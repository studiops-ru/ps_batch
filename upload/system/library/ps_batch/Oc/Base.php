<?php
namespace PsBatch\Oc;

use PsBatch\Kernel;
use PsBatch\Platform;

abstract class Base
{
    protected $c;

    public function __construct($controller)
    {
        $this->c = $controller;
    }

    public function __get($key)
    {
        return $this->c->$key;
    }

    protected function kernel(): Kernel
    {
        return ps_batch_boot($this->registry());
    }

    protected function registry()
    {
        $c = $this->c;
        return \Closure::bind(function () {
            return $this->registry;
        }, $c, get_class($c))();
    }

    protected function can(string $type, string $name = 'base'): bool
    {
        return (bool)$this->user->hasPermission($type, Platform::permissionRoute($name));
    }

    protected function canProducts(): bool
    {
        return (bool)$this->user->hasPermission('modify', 'catalog/product');
    }

    protected function adminLink(string $name, string $method = '', string $args = ''): string
    {
        $query = 'user_token=' . $this->session->data['user_token'] . ($args !== '' ? '&' . $args : '');
        return html_entity_decode($this->url->link(Platform::moduleRoute($name, $method), $query, true), ENT_QUOTES, 'UTF-8');
    }

    protected function coreLink(string $route, string $args = ''): string
    {
        if (Platform::four() && $route === 'catalog/product/edit') {
            $route = 'catalog/product.form';
        }
        return html_entity_decode($this->url->link($route, 'user_token=' . $this->session->data['user_token'] . ($args !== '' ? '&' . $args : ''), true), ENT_QUOTES, 'UTF-8');
    }

    protected function lang(): void
    {
        $this->load->language(Platform::languagePath());
    }

    protected function t(string $key): string
    {
        return (string)$this->language->get($key);
    }

    protected function view(string $name, array $data): string
    {
        return $this->load->view(Platform::viewPath($name), $data);
    }

    protected function input(): array
    {
        $in = json_decode((string)file_get_contents('php://input'), true);
        return is_array($in) ? $in : [];
    }

    protected function json(array $data): void
    {
        $this->response->addHeader('Content-Type: application/json; charset=utf-8');
        $this->response->setOutput(json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    protected function adminLayout(array $data): array
    {
        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');
        return $data;
    }

    protected function asset(string $file): string
    {
        if (Platform::four()) {
            return '../extension/ps_batch/admin/view/javascript/ps_batch/' . $file . '?v=' . Kernel::VERSION;
        }
        $abs = DIR_APPLICATION . 'view/javascript/ps_batch/' . $file;
        return 'view/javascript/ps_batch/' . $file . '?v=' . (is_file($abs) ? filemtime($abs) : Kernel::VERSION);
    }

    protected function jsonAttr($value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    }

    protected function texts(string $prefix): array
    {
        $out = [];
        foreach ($this->language->all() as $k => $v) {
            if (strpos($k, $prefix) === 0) {
                $out[substr($k, strlen($prefix))] = $v;
            }
        }
        return $out;
    }

    protected function languageId(): int
    {
        return (int)$this->config->get('config_language_id');
    }
}
