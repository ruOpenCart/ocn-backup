<?php
declare(strict_types=1);

use OcnBackup\{Notice,Transfer,TransferFailure};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors','0');
ini_set('log_errors','0');
ini_set('zend.exception_ignore_args','1');
umask(0077);
set_error_handler(static function (): never { throw new RuntimeException('io'); });
require_once dirname(__DIR__).'/notice.php';
require_once dirname(__DIR__).'/transfer.php';
$lang = getenv('OCN_LANG') ?: 'ru';
$ru = str_starts_with($lang, 'ru');
$ask = static function (string $label): string {
    fwrite(STDERR, $label.' > ');
    $line = fgets(STDIN, 65537);
    if (!is_string($line)) throw new TransferFailure('input');
    return trim($line);
};
try {
    $action = $argv[1] ?? '';
    if (in_array($action, ['pack','check-kit'], true)) {
        require_once dirname(__DIR__).'/transfer_kit.php';
        fwrite(STDERR, Notice::text($lang).PHP_EOL);
        $pack = $action === 'pack';
        Transfer::check($pack ? (count($argv) === 4 && $argv[3] === '--tested') : count($argv) === 3, 'arguments');
        echo json_encode(\OcnBackup\TransferKit::run($argv[2], $pack), JSON_THROW_ON_ERROR), PHP_EOL;
        exit;
    }
    if ($action === 'drill' || $action === 'scheduled-drill') {
        fwrite(STDERR, Notice::text($lang).PHP_EOL);
        Transfer::check(count($argv) === 3 && $argv[2] === '--tested', 'confirmation');
        $request = json_decode(stream_get_contents(STDIN,1048577), true, 8, JSON_THROW_ON_ERROR);
        Transfer::check(is_array($request) && feof(STDIN), 'input');
        require_once dirname(__DIR__).'/monitor.php';
        $transfer = new Transfer();
        $result = $action === 'drill' ? $transfer->drill($request)
            : \OcnBackup\Monitor::scheduled($transfer,$request,(int)filter_var(getenv('OCN_DRILL_HOURS') === false ? 168 : getenv('OCN_DRILL_HOURS'), FILTER_VALIDATE_INT));
        echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
        exit;
    }
    if ($action === 'serve') {
        fwrite(STDERR, Notice::text($lang).PHP_EOL);
        exit(\OcnBackup\TransferSandbox::serve((string)getenv('OCN_TRANSFER_DIR')));
    }
    Transfer::check(in_array($action, ['plan','apply','wizard'], true), 'action');
    $transfer = new Transfer();
    fwrite(STDERR, Notice::text($lang).PHP_EOL);
    if ($action === 'wizard') {
        $mode = $ask('select / move / clone');
        $request = ['mode'=>$mode, 'id'=>$ask('ID'), 'sha256'=>$ask('SHA-256')];
        if ($mode === 'select') {
            $request['tables'] = json_decode($ask($ru ? 'Таблицы (JSON)' : 'Tables (JSON)'), true, 4, JSON_THROW_ON_ERROR);
            $request['files'] = json_decode($ask($ru ? 'Пути (JSON)' : 'Paths (JSON)'), true, 4, JSON_THROW_ON_ERROR);
        } else $request['url'] = $ask('URL');
        $plan = $transfer->run($request, false);
        fwrite(STDERR, json_encode($plan, JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL);
        Transfer::check($plan['ready'] && $ask($ru
            ? 'Проверили на тестовом магазине, сохранили отдельную копию, понимаете риски и подтверждаете состав? Введите APPLY'
            : 'Tested, saved an independent copy, understood risks and reviewed scope? Enter APPLY') === 'APPLY', 'cancelled');
        $request += ['confirm'=>$plan['confirm'],'tested'=>true];
    } else {
        $request = json_decode(stream_get_contents(STDIN, 1048577), true, 8, JSON_THROW_ON_ERROR);
        Transfer::check(is_array($request) && feof(STDIN), 'input');
    }
    echo json_encode($transfer->run($request, $action !== 'plan'), JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), PHP_EOL;
} catch (Throwable $e) {
    $code = $e instanceof TransferFailure ? $e->getMessage() : ($e instanceof mysqli_sql_exception ? 'database' : 'failed');
    fwrite(STDERR, json_encode(['error'=>$code], JSON_THROW_ON_ERROR).PHP_EOL);
    exit(1);
}
