<?php
namespace PsBatch\Change;

use PsBatch\Kernel;

class Link extends Edit
{
    public static function defs(Kernel $k): array
    {
        return $k->memo('link_defs', function () use ($k) {
            $hasMain = in_array('main_category', $k->columns('product_to_category'), true);
            $out = [
                'category' => ['table' => 'product_to_category', 'column' => 'category_id', 'list' => 'categories', 'ops' => $hasMain ? ['add', 'remove', 'replace', 'main'] : ['add', 'remove', 'replace'], 'guard' => 'no_category'],
                'related'  => ['table' => 'product_related', 'column' => 'related_id', 'list' => 'products', 'ops' => ['add', 'remove', 'replace', 'clear']],
                'store'    => ['table' => 'product_to_store', 'column' => 'store_id', 'list' => 'stores', 'ops' => ['add', 'remove', 'replace'], 'guard' => 'no_store'],
                'layout'   => ['table' => 'product_to_layout', 'column' => 'store_id', 'list' => 'stores', 'ops' => ['set', 'clear'], 'value' => 'layout_id'],
                'filter'   => ['table' => 'product_filter', 'column' => 'filter_id', 'list' => 'filters', 'ops' => ['add', 'remove', 'replace', 'clear']],
                'download' => ['table' => 'product_to_download', 'column' => 'download_id', 'list' => 'downloads', 'ops' => ['add', 'remove', 'replace', 'clear']],
            ];
            $reg = $k->registry();
            if ($reg && $reg->has('event')) {
                $route = 'ps_batch/links';
                $args = [&$route, &$out];
                $reg->get('event')->trigger('ps_batch/links/before', $args);
            }
            return $out;
        });
    }

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $defs = self::defs($k);
        $link = isset($in['link']) && is_scalar($in['link']) ? (string)$in['link'] : '';
        if (!isset($defs[$link])) {
            $errors['link'] = 'field';
            return;
        }
        $op = isset($in['link_op']) && is_scalar($in['link_op']) ? (string)$in['link_op'] : '';
        if (!in_array($op, $defs[$link]['ops'], true)) {
            $errors['link_op'] = 'op';
            return;
        }
        $ids = [];
        foreach (isset($in['ids']) && is_array($in['ids']) ? $in['ids'] : [] as $v) {
            if (is_numeric($v) && (int)$v >= 0) {
                $ids[(int)$v] = (int)$v;
            }
        }
        $ids = array_values($ids);
        $list = $defs[$link]['list'];
        if ($list === 'products') {
            $ids = array_keys($k->dictionary()->productNames($ids));
        } elseif (isset($defs[$link]['items'])) {
            $ids = array_values(array_intersect($ids, array_keys($defs[$link]['items'])));
        } else {
            $ids = array_values(array_filter($ids, function ($id) use ($k, $list) {
                return $k->dictionary()->has($list, $id);
            }));
        }
        if ($op !== 'clear' && !$ids) {
            $errors['ids'] = 'no_ids';
        }
        if ($op === 'main' && count($ids) !== 1) {
            $errors['ids'] = 'one_id';
        }
        $a['link'] = $link;
        $a['link_op'] = $op;
        $a['ids'] = $ids;
        if ($link === 'layout') {
            $layout = isset($in['layout_id']) ? (int)$in['layout_id'] : 0;
            if ($op === 'set' && !$k->dictionary()->has('layouts', $layout)) {
                $errors['layout_id'] = 'choose';
            }
            $a['layout_id'] = $layout;
        }
    }

    protected function define(): array
    {
        $def = self::defs($this->k)[$this->a['link']];
        $link = $this->a['link'];
        $store = ['table' => $def['table'], 'key' => [$def['column']]];
        if (isset($def['value'])) {
            $store['values'] = [$def['value']];
        }
        if ($link === 'category' && in_array('main_category', $this->k->columns('product_to_category'), true)) {
            $store['values'] = ['main_category'];
        }
        $out = ['rows' => new Store($this->k, $store)];
        if ($link === 'related') {
            $out['rows'] = new Store($this->k, $store + ['ignore' => true]);
            $out['back'] = new Store($this->k, ['table' => 'product_related', 'owner' => 'related_id', 'key' => ['product_id'], 'ignore' => true]);
        }
        return $out;
    }

    public function danger(): string
    {
        return $this->a['link_op'] === 'clear' || $this->a['link_op'] === 'replace' ? 'links' : '';
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        $def = self::defs($this->k)[$this->a['link']];
        $column = $def['column'];
        $op = $this->a['link_op'];
        $ids = $this->a['ids'];
        if ($this->a['link'] === 'related') {
            $ids = array_values(array_diff($ids, [$pid]));
            if (!$ids && $op !== 'clear') {
                return 'self_only';
            }
        }
        if ($this->a['link'] === 'layout') {
            return $this->layout($state, $op, $ids);
        }
        $rows = $state['rows'];
        $have = [];
        foreach ($rows as $row) {
            $have[(int)$row[$column]] = true;
        }
        $next = [];
        foreach ($rows as $row) {
            $id = (int)$row[$column];
            if ($op === 'clear' || ($op === 'remove' && in_array($id, $ids, true)) || ($op === 'replace' && !in_array($id, $ids, true))) {
                continue;
            }
            $next[] = $row;
        }
        if ($op !== 'remove' && $op !== 'clear') {
            foreach ($ids as $id) {
                if (!isset($have[$id])) {
                    $next[] = [$column => (string)$id];
                }
            }
        }
        if (!$next && !empty($def['guard']) && $rows) {
            return $def['guard'];
        }
        if ($this->a['link'] === 'category') {
            $next = self::mainFix($this->k, $rows, $next, $op === 'main' ? $ids[0] : 0);
            if ($this->differs($rows, $next) && isset($this->k->oneC()['category'])) {
                $warn[] = 'from_1c';
            }
        }
        $state['rows'] = $next;
        if ($this->a['link'] === 'related') {
            $state['back'] = self::mirror($state['back'], $rows, $next, $this->alsoGone($state['back'], $op, $ids));
        }
        return $state;
    }

    protected function view(array $state): array
    {
        $def = self::defs($this->k)[$this->a['link']];
        $column = $def['column'];
        $rows = isset($state['rows']) ? $state['rows'] : [];
        $ids = array_map(function ($r) use ($column) {
            return (int)$r[$column];
        }, $rows);
        $names = $def['list'] === 'products' ? $this->k->dictionary()->productNames($ids) : [];
        $parts = [];
        foreach ($rows as $i => $row) {
            $id = $ids[$i];
            if (isset($def['items'])) {
                $name = isset($def['items'][$id]) ? (string)$def['items'][$id] : '#' . $id;
            } else {
                $name = $def['list'] === 'products' ? (isset($names[$id]) ? $names[$id] : '#' . $id) : $this->k->dictionary()->label($def['list'], $id);
            }
            if (!empty($row['main_category'])) {
                $name .= ' ' . self::M . 'main';
            }
            if (isset($def['value'])) {
                $value = (int)$row[$def['value']];
                $name .= ': ' . ($value ? $this->k->dictionary()->label('layouts', $value) : self::M . 'none');
            }
            $parts[] = $name;
        }
        sort($parts, SORT_STRING);
        $key = !empty($def['title']) ? 'n:' . $def['title'] : 'f:link_' . $this->a['link'];
        return [$key => $parts ? implode('; ', $parts) : self::M . 'empty'];
    }

    private function differs(array $a, array $b): bool
    {
        return $this->stores['rows']->canon($a) !== $this->stores['rows']->canon($b);
    }

    private function alsoGone(array $back, string $op, array $ids): array
    {
        $out = [];
        foreach ($back as $row) {
            $id = (int)$row['product_id'];
            if ($op === 'clear' || ($op === 'remove' && in_array($id, $ids, true)) || ($op === 'replace' && !in_array($id, $ids, true))) {
                $out[] = $id;
            }
        }
        return $out;
    }

    private function layout(array $state, string $op, array $stores)
    {
        $rows = [];
        foreach ($state['rows'] as $row) {
            if ($op === 'clear' && (!$stores || in_array((int)$row['store_id'], $stores, true))) {
                continue;
            }
            if ($op === 'set' && in_array((int)$row['store_id'], $stores, true)) {
                $row['layout_id'] = (string)(int)$this->a['layout_id'];
            }
            $rows[] = $row;
        }
        if ($op === 'set') {
            foreach ($stores as $store) {
                $found = false;
                foreach ($rows as $row) {
                    $found = $found || (int)$row['store_id'] === $store;
                }
                if (!$found) {
                    $rows[] = ['store_id' => (string)$store, 'layout_id' => (string)(int)$this->a['layout_id']];
                }
            }
        }
        $state['rows'] = $rows;
        return $state;
    }

    public static function mainFix(Kernel $k, array $before, array $next, int $main = 0): array
    {
        if (!in_array('main_category', $k->columns('product_to_category'), true)) {
            return $next;
        }
        $had = false;
        foreach ($before as $row) {
            $had = $had || !empty($row['main_category']);
        }
        $has = false;
        foreach ($next as $i => $row) {
            $next[$i]['main_category'] = isset($row['main_category']) ? (string)(int)$row['main_category'] : '0';
            if ($main > 0) {
                $next[$i]['main_category'] = (int)$row['category_id'] === $main ? '1' : '0';
            }
            $has = $has || $next[$i]['main_category'] === '1';
        }
        if (!$has && $next && ($had || !$before)) {
            $next[0]['main_category'] = '1';
        }
        return $next;
    }

    public static function mirror(array $back, array $before, array $after, array $alsoGone = []): array
    {
        $was = array_map(function ($r) {
            return (int)$r['related_id'];
        }, $before);
        $now = array_map(function ($r) {
            return (int)$r['related_id'];
        }, $after);
        $gone = array_merge(array_diff($was, $now), $alsoGone);
        $next = [];
        $have = [];
        foreach ($back as $row) {
            if (!in_array((int)$row['product_id'], $gone, true)) {
                $next[] = $row;
                $have[(int)$row['product_id']] = true;
            }
        }
        foreach (array_diff($now, $was) as $id) {
            if (!isset($have[$id])) {
                $next[] = ['product_id' => (string)$id];
            }
        }
        return $next;
    }
}
