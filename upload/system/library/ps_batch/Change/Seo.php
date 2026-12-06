<?php
namespace PsBatch\Change;

use PsBatch\Kernel;
use PsBatch\Redirects;

class Seo extends Edit
{
    const OPS = ['generate', 'regenerate', 'replace', 'clear'];
    const MAX = 200;
    const LETTERS = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k',
        'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts',
        'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];

    private $used = [];

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $a['languages'] = Attribute::languages($in, $k, $errors);
        $stores = [];
        foreach (isset($in['stores']) && is_array($in['stores']) ? $in['stores'] : [] as $v) {
            if ($k->dictionary()->has('stores', (int)$v)) {
                $stores[(int)$v] = (int)$v;
            }
        }
        if (!$stores) {
            $errors['stores'] = 'stores';
        }
        $a['stores'] = array_values($stores);
        $op = isset($in['seo_op']) && is_scalar($in['seo_op']) ? (string)$in['seo_op'] : '';
        if (!in_array($op, self::OPS, true)) {
            $errors['seo_op'] = 'op';
            return;
        }
        $a['seo_op'] = $op;
        $a['template'] = isset($in['template']) && is_scalar($in['template']) ? trim((string)$in['template']) : '';
        if ($a['template'] === '') {
            $a['template'] = '{name}';
        }
        $a['redirect'] = in_array($op, ['regenerate', 'replace', 'clear'], true) && (!array_key_exists('redirect', $in) || !empty($in['redirect']));
        $a['find'] = isset($in['find']) && is_scalar($in['find']) ? (string)$in['find'] : '';
        $a['to'] = isset($in['to']) && is_scalar($in['to']) ? (string)$in['to'] : '';
        if ($op === 'replace' && $a['find'] === '') {
            $errors['find'] = 'empty_find';
        }
    }

    protected function define(): array
    {
        return ['rows' => new Store($this->k, [
            'table'  => 'seo_url',
            'owner'  => \PsBatch\Platform::four() ? 'value' : 'query',
            'query'  => !\PsBatch\Platform::four(),
            'pk'     => 'seo_url_id',
            'key'    => ['store_id', 'language_id'],
            'values' => ['keyword'],
            'where'  => (\PsBatch\Platform::four() ? "`key` = 'product_id' AND " : '') . 'store_id IN (' . self::in($this->a['stores']) . ') AND language_id IN (' . self::in($this->a['languages']) . ')',
        ])];
    }

    public function danger(): string
    {
        if (!in_array($this->a['seo_op'], ['regenerate', 'replace', 'clear'], true)) {
            return '';
        }
        return !empty($this->a['redirect']) ? 'seo_redirect' : 'seo';
    }

    public function writeMany(array $items): void
    {
        parent::writeMany($items);
        if (empty($this->a['redirect'])) {
            return;
        }
        $rows = [];
        foreach ($items as $pid => $item) {
            $after = [];
            foreach (isset($item['after']['rows']) ? $item['after']['rows'] : [] as $r) {
                $after[(int)$r['store_id'] . '|' . (int)$r['language_id']] = (string)$r['keyword'];
            }
            foreach (isset($item['before']['rows']) ? $item['before']['rows'] : [] as $r) {
                $slot = (int)$r['store_id'] . '|' . (int)$r['language_id'];
                $old = (string)$r['keyword'];
                if ($old !== '' && (!isset($after[$slot]) || $after[$slot] !== $old)) {
                    $rows[] = [(int)$r['store_id'], (int)$r['language_id'], $old, (int)$pid];
                }
            }
        }
        Redirects::add($this->k, $rows);
        Redirects::prune($this->k, array_keys($items));
    }

    protected function written(array $ids): void
    {
        Redirects::prune($this->k, $ids);
    }

    protected function extend(array $states): array
    {
        $states = Text::context($this->k, $states);
        $k = $this->k;
        $rows = $k->db()->query("SELECT product_id, language_id, name FROM `" . $k->core('product_description') . "`
            WHERE product_id IN (" . self::in(array_keys($states)) . ") AND language_id IN (" . self::in($this->a['languages']) . ")")->rows;
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            if (isset($states[$pid])) {
                $states[$pid]['names'][(int)$r['language_id']] = (string)$r['name'];
            }
        }
        return $states;
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        $op = $this->a['seo_op'];
        $index = [];
        foreach ($state['rows'] as $i => $row) {
            $index[(int)$row['store_id'] . '|' . (int)$row['language_id']] = $i;
        }
        $rows = $state['rows'];
        $ctx = isset($state['ctx']) ? $state['ctx'] : [];
        foreach ($this->a['stores'] as $store) {
            foreach ($this->a['languages'] as $lang) {
                $key = $store . '|' . $lang;
                $has = isset($index[$key]);
                $old = $has ? (string)$rows[$index[$key]]['keyword'] : '';
                if ($op === 'clear') {
                    if ($has) {
                        unset($rows[$index[$key]]);
                        $warn[] = !empty($this->a['redirect']) ? 'seo_redirect' : 'seo_change';
                    }
                    continue;
                }
                if ($op === 'replace') {
                    if (!$has) {
                        continue;
                    }
                    if (strpos($old, $this->a['find']) === false) {
                        continue;
                    }
                    $next = trim(str_replace($this->a['find'], self::slug($this->a['to']), $old), '-_');
                } else {
                    if ($op === 'generate' && $old !== '') {
                        continue;
                    }
                    $name = isset($state['names'][$lang]) ? $state['names'][$lang] : '';
                    $next = self::slug(self::dec(Text::fill(self::enc($this->a['template']), $ctx, $name)));
                }
                if ($next === '' || $next === $old) {
                    continue;
                }
                $next = $this->unique($pid, $store, $lang, $next, $ctx);
                if ($next === $old) {
                    continue;
                }
                if ($has) {
                    $rows[$index[$key]]['keyword'] = $next;
                    $warn[] = !empty($this->a['redirect']) ? 'seo_redirect' : 'seo_change';
                } else {
                    $row = ['store_id' => (string)$store, 'language_id' => (string)$lang, 'keyword' => $next];
                    if (\PsBatch\Platform::four()) {
                        $row['key'] = 'product_id';
                        $row['sort_order'] = 1;
                    }
                    $rows[] = $row;
                }
            }
        }
        $state['rows'] = array_values($rows);
        return $state;
    }

    protected function view(array $state): array
    {
        $dict = $this->k->dictionary();
        $manyL = count($this->a['languages']) > 1;
        $manyS = count($this->a['stores']) > 1;
        $label = function (int $store, int $lang) use ($dict, $manyL, $manyS) {
            $bits = [];
            if ($manyS) {
                $bits[] = $dict->label('stores', $store);
            }
            if ($manyL) {
                $bits[] = $dict->label('language_codes', $lang);
            }
            return 'f:seo' . ($bits ? '#' . implode(', ', $bits) : '');
        };
        $out = [];
        foreach ($this->a['stores'] as $store) {
            foreach ($this->a['languages'] as $lang) {
                $out[$label($store, $lang)] = self::M . 'empty';
            }
        }
        foreach (isset($state['rows']) ? $state['rows'] : [] as $row) {
            $out[$label((int)$row['store_id'], (int)$row['language_id'])] = (string)$row['keyword'];
        }
        return $out;
    }

    private function unique(int $pid, int $store, int $lang, string $slug, array $ctx): string
    {
        $candidates = [$slug];
        $model = isset($ctx['model']) ? substr(self::slug(self::dec((string)$ctx['model'])), 0, 40) : '';
        if ($model !== '') {
            $candidates[] = $slug . '-' . $model;
        }
        $candidates[] = $slug . '-' . $pid;
        foreach ($candidates as $c) {
            $tag = $store . '|' . $c;
            if ((!isset($this->used[$tag]) || $this->used[$tag] === $pid) && !$this->taken($pid, $store, $c)) {
                $this->used[$tag] = $pid;
                return $c;
            }
        }
        return $slug . '-' . $pid . '-' . substr(md5($slug), 0, 4);
    }

    private function taken(int $pid, int $store, string $keyword): bool
    {
        $db = $this->k->db();
        $other = \PsBatch\Platform::four() ? "(`key` <> 'product_id' OR `value` <> '" . $pid . "')" : "query <> 'product_id=" . $pid . "'";
        $q = $db->query("SELECT 1 FROM `" . $this->k->core('seo_url') . "` WHERE store_id = " . $store
            . " AND keyword = '" . $db->escape($keyword) . "' AND " . $other . " LIMIT 1");
        return (bool)$q->num_rows;
    }

    public static function slug(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $text = strtr($text, self::LETTERS);
        $text = (string)preg_replace('/[^a-z0-9_]+/', '-', $text);
        $text = trim($text, '-_');
        if (strlen($text) > self::MAX) {
            $text = rtrim(substr($text, 0, self::MAX), '-_');
        }
        return $text;
    }
}
