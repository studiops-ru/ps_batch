<?php
namespace PsBatch\Change;

use PsBatch\Action;
use PsBatch\Formula;
use PsBatch\Kernel;

class Field extends Edit
{
    const CORE = [
        'quantity'        => ['type' => 'number', 'decimals' => 0, 'group' => 'main'],
        'status'          => ['type' => 'bool', 'on_off' => true, 'group' => 'main'],
        'manufacturer_id' => ['type' => 'list', 'list' => 'manufacturers', 'none' => true, 'group' => 'main'],
        'model'           => ['type' => 'text', 'required' => true, 'group' => 'main'],
        'sku'             => ['type' => 'text', 'group' => 'main'],
        'upc'             => ['type' => 'text', 'group' => 'codes'],
        'ean'             => ['type' => 'text', 'group' => 'codes'],
        'jan'             => ['type' => 'text', 'group' => 'codes'],
        'isbn'            => ['type' => 'text', 'group' => 'codes'],
        'mpn'             => ['type' => 'text', 'group' => 'codes'],
        'location'        => ['type' => 'text', 'group' => 'stock'],
        'stock_status_id' => ['type' => 'list', 'list' => 'stock_statuses', 'group' => 'stock'],
        'tax_class_id'    => ['type' => 'list', 'list' => 'tax_classes', 'none' => true, 'group' => 'other'],
        'minimum'         => ['type' => 'number', 'decimals' => 0, 'min' => 1, 'group' => 'stock'],
        'subtract'        => ['type' => 'bool', 'group' => 'stock'],
        'shipping'        => ['type' => 'bool', 'group' => 'stock'],
        'date_available'  => ['type' => 'date', 'group' => 'stock'],
        'weight'          => ['type' => 'number', 'decimals' => 8, 'group' => 'size'],
        'weight_class_id' => ['type' => 'list', 'list' => 'weight_classes', 'group' => 'size'],
        'length'          => ['type' => 'number', 'decimals' => 8, 'group' => 'size'],
        'width'           => ['type' => 'number', 'decimals' => 8, 'group' => 'size'],
        'height'          => ['type' => 'number', 'decimals' => 8, 'group' => 'size'],
        'length_class_id' => ['type' => 'list', 'list' => 'length_classes', 'group' => 'size'],
        'points'          => ['type' => 'number', 'decimals' => 0, 'group' => 'other'],
        'sort_order'      => ['type' => 'number', 'decimals' => 0, 'signed' => true, 'group' => 'other'],
        'noindex'         => ['type' => 'bool', 'group' => 'other'],
    ];
    const HIDDEN = ['product_id', 'image', 'price', 'viewed', 'date_added', 'date_modified'];
    const UNIQUE = ['model', 'sku', 'upc', 'ean', 'jan', 'isbn', 'mpn'];
    const TEXT_OPS = ['set', 'append', 'prepend', 'replace', 'clear'];
    const NUMBER_OPS = ['set', 'add', 'sub', 'mul', 'div', 'addp', 'subp'];

    public static function catalog(Kernel $k): array
    {
        $types = $k->columnTypes('product');
        $out = [];
        foreach (self::CORE as $name => $def) {
            if (isset($types[$name])) {
                $out[$name] = $def + ['name' => $name];
            }
        }
        foreach ($types as $name => $type) {
            if (isset($out[$name]) || in_array($name, self::HIDDEN, true)) {
                continue;
            }
            $def = self::guess($type);
            if ($def !== null) {
                $out[$name] = $def + ['name' => $name, 'custom' => true, 'group' => 'custom'];
            }
        }
        return $out;
    }

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $catalog = self::catalog($k);
        $file = $a['source'] === 'file';
        $a['changes'] = [];
        $seen = [];
        $rows = isset($in['changes']) && is_array($in['changes']) ? array_values($in['changes']) : [];
        foreach ($rows as $i => $row) {
            $slot = 'change_' . $i;
            $name = is_array($row) && isset($row['field']) && is_scalar($row['field']) ? (string)$row['field'] : '';
            if ($name === '' && count($rows) > 1) {
                continue;
            }
            if (!isset($catalog[$name])) {
                $errors[$slot] = 'field';
                continue;
            }
            if (isset($seen[$name])) {
                $errors[$slot] = 'field_twice';
                continue;
            }
            $seen[$name] = true;
            $c = self::one($catalog[$name], $row, $k, $file, $errors, $slot);
            if ($c !== null) {
                $a['changes'][] = $c + ['field' => $name, 'custom' => !empty($catalog[$name]['custom'])];
            }
        }
        if (!$rows || (!$a['changes'] && !$errors)) {
            $errors['change_0'] = 'field';
        }
    }

    protected function define(): array
    {
        $values = [];
        $numeric = [];
        foreach ($this->a['changes'] as $c) {
            $values[] = $c['field'];
            if ($c['type'] === 'number') {
                $numeric[$c['field']] = (int)$c['decimals'];
            }
        }
        return ['product' => new Store($this->k, ['table' => 'product', 'pk' => 'product_id', 'values' => $values, 'select' => [], 'numeric' => $numeric])];
    }

    public function danger(): string
    {
        foreach ($this->a['changes'] as $c) {
            if ($c['op'] === 'clear') {
                return 'clear';
            }
        }
        return '';
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        $row = self::row($state, 'product');
        if (!$row) {
            return 'missing';
        }
        $protected = $this->k->oneC();
        foreach ($this->a['changes'] as $c) {
            $field = $c['field'];
            $old = isset($row[$field]) ? (string)$row[$field] : '';
            $new = $this->next($pid, $c, $old);
            if ($new === null) {
                return 'no_file_value';
            }
            if ($c['type'] === 'text') {
                if (!empty($c['required']) && trim($new) === '') {
                    return 'required';
                }
                if (!$this->k->textFits('product', $field, $new)) {
                    return 'too_long';
                }
                if ($c['op'] === 'set' && in_array($field, self::UNIQUE, true)) {
                    $warn[] = 'same_value';
                }
            }
            if ($c['type'] === 'number' && !$this->k->numberFits('product', $field, (float)$new)) {
                return 'too_long';
            }
            if ($new !== $old && isset($protected[$field])) {
                $warn[] = 'from_1c';
            }
            $row[$field] = $new;
        }
        $state['product'] = [$row];
        return $state;
    }

    protected function view(array $state): array
    {
        $row = self::row($state, 'product');
        $out = [];
        foreach ($this->a['changes'] as $c) {
            $key = (!empty($c['custom']) ? 'n:' : 'f:') . $c['field'];
            $out[$key] = $this->show($c, isset($row[$c['field']]) ? (string)$row[$c['field']] : '');
        }
        return $out;
    }

    private function next(int $pid, array $c, string $old): ?string
    {
        switch ($c['type']) {
            case 'number':
                if ($c['op'] === 'file') {
                    $file = $this->fromFile($pid);
                    if ($file === null) {
                        return null;
                    }
                    $v = $file;
                } else {
                    $v = Formula::apply($c['op'], (float)$old, (float)$c['value']);
                }
                $v = round($v, (int)$c['decimals']);
                if (isset($c['min'])) {
                    $v = max((float)$c['min'], $v);
                } elseif (empty($c['signed'])) {
                    $v = max(min(0.0, (float)$old), $v);
                }
                return number_format($v, (int)$c['decimals'], '.', '');
            case 'text':
                return self::textOp($old, $c);
        }
        return (string)$c['value'];
    }

    private function show(array $c, string $value): string
    {
        switch ($c['type']) {
            case 'number':
                return self::number($value);
            case 'bool':
                if (!empty($c['on_off'])) {
                    return self::M . ((int)$value === 1 ? 'on' : 'off');
                }
                return self::M . ((int)$value === 1 ? 'yes' : 'no');
            case 'list':
                return $value === '' || (int)$value === 0 ? self::M . 'none' : $this->k->dictionary()->label($c['list'], (int)$value);
            case 'date':
                return substr($value, 0, 10) === '0000-00-00' ? self::M . 'none' : substr($value, 0, 10);
        }
        return $value === '' ? self::M . 'empty' : self::dec($value);
    }

    private static function one(array $def, $row, Kernel $k, bool $file, array &$errors, string $slot): ?array
    {
        $row = is_array($row) ? $row : [];
        $op = isset($row['op']) && is_scalar($row['op']) ? (string)$row['op'] : 'set';
        $type = $def['type'];
        $base = ['type' => $type, 'op' => $op, 'value' => null];
        if (!empty($def['on_off'])) {
            $base['on_off'] = true;
        }
        if (!empty($def['signed'])) {
            $base['signed'] = true;
        }
        if ($type === 'number') {
            $base['decimals'] = $def['decimals'];
            if (isset($def['min'])) {
                $base['min'] = $def['min'];
            }
            if ($op === 'file') {
                if (!$file) {
                    $errors[$slot] = 'op';
                    return null;
                }
                return $base;
            }
            if (!in_array($op, self::NUMBER_OPS, true)) {
                $errors[$slot] = 'op';
                return null;
            }
            $value = Formula::number(isset($row['value']) ? $row['value'] : '');
            $code = Formula::check($op, $value, true);
            if ($code !== '') {
                $errors[$slot] = $code;
                return null;
            }
            $base['value'] = $value;
            return $base;
        }
        if ($type === 'text') {
            $spec = self::textSpec($row, self::TEXT_OPS, !empty($def['required']), $errors, $slot);
            if ($spec === null) {
                return null;
            }
            return $spec + ['type' => 'text', 'required' => !empty($def['required'])];
        }
        $raw = isset($row['value']) && is_scalar($row['value']) ? trim((string)$row['value']) : '';
        $base['op'] = 'set';
        if ($type === 'bool') {
            if ($raw !== '0' && $raw !== '1') {
                $errors[$slot] = 'choose';
                return null;
            }
            $base['value'] = $raw;
            return $base;
        }
        if ($type === 'date') {
            if (!Action::date($raw)) {
                $errors[$slot] = 'date';
                return null;
            }
            $base['value'] = $raw;
            return $base;
        }
        $id = (int)$raw;
        if ($raw === '' || ($id === 0 && empty($def['none'])) || ($id !== 0 && !$k->dictionary()->has($def['list'], $id))) {
            $errors[$slot] = 'choose';
            return null;
        }
        $base['value'] = (string)$id;
        $base['list'] = $def['list'];
        return $base;
    }

    private static function guess(string $type): ?array
    {
        if (preg_match('/^tinyint\(1\)/i', $type)) {
            return ['type' => 'bool'];
        }
        if (preg_match('/^(tiny|small|medium)?int/i', $type)) {
            return ['type' => 'number', 'decimals' => 0];
        }
        if (preg_match('/^(decimal|float|double)/i', $type)) {
            return ['type' => 'number', 'decimals' => 8];
        }
        if (preg_match('/^((var)?char|text)/i', $type)) {
            return ['type' => 'text'];
        }
        if (preg_match('/^date$/i', $type)) {
            return ['type' => 'date'];
        }
        return null;
    }
}
