<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = __DIR__;
do {
    $root = dirname($root);
} while (!is_file($root . '/admin/config.php') && dirname($root) !== $root);
$config = is_file($root . '/admin/config.php') ? $root . '/admin/config.php' : $root . '/config.php';
if (!is_file($config)) {
    fwrite(STDERR, "ps_batch: не найден config.php в $root\n");
    exit(1);
}
require $config;
require __DIR__ . '/bootstrap.php';

$args = array_slice($argv, 1);
$command = $args ? array_shift($args) : 'status';
$opts = [];
foreach ($args as $a) {
    if (preg_match('/^--([a-z_]+)=(.*)$/s', $a, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z_]+)$/', $a, $m)) {
        $opts[$m[1]] = true;
    }
}

try {
    $db = new \PsBatch\Cli\Db(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $kernel = new \PsBatch\Kernel($db, DB_PREFIX);
    switch ($command) {
        case 'install':
            $lines = $kernel->schema()->install([isset($opts['group']) ? (int)$opts['group'] : 1], true);
            break;
        case 'uninstall':
            $lines = $kernel->schema()->uninstall(true, !empty($opts['purge']));
            break;
        case 'status':
            $s = $kernel->schema()->status();
            $s['status'] = $kernel->settings()->status();
            $lines = [json_encode($s, JSON_UNESCAPED_UNICODE)];
            if (!$kernel->schema()->healthy()) {
                echo implode("\n", $lines), "\n";
                fwrite(STDERR, "ps_batch: установка неполная\n");
                exit(2);
            }
            break;
        default:
            fwrite(STDERR, "ps_batch: команды install [--group=N] | uninstall [--purge] | status\n");
            exit(1);
    }
    echo implode("\n", $lines), "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'ps_batch: ' . $e->getMessage() . "\n");
    exit(1);
}
