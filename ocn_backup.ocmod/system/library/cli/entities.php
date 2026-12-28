<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
umask(0077);
require_once dirname(__DIR__) . '/notice.php';
require_once dirname(__DIR__) . '/entity.php';

$language = getenv('OCN_LANG') ?: 'ru';
fwrite(STDERR, \OcnBackup\Notice::text($language) . PHP_EOL);
fwrite(STDERR, (str_starts_with(strtolower($language), 'ru')
    ? 'Могут вернуться старые цены, остатки, данные покупателей и заказы. Остановите запись и сохраните отдельную копию БД и файлов.'
    : 'Old prices, stock, customer information and orders may return. Stop writers and keep a separate database and file backup.') . PHP_EOL);

try {
    if (!(($argc === 7 && $argv[1] === 'plan') || ($argc === 8 && $argv[1] === 'apply'))
        || !preg_match('/^[1-9][0-9]{0,9}$/D', $argv[6])) {
        throw new InvalidArgumentException();
    }
    $result = \OcnBackup\Entity::run($argv[2], $argv[3], $argv[4], $argv[5], (int)$argv[6],
        $argv[7] ?? null, (string)getenv('OCN_ENTITY_CONFIRM'));
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit($result['state'] === 'blocked' ? 2 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, "Entity import failed. Check arguments, permissions, schema and connection.\n");
    exit(1);
}
