<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(1);
$base = __DIR__.'/../ocn_backup.ocmod';
require __DIR__.'/screens/ui140/upload/system/storage/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader("$base/admin/view/template/module"),['autoescape'=>false]);
foreach(['ru-ru','en-gb'] as $lang) {
    $_=[];
    require "$base/admin/language/$lang/module/backup.php";
    $body=$twig->render('backup.twig', ['api'=>'/fixture','version'=>json_decode(file_get_contents("$base/install.json"))->version,
        'backup_ui'=>json_decode($_['backup_ui'],true),'heading_title'=>$_['heading_title'],
        'can_restore'=>true,'can_create'=>true,'can_download'=>true,'can_schedule'=>true,'can_delete'=>true,
        'can_history'=>true,'can_cloud'=>true,'restore_enabled'=>true,'files_restore_enabled'=>true]);
    file_put_contents(__DIR__."/screens/ui140/$lang.html",$body);
}
