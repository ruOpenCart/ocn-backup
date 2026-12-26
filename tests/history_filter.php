<?php
declare(strict_types=1);

use OcnBackup\HistoryFilter;

require __DIR__ . '/../ocn_backup.ocmod/system/library/history_filter.php';

function assertHistory(bool $valid, string $reason): void {
    if (!$valid) {
        throw new LogicException($reason);
    }
}

$web = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'ocn-history-' . bin2hex(random_bytes(8));
$admin = $web . DIRECTORY_SEPARATOR . 'back_office';
assertHistory(mkdir($web, 0700) && mkdir($admin, 0700), 'Cannot create isolated fixture');
try {
    $good = [
        'index.php' => '<?php echo "Store";',
        'cron.php' => '',
        'back_office/index.php' => '<?php echo "Admin";',
        'back_office/controller/item.php' => '<?php $token = $this->session->data["user_token"];',
        'catalog/language/ru-ru/shop.php' => '<?php $_["entry_api_key"] = "Ключ API"; $_["entry_password"] = "Пароль";',
        'catalog/view/template/module/a.twig' => '<p>{{ greeting }}</p>',
        'catalog/view/stylesheet/ocn.css' => '.ocn {color: #fff}',
        'extension/ocn_example/catalog/controller/module/demo.php' => '<?php $header = "Authorization: Bearer " . $token;',
        'extension/ocn_example/admin/view/javascript/service.js' => 'const message = "🛒";',
        'extension/ocn_example/system/library/info.php' => '<?php $args = ["api_key" => $value];',
        'system/library/mail/smtp.php' => '<?php $password = getenv("MAIL_PASSWORD");',
        'system/helper/limit.php' => str_repeat('a', 1048576)
    ];
    $forbidden = [
        'config.php', 'back_office/config.php', 'system/config/catalog.php', 'system/storage/logs/demo.php',
        'system/library/vendor/demo.php', 'catalog/controller/config-local.php', 'catalog/controller/.env.php',
        'catalog/controller/credentials.php', 'catalog/controller/hidden.sql.php', 'catalog/controller/db/demo.php',
        'catalog/controller/.git/HEAD.php', 'catalog/controller/media/demo.js', 'catalog/controller/tmp/test.php',
        'catalog/controller/unsafe file.php', 'catalog/controller/кот.php', 'catalog/controller/example.php.bak',
        'extension/demo/catalog/model/uploads/entry.php', 'extension/demo/system/storage/cache/a.php',
        'image/catalog/public.php', 'upload/source.js', 'admin/controller/unrelated.php',
        'catalog/view/test.sql', 'extension/foo/readme.md', 'catalog/controller/test.php.old.php'
    ];
    foreach ($good + array_fill_keys($forbidden, '<?php echo "unexpected";') as $name => $data) {
        if (!is_dir(dirname("$web/$name"))) {
            mkdir(dirname("$web/$name"), 0700, true);
        }
        file_put_contents("$web/$name", $data);
    }
    if (DIRECTORY_SEPARATOR === '/') {
        symlink("$web/config.php", "$web/catalog/controller/linked.php");
        symlink("$web/admin", "$web/catalog/controller/other");
        link("$web/config.php", "$web/catalog/controller/hard.php");
        assertHistory(HistoryFilter::read("$web/catalog/controller/linked.php") === null
            && HistoryFilter::read("$web/catalog/controller/hard.php") === null, 'Linked source accepted');
    }
    $inventory = iterator_to_array(HistoryFilter::paths($web, $admin));
    assertHistory(!array_diff_key($inventory, $good) && !array_diff_key($good, $inventory), 'Allowlist mismatch');
    foreach ($inventory as $path => $file) {
        assertHistory(HistoryFilter::read($file) === $good[$path], "Unexpected exclusion: $path");
    }
    $synthetic = bin2hex(random_bytes(8));
    $unsafe = [
        '<?php define("DB_PASSWORD", "sample");',
        '<?php $apiKey = "sample";',
        '<?php $config["client_secret"] = "sample";',
        '<?php define("PAYMENT_GATEWAY_API_KEY", "sample");',
        '<?php $gateway->setAccessToken("sample");',
        '<?php $headers = ["X-API-Key: sample"];',
        '<?php $x = ["refresh_token" => "sample"];',
        '<?php // Authorization: Bearer ' . $synthetic,
        '<?php // https://example.test/a?access_token=' . $synthetic,
        '<?php // https://user:sample@example.test/',
        'const data = {accessToken:"sample"};',
        '-----BEGIN RSA PRIVATE KEY-----',
        'AKIA' . strtoupper($synthetic),
        'ghp_' . $synthetic,
        'eyJhbGc.abc.abc',
        'const value="' . bin2hex(random_bytes(32)) . '";',
        "-- MySQL dump\n", "\x00text", "a\xff", "bad\x01", "a\u{202e}", str_repeat('x', 1048577)
    ];
    foreach ($unsafe as $i => $text) {
        file_put_contents($inventory['index.php'], $text);
        assertHistory(HistoryFilter::read($inventory['index.php']) === null, "Unsafe sample accepted: $i");
    }
    echo 'PASS source allowlist, text limits, ', count($unsafe), ' rejected samples', PHP_EOL;
} finally {
    $tree = new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            unlink($entry->getPathname());
        } else {
            rmdir($entry->getPathname());
        }
    }
    rmdir($web);
}
