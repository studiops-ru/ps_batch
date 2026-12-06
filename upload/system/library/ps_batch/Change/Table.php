<?php
namespace PsBatch\Change;

use PsBatch\Kernel;

class Table
{
    private $k;
    private $name;
    private $pk;
    private $qty;

    public function __construct(Kernel $k, string $name)
    {
        $this->k = $k;
        $this->name = $name;
        $this->pk = $name . '_id';
        $this->qty = $name === 'product_discount';
    }

    public function name(): string
    {
        return $this->name;
    }

    public function pk(): string
    {
        return $this->pk;
    }

    public function hasQuantity(): bool
    {
        return $this->qty;
    }

    public function rows(array $ids, ?array $groups = null): array
    {
        $out = [];
        if (!$ids || ($groups !== null && !$groups)) {
            return $out;
        }
        $sql = "SELECT * FROM `" . $this->k->core($this->name) . "` WHERE product_id IN (" . self::in($ids) . ")"
            . ($groups !== null ? " AND customer_group_id IN (" . self::in($groups) . ")" : '') . " ORDER BY `" . $this->pk . "`";
        foreach ($this->k->db()->query($sql)->rows as $r) {
            $out[(int)$r['product_id']][] = $r;
        }
        return $out;
    }

    public function core(array $row): array
    {
        return [
            (int)$row['customer_group_id'],
            $this->qty ? (int)$row['quantity'] : 0,
            (int)$row['priority'],
            self::money((float)$row['price']),
            substr((string)$row['date_start'], 0, 10),
            substr((string)$row['date_end'], 0, 10),
        ];
    }

    public function canon(array $rows): string
    {
        $list = [];
        foreach ($rows as $row) {
            $list[] = implode('|', $this->core($row));
        }
        sort($list, SORT_STRING);
        return implode(';', $list);
    }

    public function show(array $row): array
    {
        return [
            'g'  => (int)$row['customer_group_id'],
            'q'  => $this->qty ? (int)$row['quantity'] : 0,
            'p'  => (float)$row['price'],
            'ds' => substr((string)$row['date_start'], 0, 10),
            'de' => substr((string)$row['date_end'], 0, 10),
            't'  => $this->qty ? 'd' : 's',
        ];
    }

    public function fresh(int $pid, int $group, float $price, array $a): array
    {
        $row = ['product_id' => (string)$pid, 'customer_group_id' => (string)$group];
        if ($this->qty) {
            $row['quantity'] = (string)(int)$a['quantity'];
        }
        $row['priority'] = (string)(int)$a['priority'];
        $row['price'] = self::money($price);
        $row['date_start'] = $a['date_start'];
        $row['date_end'] = $a['date_end'];
        return $row;
    }

    public static function open(array $row): bool
    {
        $end = substr((string)$row['date_end'], 0, 10);
        return $end === '' || $end === '0000-00-00';
    }

    public static function current(array $row, string $today): bool
    {
        return self::open($row) || substr((string)$row['date_end'], 0, 10) > $today;
    }

    public static function active(array $row, string $today): bool
    {
        $start = substr((string)$row['date_start'], 0, 10);
        return self::current($row, $today) && ($start === '' || $start === '0000-00-00' || $start <= $today);
    }

    public function write(array $items): void
    {
        $gone = [];
        $updates = [];
        $inserts = [];
        foreach ($items as $pid => $pair) {
            $old = [];
            foreach ($pair[0] as $row) {
                $old[(int)$row[$this->pk]] = $row;
            }
            $keep = [];
            foreach ($pair[1] as $row) {
                $id = isset($row[$this->pk]) ? (int)$row[$this->pk] : 0;
                if ($id && isset($old[$id])) {
                    $keep[$id] = true;
                    if ($this->core($row) !== $this->core($old[$id])) {
                        $updates[$id] = $row;
                    }
                    continue;
                }
                $row['product_id'] = (string)(int)$pid;
                $inserts[] = $row;
            }
            foreach (array_diff(array_keys($old), array_keys($keep)) as $id) {
                $gone[] = $id;
            }
        }
        $this->deleteIds($gone);
        $this->updateRows($updates);
        $this->insertRows($inserts, $this->fields());
    }

    public function replace(array $items): void
    {
        $gone = [];
        $inserts = [];
        foreach ($items as $pair) {
            foreach ($pair[0] as $row) {
                $gone[] = (int)$row[$this->pk];
            }
            foreach ($pair[1] as $row) {
                $inserts[] = $row;
            }
        }
        $this->deleteIds($gone);
        $wanted = [];
        foreach ($inserts as $row) {
            if (!empty($row[$this->pk])) {
                $wanted[] = (int)$row[$this->pk];
            }
        }
        $taken = [];
        foreach (array_chunk($wanted, 500) as $chunk) {
            foreach ($this->k->db()->query("SELECT `" . $this->pk . "` AS id FROM `" . $this->k->core($this->name) . "` WHERE `" . $this->pk . "` IN (" . self::in($chunk) . ")")->rows as $r) {
                $taken[(int)$r['id']] = true;
            }
        }
        foreach ($inserts as &$row) {
            if (!empty($row[$this->pk]) && isset($taken[(int)$row[$this->pk]])) {
                unset($row[$this->pk]);
            }
        }
        unset($row);
        $columns = $this->k->columns($this->name);
        $groups = [];
        foreach ($inserts as $row) {
            $cols = array_values(array_intersect(array_keys($row), $columns));
            $groups[implode(',', $cols)][] = $row;
        }
        foreach ($groups as $cols => $rows) {
            $this->insertRows($rows, explode(',', $cols));
        }
    }

    private function fields(): array
    {
        $out = ['product_id', 'customer_group_id'];
        if ($this->qty) {
            $out[] = 'quantity';
        }
        return array_merge($out, ['priority', 'price', 'date_start', 'date_end']);
    }

    private function deleteIds(array $ids): void
    {
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $this->k->db()->query("DELETE FROM `" . $this->k->core($this->name) . "` WHERE `" . $this->pk . "` IN (" . self::in($chunk) . ")");
        }
    }

    private function insertRows(array $rows, array $cols): void
    {
        if (!$rows || !$cols) {
            return;
        }
        $db = $this->k->db();
        $names = implode(', ', array_map(function ($c) {
            return "`" . $c . "`";
        }, $cols));
        foreach (array_chunk($rows, 200) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $cells = [];
                foreach ($cols as $c) {
                    $v = array_key_exists($c, $row) ? $row[$c] : null;
                    $cells[] = $v === null ? 'NULL' : "'" . $db->escape((string)$v) . "'";
                }
                $values[] = '(' . implode(', ', $cells) . ')';
            }
            $db->query("INSERT INTO `" . $this->k->core($this->name) . "` (" . $names . ") VALUES " . implode(', ', $values));
        }
    }

    private function updateRows(array $rows): void
    {
        if (!$rows) {
            return;
        }
        $db = $this->k->db();
        foreach (array_chunk($rows, 200, true) as $chunk) {
            $sets = [];
            foreach (array_diff($this->fields(), ['product_id']) as $col) {
                $cases = [];
                foreach ($chunk as $id => $row) {
                    $cases[] = "WHEN " . (int)$id . " THEN '" . $db->escape($this->cell($col, $row)) . "'";
                }
                $sets[] = "`" . $col . "` = CASE `" . $this->pk . "` " . implode(' ', $cases) . " ELSE `" . $col . "` END";
            }
            $db->query("UPDATE `" . $this->k->core($this->name) . "` SET " . implode(', ', $sets) . " WHERE `" . $this->pk . "` IN (" . self::in(array_keys($chunk)) . ")");
        }
    }

    private function cell(string $col, array $row): string
    {
        if ($col === 'price') {
            return self::money((float)$row['price']);
        }
        if ($col === 'date_start' || $col === 'date_end') {
            return substr((string)$row[$col], 0, 10);
        }
        return (string)(int)$row[$col];
    }

    private static function money(float $v): string
    {
        return number_format($v, 4, '.', '');
    }

    private static function in(array $ids): string
    {
        return implode(',', array_map('intval', $ids));
    }
}
