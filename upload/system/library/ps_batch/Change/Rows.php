<?php
namespace PsBatch\Change;

use PsBatch\Kernel;
use PsBatch\Rounding;

abstract class Rows extends Base
{
    protected $t;

    abstract protected function table(): string;

    public function __construct(Kernel $k, array $action, Rounding $rounding)
    {
        parent::__construct($k, $action, $rounding);
        $this->t = new Table($k, $this->table());
    }

    public function load(array $ids): array
    {
        $out = [];
        foreach ($this->prices($ids) as $pid => $price) {
            $out[$pid] = ['price' => $price, 'rows' => [], 'groups' => []];
        }
        foreach ($this->t->rows(array_keys($out), $this->a['groups']) as $pid => $rows) {
            $out[$pid]['rows'] = $rows;
        }
        if ($this->isSpecial() && $out) {
            $today = self::today();
            $discounts = new Table($this->k, 'product_discount');
            foreach ($discounts->rows(array_keys($out), $this->a['groups']) as $pid => $rows) {
                foreach ($rows as $row) {
                    if (!Table::active($row, $today)) {
                        continue;
                    }
                    $g = (int)$row['customer_group_id'];
                    $key = (int)$row['quantity'] <= 1 ? 'price' : 'qty';
                    $p = (float)$row['price'];
                    if (!isset($out[$pid]['groups'][$g][$key]) || $p < $out[$pid]['groups'][$g][$key]) {
                        $out[$pid]['groups'][$g][$key] = $p;
                    }
                }
            }
        }
        return $out;
    }

    public function compute(int $pid, array $state): array
    {
        $base = $state['price'];
        $rows = $state['rows'];
        $a = $this->a;
        $t = $this->t;
        $warn = [];
        $after = [];
        $today = self::today();
        if ($a['mode'] === 'set') {
            $file = $this->fromFile($pid);
            if ($file === null && $base <= 0) {
                return self::result('skip', 'no_price');
            }
            $new = $this->calc($file === null ? $base : $file, $this->table());
            if ($new === null) {
                return self::result('skip', 'pretty_none');
            }
            if ($new <= 0) {
                return self::result('skip', 'not_positive', null, null, [], $this->display($base, $rows, []));
            }
            if ($base > 0 && ($new > $base || self::same($new, $base))) {
                return self::result('skip', 'not_below', null, null, [], ['price' => $base, 'from' => [], 'to' => [$t->show($t->fresh($pid, $a['groups'][0], $new, $a))]]);
            }
            $groups = [];
            foreach ($a['groups'] as $g) {
                $limit = $this->groupLimit($state, $g);
                if ($limit !== null && ($new > $limit || self::same($new, $limit))) {
                    $warn[] = 'group_price';
                    continue;
                }
                if ($this->isSpecial() && isset($state['groups'][$g]['qty']) && $state['groups'][$g]['qty'] < $new) {
                    $warn[] = 'qty_discounts';
                }
                $groups[] = $g;
            }
            if (!$groups) {
                return self::result('skip', 'not_below_group');
            }
            foreach ($rows as $row) {
                $g = (int)$row['customer_group_id'];
                if ($a['existing'] === 'replace' && in_array($g, $groups, true) && (!$t->hasQuantity() || (int)$row['quantity'] === (int)$a['quantity'])) {
                    if ((float)$row['price'] < $new - 0.00005 && Table::current($row, $today)) {
                        $warn[] = 'worse';
                    }
                    continue;
                }
                $after[] = $row;
            }
            foreach ($groups as $g) {
                $after[] = $t->fresh($pid, $g, $new, $a);
            }
            if ($this->big($base, $new)) {
                $warn[] = 'big';
            }
        } elseif ($a['mode'] === 'change') {
            $touched = 0;
            foreach ($rows as $row) {
                if (!$this->inScope($row, $today)) {
                    $after[] = $row;
                    continue;
                }
                $touched++;
                if ($a['change_price']) {
                    $old = (float)$row['price'];
                    $np = $this->calc($old, $this->table());
                    if ($np === null) {
                        return self::result('skip', 'pretty_none');
                    }
                    if ($np <= 0) {
                        return self::result('skip', 'not_positive', null, null, [], $this->display($base, $rows, []));
                    }
                    if ($base <= 0 || $np > $base || self::same($np, $base)) {
                        return self::result('skip', 'not_below');
                    }
                    $limit = $this->groupLimit($state, (int)$row['customer_group_id']);
                    if ($limit !== null && ($np > $limit || self::same($np, $limit))) {
                        return self::result('skip', 'not_below_group');
                    }
                    if ($this->big($old, $np)) {
                        $warn[] = 'big';
                    }
                    $row['price'] = self::money($np);
                }
                if ($a['change_dates']) {
                    if (isset($a['new_start']) && $a['new_start'] !== null) {
                        $row['date_start'] = $a['new_start'];
                    }
                    if (isset($a['new_end']) && $a['new_end'] !== null) {
                        $row['date_end'] = $a['new_end'];
                    }
                    $ds = substr((string)$row['date_start'], 0, 10);
                    $de = substr((string)$row['date_end'], 0, 10);
                    if ($ds !== '0000-00-00' && $de !== '0000-00-00' && $de <= $ds) {
                        return self::result('skip', 'dates_order');
                    }
                }
                $after[] = $row;
            }
            if (!$touched) {
                return self::result('skip', 'no_rows');
            }
        } else {
            foreach ($rows as $row) {
                if (!$this->inScope($row, $today)) {
                    $after[] = $row;
                }
            }
        }
        if ($t->canon($rows) === $t->canon($after)) {
            return self::result('same');
        }
        return self::result('changed', '', $rows, $after, array_values(array_unique($warn)), $this->display($base, $rows, $after));
    }

    public function writeMany(array $items): void
    {
        $pairs = [];
        foreach ($items as $pid => $item) {
            $pairs[$pid] = [$item['before'], $item['after']];
        }
        $this->t->write($pairs);
        $this->touch(array_keys($items));
    }

    public function current(array $ids): array
    {
        $out = [];
        foreach (array_keys($this->prices($ids)) as $pid) {
            $out[$pid] = [];
        }
        foreach ($this->t->rows(array_keys($out), $this->a['groups']) as $pid => $rows) {
            $out[$pid] = $rows;
        }
        return $out;
    }

    public function equal($a, $b): bool
    {
        return is_array($a) && is_array($b) && $this->t->canon($a) === $this->t->canon($b);
    }

    public function restoreMany(array $items, array $current): array
    {
        $out = [];
        $pairs = [];
        foreach ($items as $pid => $item) {
            if (!isset($current[$pid])) {
                $out[$pid] = 'conflict';
            } elseif ($this->equal($current[$pid], $item['before'])) {
                $out[$pid] = 'already';
            } elseif (!$this->equal($current[$pid], $item['after'])) {
                $out[$pid] = 'conflict';
            } else {
                $pairs[$pid] = [$current[$pid], $item['before']];
                $out[$pid] = 'restored';
            }
        }
        $this->t->replace($pairs);
        $this->touch(array_keys($pairs));
        return $out;
    }

    private function isSpecial(): bool
    {
        return $this->t->name() === 'product_special';
    }

    private function groupLimit(array $state, int $group): ?float
    {
        if (!$this->isSpecial() || !isset($state['groups'][$group]['price'])) {
            return null;
        }
        return (float)$state['groups'][$group]['price'];
    }

    private function inScope(array $row, string $today): bool
    {
        $a = $this->a;
        if (!in_array((int)$row['customer_group_id'], $a['groups'], true)) {
            return false;
        }
        if ($this->t->hasQuantity() && $a['qty_filter'] !== null && (int)$row['quantity'] !== (int)$a['qty_filter']) {
            return false;
        }
        if ($a['mode'] === 'delete') {
            return $a['scope'] === 'all' || !Table::current($row, $today);
        }
        return $a['scope'] === 'all' || Table::current($row, $today);
    }

    private function display(float $base, array $before, array $after): array
    {
        return ['price' => $base, 'from' => self::shows($this->t, $before), 'to' => self::shows($this->t, $after)];
    }
}
