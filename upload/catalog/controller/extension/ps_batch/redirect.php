<?php
class ControllerExtensionPsBatchRedirect extends Controller {

    public function notFound(&$route, &$data) {
        require_once DIR_SYSTEM . 'library/ps_batch/bootstrap.php';
        \PsBatch\Oc\Catalog\Redirect::handle($this->registry);
    }
}
