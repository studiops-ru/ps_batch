<?php
namespace PsBatch\Change;

use PsBatch\Formula;
use PsBatch\Kernel;

class Options extends Edit
{
    const MODES = ['edit', 'add', 'remove'];
    const LISTS = ['select', 'radio', 'checkbox', 'image'];
    const NUMBERS = ['price' => 4, 'quantity' => 0, 'points' => 0, 'weight' => 8];
    const NUMBER_OPS = ['set', 'add', 'sub', 'mul', 'div', 'addp', 'subp'];
    const VALUES = ['quantity', 'subtract', 'price', 'price_prefix', 'points', 'points_prefix', 'weight', 'weight_prefix'];

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $dict = $k->dictionary();
        $option = isset($in['option_id']) ? (int)$in['option_id'] : 0;
        if (!$dict->has('options', $option)) {
            $errors['option_id'] = 'choose';
            return;
        }
        $a['option_id'] = $option;
        $a['option_type'] = (string)$dict->all('option_types')[$option];
        $mode = isset($in['option_mode']) && is_scalar($in['option_mode']) ? (string)$in['option_mode'] : '';
        if (!in_array($mode, self::MODES, true)) {
            $errors['option_mode'] = 'op';
            return;
        }
        $a['option_mode'] = $mode;
        $known = $dict->optionValues($option);
        $values = [];
        $asked = isset($in['value_ids']) && is_array($in['value_ids']) ? $in['value_ids'] : [];
        foreach ($asked as $v) {
            if (isset($known[(int)$v])) {
                $values[(int)$v] = (int)$v;
            }
        }
        if ($asked && !$values) {
            $errors['value_ids'] = 'no_ids';
        }
        $a['value_ids'] = array_values($values);
        $a['whole'] = !empty($in['whole']);
        $list = in_array($a['option_type'], self::LISTS, true);
        if ($mode === 'edit') {
            self::editSpec($in, $a, $errors);
        } elseif ($mode === 'add') {
            self::addSpec($in, $a, $errors, $list);
        } elseif ($list && !$a['whole'] && !$a['value_ids'] && !isset($errors['value_ids'])) {
            $errors['value_ids'] = 'no_ids';
        }
    }

    private static function editSpec(array $in, array &$a, array &$errors): void
    {
        $a['changes'] = [];
        $seen = [];
        $rows = isset($in['changes']) && is_array($in['changes']) ? array_values($in['changes']) : [];
        foreach ($rows as $i => $row) {
            $slot = 'change_' . $i;
            $field = is_array($row) && isset($row['field']) && is_scalar($row['field']) ? (string)$row['field'] : '';
            if (isset($seen[$field])) {
                $errors[$slot] = 'field_twice';
                continue;
            }
            $seen[$field] = true;
            if ($field === 'subtract' || $field === 'required') {
                $raw = isset($row['value']) && is_scalar($row['value']) ? (string)$row['value'] : '';
                if ($raw !== '0' && $raw !== '1') {
                    $errors[$slot] = 'choose';
                    continue;
                }
                $a['changes'][] = ['field' => $field, 'op' => 'set', 'value' => $raw];
                continue;
            }
            if (!isset(self::NUMBERS[$field])) {
                $errors[$slot] = 'field';
                continue;
            }
            $op = isset($row['op']) && is_scalar($row['op']) ? (string)$row['op'] : '';
            if (!in_array($op, self::NUMBER_OPS, true)) {
                $errors[$slot] = 'op';
                continue;
            }
            $value = Formula::number(isset($row['value']) ? $row['value'] : '');
            $code = Formula::check($op, $value, true);
            if ($code !== '') {
                $errors[$slot] = $code;
                continue;
            }
            $a['changes'][] = ['field' => $field, 'op' => $op, 'value' => $value];
        }
        if (!$rows) {
            $errors['change_0'] = 'field';
        }
    }

    private static function addSpec(array $in, array &$a, array &$errors, bool $list): void
    {
        if ($list && !$a['value_ids'] && !isset($errors['value_ids'])) {
            $errors['value_ids'] = 'no_ids';
        }
        $a['required'] = !empty($in['required']) ? 1 : 0;
        $a['text_value'] = !$list && isset($in['text_value']) && is_scalar($in['text_value']) ? self::enc((string)$in['text_value']) : '';
        $data = isset($in['data']) && is_array($in['data']) ? $in['data'] : [];
        $a['data'] = [
            'quantity'      => (string)max(0, isset($data['quantity']) ? (int)$data['quantity'] : 0),
            'subtract'      => !empty($data['subtract']) ? '1' : '0',
            'price'         => self::amount($data, 'price', 4, $errors),
            'price_prefix'  => isset($data['price_prefix']) && $data['price_prefix'] === '-' ? '-' : '+',
            'points'        => (string)max(0, isset($data['points']) ? (int)$data['points'] : 0),
            'points_prefix' => isset($data['points_prefix']) && $data['points_prefix'] === '-' ? '-' : '+',
            'weight'        => self::amount($data, 'weight', 8, $errors),
            'weight_prefix' => isset($data['weight_prefix']) && $data['weight_prefix'] === '-' ? '-' : '+',
        ];
    }

    private static function amount(array $data, string $key, int $decimals, array &$errors): string
    {
        $raw = isset($data[$key]) ? $data[$key] : '';
        if ($raw === '' || $raw === null) {
            return number_format(0, $decimals, '.', '');
        }
        $v = Formula::number($raw);
        if ($v === null || $v < 0) {
            $errors['data_' . $key] = 'number';
            return number_format(0, $decimals, '.', '');
        }
        return number_format($v, $decimals, '.', '');
    }

    protected function define(): array
    {
        $option = (int)$this->a['option_id'];
        $k = $this->k;
        $editing = $this->a['option_mode'] === 'edit';
        $touched = $editing ? array_column($this->a['changes'], 'field') : [];
        $poValues = in_array('value', $k->columns('product_option'), true) ? ['value', 'required'] : ['required'];
        return [
            'po'  => new Store($k, ['table' => 'product_option', 'pk' => 'product_option_id', 'key' => ['option_id'],
                'values' => $editing ? array_values(array_intersect(['required'], $touched)) : $poValues, 'where' => 'option_id = ' . $option]),
            'pov' => new Store($k, [
                'table'   => 'product_option_value',
                'pk'      => 'product_option_value_id',
                'key'     => ['option_value_id'],
                'values'  => $editing ? array_values(array_intersect(self::VALUES, $touched)) : self::VALUES,
                'numeric' => ['quantity' => 0, 'subtract' => 0, 'price' => 4, 'points' => 0, 'weight' => 8],
                'where'   => 'option_id = ' . $option,
            ]),
        ];
    }

    public function danger(): string
    {
        if ($this->a['option_mode'] !== 'remove') {
            return '';
        }
        return !$this->a['value_ids'] ? 'options_remove_all' : 'options_remove';
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        switch ($this->a['option_mode']) {
            case 'edit':
                return $this->edit($state, $warn);
            case 'add':
                return $this->add($state);
        }
        return $this->remove($state);
    }

    protected function written(array $ids): void
    {
        self::relink($this->k, $ids);
    }

    public static function relink(Kernel $k, array $ids): void
    {
        $db = $k->db();
        $pov = $k->core('product_option_value');
        $po = $k->core('product_option');
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = self::in($chunk);
            $own = [];
            $target = [];
            foreach ($db->query("SELECT product_option_id, product_id, option_id FROM `" . $po . "` WHERE product_id IN (" . $in . ")")->rows as $r) {
                $own[(int)$r['product_option_id']] = true;
                $target[(int)$r['product_id'] . '|' . (int)$r['option_id']] = (int)$r['product_option_id'];
            }
            $lost = [];
            foreach ($db->query("SELECT product_option_value_id, product_option_id, product_id, option_id FROM `" . $pov . "` WHERE product_id IN (" . $in . ")")->rows as $r) {
                $pair = (int)$r['product_id'] . '|' . (int)$r['option_id'];
                if (!isset($own[(int)$r['product_option_id']]) && isset($target[$pair])) {
                    $lost[(int)$r['product_option_value_id']] = [(int)$r['product_option_id'], $target[$pair]];
                }
            }
            if (!$lost) {
                continue;
            }
            $elsewhere = [];
            foreach (array_chunk(array_unique(array_column($lost, 0)), 500) as $part) {
                foreach ($db->query("SELECT product_option_id AS id FROM `" . $po . "` WHERE product_option_id IN (" . self::in($part) . ")")->rows as $r) {
                    $elsewhere[(int)$r['id']] = true;
                }
            }
            foreach (array_chunk($lost, 200, true) as $part) {
                $cases = '';
                $list = [];
                foreach ($part as $valueId => $link) {
                    if (!isset($elsewhere[$link[0]])) {
                        $cases .= ' WHEN ' . (int)$valueId . ' THEN ' . (int)$link[1];
                        $list[] = (int)$valueId;
                    }
                }
                if ($list) {
                    $db->query("UPDATE `" . $pov . "` SET product_option_id = CASE product_option_value_id" . $cases . " ELSE product_option_id END WHERE product_option_value_id IN (" . implode(',', $list) . ")");
                }
            }
        }
    }

    protected function view(array $state): array
    {
        $dict = $this->k->dictionary();
        $name = $dict->label('options', (int)$this->a['option_id']);
        $m = self::M;
        $out = [];
        foreach (isset($state['po']) ? $state['po'] : [] as $row) {
            $out['n:' . $name . ' ' . $m . 'required'] = $m . ((int)$row['required'] === 1 ? 'yes' : 'no');
            if (isset($row['value']) && $row['value'] !== '') {
                $out['n:' . $name] = self::dec((string)$row['value']);
            }
        }
        foreach (isset($state['pov']) ? $state['pov'] : [] as $row) {
            $key = 'n:' . $name . ': ' . $dict->label('option_values', (int)$row['option_value_id']);
            $out[$key] = (int)$row['quantity'] . ' ' . $m . 'pcs · ' . $row['price_prefix'] . self::number($row['price']) . ' ' . $m . 'money'
                . ((float)$row['points'] > 0 ? ' · ' . $row['points_prefix'] . (int)$row['points'] . ' ' . $m . 'points' : '')
                . ((float)$row['weight'] > 0 ? ' · ' . $row['weight_prefix'] . self::number($row['weight']) . ' ' . $m . 'weight' : '')
                . ((int)$row['subtract'] === 1 ? ' · ' . $m . 'subtract' : '');
        }
        return $out;
    }

    private function edit(array $state, array &$warn)
    {
        if (!$state['po'] && !$state['pov']) {
            return 'no_options';
        }
        foreach ($this->a['changes'] as $c) {
            if ($c['field'] === 'required') {
                foreach ($state['po'] as $i => $row) {
                    $state['po'][$i]['required'] = $c['value'];
                }
                continue;
            }
            foreach ($state['pov'] as $i => $row) {
                if ($this->a['value_ids'] && !in_array((int)$row['option_value_id'], $this->a['value_ids'], true)) {
                    continue;
                }
                $next = $this->next($c, (string)$row[$c['field']], $warn);
                if ($next === null) {
                    return 'too_long';
                }
                $state['pov'][$i][$c['field']] = $next;
            }
        }
        return $state;
    }

    private function next(array $c, string $old, array &$warn): ?string
    {
        if ($c['field'] === 'subtract') {
            return (string)$c['value'];
        }
        $decimals = self::NUMBERS[$c['field']];
        $v = Formula::apply($c['op'], (float)$old, (float)$c['value']);
        if ($c['field'] === 'price') {
            $v = $this->stored('product_option_value', $v);
        }
        $v = max(min(0.0, (float)$old), round($v, $decimals));
        if (!$this->k->numberFits('product_option_value', $c['field'], $v)) {
            return null;
        }
        if ($c['field'] === 'quantity' && isset($this->k->oneC()['quantity'])) {
            $warn[] = 'from_1c';
        }
        return number_format($v, $decimals, '.', '');
    }

    private function add(array $state)
    {
        $option = (int)$this->a['option_id'];
        if (!$state['po']) {
            $row = ['option_id' => (string)$option, 'required' => (string)$this->a['required']];
            if (in_array('value', $this->k->columns('product_option'), true)) {
                $row['value'] = $this->a['text_value'];
            }
            $state['po'][] = $row;
        } elseif ($this->a['text_value'] !== '' && array_key_exists('value', $state['po'][0])) {
            $state['po'][0]['value'] = $this->a['text_value'];
        }
        $have = [];
        foreach ($state['pov'] as $row) {
            $have[(int)$row['option_value_id']] = true;
        }
        foreach ($this->a['value_ids'] as $id) {
            if (isset($have[$id])) {
                continue;
            }
            $row = $this->a['data'] + ['option_id' => (string)$option, 'option_value_id' => (string)$id, 'product_option_id' => '0'];
            $row['price'] = number_format($this->stored('product_option_value', (float)$row['price']), 4, '.', '');
            $state['pov'][] = $row;
        }
        return $state;
    }

    private function remove(array $state)
    {
        if (!$state['po'] && !$state['pov']) {
            return 'no_options';
        }
        $values = $this->a['value_ids'];
        $next = [];
        foreach ($state['pov'] as $row) {
            if ($values && !in_array((int)$row['option_value_id'], $values, true)) {
                $next[] = $row;
            }
        }
        $state['pov'] = $next;
        if (!$values || (!$next && in_array($this->a['option_type'], self::LISTS, true))) {
            $state['po'] = [];
        }
        return $state;
    }
}
