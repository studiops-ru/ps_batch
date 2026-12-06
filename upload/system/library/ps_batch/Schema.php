<?php
namespace PsBatch;

class Schema
{
    const DB_VERSION = 4;
    const VERSION_KEY = 'ps_batch_version';
    const CODE = 'ps_batch';

    private $k;

    public function __construct(Kernel $kernel)
    {
        $this->k = $kernel;
    }

    public function tables(): array
    {
        return [
            'redirect' => "
                `redirect_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `store_id` INT NOT NULL DEFAULT 0,
                `language_id` INT NOT NULL DEFAULT 0,
                `keyword` VARCHAR(255) NOT NULL,
                `product_id` INT NOT NULL,
                `date_added` DATETIME NOT NULL,
                PRIMARY KEY (`redirect_id`),
                UNIQUE KEY `idx_keyword` (`store_id`, `keyword`(191)),
                KEY `idx_product` (`product_id`)",

            'log' => "
                `batch_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `kind` VARCHAR(16) NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `summary` VARCHAR(255) NOT NULL DEFAULT '',
                `params` MEDIUMTEXT NOT NULL,
                `total` INT UNSIGNED NOT NULL DEFAULT 0,
                `done` INT UNSIGNED NOT NULL DEFAULT 0,
                `changed` INT UNSIGNED NOT NULL DEFAULT 0,
                `same` INT UNSIGNED NOT NULL DEFAULT 0,
                `skipped` INT UNSIGNED NOT NULL DEFAULT 0,
                `adjusted` INT UNSIGNED NOT NULL DEFAULT 0,
                `restored` INT UNSIGNED NOT NULL DEFAULT 0,
                `conflicts` INT UNSIGNED NOT NULL DEFAULT 0,
                `date_added` DATETIME NOT NULL,
                `date_modified` DATETIME NOT NULL,
                PRIMARY KEY (`batch_id`),
                KEY `idx_status` (`status`)",

            'item' => "
                `batch_id` INT UNSIGNED NOT NULL,
                `product_id` INT UNSIGNED NOT NULL,
                `before` MEDIUMTEXT NOT NULL,
                `after` MEDIUMTEXT NOT NULL,
                `state` TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (`batch_id`, `product_id`)",

            'preset' => "
                `preset_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(128) NOT NULL,
                `data` MEDIUMTEXT NOT NULL,
                `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `date_added` DATETIME NOT NULL,
                `date_modified` DATETIME NOT NULL,
                PRIMARY KEY (`preset_id`),
                KEY `idx_name` (`name`)",
        ];
    }

    public static function events(): array
    {
        $list = [
            ['admin/view/common/column_left/before', 'event', 'menu', 0],
            ['admin/model/user/user_group/addUserGroup/after', 'event', 'userGroupChanged', 0],
            ['catalog/controller/error/not_found/before', 'redirect', 'notFound', 0],
            ['admin/model/user/user_group/editUserGroup/after', 'event', 'userGroupChanged', 0],
        ];
        $out = [];
        foreach ($list as $e) {
            $out[] = ['trigger' => $e[0], 'action' => Platform::moduleRoute($e[1], $e[2]), 'sort_order' => $e[3]];
        }
        return $out;
    }

    public static function adminRoutes(): array
    {
        return [Platform::permissionRoute('base'), Platform::permissionRoute('tool')];
    }

    public function install(array $userGroupIds = [], bool $registerExtension = false): array
    {
        $db = $this->k->db();
        if ($registerExtension) {
            $q = $db->query("SELECT extension_id FROM `" . $this->k->core('extension') . "` WHERE `type` = 'module' AND `code` = '" . self::CODE . "'");
            if (!$q->num_rows) {
                $db->query("INSERT INTO `" . $this->k->core('extension') . "` SET " . (Platform::four() ? "`extension` = 'ps_batch', " : '') . "`type` = 'module', `code` = '" . self::CODE . "'");
            }
        }
        $report = [];
        $this->createTables($this->tableOptions());
        $this->migrate();
        $report[] = 'таблиц: ' . count($this->existingTables()) . ' из ' . count($this->tables());

        $this->registerEvents();
        $report[] = 'событий: ' . count(self::events());

        foreach ($userGroupIds as $groupId) {
            $this->grantPermissions((int)$groupId);
        }
        foreach ($db->query("SELECT user_group_id FROM `" . $this->k->core('user_group') . "`")->rows as $row) {
            $this->syncPermissions((int)$row['user_group_id']);
        }

        $settings = $this->k->settings();
        if ($settings->getRaw('status') === null) {
            $settings->setStatus(1);
        }
        $settings->setRaw('db_version', (string)self::DB_VERSION);
        $this->remember();
        return $report;
    }

    public function upgrade(): array
    {
        $this->remember();
        $settings = $this->k->settings();
        if ((int)$settings->getRaw('db_version', 0) >= self::DB_VERSION || !$this->existingTables()) {
            return [];
        }
        $this->createTables($this->tableOptions());
        $this->migrate();
        $this->registerEvents();
        $settings->setRaw('db_version', (string)self::DB_VERSION);
        return ['схема обновлена до версии ' . self::DB_VERSION];
    }

    public function uninstall(bool $unregisterExtension = false, bool $purge = false): array
    {
        $db = $this->k->db();
        if ($unregisterExtension) {
            $db->query("DELETE FROM `" . $this->k->core('extension') . "` WHERE `type` = 'module' AND `code` = '" . self::CODE . "'");
        }
        $db->query("DELETE FROM `" . $this->k->core('event') . "` WHERE `code` = '" . self::CODE . "'");
        $db->query("DELETE FROM `" . $this->k->core('setting') . "` WHERE store_id = 0 AND `key` = '" . self::VERSION_KEY . "'");
        $this->revokePermissions();
        if (!$purge) {
            $this->k->settings()->forget('status');
            return ['события и права ps_batch удалены; журнал, наборы и настройки сохранены (полное удаление — uninstall --purge)'];
        }
        foreach (array_keys($this->tables()) as $name) {
            $db->query("DROP TABLE IF EXISTS `" . $this->k->table($name) . "`");
        }
        $this->k->settings()->purge();
        return ['таблицы, события, права и настройки ps_batch удалены'];
    }

    public function registerEvents(): void
    {
        $db = $this->k->db();
        $table = $this->k->core('event');
        $db->query("DELETE FROM `" . $table . "` WHERE `code` = '" . self::CODE . "'");
        foreach (self::events() as $e) {
            $db->query("INSERT INTO `" . $table . "` SET " . (Platform::four() ? "description = 'PS Batch', " : '') . "`code` = '" . self::CODE . "', `trigger` = '" . $db->escape($e['trigger'])
                . "', `action` = '" . $db->escape($e['action']) . "', `status` = 1, `sort_order` = " . (int)$e['sort_order']);
        }
    }

    public function grantPermissions(int $userGroupId): void
    {
        $this->updatePermissions($userGroupId, function (array $perm) {
            foreach (['access', 'modify'] as $type) {
                $list = isset($perm[$type]) && is_array($perm[$type]) ? $perm[$type] : [];
                foreach (self::adminRoutes() as $route) {
                    if (!in_array($route, $list, true)) {
                        $list[] = $route;
                    }
                }
                $perm[$type] = $list;
            }
            return $perm;
        });
    }

    public function syncPermissions(int $userGroupId): bool
    {
        $base = Platform::permissionRoute('base');
        $tool = Platform::permissionRoute('tool');
        return $this->updatePermissions($userGroupId, function (array $perm) use ($base, $tool) {
            foreach (['access', 'modify'] as $type) {
                $list = isset($perm[$type]) && is_array($perm[$type]) ? array_values($perm[$type]) : [];
                $want = in_array($base, $list, true);
                $has = in_array($tool, $list, true);
                if ($want && !$has) {
                    $list[] = $tool;
                } elseif (!$want && $has) {
                    $list = array_values(array_diff($list, [$tool]));
                }
                $perm[$type] = $list;
            }
            return $perm;
        });
    }

    public function revokePermissions(): void
    {
        foreach ($this->k->db()->query("SELECT user_group_id FROM `" . $this->k->core('user_group') . "`")->rows as $row) {
            $this->updatePermissions((int)$row['user_group_id'], function (array $perm) {
                foreach (['access', 'modify'] as $type) {
                    if (isset($perm[$type]) && is_array($perm[$type])) {
                        $perm[$type] = array_values(array_diff($perm[$type], self::adminRoutes()));
                    }
                }
                return $perm;
            });
        }
    }

    public function status(): array
    {
        $db = $this->k->db();
        $events = (int)$db->query("SELECT COUNT(*) AS c FROM `" . $this->k->core('event') . "` WHERE `code` = '" . self::CODE . "' AND `status` = 1")->row['c'];
        return [
            'version'        => Kernel::VERSION,
            'db_version'     => (int)$this->k->settings()->getRaw('db_version', 0),
            'tables_total'   => count($this->tables()),
            'tables_present' => count($this->existingTables()),
            'events_total'   => count(self::events()),
            'events_present' => $events,
        ];
    }

    public function healthy(): bool
    {
        $s = $this->status();
        return $s['tables_present'] === $s['tables_total'] && $s['events_present'] === $s['events_total'];
    }

    public function existingTables(): array
    {
        $db = $this->k->db();
        $base = $this->k->table('');
        $q = $db->query("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . $db->escape(str_replace('_', '\\_', $base)) . "%'");
        $present = [];
        foreach ($q->rows as $row) {
            $present[] = substr($row['t'], strlen($base));
        }
        return array_values(array_intersect(array_keys($this->tables()), $present));
    }

    private function remember(): void
    {
        $db = $this->k->db();
        $table = $this->k->core('setting');
        $q = $db->query("SELECT `value` FROM `" . $table . "` WHERE store_id = 0 AND `key` = '" . self::VERSION_KEY . "'");
        if ($q->num_rows === 1 && (string)$q->row['value'] === Kernel::VERSION) {
            return;
        }
        $db->query("DELETE FROM `" . $table . "` WHERE store_id = 0 AND `key` = '" . self::VERSION_KEY . "'");
        $db->query("INSERT INTO `" . $table . "` SET store_id = 0, `code` = '" . Platform::CODE . "', `key` = '" . self::VERSION_KEY . "', `value` = '" . $db->escape(Kernel::VERSION) . "', serialized = 0");
    }

    private function migrate(): void
    {
        $db = $this->k->db();
        $settings = $this->k->settings();
        if ((int)$settings->getRaw('db_version', 0) < 3 && (int)$settings->get('journal_days') === 180) {
            $settings->save(['journal_days' => 30]);
        }
        $add = ['log' => ['adjusted' => "INT UNSIGNED NOT NULL DEFAULT 0 AFTER `skipped`"]];
        foreach ($add as $table => $columns) {
            $have = [];
            foreach ($db->query("SHOW COLUMNS FROM `" . $this->k->table($table) . "`")->rows as $r) {
                $have[$r['Field']] = true;
            }
            foreach ($columns as $name => $spec) {
                if (!isset($have[$name])) {
                    $db->query("ALTER TABLE `" . $this->k->table($table) . "` ADD `" . $name . "` " . $spec);
                }
            }
        }
    }

    private function createTables(string $options): void
    {
        foreach ($this->tables() as $name => $body) {
            $this->k->db()->query("CREATE TABLE IF NOT EXISTS `" . $this->k->table($name) . "` (" . $body . ") ENGINE=InnoDB " . $options);
        }
    }

    private function tableOptions(): string
    {
        $db = $this->k->db();
        $q = $db->query("SELECT c.CHARACTER_SET_NAME AS cs, t.TABLE_COLLATION AS co
            FROM information_schema.TABLES t
            JOIN information_schema.COLLATION_CHARACTER_SET_APPLICABILITY c ON c.COLLATION_NAME = t.TABLE_COLLATION
            WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = '" . $db->escape($this->k->core('product')) . "'");
        if ($q->num_rows && preg_match('/^\w+$/', $q->row['cs']) && preg_match('/^\w+$/', $q->row['co'])) {
            return 'DEFAULT CHARSET=' . $q->row['cs'] . ' COLLATE=' . $q->row['co'];
        }
        return 'DEFAULT CHARSET=utf8';
    }

    private function updatePermissions(int $userGroupId, callable $change): bool
    {
        $db = $this->k->db();
        $table = $this->k->core('user_group');
        $q = $db->query("SELECT permission FROM `" . $table . "` WHERE user_group_id = " . $userGroupId);
        if (!$q->num_rows) {
            return false;
        }
        $perm = json_decode((string)$q->row['permission'], true);
        $perm = is_array($perm) ? $perm : [];
        $new = $change($perm);
        if ($new === $perm) {
            return false;
        }
        $db->query("UPDATE `" . $table . "` SET permission = '" . $db->escape(json_encode($new)) . "' WHERE user_group_id = " . $userGroupId);
        return true;
    }
}
