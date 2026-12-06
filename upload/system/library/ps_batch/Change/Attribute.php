<?php
namespace PsBatch\Change;

use PsBatch\Kernel;

class Attribute extends Edit
{
    const OPS = ['set', 'fill', 'replace', 'clear'];

    public static function languages(array $in, Kernel $k, array &$errors, string $slot = 'languages'): array
    {
        $known = $k->dictionary()->languages();
        $out = [];
        foreach (isset($in['languages']) && is_array($in['languages']) ? $in['languages'] : [] as $v) {
            if (isset($known[(int)$v])) {
                $out[(int)$v] = (int)$v;
            }
        }
        if (!$out) {
            $errors[$slot] = 'languages';
        }
        return array_values($out);
    }

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $a['languages'] = self::languages($in, $k, $errors);
        $a['changes'] = [];
        $seen = [];
        $rows = isset($in['changes']) && is_array($in['changes']) ? array_values($in['changes']) : [];
        foreach ($rows as $i => $row) {
            $slot = 'change_' . $i;
            $id = is_array($row) && isset($row['attribute_id']) ? (int)$row['attribute_id'] : 0;
            if (!$k->dictionary()->has('attributes', $id)) {
                $errors[$slot] = 'choose';
                continue;
            }
            if (isset($seen[$id])) {
                $errors[$slot] = 'field_twice';
                continue;
            }
            $seen[$id] = true;
            $spec = self::textSpec($row, self::OPS, false, $errors, $slot);
            if ($spec !== null) {
                $a['changes'][] = $spec + ['attribute_id' => $id];
            }
        }
        if (!$rows) {
            $errors['changes'] = 'no_changes';
        }
    }

    protected function define(): array
    {
        $ids = array_column($this->a['changes'], 'attribute_id');
        return ['rows' => new Store($this->k, [
            'table'  => 'product_attribute',
            'key'    => ['attribute_id', 'language_id'],
            'values' => ['text'],
            'where'  => 'attribute_id IN (' . self::in($ids) . ') AND language_id IN (' . self::in($this->a['languages']) . ')',
        ])];
    }

    public function danger(): string
    {
        foreach ($this->a['changes'] as $c) {
            if ($c['op'] === 'clear') {
                return 'attribute_remove';
            }
        }
        return '';
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        $index = [];
        foreach ($state['rows'] as $i => $row) {
            $index[(int)$row['attribute_id'] . '|' . (int)$row['language_id']] = $i;
        }
        $rows = $state['rows'];
        foreach ($this->a['changes'] as $c) {
            foreach ($this->a['languages'] as $lang) {
                $key = (int)$c['attribute_id'] . '|' . $lang;
                $has = isset($index[$key]);
                if ($c['op'] === 'clear') {
                    if ($has) {
                        unset($rows[$index[$key]]);
                    }
                    continue;
                }
                if (!$has) {
                    if ($c['op'] === 'set' || $c['op'] === 'fill') {
                        $rows[] = ['attribute_id' => (string)$c['attribute_id'], 'language_id' => (string)$lang, 'text' => $c['value']];
                    }
                    continue;
                }
                $old = (string)$rows[$index[$key]]['text'];
                $next = self::textOp($old, $c);
                if ($next === $old) {
                    continue;
                }
                if (trim($next) === '') {
                    unset($rows[$index[$key]]);
                    continue;
                }
                if (!$this->k->textFits('product_attribute', 'text', $next)) {
                    return 'too_long';
                }
                $rows[$index[$key]]['text'] = $next;
            }
        }
        if (isset($this->k->oneC()['attributes'])) {
            $warn[] = 'from_1c';
        }
        $state['rows'] = array_values($rows);
        return $state;
    }

    protected function view(array $state): array
    {
        $dict = $this->k->dictionary();
        $many = count($this->a['languages']) > 1;
        $out = [];
        foreach ($this->a['changes'] as $c) {
            foreach ($this->a['languages'] as $lang) {
                $out['n:' . $dict->label('attributes', (int)$c['attribute_id']) . ($many ? ' (' . $dict->label('language_codes', $lang) . ')' : '')] = self::M . 'empty';
            }
        }
        foreach (isset($state['rows']) ? $state['rows'] : [] as $row) {
            $out['n:' . $dict->label('attributes', (int)$row['attribute_id']) . ($many ? ' (' . $dict->label('language_codes', (int)$row['language_id']) . ')' : '')] = self::dec((string)$row['text']);
        }
        return $out;
    }
}
