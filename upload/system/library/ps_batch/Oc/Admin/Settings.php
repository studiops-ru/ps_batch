<?php
namespace PsBatch\Oc\Admin;

use PsBatch\Kernel;
use PsBatch\Oc\Base;
use PsBatch\Settings as Store;

class Settings extends Base
{
    public function index(): void
    {
        $k = $this->kernel();
        $k->schema()->upgrade();
        $this->lang();
        $this->document->setTitle($this->t('heading_title'));
        $this->document->addStyle($this->asset('ps_batch.css'));
        $data = ['oc4' => \PsBatch\Platform::four()];
        $data['breadcrumbs'] = [
            ['text' => $this->t('text_home'), 'href' => $this->coreLink('common/dashboard')],
            ['text' => $this->t('text_extension'), 'href' => $this->coreLink('marketplace/extension', 'type=module')],
            ['text' => $this->t('heading_title'), 'href' => $this->adminLink('base')],
        ];
        $data['save'] = $this->adminLink('base', 'save');
        $data['repair'] = $this->adminLink('base', 'repair');
        $data['tool'] = $this->adminLink('tool');
        $data['back'] = $this->coreLink('marketplace/extension', 'type=module');
        $data['status'] = $k->settings()->status();
        $data['can_modify'] = $this->can('modify');
        $data['version'] = Kernel::VERSION;
        $data['healthy'] = $k->schema()->healthy();
        $s = $k->schema()->status();
        $data['install_info'] = sprintf($this->t('text_install_info'), $s['tables_present'], $s['tables_total'], $s['events_present'], $s['events_total']);
        $this->load->language('extension/ps_batch/support');
        $support = $k->support()->data($this->t('ps_batch_locale'), [
            'state' => $data['install_info'],
            'labels' => $this->texts('support_info_'),
        ]);
        $data['redirects'] = sprintf($this->t('text_redirects'), \PsBatch\Redirects::count($k));
        $data['support_pane'] = $this->view('support', ['support' => $support]);
        $data['support_footer'] = $this->view('support_footer', ['support' => $support]);
        $settings = $k->settings()->all();
        $data['journal_days'] = (int)$settings['journal_days'];
        $data['choices'] = [];
        foreach (Store::options() as $key => $values) {
            $options = [];
            foreach ($values as $v) {
                $options[] = ['value' => $v, 'text' => $this->t('round_' . str_replace('round_', '', $key) . '_' . str_replace('.', '_', $v)), 'checked' => (string)$settings[$key] === $v];
            }
            $data['choices'][] = ['key' => $key, 'label' => $this->t('entry_' . $key), 'options' => $options];
        }
        $this->response->setOutput($this->view('setting', $this->adminLayout($data)));
    }

    public function save(): void
    {
        $this->lang();
        if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->can('modify')) {
            $this->json(['error' => $this->t('error_permission')]);
            return;
        }
        $input = $this->input();
        $k = $this->kernel();
        if (isset($input['settings']) && is_array($input['settings'])) {
            $k->settings()->save($input['settings']);
        }
        if (isset($input['status'])) {
            $k->settings()->setStatus((int)$input['status'] ? 1 : 0);
        }
        $this->json(['success' => $this->t('text_success')]);
    }

    public function repair(): void
    {
        $this->lang();
        if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->can('modify')) {
            $this->json(['error' => $this->t('error_permission')]);
            return;
        }
        $schema = $this->kernel()->schema();
        $schema->install([(int)$this->user->getGroupId()]);
        $s = $schema->status();
        $this->json(['success' => $this->t('text_repaired') . ' ' . sprintf($this->t('text_install_info'), $s['tables_present'], $s['tables_total'], $s['events_present'], $s['events_total'])]);
    }

    public function install(): void
    {
        if ($this->canInstall()) {
            $this->kernel()->schema()->install([(int)$this->user->getGroupId()]);
        }
    }

    public function uninstall(): void
    {
        if ($this->canInstall()) {
            $this->kernel()->schema()->uninstall();
        }
    }

    private function canInstall(): bool
    {
        return $this->user->hasPermission('modify', \PsBatch\Platform::four() ? 'extension/module' : 'extension/extension/module') || $this->can('modify');
    }
}
