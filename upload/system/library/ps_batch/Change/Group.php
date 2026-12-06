<?php
namespace PsBatch\Change;

use PsBatch\Kernel;
use PsBatch\Rounding;

class Group extends Base
{
    private $d;
    private $s;

    public function __construct(Kernel $k, array $action, Rounding $rounding)
    {
        parent::__construct($k, $action, $rounding);
        $this->d = new Table($k, 'product_discount');
        $this->s = new Table($k, 'product_special');
    }

    public function load(array $ids): array
    {
        $out = [];
        foreach ($this->prices($ids) as $pid => $price) {
            $out[$pid] = ['price' => $price, 'discount' => [], 'special' => []];
        }
        foreach ($this->d->rows(array_keys($out), $this->a['groups']) as $pid => $rows) {
            $out[$pid]['discount'] = $rows;
        }
        foreach ($this->s->rows(array_keys($out), $this->a['groups']) as $pid => $rows) {
            $out[$pid]['special'] = $rows;
        }
        return $out;
    }

    public function compute(int $pid, array $state): array
    {
        $base = $state['price'];
        $file = $this->fromFile($pid);
        $today = self::today();
        $d = $state['discount'];
        $s = $state['special'];
        $warn = [];
        $lines = [];
        $done = [];
        $first = '';
        foreach ($this->a['groups'] as $g) {
            $r = $this->group($pid, $g, $base, $file, $d, $s, $today);
            if (isset($r['skip'])) {
                $first = $first === '' ? $r['skip'] : $first;
                $lines[] = ['g' => $g, 'from' => $r['from'], 'to' => null, 'own' => $r['own'], 'skip' => $r['skip']];
                continue;
            }
            $d = $r['discount'];
            $s = $r['special'];
            $warn = array_merge($warn, $r['warn']);
            $line = ['g' => $g, 'from' => $r['from'], 'to' => $r['to'], 'own' => $r['own']];
            $lines[] = $line;
            $done[] = $line;
            if ($g === $this->k->defaultGroup() && (!$r['own'] || !self::same($r['from'], $r['to']))) {
                $warn[] = 'default_group';
            }
        }
        $display = ['price' => $base, 'groups' => $lines];
        if (!$done) {
            return self::result('skip', $first, null, null, [], $display);
        }
        $before = $this->pick($state['discount'], $state['special']);
        $after = $this->pick($d, $s);
        if ($this->equal($before, $after)) {
            return $first !== '' ? self::result('skip', $first, null, null, [], $display) : self::result('same');
        }
        if ($first !== '') {
            $warn[] = 'groups_part';
        }
        $from = $this->cascaded($before);
        $to = $this->cascaded($after);
        if ($from || $to) {
            $display['rows_from'] = $from;
            $display['rows_to'] = $to;
        }
        $before['main'] = self::money($base);
        $before['groups'] = $done;
        return self::result('changed', '', $before, $after, array_values(array_unique($warn)), $display);
    }

    public function writeMany(array $items): void
    {
        $pairs = [];
        foreach ($items as $pid => $item) {
            foreach (['discount', 'special'] as $key) {
                if (isset($item['before'][$key], $item['after'][$key])) {
                    $pairs[$key][$pid] = [$item['before'][$key], $item['after'][$key]];
                }
            }
        }
        foreach ($pairs as $key => $list) {
            $this->table($key)->write($list);
        }
        $this->touch(array_keys($items));
    }

    public function current(array $ids): array
    {
        $out = [];
        $d = [];
        $s = [];
        $ids = array_keys($this->prices($ids));
        foreach ($this->d->rows($ids, $this->a['groups']) as $pid => $rows) {
            $d[$pid] = $rows;
        }
        if ($this->cascade('special')) {
            foreach ($this->s->rows($ids, $this->a['groups']) as $pid => $rows) {
                $s[$pid] = $rows;
            }
        }
        foreach ($ids as $pid) {
            $out[$pid] = $this->pick(isset($d[$pid]) ? $d[$pid] : [], isset($s[$pid]) ? $s[$pid] : []);
        }
        return $out;
    }

    public function equal($a, $b): bool
    {
        if (!is_array($a) || !is_array($b) || !isset($a['discount'], $b['discount']) || $this->d->canon($a['discount']) !== $this->d->canon($b['discount'])) {
            return false;
        }
        return !$this->cascade('special') || $this->s->canon(isset($a['special']) ? $a['special'] : []) === $this->s->canon(isset($b['special']) ? $b['special'] : []);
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
                foreach (['discount', 'special'] as $key) {
                    if (isset($item['before'][$key], $current[$pid][$key])) {
                        $pairs[$key][$pid] = [$current[$pid][$key], $item['before'][$key]];
                    }
                }
                $out[$pid] = 'restored';
            }
        }
        $restored = [];
        foreach ($pairs as $key => $list) {
            $this->table($key)->replace($list);
            $restored = array_merge($restored, array_keys($list));
        }
        $this->touch(array_values(array_unique($restored)));
        return $out;
    }

    private function group(int $pid, int $g, float $base, ?float $file, array $d, array $s, string $today): array
    {
        $own = [];
        $best = null;
        foreach ($d as $i => $row) {
            if ((int)$row['customer_group_id'] !== $g || (int)$row['quantity'] > 1 || !Table::current($row, $today)) {
                continue;
            }
            $own[] = $i;
            if (Table::active($row, $today) && ($best === null || self::first($row, $d[$best]))) {
                $best = $i;
            }
        }
        $has = $best !== null;
        $old = $has ? (float)$d[$best]['price'] : $base;
        $skip = function ($reason) use ($old, $has) {
            return ['skip' => $reason, 'from' => $old, 'own' => $has];
        };
        if (!$has && ($this->a['missing'] === 'skip' || ($file === null && $this->a['op'] === 'round'))) {
            return $skip('group_none');
        }
        if (!$has && $file === null && $base <= 0) {
            return $skip('no_price');
        }
        $new = $this->calc($file === null ? $old : $file, 'product_discount');
        if (($code = $this->bad($new, $base)) !== '') {
            return $skip($code);
        }
        foreach ($own as $i) {
            $np = $file !== null || $i === $best ? $new : $this->calc((float)$d[$i]['price'], 'product_discount');
            if (($code = $this->bad($np, $base)) !== '') {
                return $skip($code);
            }
            $d[$i]['price'] = self::money($np);
        }
        if (!$has) {
            $d[] = $this->d->fresh($pid, $g, $new, $this->a);
        }
        $warn = $this->big($old, $new) ? ['big'] : [];
        $ratio = $old > 0 ? $new / $old : 0;
        $d = $this->follow('discount', $d, $g, $new, $ratio, $today, $warn);
        $s = $this->follow('special', $s, $g, $new, $ratio, $today, $warn);
        foreach ([$d, $s] as $rows) {
            if (is_string($rows)) {
                return $skip($rows);
            }
        }
        return ['from' => $old, 'to' => $new, 'own' => $has, 'discount' => $d, 'special' => $s, 'warn' => $warn];
    }

    private function follow(string $key, $rows, int $g, float $new, float $ratio, string $today, array &$warn)
    {
        if (is_string($rows)) {
            return $rows;
        }
        foreach ($rows as $i => $row) {
            if ((int)$row['customer_group_id'] !== $g || ($key === 'discount' && (int)$row['quantity'] <= 1) || !Table::current($row, $today)) {
                continue;
            }
            if ($this->cascade($key) && $ratio > 0) {
                $np = $this->scale((float)$row['price'], $ratio, 'product_' . $key);
                if ($np === null) {
                    return 'pretty_none';
                }
                if ($np <= 0) {
                    return 'not_positive';
                }
                $rows[$i]['price'] = self::money($np);
            } else {
                $warn[] = 'rows';
            }
            if ((float)$rows[$i]['price'] > $new - 0.00005) {
                $warn[] = 'rows_not_below';
            }
        }
        return $rows;
    }

    private function bad(?float $v, float $base): string
    {
        if ($v === null) {
            return 'pretty_none';
        }
        if ($v <= 0) {
            return 'not_positive';
        }
        if ($base > 0 && ($v > $base || self::same($v, $base))) {
            return 'group_not_below';
        }
        return '';
    }

    private static function first(array $a, array $b): bool
    {
        if ((int)$a['priority'] !== (int)$b['priority']) {
            return (int)$a['priority'] < (int)$b['priority'];
        }
        return (float)$a['price'] < (float)$b['price'];
    }

    private function pick(array $d, array $s): array
    {
        $out = ['discount' => []];
        foreach ($d as $row) {
            if ($this->cascade('discount') || (int)$row['quantity'] <= 1) {
                $out['discount'][] = $row;
            }
        }
        if ($this->cascade('special')) {
            $out['special'] = array_values($s);
        }
        return $out;
    }

    private function cascaded(array $state): array
    {
        $out = [];
        if ($this->cascade('discount')) {
            $rows = [];
            foreach ($state['discount'] as $row) {
                if ((int)$row['quantity'] > 1) {
                    $rows[] = $row;
                }
            }
            $out = self::shows($this->d, $rows);
        }
        if ($this->cascade('special') && !empty($state['special'])) {
            $out = array_merge($out, self::shows($this->s, $state['special']));
        }
        return $out;
    }

    private function cascade(string $key): bool
    {
        return !empty($this->a['cascade'][$key]);
    }

    private function table(string $key): Table
    {
        return $key === 'special' ? $this->s : $this->d;
    }
}
