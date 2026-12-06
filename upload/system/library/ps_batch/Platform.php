<?php
namespace PsBatch;

class Platform
{
    const CODE = 'ps_batch';

    public static function four(): bool
    {
        return defined('DIR_EXTENSION');
    }

    public static function moduleRoute(string $name = 'base', string $method = ''): string
    {
        if (self::four()) {
            $route = 'extension/ps_batch/' . ($name === 'base' ? 'module/ps_batch' : $name);
            return $method === '' ? $route : $route . '.' . $method;
        }
        $route = $name === 'base' ? 'extension/module/ps_batch' : 'extension/ps_batch/' . $name;
        return $method === '' ? $route : $route . '/' . $method;
    }

    public static function permissionRoute(string $name = 'base'): string
    {
        return $name === 'base' || self::four() ? self::moduleRoute($name) : 'extension/ps_batch';
    }

    public static function viewPath(string $name): string
    {
        return 'extension/ps_batch/' . $name;
    }

    public static function languagePath(): string
    {
        return self::moduleRoute();
    }
}
