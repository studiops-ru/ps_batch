<?php
namespace PsBatch;

class Import
{
    const MAX_ROWS = 100000;
    const MAX_COLS = 50;
    const MAX_BYTES = 20971520;
    const FIELDS = ['model', 'sku', 'ean', 'upc', 'jan', 'isbn', 'mpn'];
    const SAMPLE = 8;
    const PROBE = 2000;

    private $k;
    private $cache = [];

    public function __construct(Kernel $kernel)
    {
        $this->k = $kernel;
    }

    public static function dirs(): array
    {
        $out = [];
        $out[] = rtrim(defined('DIR_STORAGE') ? DIR_STORAGE : rtrim(DIR_SYSTEM, '/\\') . '/storage/', '/\\') . '/ps_batch/';
        if (defined('DIR_CACHE')) {
            $out[] = rtrim(DIR_CACHE, '/\\') . '/ps_batch/';
        }
        $out[] = rtrim(sys_get_temp_dir(), '/\\') . '/ps_batch_' . substr(md5(DIR_SYSTEM), 0, 8) . '/';
        return $out;
    }

    public static function dir(): string
    {
        foreach (self::dirs() as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (is_dir($dir) && is_writable($dir)) {
                return $dir;
            }
        }
        return self::dirs()[0];
    }

    public function store(string $tmp, string $name): array
    {
        $size = (int)@filesize($tmp);
        if ($size <= 0) {
            return ['error' => 'empty'];
        }
        if ($size > self::MAX_BYTES) {
            return ['error' => 'size'];
        }
        $source = self::open($tmp, $name);
        if (is_string($source)) {
            return ['error' => $source];
        }
        $dir = self::dir();
        $this->cleanup();
        $token = bin2hex(random_bytes(16));
        $fh = @fopen($dir . $token . '.jsonl', 'w');
        if (!$fh) {
            return ['error' => 'write'];
        }
        $count = 0;
        $columns = 0;
        $sample = [];
        $probe = [];
        $buf = '';
        foreach ($source as $entry) {
            $buf .= json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
            if (strlen($buf) > 1048576) {
                fwrite($fh, $buf);
                $buf = '';
            }
            $count++;
            $columns = max($columns, count($entry[1]));
            if ($count <= self::SAMPLE) {
                $sample[] = $entry[1];
            }
            if ($count <= self::PROBE) {
                $probe[] = $entry[1];
            }
            if ($count >= self::MAX_ROWS) {
                break;
            }
        }
        fwrite($fh, $buf);
        fclose($fh);
        if (!$count) {
            @unlink($dir . $token . '.jsonl');
            return ['error' => 'norows'];
        }
        $meta = ['name' => self::cut(basename($name), 120), 'rows' => $count, 'columns' => $columns];
        if (@file_put_contents($dir . $token . '.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)) === false) {
            return ['error' => 'write'];
        }
        $guess = self::guess($probe);
        $guess['field'] = $this->bestField($probe, $guess['key'], $guess['header']);
        return ['token' => $token, 'name' => $meta['name'], 'rows' => $count, 'columns' => $columns, 'sample' => $sample, 'guess' => $guess];
    }

    public function load(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        foreach (self::dirs() as $dir) {
            if (is_file($dir . $token . '.json') && is_file($dir . $token . '.jsonl')) {
                $meta = json_decode((string)file_get_contents($dir . $token . '.json'), true);
                if (!is_array($meta)) {
                    return null;
                }
                $meta['file'] = $dir . $token . '.jsonl';
                return $meta;
            }
        }
        return null;
    }

    public function forget(string $token): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token)) {
            foreach (self::dirs() as $dir) {
                @unlink($dir . $token . '.json');
                @unlink($dir . $token . '.jsonl');
            }
        }
    }

    public function match(array $data, int $keyCol, int $priceCol, string $field, bool $header, bool $needValue = true): array
    {
        $field = in_array($field, self::FIELDS, true) ? $field : 'model';
        $index = $this->index($field);
        $out = ['values' => [], 'rows' => 0, 'not_found' => [], 'not_found_count' => 0, 'ambiguous' => [], 'ambiguous_count' => 0,
            'bad' => [], 'bad_count' => 0, 'duplicates' => 0];
        $seen = [];
        $fh = @fopen($data['file'], 'r');
        if (!$fh) {
            return $out;
        }
        $first = true;
        while (($text = fgets($fh)) !== false) {
            $entry = json_decode($text, true);
            if (!is_array($entry) || !isset($entry[0], $entry[1]) || !is_array($entry[1])) {
                continue;
            }
            if ($first) {
                $first = false;
                if ($header) {
                    continue;
                }
            }
            $line = (int)$entry[0];
            $row = $entry[1];
            $raw = isset($row[$keyCol]) ? trim((string)$row[$keyCol]) : '';
            if ($raw === '') {
                continue;
            }
            $out['rows']++;
            $key = self::norm($raw);
            $price = $needValue ? self::price(isset($row[$priceCol]) ? $row[$priceCol] : '') : 0.0;
            if ($price === null || $price < 0 || $price > Formula::MAX) {
                $out['bad_count']++;
                if (count($out['bad']) < 30) {
                    $out['bad'][] = ['line' => $line, 'key' => $raw, 'value' => isset($row[$priceCol]) ? (string)$row[$priceCol] : ''];
                }
                continue;
            }
            if (!isset($index[$key])) {
                $out['not_found_count']++;
                if (count($out['not_found']) < 30) {
                    $out['not_found'][] = ['line' => $line, 'key' => $raw];
                }
                continue;
            }
            if (count($index[$key]) > 1) {
                $out['ambiguous_count']++;
                if (count($out['ambiguous']) < 30) {
                    $out['ambiguous'][] = ['line' => $line, 'key' => $raw, 'count' => count($index[$key])];
                }
                continue;
            }
            $pid = $index[$key][0];
            if (isset($seen[$pid])) {
                $out['duplicates']++;
            }
            $seen[$pid] = true;
            $out['values'][$pid] = $price;
        }
        fclose($fh);
        return $out;
    }

    public function bestField(array $rows, int $keyCol, bool $header): string
    {
        $keys = [];
        foreach (array_slice($rows, $header ? 1 : 0, self::PROBE) as $row) {
            if (isset($row[$keyCol]) && trim((string)$row[$keyCol]) !== '') {
                $keys[self::norm((string)$row[$keyCol])] = true;
            }
        }
        $best = 'model';
        $max = 0;
        foreach (self::FIELDS as $field) {
            $hits = count(array_intersect_key($keys, $this->index($field)));
            if ($hits > $max) {
                $max = $hits;
                $best = $field;
            }
        }
        return $best;
    }

    public function cleanup(): void
    {
        foreach (self::dirs() as $dir) {
            foreach (array_merge((array)glob($dir . '*.json'), (array)glob($dir . '*.jsonl')) as $file) {
                if (is_file($file) && filemtime($file) < time() - 86400) {
                    @unlink($file);
                }
            }
        }
    }

    public static function guess(array $rows): array
    {
        $first = isset($rows[0]) ? $rows[0] : [];
        $key = -1;
        $price = -1;
        $header = false;
        foreach ($first as $i => $cell) {
            $c = function_exists('mb_strtolower') ? mb_strtolower((string)$cell, 'UTF-8') : strtolower((string)$cell);
            if ($key < 0 && preg_match('/артикул|модел|model|sku|код|ean|штрих|barcode|mpn/u', $c)) {
                $key = $i;
                $header = true;
            } elseif ($price < 0 && preg_match('/цен|price|стоим|руб|розн/u', $c)) {
                $price = $i;
                $header = true;
            }
        }
        $probe = array_slice($rows, $header ? 1 : 0, 50);
        $cols = $probe ? max(array_map('count', $probe)) : 0;
        if ($price < 0) {
            for ($i = $cols - 1; $i >= 0; $i--) {
                if ($i !== $key && self::share($probe, $i, true) > 0.8) {
                    $price = $i;
                    break;
                }
            }
        }
        if ($key < 0) {
            for ($i = 0; $i < $cols; $i++) {
                if ($i !== $price && self::share($probe, $i, false) > 0.8) {
                    $key = $i;
                    break;
                }
            }
        }
        return ['key' => max(0, $key), 'price' => max(0, $price), 'header' => $header];
    }

    public static function price($raw): ?float
    {
        $s = str_replace(["\xE2\x88\x92", "\xE2\x80\x93", "\xE2\x80\x94"], '-', (string)$raw);
        $s = preg_replace('/[^0-9,.\-\s\x{00A0}]/u', '', $s);
        $s = preg_replace('/^[^0-9\-]+|[^0-9]+$/u', '', (string)$s);
        if (substr_count($s, ',') === 1 && substr_count($s, '.') === 1) {
            $s = strpos($s, ',') < strpos($s, '.') ? str_replace(',', '', $s) : str_replace('.', '', $s);
        }
        return Formula::number($s);
    }

    public static function norm(string $s): string
    {
        $s = preg_replace('/\s+/u', ' ', trim($s));
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }

    public static function rows(string $path, string $name = '')
    {
        $source = self::open($path, $name);
        if (is_string($source)) {
            return $source;
        }
        $out = [];
        foreach ($source as $entry) {
            $out[] = $entry;
        }
        return $out;
    }

    public static function open(string $path, string $name = '')
    {
        $head = (string)file_get_contents($path, false, null, 0, 8);
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'xls' || strncmp($head, "\xD0\xCF\x11\xE0", 4) === 0) {
            return 'xls';
        }
        if (strncmp($head, "PK\x03\x04", 4) === 0) {
            if (!class_exists('ZipArchive') || !class_exists('XMLReader')) {
                return 'nozip';
            }
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) {
                return 'xlsx';
            }
            $sheet = self::firstSheet($zip);
            $hasShared = $zip->locateName('xl/sharedStrings.xml') !== false;
            $hasSheet = $sheet !== '' && $zip->locateName($sheet) !== false;
            $zip->close();
            if (!$hasSheet) {
                return 'xlsx';
            }
            return self::xlsxStream($path, $sheet, $hasShared ? self::sharedStrings($path) : []);
        }
        return self::csvStream(self::text($path));
    }

    public static function text(string $path): string
    {
        $s = (string)file_get_contents($path);
        if (strncmp($s, "\xEF\xBB\xBF", 3) === 0) {
            return substr($s, 3);
        }
        if (strncmp($s, "\xFF\xFE", 2) === 0) {
            return self::convert(substr($s, 2), 'UTF-16LE');
        }
        if (strncmp($s, "\xFE\xFF", 2) === 0) {
            return self::convert(substr($s, 2), 'UTF-16BE');
        }
        return preg_match('//u', $s) ? $s : self::convert($s, 'Windows-1251');
    }

    public static function delimiter(string $s): string
    {
        $lines = [];
        foreach (preg_split('/\r\n|\n|\r/', substr($s, 0, 131072)) as $line) {
            if (trim($line) !== '') {
                $lines[] = $line;
            }
            if (count($lines) >= 20) {
                break;
            }
        }
        $best = ';';
        $bestScore = 0;
        foreach ([';', "\t", ','] as $d) {
            $counts = array_filter(array_map(function ($l) use ($d) {
                return substr_count($l, $d);
            }, $lines));
            if (!$counts) {
                continue;
            }
            $freq = array_count_values($counts);
            arsort($freq);
            $score = reset($freq) * 1000 + count($counts);
            if ($score > $bestScore) {
                $best = $d;
                $bestScore = $score;
            }
        }
        return $best;
    }

    private static function convert(string $s, string $from): string
    {
        if (function_exists('mb_convert_encoding')) {
            return (string)mb_convert_encoding($s, 'UTF-8', $from);
        }
        return (string)iconv($from, 'UTF-8//IGNORE', $s);
    }

    private static function csvStream(string $s)
    {
        $delim = self::delimiter($s);
        $h = fopen('php://temp', 'r+');
        fwrite($h, $s);
        unset($s);
        rewind($h);
        $line = 0;
        while (($row = fgetcsv($h, 0, $delim, '"', '\\')) !== false) {
            $line++;
            $row = self::clean($row);
            if ($row) {
                yield [$line, $row];
            }
        }
        fclose($h);
    }

    private static function xlsxStream(string $path, string $sheet, array $shared)
    {
        $r = new \XMLReader();
        if (!@$r->open('zip://' . $path . '#' . $sheet, null, LIBXML_NONET | LIBXML_COMPACT)) {
            return;
        }
        $row = null;
        $number = 0;
        $col = 0;
        $type = '';
        $val = '';
        while (@$r->read()) {
            if ($r->nodeType === \XMLReader::ELEMENT) {
                $name = $r->localName;
                if ($name === 'row') {
                    $attr = (int)$r->getAttribute('r');
                    $number = $attr > 0 ? $attr : $number + 1;
                    $row = $r->isEmptyElement ? null : [];
                } elseif ($name === 'c' && $row !== null) {
                    $ref = (string)$r->getAttribute('r');
                    $col = $ref !== '' ? self::colIndex($ref) : count($row);
                    $type = (string)$r->getAttribute('t');
                    $val = '';
                } elseif ($name === 'v' && $row !== null) {
                    $val = $r->readString();
                } elseif ($name === 't' && $row !== null && $type === 'inlineStr') {
                    $val .= $r->readString();
                }
            } elseif ($r->nodeType === \XMLReader::END_ELEMENT && $row !== null) {
                if ($r->localName === 'c') {
                    if ($type === 's') {
                        $val = isset($shared[(int)$val]) ? $shared[(int)$val] : '';
                    }
                    if ($col < self::MAX_COLS) {
                        $row[$col] = $val;
                    }
                } elseif ($r->localName === 'row') {
                    $full = [];
                    $max = $row ? max(array_keys($row)) : -1;
                    for ($i = 0; $i <= $max; $i++) {
                        $full[] = isset($row[$i]) ? $row[$i] : '';
                    }
                    $full = self::clean($full);
                    if ($full) {
                        yield [$number, $full];
                    }
                    $row = null;
                }
            }
        }
        $r->close();
    }

    private static function firstSheet(\ZipArchive $zip): string
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb !== false && $rels !== false && preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $wb, $m)
            && preg_match('/<Relationship\b[^>]*\bId="' . preg_quote($m[1], '/') . '"[^>]*\bTarget="([^"]+)"/', $rels, $t)) {
            $target = ltrim($t[1], '/');
            return strpos($target, 'xl/') === 0 ? $target : 'xl/' . $target;
        }
        return 'xl/worksheets/sheet1.xml';
    }

    private static function sharedStrings(string $path): array
    {
        $out = [];
        $r = new \XMLReader();
        if (!@$r->open('zip://' . $path . '#xl/sharedStrings.xml', null, LIBXML_NONET | LIBXML_COMPACT)) {
            return $out;
        }
        $buf = null;
        $skip = 0;
        while (@$r->read()) {
            if ($r->nodeType === \XMLReader::ELEMENT) {
                if ($r->localName === 'si') {
                    $buf = '';
                } elseif ($r->localName === 'rPh' && !$r->isEmptyElement) {
                    $skip++;
                } elseif ($r->localName === 't' && $buf !== null && !$skip) {
                    $buf .= $r->readString();
                }
            } elseif ($r->nodeType === \XMLReader::END_ELEMENT) {
                if ($r->localName === 'rPh') {
                    $skip = max(0, $skip - 1);
                } elseif ($r->localName === 'si') {
                    $out[] = (string)$buf;
                    $buf = null;
                }
            }
        }
        $r->close();
        return $out;
    }

    private static function colIndex(string $ref): int
    {
        $n = 0;
        $len = strlen($ref);
        for ($i = 0; $i < $len && ctype_alpha($ref[$i]); $i++) {
            $n = $n * 26 + (ord(strtoupper($ref[$i])) - 64);
        }
        return max(0, $n - 1);
    }

    private static function clean(array $row): array
    {
        $row = array_slice(array_map(function ($c) {
            return trim(str_replace("\xC2\xA0", ' ', (string)$c));
        }, $row), 0, self::MAX_COLS);
        foreach ($row as $c) {
            if ($c !== '') {
                return $row;
            }
        }
        return [];
    }

    private static function share(array $rows, int $col, bool $numeric): float
    {
        $all = 0;
        $hit = 0;
        foreach ($rows as $row) {
            $v = isset($row[$col]) ? trim((string)$row[$col]) : '';
            if ($v === '') {
                continue;
            }
            $all++;
            $isNum = self::price($v) !== null && preg_match('/\d/', $v);
            if ($numeric ? $isNum : !$isNum || strlen($v) >= 6) {
                $hit++;
            }
        }
        return $all ? $hit / $all : 0;
    }

    private function index(string $field): array
    {
        return $this->cached('index:' . $field, function () use ($field) {
            $out = [];
            $rows = $this->k->db()->query("SELECT product_id, `" . $field . "` AS v FROM `" . $this->k->core('product') . "` WHERE `" . $field . "` <> ''")->rows;
            foreach ($rows as $r) {
                $out[self::norm(html_entity_decode((string)$r['v'], ENT_QUOTES, 'UTF-8'))][] = (int)$r['product_id'];
            }
            return $out;
        });
    }

    private function cached(string $key, callable $make)
    {
        if (!array_key_exists($key, $this->cache)) {
            $this->cache = [$key => $make()];
        }
        return $this->cache[$key];
    }

    private static function cut(string $s, int $len): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $len) : substr($s, 0, $len);
    }
}
