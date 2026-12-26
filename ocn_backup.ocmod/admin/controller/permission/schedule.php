<?php
namespace Opencart\Admin\Controller\Extension\OcnBackup\Permission;

// OpenCart enumerates controller paths in the user group permissions editor.
final class Schedule extends \Opencart\System\Engine\Controller {
    public function index(): void {
        $this->response->addHeader('HTTP/1.1 404 Not Found');
    }
}
