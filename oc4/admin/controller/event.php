<?php
namespace Opencart\Admin\Controller\Extension\PsBatch;

class Event extends \Opencart\System\Engine\Controller {

    public function menu(&$route, &$data) { return $this->h()->menu($route, $data); }
    public function userGroupChanged(&$route, &$args, &$output) { return $this->h()->userGroupChanged($route, $args, $output); }

    private function h() {
        require_once DIR_EXTENSION . 'ps_batch/system/library/ps_batch/bootstrap.php';
        return new \PsBatch\Oc\Admin\Events($this);
    }
}
