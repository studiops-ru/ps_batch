<?php
namespace PsBatch;

class Kernel
{
    const VERSION = '1.2.1';

    private $db;
    private $prefix;
    private $settings;
    private $registry;
    private $services = [];

    public function __construct($db, string $prefix, ?array $settings = null, $registry = null)
    {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->registry = $registry;
        $this->settings = new Settings($db, $prefix, $settings);
    }

    public static function fromRegistry($registry): self
    {
        $config = $registry->get('config');
        $raw = $config ? $config->get(Settings::KEY) : null;
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        return new self($registry->get('db'), DB_PREFIX, is_array($raw) ? $raw : null, $registry);
    }

    public function db()
    {
        return $this->db;
    }

    public function table(string $name): string
    {
        return $this->prefix . 'ps_batch_' . $name;
    }

    public function core(string $name): string
    {
        return $this->prefix . $name;
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function registry()
    {
        return $this->registry;
    }

    public function support(): Support
    {
        return $this->service('support', function () {
            return new Support($this->db, $this->prefix, ['code' => Platform::CODE, 'name' => 'PS Batch', 'version' => self::VERSION, 'dir' => __DIR__]);
        });
    }

    public function schema(): Schema
    {
        return $this->service('schema', function () {
            return new Schema($this);
        });
    }

    public function journal(): Journal
    {
        return $this->service('journal', function () {
            return new Journal($this);
        });
    }

    public function presets(): Presets
    {
        return $this->service('presets', function () {
            return new Presets($this);
        });
    }

    public function selection(): Selection
    {
        return $this->service('selection', function () {
            return new Selection($this);
        });
    }

    public function import(): Import
    {
        return $this->service('import', function () {
            return new Import($this);
        });
    }

    public function runner(): Runner
    {
        return $this->service('runner', function () {
            return new Runner($this);
        });
    }

    public function columns(string $table): array
    {
        return $this->service('columns:' . $table, function () use ($table) {
            $out = [];
            foreach ($this->db->query("SHOW COLUMNS FROM `" . $this->core($table) . "`")->rows as $r) {
                $out[] = $r['Field'];
            }
            return $out;
        });
    }

    public function columnTypes(string $table): array
    {
        return $this->service('column_types:' . $table, function () use ($table) {
            $out = [];
            foreach ($this->db->query("SHOW COLUMNS FROM `" . $this->core($table) . "`")->rows as $r) {
                $out[$r['Field']] = (string)$r['Type'];
            }
            return $out;
        });
    }

    public function textFits(string $table, string $column, string $value): bool
    {
        $types = $this->columnTypes($table);
        if (!isset($types[$column])) {
            return true;
        }
        $type = strtolower($types[$column]);
        if (preg_match('/char\((\d+)\)/', $type, $m)) {
            return mb_strlen($value, 'UTF-8') <= (int)$m[1];
        }
        $bytes = ['tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215];
        return !isset($bytes[$type]) || strlen($value) <= $bytes[$type];
    }

    public function numberFits(string $table, string $column, float $value): bool
    {
        $types = $this->columnTypes($table);
        if (!isset($types[$column])) {
            return true;
        }
        $type = strtolower($types[$column]);
        $unsigned = strpos($type, 'unsigned') !== false;
        if ($unsigned && $value < 0) {
            return false;
        }
        if (preg_match('/^decimal\((\d+),(\d+)\)/', $type, $m)) {
            return abs($value) < pow(10, (int)$m[1] - (int)$m[2]);
        }
        $limits = ['tinyint' => 127, 'smallint' => 32767, 'mediumint' => 8388607, 'int' => 2147483647];
        if (preg_match('/^(tinyint|smallint|mediumint|int)/', $type, $m)) {
            $max = $limits[$m[1]];
            return $unsigned ? $value <= $max * 2 + 1 : abs($value) <= $max;
        }
        return true;
    }

    public function memo(string $name, callable $factory)
    {
        return $this->service($name, $factory);
    }

    public function dictionary(): Dictionary
    {
        return $this->service('dictionary', function () {
            return new Dictionary($this);
        });
    }

    public function oneC(): array
    {
        return $this->service('one_c', function () {
            $q = $this->db->query("SELECT `value` FROM `" . $this->core('setting') . "` WHERE store_id = 0 AND `key` = 'module_ps_1c_settings' LIMIT 1");
            if (!$q->num_rows) {
                return [];
            }
            $s = json_decode((string)$q->row['value'], true);
            $s = is_array($s) ? $s : [];
            $out = [];
            if (!isset($s['write_price']) || $s['write_price']) {
                $out['price'] = true;
            }
            if (!isset($s['write_stock']) || $s['write_stock']) {
                $out['quantity'] = true;
            }
            foreach (isset($s['update_fields']) && is_array($s['update_fields']) ? $s['update_fields'] : [] as $f) {
                $out[(string)$f] = true;
            }
            return $out;
        });
    }

    public function customerGroups(int $languageId = 0): array
    {
        return $this->service('groups:' . $languageId, function () use ($languageId) {
            if ($languageId <= 0) {
                $q = $this->db->query("SELECT `value` FROM `" . $this->core('setting') . "` WHERE store_id = 0 AND `key` = 'config_language_id'");
                $languageId = $q->num_rows ? (int)$q->row['value'] : 1;
            }
            $out = [];
            $rows = $this->db->query("SELECT cg.customer_group_id, cgd.name FROM `" . $this->core('customer_group') . "` cg
                LEFT JOIN `" . $this->core('customer_group_description') . "` cgd ON cgd.customer_group_id = cg.customer_group_id AND cgd.language_id = " . (int)$languageId . "
                ORDER BY cg.sort_order, cgd.name, cg.customer_group_id")->rows;
            foreach ($rows as $r) {
                $id = (int)$r['customer_group_id'];
                $name = $r['name'] !== null && $r['name'] !== '' ? html_entity_decode($r['name'], ENT_QUOTES, 'UTF-8') : '#' . $id;
                $out[$id] = ['id' => $id, 'name' => $name];
            }
            return $out;
        });
    }

    public function defaultGroup(): int
    {
        return $this->service('default_group', function () {
            $q = $this->db->query("SELECT `value` FROM `" . $this->core('setting') . "` WHERE store_id = 0 AND `key` = 'config_customer_group_id'");
            return $q->num_rows ? (int)$q->row['value'] : 1;
        });
    }

    public function languageId(): int
    {
        return $this->service('language_id', function () {
            $config = $this->registry && $this->registry->has('config') ? $this->registry->get('config') : null;
            if ($config && (int)$config->get('config_language_id') > 0) {
                return (int)$config->get('config_language_id');
            }
            $q = $this->db->query("SELECT l.language_id FROM `" . $this->core('setting') . "` s JOIN `" . $this->core('language') . "` l ON l.code = s.`value`
                WHERE s.store_id = 0 AND s.`key` = 'config_admin_language' LIMIT 1");
            return $q->num_rows ? (int)$q->row['language_id'] : 1;
        });
    }

    public function options(): array
    {
        return $this->service('options', function () {
            $out = [];
            $rows = $this->db->query("SELECT o.option_id, od.name, COUNT(pov.product_option_value_id) AS n, SUM(pov.price <> 0) AS priced
                FROM `" . $this->core('option') . "` o
                LEFT JOIN `" . $this->core('option_description') . "` od ON od.option_id = o.option_id AND od.language_id = " . $this->languageId() . "
                JOIN `" . $this->core('product_option_value') . "` pov ON pov.option_id = o.option_id
                GROUP BY o.option_id ORDER BY o.sort_order, od.name")->rows;
            foreach ($rows as $r) {
                $out[] = ['id' => (int)$r['option_id'], 'name' => html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8'), 'values' => (int)$r['n'], 'priced' => (int)$r['priced']];
            }
            return $out;
        });
    }

    public function triggers(): array
    {
        return $this->triggerInfo()['other'];
    }

    public function rounded(): array
    {
        return $this->triggerInfo()['rounded'];
    }

    public function storedRound(string $table): ?int
    {
        $rounded = $this->rounded();
        return isset($rounded[$table]) ? $rounded[$table] : null;
    }

    private function triggerInfo(): array
    {
        return $this->service('triggers', function () {
            $names = [];
            foreach (['product', 'product_special', 'product_discount', 'product_option_value'] as $t) {
                $names[$this->core($t)] = $t;
            }
            $quoted = array_map(function ($t) {
                return "'" . $this->db->escape($t) . "'";
            }, array_keys($names));
            $q = $this->db->query("SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS tbl, ACTION_TIMING AS timing, ACTION_STATEMENT AS stmt FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE IN (" . implode(',', $quoted) . ") AND EVENT_MANIPULATION IN ('INSERT', 'UPDATE')");
            $seen = [];
            foreach ($q->rows as $r) {
                $table = isset($names[$r['tbl']]) ? $names[$r['tbl']] : $r['tbl'];
                $decimals = isset($r['stmt']) && strtoupper((string)$r['timing']) === 'BEFORE' ? self::roundingOf((string)$r['stmt']) : null;
                $seen[$table][] = ['name' => $r['name'], 'decimals' => $decimals];
            }
            $other = [];
            $rounded = [];
            foreach ($seen as $table => $list) {
                $values = array_unique(array_column($list, 'decimals'));
                if (count($values) === 1 && $values[0] !== null) {
                    $rounded[$table] = (int)$values[0];
                    continue;
                }
                foreach ($list as $t) {
                    $other[] = $t['name'];
                }
            }
            return ['other' => $other, 'rounded' => $rounded];
        });
    }

    public static function roundingOf(string $statement): ?int
    {
        if (preg_match('/^\s*(?:BEGIN\s+)?SET\s+NEW\.`?price`?\s*=\s*ROUND\(\s*NEW\.`?price`?\s*(?:,\s*(\d+)\s*)?\)\s*;?\s*(?:END\s*;?\s*)?$/i', $statement, $m)) {
            return isset($m[1]) && $m[1] !== '' ? (int)$m[1] : 0;
        }
        return null;
    }

    public function notify(array $ids, string $kind, int $batch): void
    {
        if (!$ids || !$this->registry || !$this->registry->has('event')) {
            return;
        }
        $route = 'ps_batch/changed';
        $data = ['product_ids' => array_values(array_map('intval', $ids)), 'kind' => $kind, 'batch' => $batch];
        $args = [&$route, &$data];
        $this->registry->get('event')->trigger('ps_batch/changed/after', $args);
    }

    public function lock(string $name, int $timeout = 0): bool
    {
        $q = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($this->lockName($name)) . "', " . max(0, $timeout) . ") AS l");
        return $q->num_rows && (int)$q->row['l'] === 1;
    }

    public function unlock(string $name): void
    {
        $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($this->lockName($name)) . "') AS l");
    }

    public function transactional(array $names = ['product', 'product_special', 'product_discount', 'product_option_value', 'ps_batch_log', 'ps_batch_item']): bool
    {
        sort($names);
        return $this->service('transactional:' . implode(',', $names), function () use ($names) {
            $tables = [];
            foreach ($names as $t) {
                $tables[] = "'" . $this->db->escape($this->core($t)) . "'";
            }
            $q = $this->db->query("SELECT COUNT(*) AS n, SUM(ENGINE = 'InnoDB') AS i FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (" . implode(',', $tables) . ")");
            return $q->num_rows && (int)$q->row['n'] === count($names) && (int)$q->row['i'] === count($names);
        });
    }

    public function begin(): void
    {
        $this->db->query("START TRANSACTION");
    }

    public function commit(): void
    {
        $this->db->query("COMMIT");
    }

    public function rollback(): void
    {
        $this->db->query("ROLLBACK");
    }

    private function lockName(string $name): string
    {
        $scope = $this->service('lock_scope', function () {
            $q = $this->db->query("SELECT DATABASE() AS d");
            return substr(md5(($q->num_rows ? (string)$q->row['d'] : '') . '|' . $this->prefix), 0, 16);
        });
        return 'psb_' . $scope . '_' . $name;
    }

    public function enabled(): bool
    {
        return $this->settings->status() === 1;
    }

    public function clearCache(string $kind = ''): void
    {
        if ($this->registry && $this->registry->has('cache')) {
            $this->registry->get('cache')->delete('product');
            if (in_array($kind, ['seo', 'link', 'copy'], true)) {
                $this->registry->get('cache')->delete('seopro');
            }
        }
    }

    public function reset(): void
    {
        $this->services = [];
    }

    private function service(string $name, callable $factory)
    {
        if (!array_key_exists($name, $this->services)) {
            $this->services[$name] = $factory();
        }
        return $this->services[$name];
    }
}
