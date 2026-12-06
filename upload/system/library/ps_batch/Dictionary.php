<?php
namespace PsBatch;

class Dictionary
{
    private $k;
    private $lists = [];

    public function __construct(Kernel $k)
    {
        $this->k = $k;
    }

    public function all(string $list): array
    {
        if (!array_key_exists($list, $this->lists)) {
            $this->lists[$list] = $this->build($list);
        }
        return $this->lists[$list];
    }

    public function has(string $list, int $id): bool
    {
        return isset($this->all($list)[$id]);
    }

    public function label(string $list, int $id): string
    {
        $items = $this->all($list);
        return isset($items[$id]) ? (string)$items[$id] : '#' . $id;
    }

    public function languages(): array
    {
        $out = [];
        foreach ($this->k->db()->query("SELECT language_id, name, code FROM `" . $this->k->core('language') . "` WHERE status = 1 ORDER BY sort_order, name")->rows as $r) {
            $out[(int)$r['language_id']] = ['id' => (int)$r['language_id'], 'name' => self::dec($r['name']), 'code' => (string)$r['code']];
        }
        return $out;
    }

    public function optionValues(int $optionId): array
    {
        $out = [];
        $rows = $this->k->db()->query("SELECT ov.option_value_id, ovd.name FROM `" . $this->k->core('option_value') . "` ov
            LEFT JOIN `" . $this->k->core('option_value_description') . "` ovd ON ovd.option_value_id = ov.option_value_id AND ovd.language_id = " . $this->k->languageId() . "
            WHERE ov.option_id = " . $optionId . " ORDER BY ov.sort_order, ovd.name")->rows;
        foreach ($rows as $r) {
            $out[(int)$r['option_value_id']] = self::dec((string)$r['name']);
        }
        return $out;
    }

    public function productNames(array $ids): array
    {
        $out = [];
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return $out;
        }
        $rows = $this->k->db()->query("SELECT p.product_id, pd.name FROM `" . $this->k->core('product') . "` p
            LEFT JOIN `" . $this->k->core('product_description') . "` pd ON pd.product_id = p.product_id AND pd.language_id = " . $this->k->languageId() . "
            WHERE p.product_id IN (" . implode(',', $ids) . ")")->rows;
        foreach ($rows as $r) {
            $out[(int)$r['product_id']] = self::dec((string)$r['name']);
        }
        return $out;
    }

    public function search(string $type, string $query, int $limit = 20): array
    {
        $out = [];
        if ($type === 'product') {
            $db = $this->k->db();
            $like = "'%" . $db->escape(addcslashes(htmlspecialchars($query, ENT_COMPAT, 'UTF-8'), '%_\\')) . "%'";
            $rows = $db->query("SELECT p.product_id AS id, pd.name, p.model FROM `" . $this->k->core('product') . "` p
                LEFT JOIN `" . $this->k->core('product_description') . "` pd ON pd.product_id = p.product_id AND pd.language_id = " . $this->k->languageId() . "
                WHERE pd.name LIKE " . $like . " OR p.model LIKE " . $like . " OR p.sku LIKE " . $like . (ctype_digit($query) ? " OR p.product_id = " . (int)$query : '') . "
                ORDER BY pd.name LIMIT " . $limit)->rows;
            foreach ($rows as $r) {
                $out[] = ['id' => (int)$r['id'], 'name' => self::dec((string)$r['name']) . ($r['model'] !== '' ? ' (' . self::dec((string)$r['model']) . ')' : '')];
            }
            return $out;
        }
        $lists = ['filter' => 'filters', 'download' => 'downloads'];
        foreach ($this->all(isset($lists[$type]) ? $lists[$type] : $type) as $id => $name) {
            if ($query === '' || mb_stripos($name, $query, 0, 'UTF-8') !== false) {
                $out[] = ['id' => (int)$id, 'name' => $name];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    public function forPage(): array
    {
        $pairs = function (array $map) {
            $out = [];
            foreach ($map as $id => $name) {
                $out[] = ['id' => (int)$id, 'name' => (string)$name];
            }
            return $out;
        };
        return [
            'languages'      => array_values($this->languages()),
            'stores'         => $pairs($this->all('stores')),
            'layouts'        => $pairs($this->all('layouts')),
            'manufacturers'  => $pairs($this->all('manufacturers')),
            'stock_statuses' => $pairs($this->all('stock_statuses')),
            'tax_classes'    => $pairs($this->all('tax_classes')),
            'weight_classes' => $pairs($this->all('weight_classes')),
            'length_classes' => $pairs($this->all('length_classes')),
            'attributes'     => $this->attributeRows(),
            'options'        => $this->optionRows(),
        ];
    }

    private function build(string $list): array
    {
        $k = $this->k;
        $db = $k->db();
        $lang = $k->languageId();
        $out = [];
        switch ($list) {
            case 'stores':
                $name = $db->query("SELECT `value` FROM `" . $k->core('setting') . "` WHERE store_id = 0 AND `key` = 'config_name'");
                $out[0] = $name->num_rows ? self::dec((string)$name->row['value']) : '#0';
                foreach ($db->query("SELECT store_id, name FROM `" . $k->core('store') . "` ORDER BY store_id")->rows as $r) {
                    $out[(int)$r['store_id']] = self::dec((string)$r['name']);
                }
                return $out;
            case 'language_codes':
                foreach ($db->query("SELECT language_id, code FROM `" . $k->core('language') . "`")->rows as $r) {
                    $out[(int)$r['language_id']] = (string)$r['code'];
                }
                return $out;
            case 'layouts':
                return $this->simple("SELECT layout_id AS id, name FROM `" . $k->core('layout') . "` ORDER BY name");
            case 'manufacturers':
                return $this->simple("SELECT manufacturer_id AS id, name FROM `" . $k->core('manufacturer') . "` ORDER BY name");
            case 'stock_statuses':
                return $this->simple("SELECT stock_status_id AS id, name FROM `" . $k->core('stock_status') . "` WHERE language_id = " . $lang . " ORDER BY name");
            case 'tax_classes':
                return $this->simple("SELECT tax_class_id AS id, title AS name FROM `" . $k->core('tax_class') . "` ORDER BY title");
            case 'weight_classes':
                return $this->simple("SELECT weight_class_id AS id, title AS name FROM `" . $k->core('weight_class_description') . "` WHERE language_id = " . $lang . " ORDER BY title");
            case 'length_classes':
                return $this->simple("SELECT length_class_id AS id, title AS name FROM `" . $k->core('length_class_description') . "` WHERE language_id = " . $lang . " ORDER BY title");
            case 'downloads':
                return $this->simple("SELECT download_id AS id, name FROM `" . $k->core('download_description') . "` WHERE language_id = " . $lang . " ORDER BY name");
            case 'filters':
                return $this->simple("SELECT f.filter_id AS id, CONCAT(fgd.name, ' > ', fd.name) AS name FROM `" . $k->core('filter') . "` f
                    JOIN `" . $k->core('filter_description') . "` fd ON fd.filter_id = f.filter_id AND fd.language_id = " . $lang . "
                    JOIN `" . $k->core('filter_group_description') . "` fgd ON fgd.filter_group_id = f.filter_group_id AND fgd.language_id = " . $lang . "
                    ORDER BY name");
            case 'categories':
                return $this->simple("SELECT cp.category_id AS id, GROUP_CONCAT(cd.name ORDER BY cp.level SEPARATOR ' > ') AS name FROM `" . $k->core('category_path') . "` cp
                    JOIN `" . $k->core('category_description') . "` cd ON cd.category_id = cp.path_id AND cd.language_id = " . $lang . " GROUP BY cp.category_id ORDER BY name");
            case 'groups':
                foreach ($k->customerGroups($lang) as $g) {
                    $out[(int)$g['id']] = $g['name'];
                }
                return $out;
            case 'attributes':
                foreach ($this->attributeRows() as $r) {
                    $out[$r['id']] = $r['name'];
                }
                return $out;
            case 'options':
                foreach ($this->optionRows() as $r) {
                    $out[$r['id']] = $r['name'];
                }
                return $out;
            case 'option_types':
                foreach ($this->optionRows() as $r) {
                    $out[$r['id']] = $r['type'];
                }
                return $out;
            case 'option_values':
                return $this->simple("SELECT option_value_id AS id, name FROM `" . $k->core('option_value_description') . "` WHERE language_id = " . $lang);
        }
        return $out;
    }

    private function simple(string $sql): array
    {
        $out = [];
        foreach ($this->k->db()->query($sql)->rows as $r) {
            $out[(int)$r['id']] = self::dec((string)$r['name']);
        }
        return $out;
    }

    private function attributeRows(): array
    {
        $k = $this->k;
        $lang = $k->languageId();
        $out = [];
        $rows = $k->db()->query("SELECT a.attribute_id AS id,
            COALESCE((SELECT TRIM(ad.name) FROM `" . $k->core('attribute_description') . "` ad
                WHERE ad.attribute_id = a.attribute_id AND TRIM(ad.name) <> ''
                ORDER BY (ad.language_id = " . $lang . ") DESC, ad.language_id LIMIT 1), CONCAT('#', a.attribute_id)) AS name,
            COALESCE((SELECT TRIM(gd.name) FROM `" . $k->core('attribute_group_description') . "` gd
                WHERE gd.attribute_group_id = a.attribute_group_id AND TRIM(gd.name) <> ''
                ORDER BY (gd.language_id = " . $lang . ") DESC, gd.language_id LIMIT 1), CONCAT('#', a.attribute_group_id)) AS grp
            FROM `" . $k->core('attribute') . "` a
            LEFT JOIN `" . $k->core('attribute_group') . "` ag ON ag.attribute_group_id = a.attribute_group_id
            ORDER BY ag.sort_order, grp, a.attribute_group_id, a.sort_order, name, a.attribute_id")->rows;
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => self::dec((string)$r['name']), 'group' => self::dec((string)$r['grp'])];
        }
        return $out;
    }

    private function optionRows(): array
    {
        $k = $this->k;
        $out = [];
        $rows = $k->db()->query("SELECT o.option_id AS id, o.type, od.name FROM `" . $k->core('option') . "` o
            LEFT JOIN `" . $k->core('option_description') . "` od ON od.option_id = o.option_id AND od.language_id = " . $k->languageId() . " ORDER BY o.sort_order, od.name")->rows;
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => self::dec((string)$r['name']), 'type' => (string)$r['type']];
        }
        return $out;
    }

    private static function dec(string $s): string
    {
        return html_entity_decode($s, ENT_QUOTES, 'UTF-8');
    }
}
