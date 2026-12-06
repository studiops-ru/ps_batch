<?php

if (!function_exists('ps_batch_boot')) {
    spl_autoload_register(function ($class) {
        if (strncmp($class, 'PsBatch\\', 8) !== 0) {
            return;
        }
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 8)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });

    function ps_batch_boot($registry)
    {
        if (!$registry->has('ps_batch')) {
            $registry->set('ps_batch', \PsBatch\Kernel::fromRegistry($registry));
        }
        return $registry->get('ps_batch');
    }
}
