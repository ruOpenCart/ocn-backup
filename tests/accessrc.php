<?php
declare(strict_types=1);
namespace Opencart\System\Engine {
    class Controller { public $user,$load,$language,$response,$session,$config,$request; }
}
namespace OcnBackup {
    class Writers { public static function active(string $vault): bool {return true;} }
}
namespace {
    if (PHP_SAPI!=='cli') exit(2);
    // Only the denial paths. No credentials, connection or OpenCart data required.
    define('DB_DATABASE','offline_test');
    define('DB_USERNAME','store');
    foreach (['OCN_ENTITY_OFFLINE_TARGET'=>DB_DATABASE,'OCN_ENTITY_UNDO'=>'1','OCN_ENTITY_USER'=>'fixture',
        'OCN_RESTORE_DATABASE'=>'probe','OCN_RESTORE_USER'=>'trial','OCN_RESTORE_DIR'=>'fixture',
        'OCN_RESTORE_PASSWORD'=>'fixture','OCN_ENTITY_PASSWORD'=>'fixture','OCN_BACKUP_DIR'=>'fixture'] as $key=>$value) putenv("$key=$value");
    $root=sys_get_temp_dir().'/bkrc'.bin2hex(random_bytes(12));
    mkdir($root,0700);
    define('DIR_EXTENSION',$root.'/');
    try {
        $lib=$root.'/ocn_backup/system/library';
        mkdir($lib,0700,true);
        foreach(glob(__DIR__.'/../ocn_backup.ocmod/system/library/*.php') as $file)file_put_contents($lib.'/'.basename($file),'<?php require_once '.var_export($file,true).';');
        require __DIR__.'/../ocn_backup.ocmod/admin/controller/module/backup.php';
        $api=new \Opencart\Admin\Controller\Extension\OcnBackup\Module\Backup();
        $mock=new class {
            public string $deny='';
            public string $status='';
            function language($name){}
            function get($name){return $name==='config_maintenance' ? $this->deny!=='maintenance' : $name;}
            function isLogged(){return $this->deny!=='login';}
            function hasPermission($kind,$route){return $this->deny!==(str_contains($route,'/permission/')?basename($route):$kind);}
            function addHeader($header){if(str_starts_with($header,'HTTP/'))$this->status=$header;}
            function setOutput($value){}
        };
        $api->config=$api->user=$api->response=$api->language=$api->load=$mock;
        $count=0;
        foreach(['entity_plan','entity_apply','entity_undo'] as $action) {
            $denials=['login','access','modify','restore','download','create','maintenance','csrf','method'];
            if ($action==='entity_undo') $denials[]='delete';
            foreach($denials as $deny){
                $mock->deny=$deny;
                $mock->status='';
                $api->session=(object)['data'=>['ocn_backup_csrf'=>'test']];
                $api->request=(object)['post'=>['action'=>$action,'csrf'=>$deny==='csrf'?'invalid':'test'],
                    'server'=>['REQUEST_METHOD'=>$deny==='method'?'GET':'POST']];
                $api->api();
                if($mock->status!=='HTTP/1.1 403 Forbidden')throw new RuntimeException("$action $deny");
                ++$count;
            }
        }
        echo "PASS $count isolated authorization denials\n";
    } finally {
        foreach(glob($lib.'/*.php') as $file) unlink($file);
        foreach([$lib,dirname($lib),dirname($lib,2),$root] as $dir)rmdir($dir);
    }
}
