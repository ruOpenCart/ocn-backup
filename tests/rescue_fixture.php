<?php
declare(strict_types=1);

// Changes only the disposable original installation, never a trial deployment.
if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['seed', 'break', 'active', 'rolledback'], true)
    || getenv('OCN_WEBROOT') !== '/srv/initial/web' || getenv('OCN_DB_HOST') !== 'db'
    || !is_file('/srv/initial/web/config.php')) {
    exit(1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if (in_array($argv[1], ['active', 'rolledback'], true)) {
    $vault = getenv('OCN_BACKUP_DIR');
    $read = static fn(string $path) => json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
    $journal = $read("$vault/.rescue.json");
    $writer = $read('/opt/backup/install.json')['version'];
    $checkpoint = $read("$vault/{$journal['checkpointId']}/manifest.json");
    if ($checkpoint['package'] !== $writer || $checkpoint['id'] === $journal['id']) {
        throw new RuntimeException('Checkpoint must identify the current writer');
    }
    echo "PASS original {$journal['version']}, checkpoint $writer\n";
    $active = $argv[1] === 'active';
    require '/srv/current/web/config.php';
    $db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
    $orders = $db->query('SELECT GROUP_CONCAT(order_id ORDER BY order_id) FROM oc_order WHERE order_id IN (401,402)')->fetch_row()[0];
    $columns = $db->query("SHOW COLUMNS FROM oc_product LIKE 'fixture_change'")->num_rows;
    $store = file_get_contents('http://shop/');
    if (!$store || !str_contains($store, '</html>') ||
        (getenv('RESCUE_CASE') === 'ai' && !str_contains($store, 'extension/ocn_theme_ai_simple/'))) {
        throw new RuntimeException('Unexpected storefront');
    }
    $body = file_get_contents('http://shop/admin/', false, stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>15]]));
    if (DB_DATABASE !== ($active ? 'probe' : 'opencart') || $orders !== ($active ? '401' : '401,402')
        || $columns !== ($active ? 0 : 1)
        || file_get_contents('/srv/current/storage/upload/audit.txt') !== ($active ? 'order-401' : 'order-402')
        || !str_contains($http_response_header[0], $active ? ' 200 ' : ' 503 ')
        || !str_contains((string)$body, $active ? 'login_token' : 'offline')) {
        throw new RuntimeException('Unexpected deployment state');
    }
    echo "PASS {$argv[1]} PHP " . PHP_VERSION . " SQL {$db->server_info} orders $orders schema, storage, admin HTTP\n";
    exit;
}
$db = new mysqli('db', 'root', getenv('OCN_DB_PASSWORD'), 'opencart');
$db->set_charset('utf8mb4');
$db->query("SET SESSION sql_mode = ''");
$seed = $argv[1] === 'seed';
if ($seed) {
    $db->query('CREATE DATABASE probe CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pass = $db->real_escape_string(getenv('OCN_RESTORE_PASSWORD'));
    $db->query("CREATE USER 'trial'@'%' IDENTIFIED BY '$pass'");
    $db->query("GRANT ALL PRIVILEGES ON probe.* TO 'trial'@'%'");
} elseif (realpath('/srv/current') !== '/srv/initial') {
    throw new RuntimeException('The source is no longer active');
}

$id = $seed ? 401 : 402;
$db->begin_transaction();
$db->query("INSERT INTO oc_order SET order_id=$id, order_status_id=1, store_name='Fixture',
    store_url='http://shop/', firstname='Test', lastname='Order', email='order@example.test',
    currency_id=1, currency_code='USD', currency_value=1, total=10, language_id=1,
    language_code='en-gb', date_added=NOW(), date_modified=NOW()");
$db->query("INSERT INTO oc_order_product SET order_id=$id, product_id=40,
    name='Synthetic product', model='TEST', price=10, quantity=1, total=10");
$db->commit();
if (file_put_contents('/srv/initial/storage/upload/audit.txt', "order-$id") === false) {
    throw new RuntimeException('Could not write order marker');
}
if (!$seed && file_put_contents('/srv/initial/web/admin/index.php', '<?php http_response_code(503); exit("offline");') === false) {
    throw new RuntimeException('Could not disable the synthetic admin');
}
if (!$seed) {
    $db->query("ALTER TABLE oc_product ADD COLUMN fixture_change INT NULL");
}
echo "Fixture order $id ready\n";
