<?php
namespace PsBatch;

class Selection
{
    const LACKS = ['image', 'gallery', 'description', 'meta_title', 'seo', 'category', 'manufacturer', 'attribute'];

    private $k;

    public function __construct(Kernel $kernel)
    {
        $this->k = $kernel;
    }

    public static function normalize(array $in, int $defaultGroup): array
    {
        $ints = function ($list, int $min) {
            $out = [];
            foreach (is_array($list) ? $list : [] as $v) {
                if (is_numeric($v) && (int)$v >= $min) {
                    $out[(int)$v] = (int)$v;
                }
            }
            return array_values($out);
        };
        $pick = function ($key, array $allowed) use ($in) {
            $v = isset($in[$key]) && is_scalar($in[$key]) ? (string)$in[$key] : $allowed[0];
            return in_array($v, $allowed, true) ? $v : $allowed[0];
        };
        $price = function ($key) use ($in) {
            if (!isset($in[$key]) || !is_scalar($in[$key]) || trim((string)$in[$key]) === '') {
                return null;
            }
            $v = Formula::number($in[$key]);
            return $v === null || $v < 0 ? null : $v;
        };
        $requested = $in['lack'] ?? [];
        $lacks = [];
        foreach (self::LACKS as $lack) {
            if (in_array($lack, (array)$requested, true)) {
                $lacks[] = $lack;
            }
        }
        $search = isset($in['search']) && is_scalar($in['search']) ? trim((string)$in['search']) : '';
        $group = isset($in['special_group']) ? (int)$in['special_group'] : 0;
        return [
            'categories'    => $ints(isset($in['categories']) ? $in['categories'] : [], 1),
            'subcategories' => !isset($in['subcategories']) || (bool)$in['subcategories'],
            'manufacturers' => $ints(isset($in['manufacturers']) ? $in['manufacturers'] : [], 0),
            'search'        => function_exists('mb_substr') ? mb_substr($search, 0, 128) : substr($search, 0, 128),
            'price_min'     => $price('price_min'),
            'price_max'     => $price('price_max'),
            'status'        => $pick('status', ['any', '1', '0']),
            'stock'         => $pick('stock', ['any', 'in', 'out']),
            'special'       => $pick('special', ['any', 'yes', 'no']),
            'special_group' => $group > 0 ? $group : $defaultGroup,
            'quantity_min'  => $price('quantity_min'),
            'quantity_max'  => $price('quantity_max'),
            'lack'          => $lacks,
        ];
    }

    public static function ids($list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $v) {
            if (is_numeric($v) && (int)$v > 0) {
                $out[(int)$v] = (int)$v;
            }
        }
        return array_values($out);
    }

    public static function isEmpty(array $f): bool
    {
        return !$f['categories'] && !$f['manufacturers'] && $f['search'] === '' && $f['price_min'] === null && $f['price_max'] === null
            && $f['status'] === 'any' && $f['stock'] === 'any' && $f['special'] === 'any' && $f['quantity_min'] === null && $f['quantity_max'] === null && !$f['lack'];
    }

    public function count(array $f, ?array $ids, int $languageId): int
    {
        list($join, $where) = $this->sql($f, $ids, $languageId);
        return (int)$this->k->db()->query("SELECT COUNT(*) AS c FROM `" . $this->k->core('product') . "` p " . $join . " WHERE " . $where)->row['c'];
    }

    public function all(array $f, ?array $ids, int $languageId): array
    {
        list($join, $where) = $this->sql($f, $ids, $languageId);
        $out = [];
        foreach ($this->k->db()->query("SELECT p.product_id FROM `" . $this->k->core('product') . "` p " . $join . " WHERE " . $where . " ORDER BY p.product_id")->rows as $r) {
            $out[] = (int)$r['product_id'];
        }
        return $out;
    }

    public function page(array $f, ?array $ids, int $languageId, int $groupId, int $page, int $limit): array
    {
        list($join, $where) = $this->sql($f, $ids, $languageId, true);
        $k = $this->k;
        $sql = "SELECT p.product_id, pd.name, p.model, p.sku, p.price, p.quantity, p.status, m.name AS manufacturer, (" . $this->specialSql($groupId) . ") AS special
            FROM `" . $k->core('product') . "` p " . $join . "
            LEFT JOIN `" . $k->core('manufacturer') . "` m ON m.manufacturer_id = p.manufacturer_id
            WHERE " . $where . " ORDER BY pd.name, p.product_id LIMIT " . max(0, ($page - 1) * $limit) . ", " . $limit;
        $out = [];
        foreach ($k->db()->query($sql)->rows as $r) {
            $out[] = [
                'id'           => (int)$r['product_id'],
                'name'         => html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8'),
                'model'        => html_entity_decode((string)$r['model'], ENT_QUOTES, 'UTF-8'),
                'sku'          => html_entity_decode((string)$r['sku'], ENT_QUOTES, 'UTF-8'),
                'manufacturer' => html_entity_decode((string)$r['manufacturer'], ENT_QUOTES, 'UTF-8'),
                'price'        => (float)$r['price'],
                'special'      => $r['special'] === null ? null : (float)$r['special'],
                'quantity'     => (int)$r['quantity'],
                'status'       => (int)$r['status'],
                'groups'       => [],
            ];
        }
        $prices = $this->groupPrices(array_column($out, 'id'));
        foreach ($out as &$row) {
            if (isset($prices[$row['id']])) {
                $row['groups'] = $prices[$row['id']];
            }
        }
        unset($row);
        return $out;
    }

    public function groupPrices(array $ids): array
    {
        $out = [];
        if (!$ids) {
            return $out;
        }
        $k = $this->k;
        $active = "(date_start = '0000-00-00' OR date_start < NOW()) AND (date_end = '0000-00-00' OR date_end > NOW())";
        $list = implode(',', array_map('intval', $ids));
        $sources = [
            'special' => "SELECT product_id, customer_group_id, price, priority FROM `" . $k->core('product_special') . "` WHERE product_id IN (" . $list . ") AND " . $active,
            'price'   => "SELECT product_id, customer_group_id, price, priority FROM `" . $k->core('product_discount') . "` WHERE product_id IN (" . $list . ") AND quantity = 1 AND " . $active,
        ];
        $best = [];
        foreach ($sources as $kind => $sql) {
            foreach ($k->db()->query($sql)->rows as $r) {
                $pid = (int)$r['product_id'];
                $g = (int)$r['customer_group_id'];
                $key = (int)$r['priority'] * 1000000000 + (float)$r['price'];
                if (!isset($best[$kind][$pid][$g]) || $key < $best[$kind][$pid][$g][0]) {
                    $best[$kind][$pid][$g] = [$key, (float)$r['price']];
                }
            }
        }
        foreach ($best as $kind => $byPid) {
            foreach ($byPid as $pid => $byGroup) {
                foreach ($byGroup as $g => $pair) {
                    $out[$pid][$g][$kind] = $pair[1];
                }
            }
        }
        return $out;
    }

    public function names(array $ids, int $languageId): array
    {
        if (!$ids) {
            return [];
        }
        $k = $this->k;
        $out = [];
        $rows = $k->db()->query("SELECT p.product_id, pd.name, p.model FROM `" . $k->core('product') . "` p
            LEFT JOIN `" . $k->core('product_description') . "` pd ON pd.product_id = p.product_id AND pd.language_id = " . $languageId . "
            WHERE p.product_id IN (" . implode(',', array_map('intval', $ids)) . ")")->rows;
        foreach ($rows as $r) {
            $out[(int)$r['product_id']] = [
                'name'  => html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8'),
                'model' => html_entity_decode((string)$r['model'], ENT_QUOTES, 'UTF-8'),
            ];
        }
        return $out;
    }

    public function categories(string $query, int $languageId, int $limit = 20): array
    {
        $k = $this->k;
        $db = $k->db();
        $sql = "SELECT cp.category_id, GROUP_CONCAT(cd.name ORDER BY cp.level SEPARATOR ' > ') AS name
            FROM `" . $k->core('category_path') . "` cp
            JOIN `" . $k->core('category_description') . "` cd ON cd.category_id = cp.path_id AND cd.language_id = " . $languageId . "
            GROUP BY cp.category_id"
            . ($query !== '' ? " HAVING " . $this->like(['name'], $query) : '')
            . " ORDER BY name LIMIT " . $limit;
        $out = [];
        foreach ($db->query($sql)->rows as $r) {
            $out[] = ['id' => (int)$r['category_id'], 'name' => html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8')];
        }
        return $out;
    }

    public function manufacturers(string $query, int $limit = 20): array
    {
        $k = $this->k;
        $db = $k->db();
        $out = [];
        $rows = $db->query("SELECT manufacturer_id, name FROM `" . $k->core('manufacturer') . "`"
            . ($query !== '' ? " WHERE " . $this->like(['name'], $query) : '') . " ORDER BY name LIMIT " . $limit)->rows;
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['manufacturer_id'], 'name' => html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8')];
        }
        return $out;
    }

    public function labels(array $f, int $languageId): array
    {
        $k = $this->k;
        $out = ['categories' => [], 'manufacturers' => []];
        if ($f['categories']) {
            $rows = $k->db()->query("SELECT cp.category_id, GROUP_CONCAT(cd.name ORDER BY cp.level SEPARATOR ' > ') AS name
                FROM `" . $k->core('category_path') . "` cp
                JOIN `" . $k->core('category_description') . "` cd ON cd.category_id = cp.path_id AND cd.language_id = " . $languageId . "
                WHERE cp.category_id IN (" . implode(',', $f['categories']) . ") GROUP BY cp.category_id")->rows;
            foreach ($rows as $r) {
                $out['categories'][(int)$r['category_id']] = html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8');
            }
        }
        $real = array_values(array_filter($f['manufacturers']));
        if ($real) {
            foreach ($k->db()->query("SELECT manufacturer_id, name FROM `" . $k->core('manufacturer') . "` WHERE manufacturer_id IN (" . implode(',', $real) . ")")->rows as $r) {
                $out['manufacturers'][(int)$r['manufacturer_id']] = html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8');
            }
        }
        return $out;
    }

    public function specialSql(int $groupId): string
    {
        return "SELECT ps.price FROM `" . $this->k->core('product_special') . "` ps WHERE ps.product_id = p.product_id AND ps.customer_group_id = " . $groupId
            . " AND (ps.date_start = '0000-00-00' OR ps.date_start < NOW()) AND (ps.date_end = '0000-00-00' OR ps.date_end > NOW())"
            . " ORDER BY ps.priority ASC, ps.price ASC LIMIT 1";
    }

    private function like(array $columns, string $term): string
    {
        $db = $this->k->db();
        $parts = [];
        foreach (array_unique([$term, htmlspecialchars($term, ENT_COMPAT, 'UTF-8')]) as $variant) {
            $like = $db->escape(addcslashes($variant, '%_\\'));
            foreach ($columns as $column) {
                $parts[] = $column . " LIKE '%" . $like . "%'";
            }
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    private function lack(string $what, int $languageId): string
    {
        $k = $this->k;
        $none = function (string $table, string $extra = '') use ($k) {
            return "NOT EXISTS (SELECT 1 FROM `" . $k->core($table) . "` x WHERE x.product_id = p.product_id" . $extra . ")";
        };
        switch ($what) {
            case 'image':
                return "(p.image = '' OR p.image IS NULL)";
            case 'gallery':
                return $none('product_image');
            case 'description':
                return $none('product_description', " AND x.language_id = " . $languageId . " AND x.description <> '' AND x.description <> '&lt;p&gt;&lt;br&gt;&lt;/p&gt;'");
            case 'meta_title':
                return $none('product_description', " AND x.language_id = " . $languageId . " AND x.meta_title <> ''");
            case 'seo':
                return "NOT EXISTS (SELECT 1 FROM `" . $k->core('seo_url') . "` x WHERE " . (Platform::four() ? "x.`key` = 'product_id' AND x.`value` = CAST(p.product_id AS CHAR)" : "x.query = CONCAT('product_id=', p.product_id)") . ")";
            case 'category':
                return $none('product_to_category');
            case 'manufacturer':
                return "p.manufacturer_id = 0";
            case 'attribute':
                return $none('product_attribute');
        }
        return '1';
    }

    private function sql(array $f, ?array $ids, int $languageId, bool $withDescription = false): array
    {
        $k = $this->k;
        $db = $k->db();
        $join = '';
        if ($withDescription || ($ids === null && $f['search'] !== '')) {
            $join = "LEFT JOIN `" . $k->core('product_description') . "` pd ON pd.product_id = p.product_id AND pd.language_id = " . $languageId;
        }
        if ($ids !== null) {
            return [$join, $ids ? "p.product_id IN (" . implode(',', array_map('intval', $ids)) . ")" : '0'];
        }
        $where = ['1'];
        if ($f['categories']) {
            $list = implode(',', array_map('intval', $f['categories']));
            if ($f['subcategories']) {
                $where[] = "p.product_id IN (SELECT p2c.product_id FROM `" . $k->core('product_to_category') . "` p2c JOIN `" . $k->core('category_path')
                    . "` cp ON cp.category_id = p2c.category_id WHERE cp.path_id IN (" . $list . "))";
            } else {
                $where[] = "p.product_id IN (SELECT p2c.product_id FROM `" . $k->core('product_to_category') . "` p2c WHERE p2c.category_id IN (" . $list . "))";
            }
        }
        if ($f['manufacturers']) {
            $where[] = "p.manufacturer_id IN (" . implode(',', array_map('intval', $f['manufacturers'])) . ")";
        }
        if ($f['search'] !== '') {
            $where[] = $this->like(['pd.name', 'p.model', 'p.sku'], $f['search']);
        }
        if ($f['price_min'] !== null) {
            $where[] = "p.price >= " . number_format($f['price_min'], 4, '.', '');
        }
        if ($f['price_max'] !== null) {
            $where[] = "p.price <= " . number_format($f['price_max'], 4, '.', '');
        }
        if ($f['status'] !== 'any') {
            $where[] = "p.status = " . (int)$f['status'];
        }
        if ($f['stock'] === 'in') {
            $where[] = "p.quantity > 0";
        } elseif ($f['stock'] === 'out') {
            $where[] = "p.quantity <= 0";
        }
        if ($f['special'] !== 'any') {
            $where[] = ($f['special'] === 'no' ? 'NOT ' : '') . "EXISTS (" . $this->specialSql((int)$f['special_group']) . ")";
        }
        if ($f['quantity_min'] !== null) {
            $where[] = "p.quantity >= " . (int)$f['quantity_min'];
        }
        if ($f['quantity_max'] !== null) {
            $where[] = "p.quantity <= " . (int)$f['quantity_max'];
        }
        foreach ($f['lack'] as $lack) {
            $where[] = $this->lack($lack, $languageId);
        }
        return [$join, implode(' AND ', $where)];
    }
}
