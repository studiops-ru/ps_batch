<?php
namespace PsBatch\Change;

use PsBatch\Kernel;
use PsBatch\Rounding;

class Price extends Base
{
    const TABLES = ['special' => 'product_special', 'discount' => 'product_discount'];

    private $tables = [];

    public function __construct(Kernel $k, array $action, Rounding $rounding)
    {
        parent::__construct($k, $action, $rounding);
        foreach (self::TABLES as $key => $table) {
            if (!empty($action['cascade'][$key])) {
                $this->tables[$key] = new Table($k, $table);
            }
        }
    }

    public function load(array $ids): array
    {
        $out = [];
        foreach ($this->prices($ids) as $pid => $price) {
            $out[$pid] = ['price' => $price, 'max_row' => null, 'rows' => []];
        }
        if (!$out) {
            return $out;
        }
        $db = $this->k->db();
        foreach (self::TABLES as $key => $table) {
            if (isset($this->tables[$key])) {
                foreach ($this->tables[$key]->rows(array_keys($out)) as $pid => $rows) {
                    $out[$pid]['rows'][$key] = $rows;
                }
                continue;
            }
            $rows = $db->query("SELECT product_id, MAX(price) AS mx FROM `" . $this->k->core($table) . "` WHERE product_id IN (" . self::in(array_keys($out)) . ")
                AND (date_end = '0000-00-00' OR date_end > CURDATE()) GROUP BY product_id")->rows;
            foreach ($rows as $r) {
                $pid = (int)$r['product_id'];
                $mx = (float)$r['mx'];
                if ($out[$pid]['max_row'] === null || $mx > $out[$pid]['max_row']) {
                    $out[$pid]['max_row'] = $mx;
                }
            }
        }
        return $out;
    }

    public function compute(int $pid, array $state): array
    {
        $base = $state['price'];
        $file = $this->fromFile($pid);
        $new = $this->calc($file === null ? $base : $file, 'product');
        if ($new === null) {
            return self::result('skip', 'pretty_none');
        }
        if ($new <= 0) {
            return self::result('skip', 'not_positive', null, null, [], ['from' => $base, 'to' => $new]);
        }
        $before = ['price' => self::money($base)];
        $after = ['price' => self::money($new)];
        $warn = [];
        $changed = !self::same($base, $new);
        $ratio = $base > 0 ? $new / $base : 0;
        $today = self::today();
        $rowsFrom = [];
        $rowsTo = [];
        foreach ($this->tables as $key => $t) {
            $rows = isset($state['rows'][$key]) ? $state['rows'][$key] : [];
            $next = [];
            foreach ($rows as $row) {
                if ($ratio > 0 && Table::current($row, $today)) {
                    $np = $this->scale((float)$row['price'], $ratio, self::TABLES[$key]);
                    if ($np === null) {
                        return self::result('skip', 'pretty_none');
                    }
                    if ($np <= 0) {
                        return self::result('skip', 'not_positive', null, null, [], ['from' => $base, 'to' => $new]);
                    }
                    if ($np > $new - 0.00005) {
                        $warn[] = 'rows_not_below';
                    }
                    $row['price'] = self::money($np);
                }
                $next[] = $row;
            }
            $before[$key] = $rows;
            $after[$key] = $next;
            if ($t->canon($rows) !== $t->canon($next)) {
                $changed = true;
            }
            $rowsFrom = array_merge($rowsFrom, self::shows($t, $rows));
            $rowsTo = array_merge($rowsTo, self::shows($t, $next));
        }
        if (!$changed) {
            return self::result('same');
        }
        if ($this->big($base, $new)) {
            $warn[] = 'big';
        }
        if (isset($this->k->oneC()['price'])) {
            $warn[] = 'from_1c';
        }
        if ($state['max_row'] !== null) {
            $warn[] = 'rows';
            if ($state['max_row'] >= $new) {
                $warn[] = 'rows_not_below';
            }
        }
        $display = ['from' => $base, 'to' => $new];
        if ($this->tables) {
            $display['rows_from'] = $rowsFrom;
            $display['rows_to'] = $rowsTo;
        }
        return self::result('changed', '', $before, $after, array_values(array_unique($warn)), $display);
    }

    public function writeMany(array $items): void
    {
        $prices = [];
        $pairs = [];
        foreach ($items as $pid => $item) {
            $prices[(int)$pid] = (float)$item['after']['price'];
            foreach ($this->tables as $key => $t) {
                if (isset($item['before'][$key])) {
                    $pairs[$key][$pid] = [$item['before'][$key], $item['after'][$key]];
                }
            }
        }
        $this->setPrices($prices);
        foreach ($pairs as $key => $list) {
            $this->tables[$key]->write($list);
        }
        $this->touch(array_keys($items));
    }

    public function current(array $ids): array
    {
        $out = [];
        foreach ($this->prices($ids) as $pid => $price) {
            $out[$pid] = ['price' => self::money($price)];
            foreach ($this->tables as $key => $t) {
                $out[$pid][$key] = [];
            }
        }
        foreach ($this->tables as $key => $t) {
            foreach ($t->rows(array_keys($out)) as $pid => $rows) {
                $out[$pid][$key] = $rows;
            }
        }
        return $out;
    }

    public function equal($a, $b): bool
    {
        if (!is_array($a) || !is_array($b) || !isset($a['price'], $b['price']) || !self::same((float)$a['price'], (float)$b['price'])) {
            return false;
        }
        foreach ($this->tables as $key => $t) {
            if ($t->canon(isset($a[$key]) ? $a[$key] : []) !== $t->canon(isset($b[$key]) ? $b[$key] : [])) {
                return false;
            }
        }
        return true;
    }

    public function restoreMany(array $items, array $current): array
    {
        $out = [];
        $prices = [];
        $pairs = [];
        foreach ($items as $pid => $item) {
            if (!isset($current[$pid])) {
                $out[$pid] = 'conflict';
            } elseif ($this->equal($current[$pid], $item['before'])) {
                $out[$pid] = 'already';
            } elseif (!$this->equal($current[$pid], $item['after'])) {
                $out[$pid] = 'conflict';
            } else {
                $prices[(int)$pid] = (float)$item['before']['price'];
                foreach ($this->tables as $key => $t) {
                    if (isset($item['before'][$key])) {
                        $pairs[$key][$pid] = [$current[$pid][$key], $item['before'][$key]];
                    }
                }
                $out[$pid] = 'restored';
            }
        }
        $this->setPrices($prices);
        foreach ($pairs as $key => $list) {
            $this->tables[$key]->replace($list);
        }
        $this->touch(array_keys($prices));
        return $out;
    }

    private function setPrices(array $prices): void
    {
        foreach (array_chunk($prices, 500, true) as $chunk) {
            $cases = [];
            foreach ($chunk as $pid => $price) {
                $cases[] = "WHEN " . (int)$pid . " THEN '" . self::money($price) . "'";
            }
            $this->k->db()->query("UPDATE `" . $this->k->core('product') . "` SET price = CASE product_id " . implode(' ', $cases) . " ELSE price END
                WHERE product_id IN (" . self::in(array_keys($chunk)) . ")");
        }
    }
}
