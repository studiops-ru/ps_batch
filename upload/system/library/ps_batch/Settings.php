<?php
namespace PsBatch;

class Settings
{
    const CODE = 'module_ps_batch';
    const KEY = 'module_ps_batch_settings';

    private $db;
    private $prefix;
    private $values;
    private $raw = [];

    public function __construct($db, string $prefix, ?array $preloaded = null)
    {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->values = $preloaded;
    }

    public static function defaults(): array
    {
        return [
            'round_precision' => '1',
            'round_mode'      => 'math',
            'round_pretty'    => 'no',
            'journal_days'    => 30,
        ];
    }

    public static function options(): array
    {
        return [
            'round_precision' => Rounding::PRECISIONS,
            'round_mode'      => Rounding::MODES,
            'round_pretty'    => Rounding::PRETTY,
        ];
    }

    public static function rawKey(string $name): string
    {
        return self::CODE . '_' . $name;
    }

    public function get(string $key, $default = null)
    {
        $all = $this->all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public function all(): array
    {
        if ($this->values === null) {
            $this->values = $this->load();
        }
        return array_replace(self::defaults(), array_intersect_key($this->values, self::defaults()));
    }

    public function normalize(array $input): array
    {
        $out = [];
        foreach (self::options() as $key => $allowed) {
            if (isset($input[$key]) && in_array((string)$input[$key], $allowed, true)) {
                $out[$key] = (string)$input[$key];
            }
        }
        if (isset($input['journal_days'])) {
            $out['journal_days'] = max(7, min(3650, (int)$input['journal_days']));
        }
        return $out;
    }

    public function save(array $values): void
    {
        $merged = array_replace($this->values === null ? $this->load() : $this->values, $this->normalize($values));
        $merged = array_intersect_key($merged, self::defaults());
        $this->write(self::KEY, json_encode($merged, JSON_UNESCAPED_UNICODE), 1);
        $this->values = $merged;
    }

    public function status(): int
    {
        return (int)$this->getRaw('status', 0);
    }

    public function setStatus(int $status): void
    {
        $this->setRaw('status', (string)$status);
    }

    public function setRaw(string $name, string $value): void
    {
        $this->write(self::rawKey($name), $value, 0);
        $this->raw[$name] = $value;
    }

    public function getRaw(string $name, $default = null)
    {
        if (!array_key_exists($name, $this->raw)) {
            $q = $this->db->query("SELECT `value` FROM `" . $this->prefix . "setting` WHERE store_id = 0 AND `code` = '" . self::CODE . "' AND `key` = '" . $this->db->escape(self::rawKey($name)) . "'");
            $this->raw[$name] = $q->num_rows ? $q->row['value'] : null;
        }
        return $this->raw[$name] === null ? $default : $this->raw[$name];
    }

    public function forget(string $name): void
    {
        $this->db->query("DELETE FROM `" . $this->prefix . "setting` WHERE store_id = 0 AND `code` = '" . self::CODE . "' AND `key` = '" . $this->db->escape(self::rawKey($name)) . "'");
        unset($this->raw[$name]);
    }

    public function purge(): void
    {
        $this->db->query("DELETE FROM `" . $this->prefix . "setting` WHERE `code` = '" . self::CODE . "'");
        $this->values = [];
        $this->raw = [];
    }

    private function write(string $key, string $value, int $serialized): void
    {
        $key = $this->db->escape($key);
        $this->db->query("DELETE FROM `" . $this->prefix . "setting` WHERE store_id = 0 AND `code` = '" . self::CODE . "' AND `key` = '" . $key . "'");
        $this->db->query("INSERT INTO `" . $this->prefix . "setting` SET store_id = 0, `code` = '" . self::CODE . "', `key` = '" . $key . "', `value` = '" . $this->db->escape($value) . "', serialized = " . $serialized);
    }

    private function load(): array
    {
        $q = $this->db->query("SELECT `value` FROM `" . $this->prefix . "setting` WHERE store_id = 0 AND `code` = '" . self::CODE . "' AND `key` = '" . self::KEY . "'");
        if (!$q->num_rows) {
            return [];
        }
        $data = json_decode($q->row['value'], true);
        return is_array($data) ? $data : [];
    }
}
