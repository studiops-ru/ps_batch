<?php
namespace PsBatch;

class Runner
{
    const CHUNK = 500;
    const SCAN = 500;
    const LOCK_MINUTES = 10;
    const SAMPLE = 100;
    const SKIPPED_SAMPLE = 30;

    private $k;

    public function __construct(Kernel $kernel)
    {
        $this->k = $kernel;
    }

    public function scan(array $ids, Change\Base $engine, callable $each): void
    {
        foreach (array_chunk($ids, min(self::SCAN, max(1, $engine->chunk()))) as $chunk) {
            $states = $engine->load($chunk);
            $results = [];
            foreach ($chunk as $pid) {
                $results[$pid] = isset($states[$pid]) ? $engine->compute($pid, $states[$pid])
                    : ['status' => 'skip', 'reason' => 'missing', 'before' => null, 'after' => null, 'warn' => [], 'display' => []];
            }
            $each($results);
        }
    }

    public function preview(array $filter, ?array $ids, array $action, int $languageId): array
    {
        $all = $this->k->selection()->all($filter, $ids, $languageId);
        $engine = Action::engine($this->k, $action);
        $out = ['kind' => $action['target'], 'danger' => $engine->danger(), 'rounded' => $this->k->rounded(), 'total' => count($all), 'changed' => 0, 'same' => 0, 'skipped' => 0, 'reasons' => [], 'warn' => [],
            'rows' => [], 'warn_rows' => [], 'skipped_rows' => [], 'triggers' => $this->k->triggers()];
        $this->scan($all, $engine, function (array $results) use (&$out, $engine) {
            foreach ($results as $pid => $r) {
                if ($r['status'] === 'changed') {
                    $out['changed']++;
                    foreach ($r['warn'] as $w) {
                        $out['warn'][$w] = (isset($out['warn'][$w]) ? $out['warn'][$w] : 0) + 1;
                    }
                    $forRows = count($out['rows']) < self::SAMPLE;
                    $forWarn = $r['warn'] && count($out['warn_rows']) < self::SAMPLE;
                    if ($forRows || $forWarn) {
                        $row = ['id' => $pid, 'display' => $engine->details($r), 'warn' => $r['warn']];
                        if ($forRows) {
                            $out['rows'][] = $row;
                        }
                        if ($forWarn) {
                            $out['warn_rows'][] = $row;
                        }
                    }
                } elseif ($r['status'] === 'same') {
                    $out['same']++;
                } else {
                    $out['skipped']++;
                    $out['reasons'][$r['reason']] = (isset($out['reasons'][$r['reason']]) ? $out['reasons'][$r['reason']] : 0) + 1;
                    if (count($out['skipped_rows']) < self::SKIPPED_SAMPLE) {
                        $out['skipped_rows'][] = ['id' => $pid, 'reason' => $r['reason'], 'display' => $r['display']];
                    }
                }
            }
        });
        if ($out['changed'] < 2) {
            unset($out['warn']['same_value']);
        }
        $names = $this->k->selection()->names(array_merge(array_column($out['rows'], 'id'), array_column($out['warn_rows'], 'id'), array_column($out['skipped_rows'], 'id')), $languageId);
        foreach (['rows', 'warn_rows', 'skipped_rows'] as $list) {
            foreach ($out[$list] as &$row) {
                $row['name'] = isset($names[$row['id']]) ? $names[$row['id']]['name'] : '#' . $row['id'];
                $row['model'] = isset($names[$row['id']]) ? $names[$row['id']]['model'] : '';
            }
            unset($row);
        }
        return $out;
    }

    public function export(array $filter, ?array $ids, array $action, int $languageId, callable $emit): void
    {
        $all = $this->k->selection()->all($filter, $ids, $languageId);
        $sel = $this->k->selection();
        $engine = Action::engine($this->k, $action);
        $this->scan($all, $engine, function (array $results) use ($sel, $languageId, $emit, $engine) {
            $names = $sel->names(array_keys($results), $languageId);
            foreach ($results as $pid => $r) {
                $r['display'] = $engine->details($r);
                $emit($pid, isset($names[$pid]) ? $names[$pid] : ['name' => '#' . $pid, 'model' => ''], $r);
            }
        });
    }

    public function start(array $filter, ?array $ids, array $action, int $userId, string $summary, int $languageId): array
    {
        $journal = $this->k->journal();
        if (!$this->k->lock('start', 5)) {
            return ['error' => 'busy'];
        }
        try {
            if ($journal->busy()) {
                return ['error' => 'busy'];
            }
            $all = $this->k->selection()->all($filter, $ids, $languageId);
            if (!$all) {
                return ['error' => 'empty'];
            }
            $params = ['filter' => $filter, 'explicit' => $ids !== null, 'action' => $action, 'ids' => $all];
            Journal::encode($params);
            $batch = $journal->open($action['target'], $summary, $userId, $params, count($all));
            return ['batch' => $batch, 'total' => count($all)];
        } finally {
            $this->k->unlock('start');
        }
    }

    public function run(array $ids, array $action, int $userId, string $summary, int $languageId): array
    {
        $started = $this->start(Selection::normalize([], $this->k->defaultGroup()), $ids, $action, $userId, $summary, $languageId);
        if (isset($started['error'])) {
            return $started;
        }
        $batch = (int)$started['batch'];
        $steps = 0;
        do {
            $s = $this->step($batch);
            $steps++;
        } while (empty($s['finished']) && empty($s['error']) && $steps < 1000);
        return $this->finish($batch, $summary) + ['batch' => $batch];
    }

    public function step(int $batch): array
    {
        $journal = $this->k->journal();
        if (!$this->k->lock('batch' . $batch)) {
            return $this->progress($journal->get($batch, false));
        }
        try {
            return $this->stepLocked($batch);
        } finally {
            $this->k->unlock('batch' . $batch);
        }
    }

    public function finish(int $batch, string $summary): array
    {
        $journal = $this->k->journal();
        $log = $journal->get($batch, false);
        if (!$log) {
            return ['error' => 'batch'];
        }
        if ($log['status'] === 'running' && (int)$log['done'] >= (int)$log['total']) {
            $journal->status($batch, (int)$log['changed'] > 0 ? 'applied' : 'empty', $summary);
            $this->k->clearCache((string)$log['kind']);
        }
        return $this->progress($journal->get($batch, false));
    }

    public function undoStart(int $batch): array
    {
        $journal = $this->k->journal();
        $log = $journal->get($batch, false);
        if (!$log) {
            return ['error' => 'batch'];
        }
        if (!in_array($log['status'], ['applied', 'running', 'undoing'], true)) {
            return ['error' => 'state'];
        }
        if (!$this->k->lock('batch' . $batch)) {
            return ['error' => 'busy'];
        }
        try {
            if ($journal->busy($batch)) {
                return ['error' => 'busy'];
            }
            $journal->restart($batch);
        } finally {
            $this->k->unlock('batch' . $batch);
        }
        return $this->undoProgress($batch);
    }

    public function undoStep(int $batch): array
    {
        if (!$this->k->lock('batch' . $batch)) {
            return $this->undoProgress($batch);
        }
        try {
            return $this->undoLocked($batch);
        } finally {
            $this->k->unlock('batch' . $batch);
        }
    }

    public static function undoable(array $log): bool
    {
        return in_array($log['status'], ['applied', 'running', 'undoing'], true);
    }

    public static function resumable(array $log): bool
    {
        return $log['status'] === 'running' && (int)$log['done'] < (int)$log['total'];
    }

    private function stepLocked(int $batch): array
    {
        $journal = $this->k->journal();
        $log = $journal->get($batch);
        if (!$log) {
            return ['error' => 'batch'];
        }
        $done = (int)$log['done'];
        $engine = Action::engine($this->k, $log['params']['action']);
        $chunk = $log['status'] === 'running' ? array_slice((array)$log['params']['ids'], $done, $engine->chunk()) : [];
        if (!$chunk) {
            return $this->progress($journal->get($batch, false));
        }
        $journal->heartbeat($batch);
        @set_time_limit(180);
        $states = $engine->load($chunk);
        $prior = $journal->itemsFor($batch, $chunk);
        $current = $prior ? $engine->current(array_keys($prior)) : [];
        $items = [];
        $reapply = [];
        $counters = ['changed' => 0, 'same' => 0, 'skipped' => 0, 'adjusted' => 0];
        foreach ($chunk as $pid) {
            if (isset($prior[$pid])) {
                $p = $prior[$pid];
                if (isset($current[$pid]) && $engine->equal($current[$pid], $p['after'])) {
                    $counters['changed']++;
                } elseif (isset($current[$pid]) && $engine->equal($current[$pid], $p['before'])) {
                    $reapply[$pid] = $p;
                    $counters['changed']++;
                } elseif (isset($current[$pid]) && $engine->resumes($current[$pid], $p)) {
                    $reapply[$pid] = ['before' => $current[$pid], 'after' => $p['after']];
                    $counters['changed']++;
                } else {
                    $counters['skipped']++;
                }
                continue;
            }
            if (!isset($states[$pid])) {
                $counters['skipped']++;
                continue;
            }
            $r = $engine->compute($pid, $states[$pid]);
            if ($r['status'] === 'changed') {
                $items[$pid] = ['before' => $r['before'], 'after' => $r['after']];
                $counters['changed']++;
            } elseif ($r['status'] === 'same') {
                $counters['same']++;
            } else {
                $counters['skipped']++;
            }
        }
        $write = $items + $reapply;
        $tx = $this->k->transactional($engine->tables());
        if ($tx) {
            $this->k->begin();
        }
        try {
            $journal->addItems($batch, $items);
            $engine->writeMany($write);
            $engine->settle(array_keys($prior));
            if ($write) {
                $actual = $engine->current(array_keys($write));
                foreach ($write as $pid => $item) {
                    if (isset($actual[$pid]) && !$engine->equal($actual[$pid], $item['after'])) {
                        $journal->updateAfter($batch, $pid, $actual[$pid]);
                        $counters['adjusted']++;
                    }
                }
            }
            if (!$journal->advance($batch, $done, count($chunk), $counters)) {
                throw new \RuntimeException('ps_batch: batch ' . $batch . ' moved');
            }
            if ($tx) {
                $this->k->commit();
            }
        } catch (\Throwable $e) {
            if ($tx) {
                $this->k->rollback();
            }
            throw $e;
        }
        if ($write) {
            $this->k->notify(array_keys($write), $log['params']['action']['target'], $batch);
        }
        return $this->progress($journal->get($batch, false));
    }

    private function undoLocked(int $batch): array
    {
        $journal = $this->k->journal();
        $log = $journal->get($batch);
        if (!$log) {
            return ['error' => 'batch'];
        }
        if ($log['status'] !== 'undoing') {
            return $this->undoProgress($batch);
        }
        $engine = Action::engine($this->k, $log['params']['action']);
        $items = $journal->pending($batch, $engine->chunk());
        if (!$items) {
            $journal->status($batch, (int)$log['conflicts'] > 0 ? 'partial' : 'undone');
            $this->k->clearCache((string)$log['kind']);
            return $this->undoProgress($batch);
        }
        $journal->heartbeat($batch);
        @set_time_limit(180);
        $tx = $this->k->transactional($engine->tables());
        if ($tx) {
            $this->k->begin();
        }
        try {
            $results = $engine->restoreMany($items, $engine->current(array_keys($items)));
            $states = [];
            $restored = [];
            $counters = ['restored' => 0, 'conflicts' => 0];
            foreach ($results as $pid => $res) {
                if ($res === 'conflict') {
                    $states[$pid] = Journal::CONFLICT;
                    $counters['conflicts']++;
                } else {
                    $states[$pid] = $res === 'already' ? Journal::ALREADY : Journal::RESTORED;
                    $counters['restored']++;
                    if ($res === 'restored') {
                        $restored[] = $pid;
                    }
                }
            }
            $journal->mark($batch, $states);
            $journal->add($batch, $counters);
            if ($tx) {
                $this->k->commit();
            }
        } catch (\Throwable $e) {
            if ($tx) {
                $this->k->rollback();
            }
            throw $e;
        }
        $this->k->notify($restored, $log['params']['action']['target'], $batch);
        return $this->undoProgress($batch);
    }

    private function progress(?array $log): array
    {
        if (!$log) {
            return ['error' => 'batch'];
        }
        return [
            'batch'    => (int)$log['batch_id'],
            'status'   => $log['status'],
            'total'    => (int)$log['total'],
            'done'     => min((int)$log['done'], (int)$log['total']),
            'changed'  => (int)$log['changed'],
            'same'     => (int)$log['same'],
            'skipped'  => (int)$log['skipped'],
            'adjusted' => (int)$log['adjusted'],
            'finished' => $log['status'] !== 'running' || (int)$log['done'] >= (int)$log['total'],
        ];
    }

    private function undoProgress(int $batch): array
    {
        $journal = $this->k->journal();
        $log = $journal->get($batch, false);
        if (!$log) {
            return ['error' => 'batch'];
        }
        $total = $journal->countItems($batch);
        return [
            'batch'     => $batch,
            'status'    => $log['status'],
            'total'     => $total,
            'done'      => $total - $journal->countItems($batch, Journal::PENDING),
            'restored'  => (int)$log['restored'],
            'conflicts' => (int)$log['conflicts'],
            'finished'  => $log['status'] !== 'undoing',
        ];
    }
}
