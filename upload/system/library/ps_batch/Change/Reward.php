<?php
namespace PsBatch\Change;

use PsBatch\Formula;
use PsBatch\Kernel;

class Reward extends Edit
{
    const OPS = ['set', 'add', 'sub', 'mul', 'div', 'addp', 'subp', 'pricep', 'clear'];

    public static function spec(array $in, Kernel $k, array &$a, array &$errors): void
    {
        $known = $k->customerGroups();
        foreach (isset($in['groups']) && is_array($in['groups']) ? $in['groups'] : [] as $g) {
            if (isset($known[(int)$g])) {
                $a['groups'][(int)$g] = (int)$g;
            }
        }
        $a['groups'] = array_values($a['groups']);
        if (!$a['groups']) {
            $errors['groups'] = 'groups';
        }
        $op = isset($in['reward_op']) && is_scalar($in['reward_op']) ? (string)$in['reward_op'] : '';
        if (!in_array($op, self::OPS, true)) {
            $errors['reward_op'] = 'op';
            return;
        }
        $a['reward_op'] = $op;
        $a['reward_value'] = null;
        if ($op !== 'clear') {
            $value = Formula::number(isset($in['reward_value']) ? $in['reward_value'] : '');
            $code = Formula::check($op === 'pricep' ? 'set' : $op, $value, true);
            if ($code !== '') {
                $errors['reward_value'] = $code;
                return;
            }
            $a['reward_value'] = $value;
        }
    }

    protected function define(): array
    {
        return ['rows' => new Store($this->k, [
            'table'   => 'product_reward',
            'pk'      => 'product_reward_id',
            'key'     => ['customer_group_id'],
            'values'  => ['points'],
            'where'   => 'customer_group_id IN (' . self::in($this->a['groups']) . ')',
            'numeric' => ['points' => 0],
        ])];
    }

    public function danger(): string
    {
        return $this->a['reward_op'] === 'clear' ? 'reward_clear' : '';
    }

    protected function change(int $pid, array $state, array &$warn)
    {
        $op = $this->a['reward_op'];
        $value = (float)$this->a['reward_value'];
        $by = [];
        foreach ($state['rows'] as $row) {
            $by[(int)$row['customer_group_id']] = $row;
        }
        $next = [];
        foreach ($state['rows'] as $row) {
            if (!in_array((int)$row['customer_group_id'], $this->a['groups'], true)) {
                $next[] = $row;
            }
        }
        foreach ($this->a['groups'] as $g) {
            $old = isset($by[$g]) ? (float)$by[$g]['points'] : 0.0;
            if ($op === 'clear') {
                continue;
            }
            $new = $op === 'pricep' ? (float)$state['price'] * $value / 100 : Formula::apply($op, $old, $value);
            $new = (int)min(2147483647, max(0, round($new)));
            if ($new <= 0) {
                continue;
            }
            $row = isset($by[$g]) ? $by[$g] : ['customer_group_id' => (string)$g];
            $row['points'] = (string)$new;
            $next[] = $row;
        }
        $state['rows'] = $next;
        return $state;
    }

    protected function view(array $state): array
    {
        $dict = $this->k->dictionary();
        $out = [];
        foreach ($this->a['groups'] as $g) {
            $out['n:' . $dict->label('groups', $g)] = '0';
        }
        foreach (isset($state['rows']) ? $state['rows'] : [] as $row) {
            $out['n:' . $dict->label('groups', (int)$row['customer_group_id'])] = (string)(int)$row['points'];
        }
        return $out;
    }
}
