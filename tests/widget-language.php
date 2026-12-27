<?php
declare(strict_types=1);

use Opencart\Admin\Controller\Extension\OcnBackup\Module\Backup;
use Opencart\System\Engine\{Loader, Registry};
use Opencart\System\Library\Language;

// php tests/widget-language.php /path/to/upload [path/to/staged/extension]
// No shop config, database or storage is required.
if (PHP_SAPI !== 'cli' || empty($argv[1])) exit(2);
define('DIR_EXTENSION', ($argv[2] ?? $argv[1].'/extension').'/');
foreach (['engine/registry', 'engine/controller', 'engine/loader', 'library/language'] as $file) {
    require $argv[1]."/system/$file.php";
}
require DIR_EXTENSION.'ocn_backup/admin/controller/module/backup.php';

foreach (['ru-ru'=>['Панель','Обзор','Нет доступа к хранилищу'], 'en-gb'=>['Dashboard','Overview','Storage unavailable']] as $code=>[$title,$overview,$status]) {
    $registry = new Registry();
    $language = new Language($code);
    $language->addPath('extension/ocn_backup', DIR_EXTENSION.'ocn_backup/admin/language/');
    $language->set('heading_title', $title);
    $language->set('text_home', 'dashboard-home');
    $registry->set('language', $language);
    $registry->set('event', new class {
        public function trigger(string $name, array $args): void {}
    });
    $registry->set('load', new class($registry) extends Loader {
        public function view(string $route, array $data = [], string $code = ''): string {
            return $data['title'].' / '.$data['label'];
        }
    });
    $user = new class {
        public bool $allowed = false;
        public function isLogged(): bool { return true; }
        public function hasPermission(string $type, string $route): bool { return $this->allowed; }
    };
    $registry->set('user', $user);
    $registry->set('session', (object)['data'=>['user_token'=>'']]);
    $registry->set('url', new class {
        public function link(string $route, string $query): string { return $route; }
    });
    $controller = new Backup($registry);
    $route = 'common/dashboard';
    foreach ([false, true, true] as $allowed) {
        $user->allowed = $allowed;
        $data = ['rows'=>[]];
        $controller->widget($route, $data);
        if ($language->get('heading_title') !== $title || $language->get('text_home') !== 'dashboard-home') {
            throw new LogicException("$code: widget overwrote dashboard language");
        }
        $expected = $allowed ? [[['width'=>12, 'output'=>"$overview / $status"]]] : [];
        if ($data['rows'] !== $expected) throw new LogicException("$code: widget content or access");
    }
    echo "$code: dashboard title, access and localized widget OK\n";
}
