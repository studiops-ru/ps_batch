<?php
namespace PsBatch\Change;

use PsBatch\Kernel;

class Image extends Edit
{
    const OPS = ['main_set', 'main_clear', 'main_first', 'add', 'remove', 'replace', 'clear'];

    private $missing = null;

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $op = isset($in['image_op']) && is_scalar($in['image_op']) ? (string)$in['image_op'] : '';
        if (!in_array($op, self::OPS, true)) {
            $errors['image_op'] = 'op';
            return;
        }
        $a['image_op'] = $op;
        $paths = [];
        foreach (isset($in['paths']) && is_array($in['paths']) ? $in['paths'] : [] as $p) {
            $p = is_scalar($p) ? trim(str_replace('\\', '/', (string)$p), " /") : '';
            if ($p === '') {
                continue;
            }
            if (!self::safe($p)) {
                $errors['paths'] = 'image_path';
                continue;
            }
            $paths[$p] = $p;
        }
        $a['paths'] = in_array($op, ['main_first', 'main_clear', 'clear'], true) ? [] : array_values($paths);
        if (in_array($op, ['main_first', 'main_clear', 'clear'], true)) {
            unset($errors['paths']);
        }
        if (in_array($op, ['main_set', 'add', 'remove', 'replace'], true) && !$a['paths'] && !isset($errors['paths'])) {
            $errors['paths'] = 'no_ids';
        }
        if ($op === 'main_set' && count($a['paths']) > 1) {
            $errors['paths'] = 'one_id';
        }
    }

    public static function safe(string $path): bool
    {
        return strpos($path, '..') === false && strpos($path, "\0") === false && preg_match('#^[^/].*\.(jpe?g|png|gif|webp|svg|bmp)$#iu', $path) === 1;
    }

    protected function define(): array
    {
        return [
            'product' => new Store($this->k, ['table' => 'product', 'pk' => 'product_id', 'values' => ['image'], 'select' => []]),
            'gallery' => new Store($this->k, ['table' => 'product_image', 'pk' => 'product_image_id', 'values' => ['image', 'sort_order'], 'numeric' => ['sort_order' => 0]]),
        ];
    }

    public function danger(): string
    {
        return in_array($this->a['image_op'], ['clear', 'replace', 'main_clear', 'main_set'], true) ? 'images' : '';
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        $paths = $this->a['paths'];
        if ($this->missing === null) {
            $this->missing = false;
            foreach ($paths as $p) {
                if (defined('DIR_IMAGE') && $this->a['image_op'] !== 'remove' && !is_file(DIR_IMAGE . $p)) {
                    $this->missing = true;
                }
            }
        }
        if ($this->missing) {
            $warn[] = 'no_file';
        }
        $main = self::row($state, 'product');
        if (!$main) {
            return 'missing';
        }
        $rows = $state['gallery'];
        usort($rows, function ($a, $b) {
            return (int)$a['sort_order'] - (int)$b['sort_order'] ?: (int)$a['product_image_id'] - (int)$b['product_image_id'];
        });
        switch ($this->a['image_op']) {
            case 'main_set':
                $main['image'] = $paths[0];
                break;
            case 'main_clear':
                $main['image'] = '';
                break;
            case 'main_first':
                if (!$rows) {
                    return 'no_gallery';
                }
                $first = $rows[0]['image'];
                $old = (string)$main['image'];
                $main['image'] = $first;
                if ($old === '') {
                    array_shift($rows);
                } else {
                    $rows[0]['image'] = $old;
                }
                break;
            case 'add':
                $rows = self::append($rows, $paths, (string)$main['image']);
                break;
            case 'remove':
                $rows = array_values(array_filter($rows, function ($r) use ($paths) {
                    return !in_array((string)$r['image'], $paths, true);
                }));
                break;
            case 'replace':
                $rows = self::append(array_values(array_filter($rows, function ($r) use ($paths) {
                    return in_array((string)$r['image'], $paths, true);
                })), $paths, (string)$main['image']);
                break;
            case 'clear':
                $rows = [];
                break;
        }
        $state['product'] = [$main];
        $state['gallery'] = $rows;
        return $state;
    }

    protected function view(array $state): array
    {
        $main = self::row($state, 'product');
        $names = [];
        $rows = isset($state['gallery']) ? $state['gallery'] : [];
        usort($rows, function ($a, $b) {
            return (int)$a['sort_order'] - (int)$b['sort_order'];
        });
        foreach ($rows as $row) {
            $names[] = (string)$row['image'];
        }
        return [
            'f:image'   => isset($main['image']) && $main['image'] !== '' ? (string)$main['image'] : self::M . 'empty',
            'f:gallery' => $names ? implode('; ', $names) : self::M . 'empty',
        ];
    }

    private static function append(array $rows, array $paths, string $main): array
    {
        $sort = 0;
        $have = [];
        foreach ($rows as $row) {
            $sort = max($sort, (int)$row['sort_order']);
            $have[(string)$row['image']] = true;
        }
        foreach ($paths as $p) {
            if (isset($have[$p]) || $p === $main) {
                continue;
            }
            $rows[] = ['image' => $p, 'sort_order' => (string)++$sort];
        }
        return $rows;
    }
}
