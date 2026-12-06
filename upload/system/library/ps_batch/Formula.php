<?php
namespace PsBatch;

class Formula
{
    const OPS = ['set', 'add', 'sub', 'mul', 'div', 'addp', 'subp', 'round'];
    const MAX = 1000000000;

    public static function number($raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return is_finite((float)$raw) ? (float)$raw : null;
        }
        $s = str_replace(["\xC2\xA0", "\xE2\x80\xAF", ' ', "\t"], '', trim((string)$raw));
        $s = str_replace(["\xE2\x88\x92", "\xE2\x80\x93", "\xE2\x80\x94"], '-', $s);
        $s = str_replace(',', '.', $s);
        if ($s === '' || strlen($s) > 30 || !preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            return null;
        }
        $v = (float)$s;
        return is_finite($v) ? $v : null;
    }

    public static function check(string $op, ?float $v, bool $allowZero = false): string
    {
        if (!in_array($op, self::OPS, true)) {
            return 'op';
        }
        if ($op === 'round') {
            return '';
        }
        if ($v === null) {
            return 'number';
        }
        if ($v < 0) {
            return 'negative';
        }
        if ($v > self::MAX) {
            return 'too_big';
        }
        if ((in_array($op, ['mul', 'div'], true) || ($op === 'set' && !$allowZero)) && $v == 0) {
            return 'zero';
        }
        if ($op === 'subp' && $v >= 100) {
            return 'percent';
        }
        return '';
    }

    public static function apply(string $op, float $base, float $v): float
    {
        switch ($op) {
            case 'set':
                return $v;
            case 'add':
                return $base + $v;
            case 'sub':
                return $base - $v;
            case 'mul':
                return $base * $v;
            case 'div':
                return $v == 0 ? $base : $base / $v;
            case 'addp':
                return $base * (1 + $v / 100);
            case 'subp':
                return $base * (1 - $v / 100);
        }
        return $base;
    }
}
