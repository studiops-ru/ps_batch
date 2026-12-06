<?php
class ControllerExtensionModulePsBatch extends Controller {

    public function index() { $this->h()->index(); }
    public function save() { $this->h()->save(); }
    public function repair() { $this->h()->repair(); }
    public function install() { $this->h()->install(); }
    public function uninstall() { $this->h()->uninstall(); }

    private function h() {
        require_once DIR_SYSTEM . 'library/ps_batch/bootstrap.php';
        return new \PsBatch\Oc\Admin\Settings($this);
    }
}
