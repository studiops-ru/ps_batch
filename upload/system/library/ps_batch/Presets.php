<?php
namespace PsBatch;

class Presets
{
    private $k;

    public function __construct(Kernel $kernel)
    {
        $this->k = $kernel;
    }

    public function all(): array
    {
        $out = [];
        foreach ($this->k->db()->query("SELECT preset_id, name, data FROM `" . $this->k->table('preset') . "` ORDER BY name, preset_id")->rows as $r) {
            $data = json_decode((string)$r['data'], true);
            $out[] = ['id' => (int)$r['preset_id'], 'name' => (string)$r['name'], 'data' => is_array($data) ? $data : []];
        }
        return $out;
    }

    public function save(string $name, array $data, int $userId): int
    {
        $db = $this->k->db();
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($name)));
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 128) : substr($name, 0, 128);
        if ($name === '') {
            return 0;
        }
        $json = $db->escape(json_encode($data, JSON_UNESCAPED_UNICODE));
        $q = $db->query("SELECT preset_id FROM `" . $this->k->table('preset') . "` WHERE name = '" . $db->escape($name) . "' LIMIT 1");
        if ($q->num_rows) {
            $id = (int)$q->row['preset_id'];
            $db->query("UPDATE `" . $this->k->table('preset') . "` SET data = '" . $json . "', user_id = " . $userId . ", date_modified = NOW() WHERE preset_id = " . $id);
            return $id;
        }
        $db->query("INSERT INTO `" . $this->k->table('preset') . "` SET name = '" . $db->escape($name) . "', data = '" . $json . "', user_id = " . $userId
            . ", date_added = NOW(), date_modified = NOW()");
        return (int)$db->getLastId();
    }

    public function delete(int $id): void
    {
        $this->k->db()->query("DELETE FROM `" . $this->k->table('preset') . "` WHERE preset_id = " . $id);
    }
}
