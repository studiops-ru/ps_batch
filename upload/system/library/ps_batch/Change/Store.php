<?php
namespace PsBatch\Change;

use PsBatch\Kernel;

class Store
{
    const CHUNK = 200;
    const LONG = 1000;
    const SHARED = 20;
    const NULL = "\0null";

    private $k;
    private $table;
    private $owner;
    private $pk;
    private $key;
    private $values;
    private $where;
    private $select;
    private $numeric;
    private $ignore;
    private $query;

    public function __construct(Kernel $k, array $def)
    {
        $this->k = $k;
        $this->table = $def['table'];
        $this->owner = isset($def['owner']) ? $def['owner'] : 'product_id';
        $this->pk = isset($def['pk']) ? $def['pk'] : null;
        $this->key = isset($def['key']) ? $def['key'] : [];
        $this->values = isset($def['values']) ? $def['values'] : [];
        $this->where = isset($def['where']) ? $def['where'] : '';
        $this->select = isset($def['select']) ? $def['select'] : null;
        $this->numeric = isset($def['numeric']) ? $def['numeric'] : [];
        $this->ignore = !empty($def['ignore']);
        $this->query = !empty($def['query']);
    }

    public function table(): string
    {
        return $this->table;
    }

    public function rows(array $ids): array
    {
        $out = [];
        if (!$ids) {
            return $out;
        }
        $columns = '*';
        if ($this->select !== null) {
            $columns = implode(', ', array_map([$this, 'quote'], array_values(array_unique(array_merge([$this->owner], $this->pk ? [$this->pk] : [], $this->key, $this->values, $this->select)))));
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            $sql = "SELECT " . $columns . " FROM `" . $this->k->core($this->table) . "` WHERE " . $this->ownerIn($chunk) . ($this->where !== '' ? " AND " . $this->where : '');
            foreach ($this->k->db()->query($sql)->rows as $r) {
                $out[$this->ownerOf($r)][] = $r;
            }
        }
        return $out;
    }

    public function canon(array $rows): string
    {
        $list = [];
        foreach ($rows as $row) {
            $parts = [];
            foreach (array_merge($this->key, $this->values) as $col) {
                $parts[] = $this->norm($col, isset($row[$col]) ? $row[$col] : '');
            }
            $list[] = implode('|', $parts);
        }
        sort($list, SORT_STRING);
        return implode(';', $list);
    }

    public function write(array $pairs): void
    {
        $gone = [];
        $sets = [];
        $inserts = [];
        foreach ($pairs as $pid => $pair) {
            $old = [];
            foreach ($pair[0] as $row) {
                $old[$this->identity($row)] = $row;
            }
            foreach ($pair[1] as $row) {
                $id = $this->identity($row);
                if (isset($old[$id])) {
                    foreach ($this->values as $col) {
                        $was = array_key_exists($col, $old[$id]) ? $old[$id][$col] : '';
                        $now = array_key_exists($col, $row) ? $row[$col] : '';
                        if ($this->norm($col, $was) !== $this->norm($col, $now)) {
                            $sets[$col][$now === null ? self::NULL : (string)$now][] = $this->locator((int)$pid, $old[$id]);
                        }
                    }
                    unset($old[$id]);
                    continue;
                }
                $inserts[] = $this->owned((int)$pid, $row);
            }
            foreach ($old as $row) {
                $gone[] = $this->locator((int)$pid, $row);
            }
        }
        $this->delete($gone);
        $this->update($sets);
        $this->insert($inserts);
    }

    public function within(array $rows, array $a, array $b): bool
    {
        $known = [];
        foreach (array_merge($a, $b) as $row) {
            $key = $this->keyOf($row);
            $known[$key][''] = true;
            foreach ($this->values as $col) {
                $known[$key][$col][$this->norm($col, array_key_exists($col, $row) ? $row[$col] : '')] = true;
            }
        }
        foreach ($rows as $row) {
            $key = $this->keyOf($row);
            if (!isset($known[$key])) {
                return false;
            }
            foreach ($this->values as $col) {
                if (!isset($known[$key][$col][$this->norm($col, array_key_exists($col, $row) ? $row[$col] : '')])) {
                    return false;
                }
            }
        }
        return true;
    }

    public function keyOf(array $row): string
    {
        $parts = [];
        foreach ($this->key as $col) {
            $parts[] = $this->norm($col, isset($row[$col]) ? $row[$col] : '');
        }
        return implode('|', $parts);
    }

    public function valuesOf(array $row): array
    {
        return array_intersect_key($row, array_flip($this->values));
    }

    public function bare(array $row): array
    {
        unset($row[$this->owner]);
        if ($this->pk !== null) {
            unset($row[$this->pk]);
        }
        return $row;
    }

    private function owned(int $pid, array $row): array
    {
        $row[$this->owner] = $this->query ? 'product_id=' . $pid : (string)$pid;
        return $row;
    }

    private function ownerIn(array $ids): string
    {
        if ($this->query) {
            return "`" . $this->owner . "` IN ('product_id=" . implode("','product_id=", array_map('intval', $ids)) . "')";
        }
        return "`" . $this->owner . "` IN (" . implode(',', array_map('intval', $ids)) . ")";
    }

    private function ownerOf(array $row): int
    {
        return $this->query ? (int)substr((string)$row[$this->owner], strlen('product_id=')) : (int)$row[$this->owner];
    }

    private function identity(array $row): string
    {
        if ($this->pk !== null) {
            return !empty($row[$this->pk]) ? 'pk' . (int)$row[$this->pk] : 'new';
        }
        $parts = [];
        foreach ($this->key as $col) {
            $parts[] = isset($row[$col]) ? (string)$row[$col] : '';
        }
        return implode('|', $parts);
    }

    private function locator(int $pid, array $row): array
    {
        if ($this->pk !== null) {
            return [(int)$row[$this->pk]];
        }
        $out = [$this->query ? 'product_id=' . $pid : $pid];
        foreach ($this->key as $col) {
            $out[] = (string)$row[$col];
        }
        return $out;
    }

    private function locatorColumns(): array
    {
        return $this->pk !== null ? [$this->pk] : array_merge([$this->owner], $this->key);
    }

    private function match(array $locators): string
    {
        $db = $this->k->db();
        $columns = $this->locatorColumns();
        if (count($columns) === 1) {
            return "`" . $columns[0] . "` IN (" . implode(',', array_map(function ($l) use ($db) {
                return "'" . $db->escape((string)$l[0]) . "'";
            }, $locators)) . ")";
        }
        return "(" . implode(' OR ', array_map(function ($l) {
            return "(" . $this->located($l) . ")";
        }, $locators)) . ")";
    }

    private function located(array $locator): string
    {
        $db = $this->k->db();
        $parts = [];
        foreach ($this->locatorColumns() as $i => $column) {
            $parts[] = "`" . $column . "` = '" . $db->escape((string)$locator[$i]) . "'";
        }
        return implode(' AND ', $parts);
    }

    private function delete(array $locators): void
    {
        foreach (array_chunk($locators, self::CHUNK) as $chunk) {
            $this->k->db()->query("DELETE FROM `" . $this->k->core($this->table) . "` WHERE " . $this->match($chunk));
        }
    }

    private function update(array $sets): void
    {
        $db = $this->k->db();
        $table = $this->k->core($this->table);
        foreach ($sets as $col => $byValue) {
            $rows = [];
            foreach ($byValue as $value => $locators) {
                $value = (string)$value;
                if (count($locators) > self::SHARED || count($byValue) <= 3 || strlen($value) > self::LONG) {
                    foreach (array_chunk($locators, self::CHUNK) as $chunk) {
                        $db->query("UPDATE `" . $table . "` SET `" . $col . "` = " . $this->literal($value) . " WHERE " . $this->match($chunk));
                    }
                    continue;
                }
                foreach ($locators as $locator) {
                    $rows[] = [$locator, $value];
                }
            }
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $cases = [];
                $locators = [];
                foreach ($chunk as $row) {
                    $cases[] = "WHEN " . $this->located($row[0]) . " THEN " . $this->literal($row[1]);
                    $locators[] = $row[0];
                }
                $db->query("UPDATE `" . $table . "` SET `" . $col . "` = CASE " . implode(' ', $cases) . " ELSE `" . $col . "` END WHERE " . $this->match($locators));
            }
        }
    }

    private function literal(string $value): string
    {
        return $value === self::NULL ? 'NULL' : "'" . $this->k->db()->escape($value) . "'";
    }

    private function insert(array $rows): void
    {
        if (!$rows) {
            return;
        }
        $db = $this->k->db();
        if ($this->pk !== null) {
            $wanted = [];
            foreach ($rows as $row) {
                if (!empty($row[$this->pk])) {
                    $wanted[] = (int)$row[$this->pk];
                }
            }
            $taken = [];
            foreach (array_chunk($wanted, 500) as $chunk) {
                foreach ($db->query("SELECT `" . $this->pk . "` AS id FROM `" . $this->k->core($this->table) . "` WHERE `" . $this->pk . "` IN (" . implode(',', $chunk) . ")")->rows as $r) {
                    $taken[(int)$r['id']] = true;
                }
            }
            foreach ($rows as &$row) {
                if (isset($row[$this->pk]) && (empty($row[$this->pk]) || isset($taken[(int)$row[$this->pk]]))) {
                    unset($row[$this->pk]);
                }
            }
            unset($row);
        }
        $known = $this->k->columns($this->table);
        $groups = [];
        foreach ($rows as $row) {
            $cols = array_values(array_intersect(array_keys($row), $known));
            sort($cols);
            $groups[implode(',', $cols)][] = $row;
        }
        foreach ($groups as $cols => $list) {
            $names = explode(',', $cols);
            foreach (array_chunk($list, self::CHUNK) as $chunk) {
                $values = [];
                foreach ($chunk as $row) {
                    $cells = [];
                    foreach ($names as $c) {
                        $cells[] = $row[$c] === null ? 'NULL' : "'" . $db->escape((string)$row[$c]) . "'";
                    }
                    $values[] = '(' . implode(', ', $cells) . ')';
                }
                $db->query("INSERT " . ($this->ignore ? 'IGNORE ' : '') . "INTO `" . $this->k->core($this->table) . "` (" . implode(', ', array_map([$this, 'quote'], $names)) . ") VALUES " . implode(', ', $values));
            }
        }
    }

    private function norm(string $col, $value): string
    {
        if (isset($this->numeric[$col])) {
            return number_format((float)$value, (int)$this->numeric[$col], '.', '');
        }
        return (string)$value;
    }

    private function quote(string $name): string
    {
        return "`" . $name . "`";
    }
}
