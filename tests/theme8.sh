#!/bin/bash
# Only for the fresh stock shop fixture, before Apache and the backup guard.
set -euo pipefail
[[ -f admin/config.php && ! -e extension/ocn_theme_ai_simple ]]
php -S 127.0.0.1:8776 >/dev/null 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true' EXIT
php <<'PHP'
<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('db', 'root', getenv('TEST_PASSWORD'), 'opencart');
$db->set_charset('utf8mb4');
$zip = new ZipArchive();
if ($zip->open('/tmp/theme8.zip') !== true) {
    throw new RuntimeException('Missing AI Simple fixture');
}
$manifest = json_decode($zip->getFromName('install.json'), true, 512, JSON_THROW_ON_ERROR);
if ($manifest['code'] !== 'ocn_theme_ai_simple' || !$zip->extractTo('extension/ocn_theme_ai_simple')) {
    throw new RuntimeException('Invalid AI Simple fixture');
}
$zip->close();
$query = $db->prepare("INSERT INTO oc_extension_install
    (extension_id, extension_download_id, name, description, code, version, author, link, status, date_added)
    VALUES (0, 0, ?, ?, ?, ?, ?, ?, 1, NOW())");
$query->bind_param('ssssss', $manifest['name'], $manifest['description'], $manifest['code'],
    $manifest['version'], $manifest['author'], $manifest['link']);
$query->execute();

// Install through the OpenCart controller so its startup and admin events are registered.
$deadline = microtime(true) + 10;
while (!($socket = @fsockopen('127.0.0.1', 8776, $errno, $message, 1))) {
    if (microtime(true) >= $deadline) throw new RuntimeException('Theme fixture server did not start');
    usleep(50000);
}
fclose($socket);
$curl = curl_init();
curl_setopt_array($curl, [
    CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true,
    CURLOPT_USERAGENT => 'OCN acceptance', CURLOPT_TIMEOUT => 30
]);
function fetch(string $path, array $post = []): string {
    global $curl;
    curl_setopt($curl, CURLOPT_URL, 'http://127.0.0.1:8776/' . $path);
    if ($post) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    } else {
        curl_setopt($curl, CURLOPT_HTTPGET, true);
    }
    $body = curl_exec($curl);
    if ($body === false || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
        throw new RuntimeException('Theme fixture HTTP ' . curl_getinfo($curl, CURLINFO_HTTP_CODE) . ', curl ' . curl_errno($curl));
    }
    return $body;
}
$route = 'admin/index.php?route=';
if (!preg_match('/login_token=([a-zA-Z0-9]+)/', fetch($route . 'common/login'), $login)) {
    throw new RuntimeException('Missing login form');
}
$body = fetch($route . 'common/login.login&login_token=' . $login[1],
    ['username' => 'admin', 'password' => getenv('TEST_PASSWORD')]);
if (!preg_match('/user_token=([a-zA-Z0-9]+)/', $body, $user)) {
    throw new RuntimeException('Admin login failed');
}
$result = fetch($route . 'extension/theme.install&extension=ocn_theme_ai_simple&code=ai_simple&user_token=' . $user[1]);
if (empty(json_decode($result, true)['success'])) {
    throw new RuntimeException('Theme installation failed');
}
$db->query("DELETE FROM oc_setting WHERE store_id=0 AND `key` IN ('config_theme','theme_ai_simple_status')");
$db->query("INSERT INTO oc_setting (store_id, code, `key`, value, serialized) VALUES
    (0,'config','config_theme','ai_simple',0),(0,'theme_ai_simple','theme_ai_simple_status','1',0)");
if (!str_contains(fetch('index.php'), 'extension/ocn_theme_ai_simple/')) {
    throw new RuntimeException('Theme not active on storefront');
}
echo 'AI Simple ', $manifest['version'], ' active', PHP_EOL;
PHP
