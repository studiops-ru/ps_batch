<?php
namespace PsBatch;

class Action
{
    const TARGETS = ['price', 'group', 'special', 'discount', 'option', 'field', 'text', 'seo', 'link', 'attribute', 'reward', 'options', 'image', 'copy'];
    const EDITS = [
        'field'     => Change\Field::class,
        'text'      => Change\Text::class,
        'seo'       => Change\Seo::class,
        'link'      => Change\Link::class,
        'attribute' => Change\Attribute::class,
        'reward'    => Change\Reward::class,
        'options'   => Change\Options::class,
        'image'     => Change\Image::class,
        'copy'      => Change\Copy::class,
    ];
    const MODES = ['set', 'change', 'delete'];

    public static function normalize(array $in, Kernel $k): array
    {
        $errors = [];
        $str = function ($key, $default = '') use ($in) {
            return isset($in[$key]) && is_scalar($in[$key]) ? trim((string)$in[$key]) : $default;
        };
        $file = $str('source') === 'file';
        $target = $str('target', 'price');
        if ($target === 'price' && $str('price_for') === 'groups') {
            $target = 'group';
        }
        if (!in_array($target, self::TARGETS, true) || ($file && $target === 'option')) {
            $target = 'price';
        }
        $rows = $target === 'special' || $target === 'discount';
        $mode = $rows ? ($file ? 'set' : $str('mode', 'set')) : 'change';
        if (!in_array($mode, self::MODES, true)) {
            $mode = 'set';
        }
        $a = [
            'source'       => $file ? 'file' : 'filter',
            'target'       => $target,
            'mode'         => $mode,
            'op'           => $str('op', 'addp'),
            'value'        => Formula::number($str('value')),
            'groups'       => [],
            'date_start'   => '0000-00-00',
            'date_end'     => '0000-00-00',
            'priority'     => 1,
            'quantity'     => 1,
            'existing'     => $str('existing') === 'add' ? 'add' : 'replace',
            'scope'        => 'current',
            'change_price' => true,
            'change_dates' => false,
            'qty_filter'   => null,
            'new_start'    => null,
            'new_end'      => null,
            'cascade'      => ['special' => false, 'discount' => false],
            'option_id'    => 0,
            'keep_zero'    => true,
            'missing'      => $str('missing') === 'skip' ? 'skip' : 'create',
            'rounding'     => Rounding::fromArray(isset($in['rounding']) && is_array($in['rounding']) ? $in['rounding'] : [], $k->settings()->all())->toArray(),
        ];

        if (isset(self::EDITS[$target])) {
            $a['op'] = '';
            $a['value'] = null;
            $class = self::EDITS[$target];
            $class::spec($in, $k, $a, $errors);
            return ['action' => $a, 'errors' => $errors];
        }

        if ($target === 'price' || $target === 'group') {
            $a['cascade'] = ['special' => !empty($in['cascade_special']), 'discount' => !empty($in['cascade_discount'])];
        }
        if ($target === 'option') {
            $a['option_id'] = max(0, (int)$str('option_id', '0'));
            $a['keep_zero'] = !isset($in['keep_zero']) || (bool)$in['keep_zero'];
            $a['rounding']['pretty'] = 'no';
            if ($a['option_id'] > 0) {
                $found = false;
                foreach ($k->options() as $o) {
                    $found = $found || $o['id'] === $a['option_id'];
                }
                if (!$found) {
                    $errors['option_id'] = 'option';
                }
            }
        }

        if ($rows || $target === 'group') {
            $known = $k->customerGroups();
            foreach (isset($in['groups']) && is_array($in['groups']) ? $in['groups'] : [] as $g) {
                if (isset($known[(int)$g])) {
                    $a['groups'][(int)$g] = (int)$g;
                }
            }
            $a['groups'] = array_values($a['groups']);
            if (!$a['groups']) {
                $errors['groups'] = 'groups';
            }
        }
        if ($rows) {
            if ($mode === 'delete') {
                $a['scope'] = $str('scope') === 'expired' ? 'expired' : 'all';
            } else {
                $a['scope'] = $str('scope') === 'all' ? 'all' : 'current';
            }
            if ($mode === 'change') {
                $a['change_price'] = !isset($in['change_price']) || (bool)$in['change_price'];
                $a['change_dates'] = !empty($in['change_dates']);
                if (!$a['change_price'] && !$a['change_dates']) {
                    $errors['change_price'] = 'nothing';
                }
            }
            if ($mode === 'set' || ($mode === 'change' && $a['change_dates'])) {
                $dates = [];
                foreach (['date_start', 'date_end'] as $key) {
                    $v = $str($key);
                    if ($v === '') {
                        continue;
                    }
                    if (!self::date($v)) {
                        $errors[$key] = 'date';
                    } else {
                        $dates[$key] = $v;
                    }
                }
                if (!isset($errors['date_end']) && isset($dates['date_end'])) {
                    if ($dates['date_end'] <= date('Y-m-d')) {
                        $errors['date_end'] = 'date_past';
                    } elseif (isset($dates['date_start']) && $dates['date_end'] <= $dates['date_start']) {
                        $errors['date_end'] = 'order';
                    }
                }
                if ($mode === 'set') {
                    $a['date_start'] = isset($dates['date_start']) ? $dates['date_start'] : '0000-00-00';
                    $a['date_end'] = isset($dates['date_end']) ? $dates['date_end'] : '0000-00-00';
                } else {
                    $a['new_start'] = isset($dates['date_start']) ? $dates['date_start'] : null;
                    $a['new_end'] = isset($dates['date_end']) ? $dates['date_end'] : null;
                    if (!$dates && !isset($errors['date_start']) && !isset($errors['date_end'])) {
                        $errors['date_end'] = 'dates_empty';
                    }
                }
            }
            if ($mode === 'set' && $target === 'special') {
                $p = $str('priority', '1');
                if (!preg_match('/^\d{1,5}$/', $p)) {
                    $errors['priority'] = 'priority';
                } else {
                    $a['priority'] = (int)$p;
                }
            }
            if ($target === 'discount') {
                if ($mode === 'set') {
                    $q = $str('quantity', '1');
                    if (!preg_match('/^\d{1,6}$/', $q) || (int)$q < 1) {
                        $errors['quantity'] = 'quantity';
                    } else {
                        $a['quantity'] = (int)$q;
                    }
                } else {
                    $q = $str('qty_filter');
                    if ($q !== '') {
                        if (!preg_match('/^\d{1,6}$/', $q) || (int)$q < 1) {
                            $errors['qty_filter'] = 'quantity';
                        } else {
                            $a['qty_filter'] = (int)$q;
                        }
                    }
                }
            }
        }

        $needsFormula = !$rows || $mode === 'set' || ($mode === 'change' && $a['change_price']);
        if ($needsFormula) {
            $code = Formula::check($a['op'], $a['value'], $target === 'option');
            if ($code === 'op') {
                $errors['op'] = 'op';
            } elseif ($code !== '') {
                $errors['value'] = $code;
            } elseif ($rows && $mode === 'set' && !$file && in_array($a['op'], ['add', 'addp', 'round'], true)) {
                $errors['op'] = 'op_set';
            }
            if ($a['op'] === 'round') {
                $a['value'] = null;
            }
        } else {
            $a['op'] = '';
            $a['value'] = null;
        }
        return ['action' => $a, 'errors' => $errors];
    }

    public static function date(string $v): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[1] >= 2000 && (int)$m[1] <= 2100;
    }

    public static function engine(Kernel $k, array $a): Change\Base
    {
        $rounding = new Rounding($a['rounding']['precision'], $a['rounding']['mode'], $a['target'] === 'option' ? 'no' : $a['rounding']['pretty']);
        if (isset(self::EDITS[$a['target']])) {
            $class = self::EDITS[$a['target']];
            return new $class($k, $a, $rounding);
        }
        if ($a['target'] === 'special') {
            return new Change\Special($k, $a, $rounding);
        }
        if ($a['target'] === 'discount') {
            return new Change\Discount($k, $a, $rounding);
        }
        if ($a['target'] === 'option') {
            return new Change\Option($k, $a, $rounding);
        }
        if ($a['target'] === 'group') {
            return new Change\Group($k, $a, $rounding);
        }
        return new Change\Price($k, $a, $rounding);
    }
}
