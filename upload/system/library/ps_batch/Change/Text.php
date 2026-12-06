<?php
namespace PsBatch\Change;

use PsBatch\Kernel;

class Text extends Edit
{
    const FIELDS = ['name', 'description', 'tag', 'meta_title', 'meta_description', 'meta_keyword', 'meta_h1'];
    const OPS = ['set', 'fill', 'append', 'prepend', 'replace', 'clear'];

    public static function catalog(Kernel $k): array
    {
        return array_values(array_intersect(self::FIELDS, $k->columns('product_description')));
    }

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $a['languages'] = Attribute::languages($in, $k, $errors);
        $catalog = self::catalog($k);
        $a['changes'] = [];
        $seen = [];
        $rows = isset($in['changes']) && is_array($in['changes']) ? array_values($in['changes']) : [];
        foreach ($rows as $i => $row) {
            $slot = 'change_' . $i;
            $field = is_array($row) && isset($row['field']) && is_scalar($row['field']) ? (string)$row['field'] : '';
            if (!in_array($field, $catalog, true)) {
                $errors[$slot] = 'field';
                continue;
            }
            if (isset($seen[$field])) {
                $errors[$slot] = 'field_twice';
                continue;
            }
            $seen[$field] = true;
            $spec = self::textSpec($row, self::OPS, $field === 'name', $errors, $slot);
            if ($spec !== null) {
                $a['changes'][] = $spec + ['field' => $field];
            }
        }
        if (!$rows) {
            $errors['changes'] = 'no_changes';
        }
    }

    protected function define(): array
    {
        $fields = array_column($this->a['changes'], 'field');
        return ['rows' => new Store($this->k, [
            'table'  => 'product_description',
            'key'    => ['language_id'],
            'values' => $fields,
            'select' => ['name'],
            'where'  => 'language_id IN (' . self::in($this->a['languages']) . ')',
        ])];
    }

    public function chunk(): int
    {
        return in_array('description', array_column($this->a['changes'], 'field'), true) ? 100 : 500;
    }

    public function danger(): string
    {
        foreach ($this->a['changes'] as $c) {
            if ($c['op'] === 'clear') {
                return 'clear';
            }
            if ($c['op'] === 'set' && in_array($c['field'], ['name', 'description'], true) && strpos((string)$c['value'], '{') === false) {
                return 'same_text';
            }
        }
        return '';
    }

    protected function extend(array $states): array
    {
        foreach ($this->a['changes'] as $c) {
            if (strpos((string)$c['value'], '{') !== false) {
                return self::context($this->k, $states);
            }
        }
        return $states;
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        if (!$state['rows']) {
            return 'no_text_row';
        }
        $protected = $this->k->oneC();
        $ctx = isset($state['ctx']) ? $state['ctx'] : [];
        foreach ($state['rows'] as $i => $row) {
            foreach ($this->a['changes'] as $c) {
                $field = $c['field'];
                $old = isset($row[$field]) ? (string)$row[$field] : '';
                $c['value'] = self::fill($c['value'], $ctx, (string)$row['name']);
                $new = self::textOp($old, $c);
                if ($field === 'name' && trim($new) === '') {
                    return 'required';
                }
                if (!$this->k->textFits('product_description', $field, $new)) {
                    return 'too_long';
                }
                if ($new !== $old && isset($protected[$field])) {
                    $warn[] = 'from_1c';
                }
                $state['rows'][$i][$field] = $new;
            }
        }
        return $state;
    }

    protected function view(array $state): array
    {
        $dict = $this->k->dictionary();
        $many = count($this->a['languages']) > 1;
        $out = [];
        foreach (isset($state['rows']) ? $state['rows'] : [] as $row) {
            foreach ($this->a['changes'] as $c) {
                $key = 'f:' . $c['field'] . ($many ? '#' . $dict->label('language_codes', (int)$row['language_id']) : '');
                $value = isset($row[$c['field']]) ? (string)$row[$c['field']] : '';
                $out[$key] = $value === '' ? self::M . 'empty' : self::dec($value);
            }
        }
        return $out;
    }

    public static function fill(string $template, array $ctx, string $name): string
    {
        if (strpos($template, '{') === false) {
            return $template;
        }
        $map = ['{name}' => $name];
        foreach (['model', 'sku', 'manufacturer', 'category', 'price'] as $key) {
            $map['{' . $key . '}'] = isset($ctx[$key]) ? (string)$ctx[$key] : '';
        }
        return strtr($template, $map);
    }

    public static function context(Kernel $k, array $states): array
    {
        $ids = array_keys($states);
        $lang = $k->languageId();
        $hasMain = in_array('main_category', $k->columns('product_to_category'), true);
        $rows = $k->db()->query("SELECT p.product_id, p.model, p.sku, p.price, m.name AS manufacturer FROM `" . $k->core('product') . "` p
            LEFT JOIN `" . $k->core('manufacturer') . "` m ON m.manufacturer_id = p.manufacturer_id
            WHERE p.product_id IN (" . implode(',', array_map('intval', $ids)) . ")")->rows;
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $price = rtrim(rtrim(number_format((float)$r['price'], 2, '.', ''), '0'), '.');
            $states[$pid]['ctx'] = ['model' => (string)$r['model'], 'sku' => (string)$r['sku'], 'manufacturer' => (string)$r['manufacturer'], 'price' => $price, 'category' => ''];
        }
        $rows = $k->db()->query("SELECT p2c.product_id, cd.name" . ($hasMain ? ", p2c.main_category" : ", 0 AS main_category") . " FROM `" . $k->core('product_to_category') . "` p2c
            JOIN `" . $k->core('category_description') . "` cd ON cd.category_id = p2c.category_id AND cd.language_id = " . $lang . "
            WHERE p2c.product_id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY p2c.category_id")->rows;
        $main = [];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            if (!isset($states[$pid]['ctx'])) {
                continue;
            }
            if ((int)$r['main_category'] === 1 || !isset($main[$pid])) {
                $states[$pid]['ctx']['category'] = (string)$r['name'];
                $main[$pid] = (int)$r['main_category'] === 1 ? true : (isset($main[$pid]) ? $main[$pid] : false);
            }
        }
        return $states;
    }
}
