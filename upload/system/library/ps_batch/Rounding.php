<?php
namespace PsBatch;

class Rounding
{
    const PRECISIONS = ['none', '0.01', '1', '10', '100'];
    const MODES = ['math', 'up', 'down'];
    const PRETTY = ['no', '9', '90', '99'];

    private $precision;
    private $mode;
    private $pretty;

    public function __construct(string $precision = '1', string $mode = 'math', string $pretty = 'no')
    {
        $this->precision = in_array($precision, self::PRECISIONS, true) ? $precision : '1';
        $this->mode = in_array($mode, self::MODES, true) ? $mode : 'math';
        $this->pretty = in_array($pretty, self::PRETTY, true) ? $pretty : 'no';
    }

    public static function fromArray(array $in, array $defaults): self
    {
        $pick = function ($key, $default) use ($in) {
            return isset($in[$key]) && is_scalar($in[$key]) ? (string)$in[$key] : (string)$default;
        };
        return new self(
            $pick('precision', $defaults['round_precision']),
            $pick('mode', $defaults['round_mode']),
            $pick('pretty', $defaults['round_pretty'])
        );
    }

    public function toArray(): array
    {
        return ['precision' => $this->precision, 'mode' => $this->mode, 'pretty' => $this->pretty];
    }

    public function apply(float $x): float
    {
        if ($this->pretty !== 'no') {
            return $this->pretty($x);
        }
        if ($this->precision === 'none') {
            return round($x, 4);
        }
        $step = (float)$this->precision;
        return round($this->whole($x / $step) * $step, 4);
    }

    private function whole(float $q): float
    {
        $q = round($q, 6);
        if ($this->mode === 'up') {
            return ceil($q);
        }
        if ($this->mode === 'down') {
            return floor($q);
        }
        return round($q);
    }

    public function withoutPretty(): self
    {
        return new self($this->precision, $this->mode, 'no');
    }

    private function pretty(float $x): float
    {
        $x = round($x, 6);
        if ($x <= 0) {
            return $x;
        }
        $map = ['9' => [10, 9], '90' => [100, 90], '99' => [100, 99]];
        list($step, $end) = $map[$this->pretty];
        $base = floor($x / $step) * $step + $end;
        $candidates = array_values(array_filter([$base - $step, $base, $base + $step], function ($c) {
            return $c > 0;
        }));
        if ($this->mode === 'up') {
            foreach ($candidates as $c) {
                if ($c >= $x) {
                    return (float)$c;
                }
            }
            return (float)end($candidates);
        }
        if ($this->mode === 'down') {
            foreach (array_reverse($candidates) as $c) {
                if ($c <= $x) {
                    return (float)$c;
                }
            }
            return NAN;
        }
        $best = $candidates[0];
        foreach ($candidates as $c) {
            if (abs($c - $x) <= abs($best - $x)) {
                $best = $c;
            }
        }
        return (float)$best;
    }
}
