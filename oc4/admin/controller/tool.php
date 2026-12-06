<?php
namespace Opencart\Admin\Controller\Extension\PsBatch;

class Tool extends \Opencart\System\Engine\Controller {

    public function index() { $this->h()->index(); }
    public function lookup() { $this->h()->lookup(); }
    public function products() { $this->h()->products(); }
    public function upload() { $this->h()->upload(); }
    public function preview() { $this->h()->preview(); }
    public function previewExport() { $this->h()->previewExport(); }
    public function start() { $this->h()->start(); }
    public function step() { $this->h()->step(); }
    public function finish() { $this->h()->finish(); }
    public function undoStart() { $this->h()->undoStart(); }
    public function undoStep() { $this->h()->undoStep(); }
    public function journal() { $this->h()->journal(); }
    public function journalItems() { $this->h()->journalItems(); }
    public function export() { $this->h()->export(); }
    public function presetSave() { $this->h()->presetSave(); }
    public function presetDelete() { $this->h()->presetDelete(); }
    public function dict() { $this->h()->dict(); }
    public function quick() { $this->h()->quick(); }

    private function h() {
        require_once DIR_EXTENSION . 'ps_batch/system/library/ps_batch/bootstrap.php';
        return new \PsBatch\Oc\Admin\Tool($this);
    }
}
