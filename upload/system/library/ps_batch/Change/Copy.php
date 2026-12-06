<?php
namespace PsBatch\Change;

use PsBatch\Kernel;

class Copy extends Edit
{
    const GROUPS = [
        'category'  => ['table' => 'product_to_category', 'key' => ['category_id']],
        'attribute' => ['table' => 'product_attribute', 'key' => ['attribute_id', 'language_id'], 'values' => ['text']],
        'gallery'   => ['table' => 'product_image', 'pk' => 'product_image_id', 'key' => ['image'], 'values' => ['sort_order'], 'numeric' => ['sort_order' => 0]],
        'special'   => ['table' => 'product_special', 'pk' => 'product_special_id', 'key' => ['customer_group_id', 'priority', 'price', 'date_start', 'date_end'], 'numeric' => ['price' => 4]],
        'discount'  => ['table' => 'product_discount', 'pk' => 'product_discount_id', 'key' => ['customer_group_id', 'quantity', 'priority', 'price', 'date_start', 'date_end'], 'numeric' => ['price' => 4]],
        'reward'    => ['table' => 'product_reward', 'pk' => 'product_reward_id', 'key' => ['customer_group_id'], 'values' => ['points']],
        'store'     => ['table' => 'product_to_store', 'key' => ['store_id']],
        'layout'    => ['table' => 'product_to_layout', 'key' => ['store_id'], 'values' => ['layout_id']],
        'filter'    => ['table' => 'product_filter', 'key' => ['filter_id']],
        'download'  => ['table' => 'product_to_download', 'key' => ['download_id']],
        'related'   => ['table' => 'product_related', 'key' => ['related_id'], 'ignore' => true],
    ];
    const OPTION = 'option';
    const BOOLS = ['status', 'subtract', 'shipping', 'noindex'];

    private $donor = null;

    public static function fields(Kernel $k): array
    {
        return array_merge(array_keys(Field::catalog($k)), ['price', 'image']);
    }

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $donor = isset($in['donor_id']) ? (int)$in['donor_id'] : 0;
        if (!$k->dictionary()->productNames([$donor])) {
            $errors['donor_id'] = 'choose';
        }
        $a['donor_id'] = $donor;
        $a['copy_mode'] = isset($in['copy_mode']) && $in['copy_mode'] === 'add' ? 'add' : 'replace';
        $pick = function ($key, array $allowed) use ($in) {
            $out = [];
            foreach (isset($in[$key]) && is_array($in[$key]) ? $in[$key] : [] as $v) {
                if (is_scalar($v) && in_array((string)$v, $allowed, true)) {
                    $out[(string)$v] = (string)$v;
                }
            }
            return array_values($out);
        };
        $a['fields'] = $pick('fields', self::fields($k));
        $a['desc'] = $pick('desc', Text::catalog($k));
        $a['copy_groups'] = $pick('copy_groups', array_merge(array_keys(self::GROUPS), [self::OPTION]));
        $a['prune_options'] = $a['copy_mode'] === 'replace' && in_array(self::OPTION, $a['copy_groups'], true) && !empty($in['prune_options']);
        if (!$a['fields'] && !$a['desc'] && !$a['copy_groups']) {
            $errors['copy_groups'] = 'no_copy';
        }
    }

    protected function define(): array
    {
        $k = $this->k;
        $out = [];
        $replace = $this->a['copy_mode'] === 'replace';
        if ($this->a['fields']) {
            $numeric = [];
            foreach ($this->a['fields'] as $f) {
                if (in_array($f, ['price', 'weight', 'length', 'width', 'height'], true)) {
                    $numeric[$f] = 4;
                }
            }
            $out['product'] = new Store($k, ['table' => 'product', 'pk' => 'product_id', 'values' => $this->a['fields'], 'select' => [], 'numeric' => $numeric]);
        }
        if ($this->a['desc']) {
            $out['description'] = new Store($k, ['table' => 'product_description', 'key' => ['language_id'], 'values' => $this->a['desc'], 'select' => []]);
        }
        foreach ($this->a['copy_groups'] as $g) {
            if ($g === self::OPTION) {
                $poValues = in_array('value', $k->columns('product_option'), true) ? ['value', 'required'] : ['required'];
                $out['po'] = new Store($k, ['table' => 'product_option', 'pk' => 'product_option_id', 'key' => ['option_id'], 'values' => $replace ? $poValues : []]);
                $out['pov'] = new Store($k, ['table' => 'product_option_value', 'pk' => 'product_option_value_id', 'key' => ['option_id', 'option_value_id'],
                    'values' => $replace ? Options::VALUES : [], 'numeric' => ['quantity' => 0, 'subtract' => 0, 'price' => 4, 'points' => 0, 'weight' => 8]]);
                continue;
            }
            $def = self::GROUPS[$g];
            if ($g === 'category' && in_array('main_category', $k->columns('product_to_category'), true)) {
                $def['values'] = ['main_category'];
            }
            $out[$g] = new Store($k, $def);
            if ($g === 'related') {
                $out['back'] = new Store($k, ['table' => 'product_related', 'owner' => 'related_id', 'key' => ['product_id'], 'ignore' => true]);
            }
        }
        return $out;
    }

    public function chunk(): int
    {
        return in_array('description', $this->a['desc'], true) ? 100 : 500;
    }

    public function danger(): string
    {
        if (!empty($this->a['prune_options'])) {
            return 'copy_options_remove';
        }
        return $this->a['copy_mode'] === 'replace' ? 'copy_replace' : '';
    }

    protected function written(array $ids): void
    {
        if (in_array(self::OPTION, $this->a['copy_groups'], true)) {
            Options::relink($this->k, $ids);
        }
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        if ($pid === (int)$this->a['donor_id']) {
            return 'donor';
        }
        $donor = $this->donorState();
        if (!$donor) {
            return 'missing';
        }
        $replace = $this->a['copy_mode'] === 'replace';
        foreach ($this->stores as $name => $store) {
            if ($name === 'back') {
                continue;
            }
            $source = $donor[$name];
            if ($name === 'product' || $name === 'description') {
                $state[$name] = $this->overlay($store, $name, $state[$name], $source, $replace, $warn);
                continue;
            }
            if ($name === 'related') {
                $source = array_values(array_filter($source, function ($r) use ($pid) {
                    return (int)$r['related_id'] !== $pid;
                }));
            }
            if (!$source && $replace) {
                $warn[] = 'donor_empty';
                continue;
            }
            $keep = $name === 'po' || $name === 'pov' ? empty($this->a['prune_options']) : !$replace;
            $next = $this->merge($store, $state[$name], $source, $replace, $keep);
            if ($name === 'related') {
                $also = [];
                if ($replace) {
                    $wanted = array_map(function ($r) {
                        return (int)$r['related_id'];
                    }, $source);
                    foreach ($state['back'] as $row) {
                        if (!in_array((int)$row['product_id'], $wanted, true)) {
                            $also[] = (int)$row['product_id'];
                        }
                    }
                }
                $state['back'] = Link::mirror($state['back'], $state[$name], $next, $also);
            }
            if ($name === 'category') {
                $next = Link::mainFix($this->k, $state[$name], $next);
            }
            if ($store->canon($state[$name]) !== $store->canon($next)) {
                $protected = ['category' => 'category', 'attribute' => 'attributes', 'pov' => 'quantity'];
                if (isset($protected[$name], $this->k->oneC()[$protected[$name]])) {
                    $warn[] = 'from_1c';
                }
            }
            $state[$name] = $next;
        }
        return $state;
    }

    protected function view(array $state): array
    {
        $out = [];
        $m = self::M;
        $catalog = Field::CORE + ['price' => [], 'image' => []];
        foreach (self::row($state, 'product') as $col => $value) {
            if ($col === 'product_id') {
                continue;
            }
            $text = is_numeric($value) && strpos((string)$value, '.') !== false ? self::number($value) : self::dec((string)$value);
            $out[(isset($catalog[$col]) ? 'f:' : 'n:') . $col] = (string)$value === '' ? $m . 'empty' : $text;
        }
        foreach (isset($state['description']) ? $state['description'] : [] as $row) {
            foreach ($this->a['desc'] as $col) {
                $out['f:' . $col . '#' . $this->k->dictionary()->label('language_codes', (int)$row['language_id'])] = isset($row[$col]) && $row[$col] !== '' ? self::dec((string)$row[$col]) : $m . 'empty';
            }
        }
        foreach ($this->stores as $name => $s) {
            if ($name !== 'product' && $name !== 'description' && $name !== 'back' && $name !== 'po') {
                $rows = isset($state[$name]) ? $state[$name] : [];
                $out['f:link_' . $name] = $rows ? $this->describe($name, $rows) : $m . 'empty';
            }
        }
        return $out;
    }

    private function describe(string $name, array $rows): string
    {
        $d = $this->k->dictionary();
        $money = function ($v) {
            return self::number($v);
        };
        $names = $name === 'related' ? $d->productNames(array_column($rows, 'related_id')) : [];
        $parts = [];
        foreach ($rows as $r) {
            switch ($name) {
                case 'category':
                    $parts[] = $d->label('categories', (int)$r['category_id']) . (!empty($r['main_category']) ? ' ' . self::M . 'main' : '');
                    break;
                case 'attribute':
                    $parts[] = $d->label('attributes', (int)$r['attribute_id']) . ': ' . self::dec((string)$r['text']);
                    break;
                case 'gallery':
                    $parts[] = (string)$r['image'];
                    break;
                case 'special':
                    $parts[] = $d->label('groups', (int)$r['customer_group_id']) . ': ' . $money($r['price']);
                    break;
                case 'discount':
                    $parts[] = $d->label('groups', (int)$r['customer_group_id']) . ' ×' . (int)$r['quantity'] . ': ' . $money($r['price']);
                    break;
                case 'reward':
                    $parts[] = $d->label('groups', (int)$r['customer_group_id']) . ': ' . (int)$r['points'];
                    break;
                case 'store':
                    $parts[] = $d->label('stores', (int)$r['store_id']);
                    break;
                case 'layout':
                    $parts[] = $d->label('stores', (int)$r['store_id']) . ': ' . ((int)$r['layout_id'] ? $d->label('layouts', (int)$r['layout_id']) : self::M . 'none');
                    break;
                case 'filter':
                    $parts[] = $d->label('filters', (int)$r['filter_id']);
                    break;
                case 'download':
                    $parts[] = $d->label('downloads', (int)$r['download_id']);
                    break;
                case 'related':
                    $parts[] = isset($names[(int)$r['related_id']]) ? $names[(int)$r['related_id']] : '#' . (int)$r['related_id'];
                    break;
                case 'pov':
                    $parts[] = $d->label('options', (int)$r['option_id']) . ': ' . $d->label('option_values', (int)$r['option_value_id']) . ' (' . (int)$r['quantity'] . ' ' . self::M . 'pcs)';
                    break;
            }
        }
        sort($parts, SORT_STRING);
        return implode('; ', $parts);
    }

    private function donorState(): array
    {
        if ($this->donor === null) {
            $id = (int)$this->a['donor_id'];
            $this->donor = [];
            foreach ($this->stores as $name => $store) {
                if ($name === 'back') {
                    continue;
                }
                $rows = $store->rows([$id]);
                $this->donor[$name] = isset($rows[$id]) ? $rows[$id] : [];
            }
            if (isset($this->stores['product']) && !$this->donor['product']) {
                $this->donor = [];
            }
        }
        return $this->donor;
    }

    private function overlay(Store $store, string $name, array $rows, array $source, bool $replace, array &$warn): array
    {
        $columns = $name === 'product' ? $this->a['fields'] : $this->a['desc'];
        $protected = $this->k->oneC();
        $byKey = [];
        foreach ($source as $row) {
            $byKey[$store->keyOf($row)] = $row;
        }
        foreach ($rows as $i => $row) {
            $key = $store->keyOf($row);
            if (!isset($byKey[$key])) {
                continue;
            }
            foreach ($columns as $col) {
                $value = array_key_exists($col, $byKey[$key]) ? $byKey[$key][$col] : null;
                $old = array_key_exists($col, $row) ? $row[$col] : null;
                if ($value === null || trim((string)$value) === '') {
                    $warn[] = 'donor_empty';
                    continue;
                }
                if (!$replace && !$this->blank($col, $old)) {
                    continue;
                }
                if ((string)$old !== (string)$value) {
                    if (in_array($col, Field::UNIQUE, true)) {
                        $warn[] = 'same_value';
                    }
                    if (isset($protected[$col])) {
                        $warn[] = 'from_1c';
                    }
                }
                $rows[$i][$col] = $value;
            }
        }
        return $rows;
    }

    private function blank(string $col, $value): bool
    {
        if ($value === null || trim((string)$value) === '' || substr((string)$value, 0, 10) === '0000-00-00') {
            return true;
        }
        return is_numeric($value) && (float)$value === 0.0 && !in_array($col, self::BOOLS, true);
    }

    private function merge(Store $store, array $rows, array $source, bool $replace, bool $keep): array
    {
        $byKey = [];
        foreach ($source as $row) {
            $byKey[$store->keyOf($row)] = $row;
        }
        $next = [];
        foreach ($rows as $row) {
            $key = $store->keyOf($row);
            if (isset($byKey[$key])) {
                $next[] = $replace ? $store->valuesOf($byKey[$key]) + $row : $row;
                unset($byKey[$key]);
            } elseif ($keep) {
                $next[] = $row;
            }
        }
        foreach ($byKey as $row) {
            $row = $store->bare($row);
            if (array_key_exists('product_option_id', $row)) {
                $row['product_option_id'] = '0';
            }
            if (!$replace && array_key_exists('main_category', $row)) {
                $row['main_category'] = '0';
            }
            $next[] = $row;
        }
        return $next;
    }
}
