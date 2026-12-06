<?php
namespace PsBatch\Oc\Catalog;

use PsBatch\Redirects;

class Redirect
{
    public static function handle($registry): void
    {
        $request = $registry->get('request');
        $route = isset($request->get['_route_']) && is_string($request->get['_route_']) ? $request->get['_route_'] : '';
        if ($route === '') {
            return;
        }
        try {
            $store = (int)$registry->get('config')->get('config_store_id');
            $pid = Redirects::target($registry->get('db'), DB_PREFIX, $store, $route);
        } catch (\Throwable $e) {
            return;
        }
        if ($pid <= 0) {
            return;
        }
        $url = str_replace('&amp;', '&', (string)$registry->get('url')->link('product/product', 'product_id=' . $pid, true));
        $path = (string)parse_url($url, PHP_URL_PATH);
        if (trim(rawurldecode($path), '/') === trim(rawurldecode($route), '/') || strpos($url, '_route_=') !== false) {
            return;
        }
        $registry->get('response')->redirect($url, 301);
    }
}
