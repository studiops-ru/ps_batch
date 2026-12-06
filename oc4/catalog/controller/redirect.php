<?php
namespace Opencart\Catalog\Controller\Extension\PsBatch;

class Redirect extends \Opencart\System\Engine\Controller {

    public function notFound(&$route, &$data) {
        require_once DIR_EXTENSION . 'ps_batch/system/library/ps_batch/bootstrap.php';
        \PsBatch\Oc\Catalog\Redirect::handle($this->registry);
    }
}
