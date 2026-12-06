<?php
namespace PsBatch;

class Redirects
{
    const TABLE = 'ps_batch_redirect';
    const MAX = 255;

    public static function add(Kernel $k, array $rows): void
    {
        $db = $k->db();
        foreach (array_chunk($rows, 200) as $chunk) {
            $values = [];
            foreach ($chunk as $r) {
                $keyword = trim((string)$r[2]);
                if ($keyword === '' || strlen($keyword) > self::MAX) {
                    continue;
                }
                $values[] = "(" . (int)$r[0] . ", " . (int)$r[1] . ", '" . $db->escape($keyword) . "', " . (int)$r[3] . ", NOW())";
            }
            if ($values) {
                $db->query("INSERT INTO `" . $k->table('redirect') . "` (store_id, language_id, keyword, product_id, date_added) VALUES " . implode(', ', $values)
                    . " ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), language_id = VALUES(language_id), date_added = VALUES(date_added)");
            }
        }
    }

    public static function prune(Kernel $k, array $ids): void
    {
        $db = $k->db();
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk) {
            $rows = $db->query("SELECT redirect_id, store_id, keyword FROM `" . $k->table('redirect') . "` WHERE product_id IN (" . implode(',', $chunk) . ")")->rows;
            if (!$rows) {
                continue;
            }
            $keywords = array_values(array_unique(array_map(function ($r) use ($db) {
                return "'" . $db->escape((string)$r['keyword']) . "'";
            }, $rows)));
            $used = [];
            foreach (array_chunk($keywords, 500) as $part) {
                foreach ($db->query("SELECT store_id, keyword FROM `" . $k->core('seo_url') . "` WHERE keyword IN (" . implode(',', $part) . ")")->rows as $s) {
                    $used[(int)$s['store_id'] . '|' . self::fold((string)$s['keyword'])] = true;
                }
            }
            $gone = [];
            foreach ($rows as $r) {
                if (isset($used[(int)$r['store_id'] . '|' . self::fold((string)$r['keyword'])])) {
                    $gone[] = (int)$r['redirect_id'];
                }
            }
            if ($gone) {
                $db->query("DELETE FROM `" . $k->table('redirect') . "` WHERE redirect_id IN (" . implode(',', $gone) . ")");
            }
        }
    }

    public static function count(Kernel $k): int
    {
        return (int)$k->db()->query("SELECT COUNT(*) AS c FROM `" . $k->table('redirect') . "`")->row['c'];
    }

    public static function target($db, string $prefix, int $store, string $route): int
    {
        $parts = array_values(array_filter(explode('/', trim($route, '/')), 'strlen'));
        if (!$parts) {
            return 0;
        }
        $keyword = (string)preg_replace('/\.html?$/i', '', rawurldecode((string)end($parts)));
        if ($keyword === '' || strlen($keyword) > self::MAX) {
            return 0;
        }
        $q = $db->query("SELECT r.product_id FROM `" . $prefix . self::TABLE . "` r
            JOIN `" . $prefix . "product` p ON p.product_id = r.product_id AND p.status = 1
            JOIN `" . $prefix . "product_to_store` ps ON ps.product_id = r.product_id AND ps.store_id = " . $store . "
            WHERE r.store_id = " . $store . " AND r.keyword = '" . $db->escape($keyword) . "' LIMIT 1");
        return $q->num_rows ? (int)$q->row['product_id'] : 0;
    }

    private static function fold(string $s): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }
}
