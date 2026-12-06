<?php
namespace PsBatch\Change;

use PsBatch\Formula;
use PsBatch\Kernel;
use PsBatch\Rounding;

abstract class Base
{
    const BIG = 3.0;
    const SHOW = 8;

    protected $k;
    protected $a;
    protected $r;

    public function __construct(Kernel $k, array $action, Rounding $rounding)
    {
        $this->k = $k;
        $this->a = $action;
        $this->r = $rounding;
    }

    abstract public function load(array $ids): array;

    abstract public function compute(int $pid, array $state): array;

    abstract public function writeMany(array $items): void;

    abstract public function current(array $ids): array;

    abstract public function equal($a, $b): bool;

    abstract public function restoreMany(array $items, array $current): array;

    public function tables(): array
    {
        return ['product', 'product_special', 'product_discount', 'product_option_value', 'ps_batch_log', 'ps_batch_item'];
    }

    public function details(array $result): array
    {
        return $result['display'];
    }

    public function resumes($current, array $item): bool
    {
        return false;
    }

    public function settle(array $ids): void
    {
    }

    public function chunk(): int
    {
        return 500;
    }

    public function danger(): string
    {
        return '';
    }

    protected function calc(float $base, string $table = ''): ?float
    {
        $v = $this->r->apply(Formula::apply((string)$this->a['op'], $base, (float)$this->a['value']));
        return is_nan($v) ? null : $this->stored($table, $v);
    }

    protected function scale(float $price, float $ratio, string $table = ''): ?float
    {
        $v = $this->r->apply($price * $ratio);
        return is_nan($v) ? null : $this->stored($table, $v);
    }

    protected function stored(string $table, float $v): float
    {
        $decimals = $table === '' ? null : $this->k->storedRound($table);
        return $decimals === null ? $v : round($v, $decimals);
    }

    protected static function today(): string
    {
        return date('Y-m-d');
    }

    protected function fromFile(int $pid): ?float
    {
        return isset($this->a['values'][$pid]) ? (float)$this->a['values'][$pid] : null;
    }

    protected function big(float $from, float $to): bool
    {
        return $from > 0 && ($to / $from > self::BIG || $to / $from < 1 / self::BIG);
    }

    protected function touch(array $ids): void
    {
        if ($ids) {
            $this->k->db()->query("UPDATE `" . $this->k->core('product') . "` SET date_modified = NOW() WHERE product_id IN (" . self::in($ids) . ")");
        }
    }

    protected function prices(array $ids): array
    {
        $out = [];
        if (!$ids) {
            return $out;
        }
        foreach ($this->k->db()->query("SELECT product_id, price FROM `" . $this->k->core('product') . "` WHERE product_id IN (" . self::in($ids) . ")")->rows as $r) {
            $out[(int)$r['product_id']] = (float)$r['price'];
        }
        return $out;
    }

    protected static function result(string $status, string $reason = '', $before = null, $after = null, array $warn = [], array $display = []): array
    {
        return ['status' => $status, 'reason' => $reason, 'before' => $before, 'after' => $after, 'warn' => $warn, 'display' => $display];
    }

    protected static function shows(Table $t, array $rows): array
    {
        $out = [];
        foreach (array_slice($rows, 0, self::SHOW) as $row) {
            $out[] = $t->show($row);
        }
        return $out;
    }

    protected static function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.00005;
    }

    protected static function money(float $v): string
    {
        return number_format($v, 4, '.', '');
    }

    protected static function in(array $ids): string
    {
        return implode(',', array_map('intval', $ids));
    }
}
