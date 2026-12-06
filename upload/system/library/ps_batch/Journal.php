<?php
namespace PsBatch;

class Journal
{
    const PACKET = 1000000;
    const PENDING = 0;
    const RESTORED = 1;
    const ALREADY = 2;
    const CONFLICT = 3;

    private $k;

    public function __construct(Kernel $kernel)
    {
        $this->k = $kernel;
    }

    public function open(string $kind, string $summary, int $userId, array $params, int $total): int
    {
        $db = $this->k->db();
        $db->query("INSERT INTO `" . $this->k->table('log') . "` SET kind = '" . $db->escape($kind) . "', status = 'running', user_id = " . $userId
            . ", summary = '" . $db->escape(self::cut($summary)) . "', params = '" . $db->escape(json_encode($params, JSON_UNESCAPED_UNICODE)) . "', total = " . $total
            . ", date_added = NOW(), date_modified = NOW()");
        return (int)$db->getLastId();
    }

    public function get(int $batch, bool $withParams = true): ?array
    {
        $cols = $withParams ? '*' : 'batch_id, kind, status, user_id, summary, total, done, changed, same, skipped, adjusted, restored, conflicts, date_added, date_modified';
        $q = $this->k->db()->query("SELECT " . $cols . ", (date_modified < NOW() - INTERVAL " . Runner::LOCK_MINUTES . " MINUTE) AS stale FROM `" . $this->k->table('log') . "` WHERE batch_id = " . $batch);
        if (!$q->num_rows) {
            return null;
        }
        $row = $q->row;
        if ($withParams) {
            $row['params'] = json_decode((string)$row['params'], true) ?: [];
        }
        return $row;
    }

    public function advance(int $batch, int $done, int $count, array $counters): bool
    {
        $db = $this->k->db();
        $set = ["done = done + " . $count];
        foreach (['changed', 'same', 'skipped', 'adjusted'] as $key) {
            if (!empty($counters[$key])) {
                $set[] = "`" . $key . "` = `" . $key . "` + " . (int)$counters[$key];
            }
        }
        $set[] = 'date_modified = NOW()';
        $db->query("UPDATE `" . $this->k->table('log') . "` SET " . implode(', ', $set) . " WHERE batch_id = " . $batch
            . " AND done = " . $done . " AND status = 'running'");
        return $db->countAffected() > 0;
    }

    public function heartbeat(int $batch): void
    {
        $this->k->db()->query("UPDATE `" . $this->k->table('log') . "` SET date_modified = NOW() WHERE batch_id = " . $batch);
    }

    public function itemsFor(int $batch, array $ids): array
    {
        $out = [];
        if (!$ids) {
            return $out;
        }
        $rows = $this->k->db()->query("SELECT product_id, `before`, `after` FROM `" . $this->k->table('item') . "` WHERE batch_id = " . $batch
            . " AND product_id IN (" . implode(',', array_map('intval', $ids)) . ")")->rows;
        foreach ($rows as $r) {
            $out[(int)$r['product_id']] = ['before' => json_decode($r['before'], true), 'after' => json_decode($r['after'], true)];
        }
        return $out;
    }

    public function add(int $batch, array $counters): void
    {
        $set = [];
        foreach (['changed', 'same', 'skipped', 'adjusted', 'restored', 'conflicts'] as $key) {
            if (!empty($counters[$key])) {
                $set[] = "`" . $key . "` = `" . $key . "` + " . (int)$counters[$key];
            }
        }
        $set[] = 'date_modified = NOW()';
        $this->k->db()->query("UPDATE `" . $this->k->table('log') . "` SET " . implode(', ', $set) . " WHERE batch_id = " . $batch);
    }

    public function status(int $batch, string $status, string $summary = ''): void
    {
        $db = $this->k->db();
        $db->query("UPDATE `" . $this->k->table('log') . "` SET status = '" . $db->escape($status) . "'"
            . ($summary !== '' ? ", summary = '" . $db->escape(self::cut($summary)) . "'" : '') . ", date_modified = NOW() WHERE batch_id = " . $batch);
    }

    public function restart(int $batch): void
    {
        $this->k->db()->query("UPDATE `" . $this->k->table('log') . "` SET status = 'undoing', done = 0, date_modified = NOW() WHERE batch_id = " . $batch);
    }

    public function busy(int $except = 0): ?array
    {
        $q = $this->k->db()->query("SELECT batch_id, status FROM `" . $this->k->table('log') . "` WHERE status IN ('running', 'undoing') AND batch_id <> " . $except
            . " AND date_modified >= NOW() - INTERVAL " . Runner::LOCK_MINUTES . " MINUTE ORDER BY batch_id DESC LIMIT 1");
        return $q->num_rows ? $q->row : null;
    }

    public function recent(int $limit = 30, int $offset = 0): array
    {
        return $this->k->db()->query("SELECT l.batch_id, l.kind, l.status, l.summary, JSON_REMOVE(JSON_EXTRACT(l.params, '$.action'), '$.values') AS journal_action, JSON_EXTRACT(l.params, '$.filter') AS journal_filter, JSON_UNQUOTE(JSON_EXTRACT(l.params, '$.explicit')) AS explicit_selection, l.total, l.done, l.changed, l.same, l.skipped, l.adjusted, l.restored, l.conflicts, l.date_added, l.user_id,
            (l.date_modified < NOW() - INTERVAL " . Runner::LOCK_MINUTES . " MINUTE) AS stale, u.username
            FROM `" . $this->k->table('log') . "` l LEFT JOIN `" . $this->k->core('user') . "` u ON u.user_id = l.user_id
            ORDER BY l.batch_id DESC LIMIT " . max(0, $offset) . ", " . $limit)->rows;
    }

    public function addItems(int $batch, array $items): void
    {
        if (!$items) {
            return;
        }
        $db = $this->k->db();
        $values = [];
        $size = 0;
        $flush = function () use ($db, &$values, &$size) {
            if ($values) {
                $db->query("REPLACE INTO `" . $this->k->table('item') . "` (batch_id, product_id, `before`, `after`, `state`) VALUES " . implode(', ', $values));
            }
            $values = [];
            $size = 0;
        };
        foreach ($items as $pid => $item) {
            $row = "(" . $batch . ", " . (int)$pid . ", '" . $db->escape(self::encode($item['before'])) . "', '"
                . $db->escape(self::encode($item['after'])) . "', " . self::PENDING . ")";
            if ($values && ($size + strlen($row) > self::PACKET || count($values) >= 100)) {
                $flush();
            }
            $values[] = $row;
            $size += strlen($row);
        }
        $flush();
    }

    public function updateAfter(int $batch, int $pid, $after): void
    {
        $db = $this->k->db();
        $db->query("UPDATE `" . $this->k->table('item') . "` SET `after` = '" . $db->escape(self::encode($after)) . "' WHERE batch_id = " . $batch
            . " AND product_id = " . $pid);
    }

    public static function encode($value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('journal: ' . json_last_error_msg());
        }
        return $json;
    }

    public function items(int $batch, int $offset, int $limit): array
    {
        $out = [];
        $rows = $this->k->db()->query("SELECT product_id, `before`, `after`, state FROM `" . $this->k->table('item') . "` WHERE batch_id = " . $batch
            . " ORDER BY product_id LIMIT " . max(0, $offset) . ", " . max(1, $limit))->rows;
        foreach ($rows as $r) {
            $out[(int)$r['product_id']] = ['before' => json_decode($r['before'], true), 'after' => json_decode($r['after'], true), 'state' => (int)$r['state']];
        }
        return $out;
    }

    public function pending(int $batch, int $limit): array
    {
        $out = [];
        $rows = $this->k->db()->query("SELECT product_id, `before`, `after` FROM `" . $this->k->table('item') . "` WHERE batch_id = " . $batch
            . " AND state = " . self::PENDING . " ORDER BY product_id DESC LIMIT " . $limit)->rows;
        foreach ($rows as $r) {
            $out[(int)$r['product_id']] = ['before' => json_decode($r['before'], true), 'after' => json_decode($r['after'], true)];
        }
        return $out;
    }

    public function countItems(int $batch, ?int $state = null): int
    {
        return (int)$this->k->db()->query("SELECT COUNT(*) AS c FROM `" . $this->k->table('item') . "` WHERE batch_id = " . $batch
            . ($state === null ? '' : " AND state = " . $state))->row['c'];
    }

    public function mark(int $batch, array $states): void
    {
        $by = [];
        foreach ($states as $pid => $state) {
            $by[(int)$state][] = (int)$pid;
        }
        foreach ($by as $state => $ids) {
            $this->k->db()->query("UPDATE `" . $this->k->table('item') . "` SET state = " . $state . " WHERE batch_id = " . $batch
                . " AND product_id IN (" . implode(',', $ids) . ")");
        }
    }

    public function cleanup(int $days): int
    {
        $db = $this->k->db();
        $ids = [];
        foreach ($db->query("SELECT batch_id FROM `" . $this->k->table('log') . "` WHERE date_added < NOW() - INTERVAL " . max(1, $days) . " DAY
            AND status NOT IN ('running', 'undoing') LIMIT 500")->rows as $r) {
            $ids[] = (int)$r['batch_id'];
        }
        if ($ids) {
            $db->query("DELETE FROM `" . $this->k->table('item') . "` WHERE batch_id IN (" . implode(',', $ids) . ")");
            $db->query("DELETE FROM `" . $this->k->table('log') . "` WHERE batch_id IN (" . implode(',', $ids) . ")");
        }
        return count($ids);
    }

    private static function cut(string $s): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, 255) : substr($s, 0, 255);
    }
}
