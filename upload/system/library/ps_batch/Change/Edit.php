<?php
namespace PsBatch\Change;

use PsBatch\Kernel;
use PsBatch\Rounding;

abstract class Edit extends Base
{
    const M = "\x01";
    const SHORT = 160;
    const CONTEXT = 50;

    protected $stores = [];

    public function __construct(Kernel $k, array $action, Rounding $rounding)
    {
        parent::__construct($k, $action, $rounding);
        $this->stores = $this->define();
    }

    abstract protected function define(): array;

    abstract protected function change(int $pid, array $state, array &$warn);

    abstract protected function view(array $state): array;

    protected function extend(array $states): array
    {
        return $states;
    }

    protected function written(array $ids): void
    {
    }

    public function tables(): array
    {
        $out = ['ps_batch_log', 'ps_batch_item', 'product'];
        foreach ($this->stores as $s) {
            $out[] = $s->table();
        }
        return array_values(array_unique($out));
    }

    public function load(array $ids): array
    {
        $out = [];
        foreach ($this->prices($ids) as $pid => $price) {
            $out[$pid] = ['price' => $price];
            foreach ($this->stores as $name => $s) {
                $out[$pid][$name] = [];
            }
        }
        foreach ($this->stores as $name => $s) {
            foreach ($s->rows(array_keys($out)) as $pid => $rows) {
                if (isset($out[$pid])) {
                    $out[$pid][$name] = $rows;
                }
            }
        }
        return $out ? $this->extend($out) : $out;
    }

    public function compute(int $pid, array $state): array
    {
        $warn = [];
        $after = $this->change($pid, $state, $warn);
        if (is_string($after)) {
            return self::result('skip', $after);
        }
        $before = array_intersect_key($state, $this->stores);
        $after = array_intersect_key($after, $this->stores);
        if ($this->equal($before, $after)) {
            return self::result('same');
        }
        if (json_encode($before) === false || json_encode($after) === false) {
            return self::result('skip', 'bad_encoding');
        }
        return self::result('changed', '', $before, $after, array_values(array_unique($warn)));
    }

    public function details(array $result): array
    {
        return $result['status'] === 'changed' ? ['lines' => $this->lines($result['before'], $result['after'])] : $result['display'];
    }

    public function resumes($current, array $item): bool
    {
        foreach ($this->stores as $name => $s) {
            if (!$s->within(isset($current[$name]) ? $current[$name] : [], isset($item['before'][$name]) ? $item['before'][$name] : [], isset($item['after'][$name]) ? $item['after'][$name] : [])) {
                return false;
            }
        }
        return true;
    }

    public function settle(array $ids): void
    {
        $this->written($ids);
    }

    public function writeMany(array $items): void
    {
        $pairs = [];
        foreach ($items as $pid => $item) {
            foreach ($this->stores as $name => $s) {
                if (isset($item['before'][$name], $item['after'][$name])) {
                    $pairs[$name][$pid] = [$item['before'][$name], $item['after'][$name]];
                }
            }
        }
        $this->apply($pairs);
        $this->written(array_keys($items));
        $this->touch(array_keys($items));
    }

    public function current(array $ids): array
    {
        $out = [];
        $ids = array_keys($this->prices($ids));
        foreach ($ids as $pid) {
            foreach ($this->stores as $name => $s) {
                $out[$pid][$name] = [];
            }
        }
        foreach ($this->stores as $name => $s) {
            foreach ($s->rows($ids) as $pid => $rows) {
                if (isset($out[$pid])) {
                    $out[$pid][$name] = $rows;
                }
            }
        }
        return $out;
    }

    public function equal($a, $b): bool
    {
        if (!is_array($a) || !is_array($b)) {
            return false;
        }
        foreach ($this->stores as $name => $s) {
            if ($s->canon(isset($a[$name]) ? $a[$name] : []) !== $s->canon(isset($b[$name]) ? $b[$name] : [])) {
                return false;
            }
        }
        return true;
    }

    public function restoreMany(array $items, array $current): array
    {
        $out = [];
        $pairs = [];
        $restored = [];
        foreach ($items as $pid => $item) {
            if (!isset($current[$pid])) {
                $out[$pid] = 'conflict';
            } elseif ($this->equal($current[$pid], $item['before'])) {
                $out[$pid] = 'already';
            } elseif (!$this->resumes($current[$pid], $item)) {
                $out[$pid] = 'conflict';
            } else {
                foreach ($this->stores as $name => $s) {
                    $pairs[$name][$pid] = [$current[$pid][$name], isset($item['before'][$name]) ? $item['before'][$name] : []];
                }
                $restored[] = (int)$pid;
                $out[$pid] = 'restored';
            }
        }
        $this->apply($pairs);
        $this->written($restored);
        $this->touch($restored);
        return $out;
    }

    public function lines(array $before, array $after, int $limit = self::SHOW): array
    {
        $from = $this->view($before);
        $to = $this->view($after);
        $out = [];
        foreach ($from + $to as $key => $unused) {
            $a = isset($from[$key]) ? (string)$from[$key] : '';
            $b = isset($to[$key]) ? (string)$to[$key] : '';
            if ($a !== $b) {
                $pair = self::short($a, $b);
                $out[] = ['k' => (string)$key, 'from' => $pair[0], 'to' => $pair[1]];
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    protected function apply(array $pairs): void
    {
        foreach ($pairs as $name => $list) {
            $this->stores[$name]->write($list);
        }
    }

    protected static function row(array $state, string $name): array
    {
        return isset($state[$name][0]) ? $state[$name][0] : [];
    }

    protected static function number($v): string
    {
        $s = rtrim(rtrim(number_format((float)$v, 8, '.', ''), '0'), '.');
        return $s === '' || $s === '-0' ? '0' : $s;
    }

    public static function enc(string $s): string
    {
        return htmlspecialchars($s, ENT_COMPAT, 'UTF-8');
    }

    public static function dec(string $s): string
    {
        return html_entity_decode($s, ENT_QUOTES, 'UTF-8');
    }

    public static function textOp(string $old, array $c): string
    {
        $value = isset($c['value']) ? (string)$c['value'] : '';
        switch ($c['op']) {
            case 'set':
                return $value;
            case 'fill':
                return trim($old) === '' ? $value : $old;
            case 'append':
                return $old . $value;
            case 'prepend':
                return $value . $old;
            case 'clear':
                return '';
            case 'replace':
                return self::replace($old, (string)$c['find'], (string)$c['to'], !empty($c['case']));
        }
        return $old;
    }

    public static function replace(string $text, string $find, string $to, bool $ignoreCase): string
    {
        if ($find === '') {
            return $text;
        }
        $with = self::enc($to);
        foreach (array_unique([self::enc($find), htmlspecialchars($find, ENT_QUOTES, 'UTF-8')]) as $needle) {
            $text = self::swap($text, $needle, $with, $ignoreCase);
        }
        return $text;
    }

    private static function swap(string $text, string $needle, string $with, bool $ignoreCase): string
    {
        if (!$ignoreCase && strpos($text, $needle) === false) {
            return $text;
        }
        $pattern = '/' . preg_quote($needle, '/') . '/' . ($ignoreCase ? 'iu' : '');
        if (!preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE)) {
            return $text;
        }
        $spans = [];
        if (preg_match_all('/&(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#[xX][0-9a-fA-F]+);/', $text, $entities, PREG_OFFSET_CAPTURE)) {
            foreach ($entities[0] as $e) {
                $spans[] = [$e[1], $e[1] + strlen($e[0])];
            }
        }
        $out = '';
        $pos = 0;
        $first = 0;
        $count = count($spans);
        foreach ($found[0] as $m) {
            $start = $m[1];
            $end = $start + strlen($m[0]);
            while ($first < $count && $spans[$first][1] <= $start) {
                $first++;
            }
            for ($i = $first; $i < $count && $spans[$i][0] < $end; $i++) {
                if ($start > $spans[$i][0] || $end < $spans[$i][1]) {
                    continue 2;
                }
            }
            $out .= substr($text, $pos, $start - $pos) . $with;
            $pos = $end;
        }
        return $out . substr($text, $pos);
    }

    public static function textSpec(array $row, array $ops, bool $required, array &$errors, string $slot): ?array
    {
        $op = isset($row['op']) && is_scalar($row['op']) ? (string)$row['op'] : '';
        if (!in_array($op, $ops, true)) {
            $errors[$slot] = 'op';
            return null;
        }
        $value = isset($row['value']) && is_scalar($row['value']) ? (string)$row['value'] : '';
        $find = isset($row['find']) && is_scalar($row['find']) ? (string)$row['find'] : '';
        $to = isset($row['to']) && is_scalar($row['to']) ? (string)$row['to'] : '';
        if ($op === 'clear' && $required) {
            $errors[$slot] = 'required';
            return null;
        }
        if (in_array($op, ['set', 'fill', 'append', 'prepend'], true) && trim($value) === '') {
            $errors[$slot] = 'empty_value';
            return null;
        }
        if ($op === 'replace' && $find === '') {
            $errors[$slot] = 'empty_find';
            return null;
        }
        return ['op' => $op, 'value' => $op === 'replace' || $op === 'clear' ? '' : self::enc($value), 'find' => $find, 'to' => $to, 'case' => !empty($row['case'])];
    }

    public static function short(string $from, string $to): array
    {
        if (mb_strlen($from, 'UTF-8') <= self::SHORT && mb_strlen($to, 'UTF-8') <= self::SHORT) {
            return [$from, $to];
        }
        $a = preg_split('//u', $from, -1, PREG_SPLIT_NO_EMPTY);
        $b = preg_split('//u', $to, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($a) || !is_array($b)) {
            return [mb_substr($from, 0, self::SHORT, 'UTF-8') . '…', mb_substr($to, 0, self::SHORT, 'UTF-8') . '…'];
        }
        $la = count($a);
        $lb = count($b);
        $max = min($la, $lb);
        $head = 0;
        while ($head < $max && $a[$head] === $b[$head]) {
            $head++;
        }
        $tail = 0;
        while ($tail < $max - $head && $a[$la - $tail - 1] === $b[$lb - $tail - 1]) {
            $tail++;
        }
        $cut = function (array $chars, int $len) use ($head, $tail) {
            $start = max(0, $head - self::CONTEXT);
            $end = max($start, $len - max(0, $tail - self::CONTEXT));
            $part = array_slice($chars, $start, min($end - $start, self::SHORT * 2));
            return ($start > 0 ? '…' : '') . implode('', $part) . ($start + count($part) < $len ? '…' : '');
        };
        return [$cut($a, $la), $cut($b, $lb)];
    }
}
