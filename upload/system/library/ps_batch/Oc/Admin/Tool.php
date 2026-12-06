<?php
namespace PsBatch\Oc\Admin;

use PsBatch\Action;
use PsBatch\Change\Copy;
use PsBatch\Change\Field;
use PsBatch\Change\Link;
use PsBatch\Change\Table;
use PsBatch\Change\Text;
use PsBatch\Formula;
use PsBatch\Import;
use PsBatch\Oc\Base;
use PsBatch\Runner;
use PsBatch\Selection;

class Tool extends Base
{
    const PAGE = 50;
    const JOURNAL = 30;
    const ITEMS = 50;

    private $reasons = null;

    public function index(): void
    {
        $this->lang();
        if (!$this->can('access', 'tool')) {
            $this->response->redirect($this->coreLink('error/permission'));
            return;
        }
        $k = $this->kernel();
        $k->schema()->upgrade();
        $k->journal()->cleanup((int)$k->settings()->get('journal_days'));
        $k->import()->cleanup();
        $this->document->setTitle($this->t('tool_title'));
        $data = [];
        $this->load->language('extension/ps_batch/support');
        $data['support_footer'] = $this->view('support_footer', ['support' => $k->support()->brief()]);
        $data['breadcrumbs'] = [
            ['text' => $this->t('text_home'), 'href' => $this->coreLink('common/dashboard')],
            ['text' => $this->t('tool_title'), 'href' => $this->adminLink('tool')],
        ];
        $data['settings'] = $this->can('access') ? $this->adminLink('base') : '';
        $data['can_modify'] = $this->canWrite();
        $data['healthy'] = $k->schema()->healthy();
        $data['groups'] = array_values($k->customerGroups($this->languageId()));
        $data['default_group'] = $k->defaultGroup();
        $data['options'] = $k->options();
        $data['rounding'] = $k->settings()->all();
        $data['ops'] = [];
        foreach (['set', 'add', 'sub', 'mul', 'div', 'addp', 'subp', 'round'] as $op) {
            $data['ops'][] = ['value' => $op, 'symbol' => $this->t('op_' . $op), 'title' => $this->t('op_title_' . $op)];
        }
        $data['fields'] = [];
        foreach (Import::FIELDS as $f) {
            $data['fields'][] = ['value' => $f, 'text' => $this->t('field_' . $f)];
        }
        $data['precisions'] = $this->choice('precision', ['none', '0.01', '1', '10', '100']);
        $data['modes'] = $this->choice('mode', ['math', 'up', 'down']);
        $data['prettys'] = $this->choice('pretty', ['no', '9', '90', '99']);
        $data['zip'] = class_exists('ZipArchive') && class_exists('XMLReader');
        $config = [
            'urls'         => [],
            'productUrl'   => html_entity_decode($this->coreLink('catalog/product/edit', 'product_id='), ENT_QUOTES, 'UTF-8'),
            'groups'       => $data['groups'],
            'defaultGroup' => $data['default_group'],
            'options'      => $data['options'],
            'canModify'    => $data['can_modify'],
            'currency'     => $this->currencyFormat(),
            'pageSize'     => self::PAGE,
            'journalPage'  => self::JOURNAL,
            'presets'      => $k->presets()->all(),
            'journal'      => $this->journalRows(0),
            'text'         => $this->texts('js_'),
            'languageId'   => $this->languageId(),
            'locale'       => $this->t('ps_batch_locale'),
            'oc4'          => \PsBatch\Platform::four(),
            'imagesUrl'    => html_entity_decode($this->coreLink('common/filemanager'), ENT_QUOTES, 'UTF-8'),
        ];
        foreach (['lookup', 'products', 'preview', 'previewExport', 'upload', 'start', 'step', 'finish', 'undoStart', 'undoStep', 'journal', 'journalItems', 'export', 'presetSave', 'presetDelete', 'dict', 'quick'] as $m) {
            $config['urls'][$m] = $this->adminLink('tool', $m);
        }
        $data['config'] = $this->jsonAttr($config);
        $data['oc4'] = \PsBatch\Platform::four();
        $data['script'] = $this->asset('tool.js');
        $data['editor_script'] = $this->asset('editor.js');
        $this->document->addStyle($this->asset('ps_batch.css'));
        $this->response->setOutput($this->view('tool', $this->adminLayout($data)));
    }

    public function lookup(): void
    {
        if (!$this->guard(false)) {
            return;
        }
        $in = $this->input();
        $q = isset($in['q']) && is_scalar($in['q']) ? trim((string)$in['q']) : '';
        $sel = $this->kernel()->selection();
        $type = isset($in['type']) && is_scalar($in['type']) ? (string)$in['type'] : 'category';
        if ($type === 'option_value') {
            $items = [];
            foreach ($this->kernel()->dictionary()->optionValues(isset($in['option_id']) ? (int)$in['option_id'] : 0) as $id => $name) {
                $items[] = ['id' => (int)$id, 'name' => $name];
            }
        } elseif (in_array($type, ['product', 'filter', 'download'], true)) {
            $items = $this->kernel()->dictionary()->search($type, $q);
        } else {
            $items = $type === 'manufacturer' ? $sel->manufacturers($q) : $sel->categories($q, $this->languageId());
        }
        $this->json(['items' => $items]);
    }

    public function dict(): void
    {
        if (!$this->guard(false)) {
            return;
        }
        $k = $this->kernel();
        $links = [];
        foreach (Link::defs($k) as $name => $def) {
            $links[] = ['name' => $name, 'ops' => $def['ops'], 'list' => $def['list'], 'title' => isset($def['title']) ? $def['title'] : '', 'items' => isset($def['items']) ? $def['items'] : null];
        }
        $this->json($k->dictionary()->forPage() + [
            'fields'      => array_values(Field::catalog($k)),
            'text_fields' => Text::catalog($k),
            'copy_fields' => Copy::fields($k),
            'links'       => $links,
            'one_c'       => array_keys($k->oneC()),
        ]);
    }

    public function quick(): void
    {
        if (!$this->guard(true)) {
            return;
        }
        $in = $this->input();
        $id = isset($in['id']) ? (int)$in['id'] : 0;
        $field = isset($in['field']) && is_scalar($in['field']) ? (string)$in['field'] : '';
        $value = isset($in['value']) && is_scalar($in['value']) ? trim((string)$in['value']) : '';
        $k = $this->kernel();
        if ($field === 'price') {
            $action = ['target' => 'price', 'op' => 'set', 'value' => $value, 'rounding' => ['precision' => 'none', 'mode' => 'math', 'pretty' => 'no']];
        } elseif ($field === 'name') {
            $action = ['target' => 'text', 'languages' => [$this->languageId()], 'changes' => [['field' => 'name', 'op' => 'set', 'value' => $value]]];
        } elseif (in_array($field, ['model', 'sku', 'quantity', 'status'], true)) {
            $op = $value === '' && $field === 'sku' ? 'clear' : 'set';
            $action = ['target' => 'field', 'changes' => [['field' => $field, 'op' => $op, 'value' => $value]]];
        } else {
            $this->json(['error' => $this->t('error_request')]);
            return;
        }
        $n = Action::normalize($action, $k);
        if ($n['errors']) {
            $code = reset($n['errors']);
            $this->json(['error' => $this->t('error_field_' . $code)]);
            return;
        }
        $names = $k->selection()->names([$id], $this->languageId());
        if (!isset($names[$id])) {
            $this->json(['error' => $this->t('error_request')]);
            return;
        }
        $n['action']['quick_field'] = $field;
        $n['action']['quick_name'] = trim($names[$id]['name']);
        $summary = sprintf($this->t('sum_quick'), $this->t('js_f_' . $field), trim($names[$id]['name']));
        $warn = [];
        try {
            $pre = $k->runner()->preview(Selection::normalize([], $k->defaultGroup()), [$id], $n['action'], $this->languageId());
            $texts = $this->texts('warn_');
            foreach (array_keys($pre['warn']) as $code) {
                if (isset($texts[$code])) {
                    $warn[] = sprintf($texts[$code], '1');
                }
            }
            $r = $k->runner()->run([$id], $n['action'], (int)$this->user->getId(), $summary, $this->languageId());
        } catch (\Throwable $e) {
            $this->failed($e);
            return;
        }
        if (isset($r['error'])) {
            $this->json(['error' => $this->t('error_' . $r['error'])]);
            return;
        }
        $filter = Selection::normalize([], $k->defaultGroup());
        $rows = $k->selection()->page($filter, [$id], $this->languageId(), $k->defaultGroup(), 1, 1);
        $this->json(['batch' => $r['batch'], 'changed' => $r['changed'], 'skipped' => $r['skipped'], 'row' => $rows ? $rows[0] : null, 'journal' => $this->journalRows(0), 'warn' => $warn]);
    }

    public function products(): void
    {
        if (!$this->guard(false)) {
            return;
        }
        $in = $this->input();
        $k = $this->kernel();
        $bad = $this->filterErrors(isset($in['filter']) && is_array($in['filter']) ? $in['filter'] : []);
        if ($bad) {
            $this->json(['error' => $this->t('error_form'), 'fields' => $bad]);
            return;
        }
        $filter = Selection::normalize(isset($in['filter']) && is_array($in['filter']) ? $in['filter'] : [], $k->defaultGroup());
        $ids = !empty($in['checked']) ? Selection::ids(isset($in['ids']) ? $in['ids'] : []) : null;
        $total = $k->selection()->count($filter, $ids, $this->languageId());
        $pages = max(1, (int)ceil($total / self::PAGE));
        $page = max(1, min($pages, isset($in['page']) ? (int)$in['page'] : 1));
        $this->json([
            'total' => $total,
            'page'  => $page,
            'pages' => $pages,
            'rows'  => $k->selection()->page($filter, $ids, $this->languageId(), $k->defaultGroup(), $page, self::PAGE),
            'empty' => $ids === null && Selection::isEmpty($filter),
        ]);
    }

    public function upload(): void
    {
        if (!$this->guard(false)) {
            return;
        }
        $file = isset($this->request->files['file']) ? $this->request->files['file'] : null;
        if (!$file || (int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $code = $file && in_array((int)$file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'size' : 'upload';
            $this->json(['error' => $this->t('error_file_' . $code)]);
            return;
        }
        @set_time_limit(120);
        $name = html_entity_decode((string)$file['name'], ENT_QUOTES, 'UTF-8');
        $r = $this->kernel()->import()->store($file['tmp_name'], $name);
        if (isset($r['error'])) {
            $this->json(['error' => $this->t('error_file_' . $r['error'])]);
            return;
        }
        $this->json($r);
    }

    public function preview(): void
    {
        if (!$this->guard(false)) {
            return;
        }
        @set_time_limit(180);
        $req = $this->request();
        if (isset($req['error'])) {
            $this->json($req);
            return;
        }
        $out = $this->kernel()->runner()->preview($req['filter'], $req['ids'], $req['action'], $this->languageId());
        $out['empty'] = $req['ids'] === null && Selection::isEmpty($req['filter']);
        if (isset($req['import'])) {
            $out['import'] = $req['import'];
        }
        $out['reason_text'] = $this->texts('reason_');
        $out['warn_text'] = $this->texts('warn_');
        $this->json($out);
    }

    public function previewExport(): void
    {
        $this->lang();
        if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->can('access', 'tool')) {
            $this->response->setOutput($this->t('error_permission'));
            return;
        }
        @set_time_limit(300);
        $payload = isset($this->request->post['payload']) ? json_decode(html_entity_decode((string)$this->request->post['payload'], ENT_QUOTES, 'UTF-8'), true) : null;
        $req = $this->request(is_array($payload) ? $payload : []);
        if (isset($req['error'])) {
            $this->response->setOutput($req['error']);
            return;
        }
        $kind = $req['action']['target'];
        $groups = $this->kernel()->customerGroups($this->languageId());
        $rows = [[$this->t('csv_id'), $this->t('csv_name'), $this->t('csv_model'), $this->t('csv_result'), $this->t('csv_before'), $this->t('csv_after'), $this->t('csv_note')]];
        $reasons = $this->texts('reason_');
        $warns = $this->texts('warn_short_');
        $this->kernel()->runner()->export($req['filter'], $req['ids'], $req['action'], $this->languageId(), function ($pid, $name, $r) use (&$rows, $kind, $groups, $reasons, $warns) {
            if ($r['status'] === 'same') {
                return;
            }
            $text = $r['display'] ? $this->displayText($kind, $r['display'], $groups) : ['', ''];
            $note = $r['status'] === 'skip' ? (isset($reasons[$r['reason']]) ? $reasons[$r['reason']] : $r['reason']) : implode('; ', array_map(function ($w) use ($warns) {
                return isset($warns[$w]) ? $warns[$w] : $w;
            }, $r['warn']));
            $rows[] = [$pid, $name['name'], $name['model'], $this->t('csv_status_' . $r['status']), $text[0], $text[1], $note];
        });
        $this->csv('ps_batch-preview-' . date('Y-m-d-His') . '.csv', $rows);
    }

    public function start(): void
    {
        if (!$this->guard(true)) {
            return;
        }
        @set_time_limit(180);
        $req = $this->request();
        if (isset($req['error'])) {
            $this->json($req);
            return;
        }
        $summary = $this->summary($req['filter'], $req['ids'] === null ? null : count($req['ids']), $req['action']);
        $r = $this->kernel()->runner()->start($req['filter'], $req['ids'], $req['action'], (int)$this->user->getId(), $summary, $this->languageId());
        if (isset($r['error'])) {
            $this->json(['error' => $this->t('error_' . $r['error'])]);
            return;
        }
        $this->json($r);
    }

    public function step(): void
    {
        if (!$this->guard(true)) {
            return;
        }
        try {
            $this->respond($this->kernel()->runner()->step($this->batch()));
        } catch (\Throwable $e) {
            $this->failed($e);
        }
    }

    private function failed(\Throwable $e): void
    {
        $this->log->write('PS Batch: ' . get_class($e) . ' (' . $e->getCode() . ') in ' . basename($e->getFile()) . ':' . $e->getLine());
        $this->json(['error' => $this->t('error_step'), 'stopped' => true]);
    }

    public function finish(): void
    {
        if (!$this->guard(true)) {
            return;
        }
        $k = $this->kernel();
        $batch = $this->batch();
        $log = $k->journal()->get($batch);
        if (!$log) {
            $this->json(['error' => $this->t('error_batch')]);
            return;
        }
        $p = $log['params'];
        $summary = $this->summary($p['filter'], $p['explicit'] ? count($p['ids']) : null, $p['action'], (int)$log['changed']);
        $r = $k->runner()->finish($batch, $summary);
        $r['journal'] = $this->journalRows(0);
        $this->respond($r);
    }

    public function undoStart(): void
    {
        if (!$this->guard(true)) {
            return;
        }
        $this->respond($this->kernel()->runner()->undoStart($this->batch()));
    }

    public function undoStep(): void
    {
        if (!$this->guard(true)) {
            return;
        }
        try {
            $r = $this->kernel()->runner()->undoStep($this->batch());
        } catch (\Throwable $e) {
            $this->failed($e);
            return;
        }
        if (!empty($r['finished'])) {
            $r['journal'] = $this->journalRows(0);
        }
        $this->respond($r);
    }

    public function journal(): void
    {
        if (!$this->guard(false)) {
            return;
        }
        $in = $this->input();
        $offset = isset($in['offset']) ? max(0, (int)$in['offset']) : 0;
        $this->json(['journal' => $this->journalRows($offset), 'offset' => $offset]);
    }

    public function journalItems(): void
    {
        if (!$this->guard(false)) {
            return;
        }
        $k = $this->kernel();
        $batch = $this->batch();
        $log = $k->journal()->get($batch, isset(Action::EDITS[$this->journalKind($batch)]));
        if (!$log) {
            $this->json(['error' => $this->t('error_batch')]);
            return;
        }
        $engine = isset(Action::EDITS[$log['kind']]) ? Action::engine($k, $log['params']['action']) : null;
        $in = $this->input();
        $total = $k->journal()->countItems($batch);
        $pages = max(1, (int)ceil($total / self::ITEMS));
        $page = max(1, min($pages, isset($in['page']) ? (int)$in['page'] : 1));
        $items = $k->journal()->items($batch, ($page - 1) * self::ITEMS, self::ITEMS);
        $names = $k->selection()->names(array_keys($items), $this->languageId());
        $rows = [];
        foreach ($items as $pid => $item) {
            $rows[] = [
                'id'      => $pid,
                'name'    => isset($names[$pid]) ? $names[$pid]['name'] : '#' . $pid,
                'model'   => isset($names[$pid]) ? $names[$pid]['model'] : '',
                'state'   => $item['state'],
                'display' => $engine ? ['lines' => $engine->lines((array)$item['before'], (array)$item['after'])] : $this->itemDisplay($log['kind'], $item['before'], $item['after']),
            ];
        }
        $this->json(['batch' => $batch, 'kind' => $log['kind'], 'total' => $total, 'page' => $page, 'pages' => $pages, 'rows' => $rows,
            'state_text' => $this->texts('item_state_')]);
    }

    public function export(): void
    {
        $this->lang();
        if (!$this->can('access', 'tool')) {
            $this->response->setOutput($this->t('error_permission'));
            return;
        }
        @set_time_limit(300);
        $k = $this->kernel();
        $batch = isset($this->request->get['batch']) ? (int)$this->request->get['batch'] : 0;
        $log = $k->journal()->get($batch, isset(Action::EDITS[$this->journalKind($batch)]));
        if (!$log) {
            $this->response->setOutput($this->t('error_batch'));
            return;
        }
        $engine = isset(Action::EDITS[$log['kind']]) ? Action::engine($k, $log['params']['action']) : null;
        $groups = $k->customerGroups($this->languageId());
        $states = $this->texts('item_state_');
        $rows = [[$this->t('csv_id'), $this->t('csv_name'), $this->t('csv_model'), $this->t('csv_before'), $this->t('csv_after'), $this->t('csv_undo')]];
        $total = $k->journal()->countItems($batch);
        for ($offset = 0; $offset < $total; $offset += 500) {
            $items = $k->journal()->items($batch, $offset, 500);
            $names = $k->selection()->names(array_keys($items), $this->languageId());
            foreach ($items as $pid => $item) {
                $text = $this->displayText($log['kind'], $engine ? ['lines' => $engine->lines((array)$item['before'], (array)$item['after'], 1000)] : $this->itemDisplay($log['kind'], $item['before'], $item['after'], 1000), $groups);
                $rows[] = [$pid, isset($names[$pid]) ? $names[$pid]['name'] : '#' . $pid, isset($names[$pid]) ? $names[$pid]['model'] : '',
                    $text[0], $text[1], isset($states[$item['state']]) ? $states[$item['state']] : ''];
            }
        }
        $this->csv('ps_batch-' . $batch . '-' . date('Y-m-d', strtotime($log['date_added'])) . '.csv', $rows);
    }

    public function presetSave(): void
    {
        if (!$this->guard(true)) {
            return;
        }
        $in = $this->input();
        $name = isset($in['name']) && is_scalar($in['name']) ? (string)$in['name'] : '';
        $data = isset($in['data']) && is_array($in['data']) ? $in['data'] : [];
        $data = [
            'filter' => isset($data['filter']) && is_array($data['filter']) ? $data['filter'] : [],
            'action' => isset($data['action']) && is_array($data['action']) ? $data['action'] : [],
            'labels' => isset($data['labels']) && is_array($data['labels']) ? $data['labels'] : [],
            'file'   => isset($data['file']) && is_array($data['file']) ? array_intersect_key($data['file'], ['key' => 1, 'price' => 1, 'field' => 1, 'header' => 1]) : [],
            'source' => isset($data['source']) && $data['source'] === 'file' ? 'file' : 'filter',
        ];
        $id = $this->kernel()->presets()->save($name, $data, (int)$this->user->getId());
        if (!$id) {
            $this->json(['error' => $this->t('error_preset_name')]);
            return;
        }
        $this->json(['success' => $this->t('text_preset_saved'), 'id' => $id, 'presets' => $this->kernel()->presets()->all()]);
    }

    public function presetDelete(): void
    {
        if (!$this->guard(true)) {
            return;
        }
        $in = $this->input();
        $this->kernel()->presets()->delete(isset($in['id']) ? (int)$in['id'] : 0);
        $this->json(['success' => $this->t('text_preset_deleted'), 'presets' => $this->kernel()->presets()->all()]);
    }

    private function guard(bool $write): bool
    {
        $this->lang();
        if ($this->request->server['REQUEST_METHOD'] !== 'POST') {
            $this->json(['error' => $this->t('error_request')]);
            return false;
        }
        if (!$this->can('access', 'tool') || ($write && !$this->canWrite())) {
            $this->json(['error' => $this->t('error_permission')]);
            return false;
        }
        return true;
    }

    private function canWrite(): bool
    {
        return $this->can('modify', 'tool') && $this->canProducts();
    }

    private function request(?array $in = null): array
    {
        $in = $in === null ? $this->input() : $in;
        $k = $this->kernel();
        $file = isset($in['source']) && $in['source'] === 'file';
        if (!$file && isset($in['filter']) && is_array($in['filter'])) {
            $bad = $this->filterErrors($in['filter']);
            if ($bad) {
                return ['error' => $this->t('error_form'), 'fields' => $bad];
            }
        }
        $filter = Selection::normalize(!$file && isset($in['filter']) && is_array($in['filter']) ? $in['filter'] : [], $k->defaultGroup());
        $ids = null;
        if (!$file && isset($in['selection']) && $in['selection'] === 'checked') {
            $ids = Selection::ids(isset($in['ids']) ? $in['ids'] : []);
            if (!$ids) {
                return ['error' => $this->t('error_no_checked')];
            }
        }
        $actionIn = isset($in['action']) && is_array($in['action']) ? $in['action'] : [];
        $actionIn['source'] = $file ? 'file' : 'filter';
        $n = Action::normalize($actionIn, $k);
        if ($n['errors']) {
            $fields = [];
            foreach ($n['errors'] as $field => $code) {
                $fields[$field] = $this->t('error_field_' . $code);
            }
            return ['error' => $this->t('error_form'), 'fields' => $fields];
        }
        $out = ['filter' => $filter, 'ids' => $ids, 'action' => $n['action']];
        if ($file) {
            $f = isset($in['file']) && is_array($in['file']) ? $in['file'] : [];
            $data = $k->import()->load(isset($f['token']) ? (string)$f['token'] : '');
            if (!$data) {
                return ['error' => $this->t('error_file_gone')];
            }
            $m = $k->import()->match($data, (int)(isset($f['key']) ? $f['key'] : 0), (int)(isset($f['price']) ? $f['price'] : 1),
                isset($f['field']) ? (string)$f['field'] : 'model', !empty($f['header']), $this->needsFileValue($n['action']));
            $values = $m['values'];
            unset($m['values']);
            $m['matched'] = count($values);
            $m['name'] = $data['name'];
            if (!$values) {
                return ['error' => $this->t('error_file_nomatch'), 'import' => $m];
            }
            $out['ids'] = array_keys($values);
            if ($this->needsFileValue($n['action'])) {
                $out['action']['values'] = $values;
            }
            $out['action']['file_name'] = $data['name'];
            $out['import'] = $m;
        }
        return $out;
    }

    private function needsFileValue(array $a): bool
    {
        if ($a['target'] === 'field') {
            return in_array('file', array_column($a['changes'], 'op'), true);
        }
        return !isset(Action::EDITS[$a['target']]);
    }

    private function filterErrors(array $f): array
    {
        $out = [];
        foreach (['price_min', 'price_max', 'quantity_min', 'quantity_max'] as $key) {
            $raw = isset($f[$key]) && is_scalar($f[$key]) ? trim((string)$f[$key]) : '';
            if ($raw === '') {
                continue;
            }
            $v = Formula::number($raw);
            if ($v === null || $v < 0) {
                $out[$key] = $this->t('error_field_number');
            }
        }
        return $out;
    }

    private function batch(): int
    {
        $in = $this->input();
        return isset($in['batch']) ? (int)$in['batch'] : 0;
    }

    private function respond(array $r): void
    {
        if (isset($r['error'])) {
            $r['error'] = $this->t('error_' . $r['error']);
        }
        $this->json($r);
    }

    private function choice(string $kind, array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            $out[] = ['value' => $v, 'text' => $this->t('round_' . $kind . '_' . str_replace('.', '_', $v))];
        }
        return $out;
    }

    private function currencyFormat(): array
    {
        $k = $this->kernel();
        $code = (string)$this->config->get('config_currency');
        $q = $k->db()->query("SELECT symbol_left, symbol_right, decimal_place FROM `" . $k->core('currency') . "` WHERE code = '" . $k->db()->escape($code) . "' LIMIT 1");
        if (!$q->num_rows) {
            return ['left' => '', 'right' => '', 'decimals' => 2];
        }
        return ['left' => trim((string)$q->row['symbol_left']), 'right' => trim((string)$q->row['symbol_right']), 'decimals' => (int)$q->row['decimal_place']];
    }

    private function journalRows(int $offset): array
    {
        $out = [];
        $canModify = $this->canWrite();
        foreach ($this->kernel()->journal()->recent(self::JOURNAL, $offset) as $r) {
            $status = $r['status'];
            $action = json_decode((string)$r['journal_action'], true);
            $filter = json_decode((string)$r['journal_filter'], true);
            $summary = (string)$r['summary'];
            if (isset($action['quick_field'], $action['quick_name'])) {
                $summary = sprintf($this->t('sum_quick'), $this->t('js_f_' . $action['quick_field']), $action['quick_name']);
            } elseif (isset($action['target'], $action['groups']) && is_array($filter)) {
                $filter = Selection::normalize($filter, $this->kernel()->defaultGroup());
                $summary = $this->summary($filter, $r['explicit_selection'] === 'true' ? (int)$r['total'] : null, $action, (int)$r['changed']);
            }
            if ((int)$r['stale'] === 1 && $status === 'running') {
                $status = 'interrupted';
            } elseif ((int)$r['stale'] === 1 && $status === 'undoing') {
                $status = 'interrupted_undo';
            }
            $out[] = [
                'batch'       => (int)$r['batch_id'],
                'date'        => date('d.m.Y H:i', strtotime($r['date_added'])),
                'user'        => (string)$r['username'],
                'summary'     => $summary,
                'status'      => $status,
                'status_text' => $this->t('journal_status_' . $status),
                'changed'     => (int)$r['changed'],
                'skipped'     => (int)$r['skipped'],
                'adjusted'    => (int)$r['adjusted'],
                'restored'    => (int)$r['restored'],
                'conflicts'   => (int)$r['conflicts'],
                'can_undo'    => $canModify && Runner::undoable($r),
                'can_resume'  => $canModify && Runner::resumable($r),
                'total'       => (int)$r['total'],
                'done'        => (int)$r['done'],
                'export'      => $this->adminLink('tool', 'export', 'batch=' . (int)$r['batch_id']),
            ];
        }
        return $out;
    }

    private function itemDisplay(string $kind, $before, $after, int $limit = 8): array
    {
        $before = is_array($before) ? $before : [];
        $after = is_array($after) ? $after : [];
        $k = $this->kernel();
        if ($kind === 'price') {
            $d = ['from' => isset($before['price']) ? (float)$before['price'] : null, 'to' => isset($after['price']) ? (float)$after['price'] : null];
            foreach (['special' => 'product_special', 'discount' => 'product_discount'] as $key => $table) {
                if (isset($before[$key]) || isset($after[$key])) {
                    $t = new Table($k, $table);
                    $d['rows_from'] = array_merge(isset($d['rows_from']) ? $d['rows_from'] : [], $this->shows($t, isset($before[$key]) ? $before[$key] : [], $limit));
                    $d['rows_to'] = array_merge(isset($d['rows_to']) ? $d['rows_to'] : [], $this->shows($t, isset($after[$key]) ? $after[$key] : [], $limit));
                }
            }
            return $d;
        }
        if ($kind === 'group') {
            $d = ['price' => isset($before['main']) ? (float)$before['main'] : null, 'groups' => isset($before['groups']) && is_array($before['groups']) ? $before['groups'] : []];
            foreach (['special' => 'product_special', 'discount' => 'product_discount'] as $key => $table) {
                $t = new Table($k, $table);
                foreach (['rows_from' => $before, 'rows_to' => $after] as $side => $state) {
                    $rows = [];
                    foreach (isset($state[$key]) && is_array($state[$key]) ? $state[$key] : [] as $row) {
                        if ($key === 'special' || (int)$row['quantity'] > 1 || !$d['groups']) {
                            $rows[] = $row;
                        }
                    }
                    if ($rows) {
                        $d[$side] = array_merge(isset($d[$side]) ? $d[$side] : [], $this->shows($t, $rows, $limit));
                    }
                }
            }
            return $d;
        }
        if ($kind === 'option') {
            $view = function ($rows) use ($limit) {
                $out = [];
                foreach (array_slice($rows, 0, $limit) as $row) {
                    $out[] = ['o' => isset($row['o']) ? $row['o'] : '', 'v' => isset($row['v']) ? $row['v'] : '', 's' => isset($row['prefix']) ? $row['prefix'] : '+',
                        'p' => (float)$row['price'], 't' => 'o'];
                }
                return $out;
            };
            return ['from' => $view($before), 'to' => $view($after)];
        }
        $t = new Table($k, $kind === 'discount' ? 'product_discount' : 'product_special');
        return ['from' => $this->shows($t, $before, $limit), 'to' => $this->shows($t, $after, $limit)];
    }

    private function shows(Table $t, array $rows, int $limit): array
    {
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $out[] = $t->show($row);
        }
        return $out;
    }

    private function journalKind(int $batch): string
    {
        $log = $this->kernel()->journal()->get($batch, false);
        return $log ? (string)$log['kind'] : '';
    }

    private function tokens(string $text): string
    {
        return (string)preg_replace_callback('/\x01([a-z]+)/', function ($m) {
            return $this->t('js_v_' . $m[1]);
        }, $text);
    }

    private function lineLabel(string $key): string
    {
        $kind = substr($key, 0, 2);
        $rest = substr($key, 2);
        if ($kind === 'n:') {
            return $this->tokens($rest);
        }
        $parts = explode('#', $rest, 2);
        return $this->t('js_f_' . $parts[0]) . (isset($parts[1]) ? ' (' . $parts[1] . ')' : '');
    }

    private function displayText(string $kind, array $d, array $groups): array
    {
        if (isset($d['lines'])) {
            $from = [];
            $to = [];
            foreach ($d['lines'] as $l) {
                $label = $this->lineLabel($l['k']);
                $from[] = $label . ': ' . $this->tokens($l['from']);
                $to[] = $label . ': ' . $this->tokens($l['to']);
            }
            return [implode('; ', $from), implode('; ', $to)];
        }
        if ($kind === 'price') {
            $from = isset($d['from']) && $d['from'] !== null ? $this->money((float)$d['from']) : '';
            $to = isset($d['to']) && $d['to'] !== null ? $this->money((float)$d['to']) : '';
            if (!empty($d['rows_from']) || !empty($d['rows_to'])) {
                $from .= '; ' . $this->rowsText(isset($d['rows_from']) ? $d['rows_from'] : [], $groups);
                $to .= '; ' . $this->rowsText(isset($d['rows_to']) ? $d['rows_to'] : [], $groups);
            }
            return [$from, $to];
        }
        if ($kind === 'group') {
            $from = [];
            $to = [];
            foreach (isset($d['groups']) ? $d['groups'] : [] as $l) {
                $name = isset($groups[$l['g']]) ? $groups[$l['g']]['name'] : '#' . $l['g'];
                $from[] = $name . ': ' . $this->money((float)$l['from']) . (empty($l['own']) ? ' ' . $this->t('csv_main_price') : '');
                if (isset($l['skip'])) {
                    $to[] = $name . ': ' . sprintf($this->t('csv_group_skip'), $this->reason($l['skip']));
                } else {
                    $to[] = $name . ': ' . $this->money((float)$l['to']);
                }
            }
            if (!empty($d['rows_from']) || !empty($d['rows_to'])) {
                $from[] = $this->rowsText(isset($d['rows_from']) ? $d['rows_from'] : [], $groups);
                $to[] = $this->rowsText(isset($d['rows_to']) ? $d['rows_to'] : [], $groups);
            }
            return [implode('; ', array_filter($from, 'strlen')), implode('; ', array_filter($to, 'strlen'))];
        }
        $from = isset($d['from']) ? $this->rowsText($d['from'], $groups) : '';
        $to = isset($d['to']) ? $this->rowsText($d['to'], $groups) : '';
        return [$from === '' ? $this->t('csv_none') : $from, $to === '' ? $this->t('csv_deleted') : $to];
    }

    private function reason(string $code): string
    {
        if ($this->reasons === null) {
            $this->reasons = $this->texts('reason_');
        }
        return isset($this->reasons[$code]) ? $this->reasons[$code] : $code;
    }

    private function rowsText(array $rows, array $groups): string
    {
        $out = [];
        foreach ($rows as $r) {
            if (isset($r['t']) && $r['t'] === 'o') {
                $out[] = $r['o'] . ' · ' . $r['v'] . ': ' . $r['s'] . $this->money((float)$r['p']);
                continue;
            }
            $g = isset($groups[$r['g']]) ? $groups[$r['g']]['name'] : '#' . $r['g'];
            $label = $r['t'] === 's' ? sprintf($this->t('csv_special'), $g) : ($r['q'] > 1 ? sprintf($this->t('csv_discount_qty'), $g, $r['q']) : sprintf($this->t('csv_group_price'), $g));
            $term = [];
            if ($r['ds'] !== '' && $r['ds'] !== '0000-00-00') {
                $term[] = sprintf($this->t('csv_from'), date('d.m.Y', strtotime($r['ds'])));
            }
            if ($r['de'] !== '' && $r['de'] !== '0000-00-00') {
                $term[] = sprintf($this->t('csv_to'), date('d.m.Y', strtotime($r['de'])));
            }
            $out[] = $label . ': ' . $this->money((float)$r['p']) . ($term ? ' (' . implode(' ', $term) . ')' : '');
        }
        return implode('; ', $out);
    }

    private function csv(string $name, array $rows): void
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($h, array_map(function ($cell) {
                $cell = (string)$cell;
                return $cell !== '' && strpos("=+-@\t\r", $cell[0]) !== false && !preg_match('/^-?\d+([.,]\d+)?$/', $cell) ? "'" . $cell : $cell;
            }, $row), ';', '"', '\\');
        }
        rewind($h);
        $body = stream_get_contents($h);
        fclose($h);
        $this->response->addHeader('Content-Type: text/csv; charset=utf-8');
        $this->response->addHeader('Content-Disposition: attachment; filename="' . $name . '"');
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->setOutput($body);
    }

    private function summary(array $filter, ?int $selected, array $a, int $count = -1): string
    {
        $parts = [];
        $op = '';
        if ($a['op'] === 'round') {
            $op = $this->t('sum_op_round');
        } elseif ($a['op'] !== '' && $a['value'] !== null) {
            $op = sprintf($this->t('sum_op_' . $a['op']), $this->number((float)$a['value']));
        }
        $file = isset($a['source']) && $a['source'] === 'file';
        $groups = [];
        $known = $this->kernel()->customerGroups($this->languageId());
        foreach ($a['groups'] as $g) {
            $groups[] = isset($known[$g]) ? $known[$g]['name'] : '#' . $g;
        }
        if ($a['target'] === 'price') {
            $what = $this->t($file ? 'sum_price_file' : 'sum_price') . ' ' . $op;
            $also = [];
            foreach (['special', 'discount'] as $key) {
                if (!empty($a['cascade'][$key])) {
                    $also[] = $this->t('sum_cascade_' . $key);
                }
            }
            $parts[] = trim($what) . ($also ? ' ' . sprintf($this->t('sum_cascade'), implode(', ', $also)) : '');
        } elseif (isset(Action::EDITS[$a['target']])) {
            $parts[] = $this->editSummary($a);
        } elseif ($a['target'] === 'group') {
            $what = $this->t($file ? 'sum_group_file' : 'sum_group') . ' ' . $op;
            $also = [];
            foreach (['special', 'discount'] as $key) {
                if (!empty($a['cascade'][$key])) {
                    $also[] = $this->t('sum_cascade_group_' . $key);
                }
            }
            $parts[] = trim($what) . ($also ? ' ' . sprintf($this->t('sum_cascade'), implode(', ', $also)) : '');
            $parts[] = implode(', ', $groups) . ($a['missing'] === 'skip' ? ' ' . $this->t('sum_group_existing') : '');
        } elseif ($a['target'] === 'option') {
            $name = $this->t('sum_option_all');
            foreach ($this->kernel()->options() as $o) {
                if ($o['id'] === (int)$a['option_id']) {
                    $name = '«' . $o['name'] . '»';
                }
            }
            $parts[] = trim(sprintf($this->t('sum_option'), $name) . ' ' . $op);
        } else {
            $what = $this->t('sum_' . $a['target'] . '_' . $a['mode']) . ($file ? ' ' . $this->t('sum_from_file') : '');
            if ($a['mode'] === 'set') {
                $what .= ' ' . $op;
                if ($a['target'] === 'discount') {
                    $what .= ' ' . sprintf($this->t('sum_from_qty'), $a['quantity']);
                }
            } elseif ($a['mode'] === 'change') {
                $bits = [];
                if ($a['change_price']) {
                    $bits[] = $op;
                }
                if ($a['change_dates']) {
                    $bits[] = $this->t('sum_dates');
                }
                $what .= ' ' . implode(', ', $bits);
            } else {
                $what .= ' (' . $this->t('sum_scope_' . $a['scope']) . ')';
            }
            $parts[] = trim($what);
            $parts[] = implode(', ', $groups);
            if ($a['mode'] === 'set' && ($a['date_start'] !== '0000-00-00' || $a['date_end'] !== '0000-00-00')) {
                $parts[] = $this->dates($a['date_start'], $a['date_end']);
            } elseif ($a['mode'] === 'change' && $a['change_dates']) {
                $parts[] = $this->dates(!empty($a['new_start']) ? $a['new_start'] : '0000-00-00', !empty($a['new_end']) ? $a['new_end'] : '0000-00-00');
            }
        }
        if ($file) {
            $parts[] = sprintf($this->t('sum_file'), isset($a['file_name']) ? $a['file_name'] : '');
        } elseif ($selected !== null) {
            $parts[] = sprintf($this->t('sum_checked'), $selected);
        } elseif (Selection::isEmpty($filter)) {
            $parts[] = $this->t('sum_all');
        } else {
            $labels = $this->kernel()->selection()->labels($filter, $this->languageId());
            if ($filter['categories']) {
                $parts[] = $this->listText($this->t('sum_categories'), array_values($labels['categories']));
            }
            if ($filter['manufacturers']) {
                $names = array_values($labels['manufacturers']);
                if (in_array(0, $filter['manufacturers'], true)) {
                    $names[] = $this->t('text_no_manufacturer');
                }
                $parts[] = $this->listText($this->t('sum_manufacturers'), $names);
            }
            $extra = count($filter['lack']);
            foreach (['search' => '', 'price_min' => null, 'price_max' => null, 'status' => 'any', 'stock' => 'any', 'special' => 'any', 'quantity_min' => null, 'quantity_max' => null] as $key => $none) {
                if ($filter[$key] !== $none) {
                    $extra++;
                }
            }
            if ($extra) {
                $parts[] = sprintf($this->t('sum_extra'), $extra);
            }
        }
        if ($count >= 0) {
            $parts[] = sprintf($this->t('sum_count'), $count);
        }
        return implode(' · ', array_filter($parts, 'strlen'));
    }

    private function editSummary(array $a): string
    {
        $dict = $this->kernel()->dictionary();
        $rowText = function (array $c, string $label) use ($dict) {
            $type = isset($c['type']) ? $c['type'] : '';
            if ($type === 'list') {
                return $label . ': ' . ((int)$c['value'] === 0 ? $this->t('js_v_none') : $dict->label($c['list'], (int)$c['value']));
            }
            if ($type === 'bool') {
                $word = !empty($c['on_off']) ? ((int)$c['value'] === 1 ? 'on' : 'off') : ((int)$c['value'] === 1 ? 'yes' : 'no');
                return $label . ': ' . $this->t('js_v_' . $word);
            }
            if ($type === 'date') {
                return $label . ': ' . $c['value'];
            }
            if ($type === 'number' && $c['value'] !== null && in_array($c['op'], ['set', 'add', 'sub', 'mul', 'div', 'addp', 'subp'], true)) {
                return $label . ' ' . sprintf($this->t('sum_op_' . $c['op']), $this->number((float)$c['value']));
            }
            $text = isset($c['value']) ? html_entity_decode((string)$c['value'], ENT_QUOTES, 'UTF-8') : '';
            return $label . ': ' . $this->t('js_op_' . $c['op']) . ($text !== '' ? ' «' . mb_substr($text, 0, 40, 'UTF-8') . '»' : '');
        };
        switch ($a['target']) {
            case 'field':
                $bits = [];
                foreach ($a['changes'] as $c) {
                    $bits[] = $rowText($c, !empty($c['custom']) ? $c['field'] : $this->t('js_f_' . $c['field']));
                }
                return $this->t('sum_field') . ' ' . implode(', ', $bits);
            case 'text':
                $bits = [];
                foreach ($a['changes'] as $c) {
                    $bits[] = $rowText($c, $this->t('js_f_' . $c['field']));
                }
                return $this->t('sum_text') . ' ' . implode(', ', $bits);
            case 'seo':
                return $this->t('js_f_seo') . ': ' . $this->t('js_seo_' . $a['seo_op']) . (!empty($a['redirect']) ? ' ' . $this->t('sum_redirect') : '');
            case 'link':
                $defs = Link::defs($this->kernel());
                $title = !empty($defs[$a['link']]['title']) ? $defs[$a['link']]['title'] : $this->t('js_f_link_' . $a['link']);
                return $title . ': ' . $this->t('js_link_op_' . $a['link_op']) . ($a['ids'] ? ' (' . count($a['ids']) . ')' : '');
            case 'attribute':
                $bits = [];
                foreach ($a['changes'] as $c) {
                    $bits[] = $rowText($c, $dict->label('attributes', (int)$c['attribute_id']));
                }
                return $this->t('sum_attribute') . ' ' . implode(', ', $bits);
            case 'reward':
                $bits = [];
                foreach ($a['groups'] as $g) {
                    $bits[] = $dict->label('groups', $g);
                }
                return $this->t('sum_reward') . ' ' . $this->t('js_reward_' . $a['reward_op']) . ($a['reward_value'] !== null ? ' ' . $this->number((float)$a['reward_value']) : '') . ' · ' . implode(', ', $bits);
            case 'options':
                return sprintf($this->t('sum_options'), $dict->label('options', (int)$a['option_id'])) . ' ' . $this->t('js_option_mode_' . $a['option_mode']);
            case 'image':
                return $this->t('sum_image') . ' ' . $this->t('js_image_' . $a['image_op']);
            case 'copy':
                $names = $dict->productNames([(int)$a['donor_id']]);
                return sprintf($this->t('sum_copy'), isset($names[(int)$a['donor_id']]) ? $names[(int)$a['donor_id']] : '#' . (int)$a['donor_id']) . (!empty($a['prune_options']) ? ' ' . $this->t('sum_prune_options') : '');
        }
        return '';
    }

    private function listText(string $label, array $names): string
    {
        $shown = array_slice($names, 0, 2);
        $more = count($names) - count($shown);
        $last = function ($name) {
            $p = strrpos($name, ' > ');
            return $p === false ? $name : substr($name, $p + 3);
        };
        return $label . ' ' . implode(', ', array_map($last, $shown)) . ($more > 0 ? ' ' . sprintf($this->t('sum_more'), $more) : '');
    }

    private function dates(string $start, string $end): string
    {
        $f = function ($d) {
            return $d === '0000-00-00' ? '…' : date('d.m.Y', strtotime($d));
        };
        return $f($start) . '–' . $f($end);
    }

    private function number(float $v): string
    {
        $s = rtrim(rtrim(number_format($v, 4, ',', ''), '0'), ',');
        return $s === '' ? '0' : $s;
    }

    private function money(float $v): string
    {
        return number_format($v, 2, ',', '');
    }
}
