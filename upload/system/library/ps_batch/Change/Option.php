<?php
namespace PsBatch\Change;

class Option extends Base
{
    public function load(array $ids): array
    {
        $out = [];
        foreach ($this->prices($ids) as $pid => $price) {
            $out[$pid] = ['price' => $price, 'rows' => []];
        }
        foreach ($this->rows(array_keys($out), true) as $pid => $rows) {
            $out[$pid]['rows'] = $rows;
        }
        return $out;
    }

    public function compute(int $pid, array $state): array
    {
        $rows = $state['rows'];
        if (!$rows) {
            return self::result('skip', 'no_options');
        }
        $after = [];
        $warn = [];
        $keepZero = !isset($this->a['keep_zero']) || $this->a['keep_zero'];
        foreach ($rows as $row) {
            $old = (float)$row['price'];
            if ($keepZero && self::same($old, 0.0)) {
                $after[] = $row;
                continue;
            }
            $np = $this->calc($old, 'product_option_value');
            if ($np === null || $np < 0) {
                $np = 0.0;
            }
            if ($old > 0 && $np > 0 && $this->big($old, $np)) {
                $warn[] = 'big';
            }
            $row['price'] = self::money($np);
            $after[] = $row;
        }
        if ($this->equal($rows, $after)) {
            return self::result('same');
        }
        return self::result('changed', '', $rows, $after, array_values(array_unique($warn)), ['price' => $state['price'], 'from' => self::view($rows), 'to' => self::view($after)]);
    }

    public function writeMany(array $items): void
    {
        $prices = [];
        foreach ($items as $item) {
            foreach ($item['after'] as $row) {
                $prices[(int)$row['id']] = (float)$row['price'];
            }
        }
        $this->setPrices($prices);
        $this->touch(array_keys($items));
    }

    public function current(array $ids): array
    {
        $out = [];
        foreach (array_keys($this->prices($ids)) as $pid) {
            $out[$pid] = [];
        }
        foreach ($this->rows(array_keys($out), false) as $pid => $rows) {
            $out[$pid] = $rows;
        }
        return $out;
    }

    public function equal($a, $b): bool
    {
        return is_array($a) && is_array($b) && self::canon($a) === self::canon($b);
    }

    public function restoreMany(array $items, array $current): array
    {
        $out = [];
        $prices = [];
        $touched = [];
        foreach ($items as $pid => $item) {
            $now = isset($current[$pid]) ? self::only($current[$pid], $item['before']) : null;
            if ($now === null) {
                $out[$pid] = 'conflict';
            } elseif ($this->equal($now, $item['before'])) {
                $out[$pid] = 'already';
            } elseif (!$this->equal($now, $item['after'])) {
                $out[$pid] = 'conflict';
            } else {
                foreach ($item['before'] as $row) {
                    $prices[(int)$row['id']] = (float)$row['price'];
                }
                $touched[] = (int)$pid;
                $out[$pid] = 'restored';
            }
        }
        $this->setPrices($prices);
        $this->touch($touched);
        return $out;
    }

    private function rows(array $ids, bool $names): array
    {
        $out = [];
        if (!$ids) {
            return $out;
        }
        $k = $this->k;
        $lang = $k->languageId();
        $optionId = isset($this->a['option_id']) ? (int)$this->a['option_id'] : 0;
        $sql = "SELECT pov.product_option_value_id, pov.product_id, pov.price, pov.price_prefix"
            . ($names ? ", od.name AS option_name, ovd.name AS value_name" : '')
            . " FROM `" . $k->core('product_option_value') . "` pov"
            . ($names ? " LEFT JOIN `" . $k->core('option_description') . "` od ON od.option_id = pov.option_id AND od.language_id = " . $lang
                . " LEFT JOIN `" . $k->core('option_value_description') . "` ovd ON ovd.option_value_id = pov.option_value_id AND ovd.language_id = " . $lang : '')
            . " WHERE pov.product_id IN (" . self::in($ids) . ")" . ($optionId > 0 ? " AND pov.option_id = " . $optionId : '')
            . " ORDER BY pov.product_option_value_id";
        foreach ($k->db()->query($sql)->rows as $r) {
            $row = ['id' => (int)$r['product_option_value_id'], 'price' => self::money((float)$r['price']), 'prefix' => (string)$r['price_prefix']];
            if ($names) {
                $row['o'] = html_entity_decode((string)$r['option_name'], ENT_QUOTES, 'UTF-8');
                $row['v'] = html_entity_decode((string)$r['value_name'], ENT_QUOTES, 'UTF-8');
            }
            $out[(int)$r['product_id']][] = $row;
        }
        return $out;
    }

    private function setPrices(array $prices): void
    {
        foreach (array_chunk($prices, 500, true) as $chunk) {
            $cases = [];
            foreach ($chunk as $id => $price) {
                $cases[] = "WHEN " . (int)$id . " THEN '" . self::money($price) . "'";
            }
            $this->k->db()->query("UPDATE `" . $this->k->core('product_option_value') . "` SET price = CASE product_option_value_id " . implode(' ', $cases) . " ELSE price END
                WHERE product_option_value_id IN (" . self::in(array_keys($chunk)) . ")");
        }
    }

    private static function only(array $current, array $like): array
    {
        $ids = [];
        foreach ($like as $row) {
            $ids[(int)$row['id']] = true;
        }
        $out = [];
        foreach ($current as $row) {
            if (isset($ids[(int)$row['id']])) {
                $out[] = $row;
            }
        }
        return count($out) === count($ids) ? $out : [];
    }

    private static function canon(array $rows): string
    {
        $list = [];
        foreach ($rows as $row) {
            $list[] = (int)$row['id'] . '|' . self::money((float)$row['price']) . '|' . $row['prefix'];
        }
        sort($list, SORT_STRING);
        return implode(';', $list);
    }

    private static function view(array $rows): array
    {
        $out = [];
        foreach (array_slice($rows, 0, self::SHOW) as $row) {
            $out[] = ['o' => isset($row['o']) ? $row['o'] : '', 'v' => isset($row['v']) ? $row['v'] : '', 's' => $row['prefix'], 'p' => (float)$row['price'], 't' => 'o'];
        }
        return $out;
    }
}
