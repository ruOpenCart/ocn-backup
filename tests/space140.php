<?php
declare(strict_types=1);

namespace OcnBackup;

require __DIR__.'/../ocn_backup.ocmod/system/library/files.php';

function disk_free_space(string $directory): float|false {
    global $responses;
    if (!$responses) throw new \LogicException('Unexpected space check');
    $value = array_shift($responses);
    if ($value === 'removed') {
        rmdir($directory);
        return false;
    }
    if ($value === 'warning') return \disk_free_space($directory.DIRECTORY_SEPARATOR.'absent');
    return $value;
}

$check = new \ReflectionMethod(Files::class,'requireSpace');
$directory = realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'bkspace'.bin2hex(random_bytes(10));
mkdir($directory,0700);
$handler = static function (): never { throw new \LogicException('Unexpected warning'); };
set_error_handler($handler);
try {
    foreach ([
        [['warning',false,16777217],null],
        [[false,false,false,false],'files'],
        [[0],'disk'],
        [[false,16777216],'disk'],
        [['removed'],'files'],
    ] as [$responses,$expected]) {
        $error = null;
        try {
            $check->invoke(null,$directory,1);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        $previous = set_error_handler($handler);
        restore_error_handler();
        if ($error !== $expected || $responses || $handler !== $previous) throw new \LogicException('Space check');
    }
    echo "PASS transient statvfs, permanent failure, low space, removed parent, handler restored\n";
} finally {
    restore_error_handler();
    if (is_dir($directory)) rmdir($directory);
}
