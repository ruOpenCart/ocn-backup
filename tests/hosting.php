<?php
declare(strict_types=1);

// Only the external fixture provisions the database, configures Apache and reads metrics.
if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') === 'metrics') {
        $samples = file('/tmp/hosting-metrics', FILE_IGNORE_NEW_LINES);
        $max = [];
        foreach ($samples as $line) {
            [$action, $seconds, $peak] = explode(' ', $line);
            $max[$action] = [max($seconds, $max[$action][0] ?? 0), max($peak, $max[$action][1] ?? 0)];
        }
        foreach (['step','restore'] as $action) {
            if (!isset($max[$action]) || $max[$action][0]>=30 || $max[$action][1]>64*1048576) {
                throw new RuntimeException('Unexpected resource usage');
            }
            printf("PASS HTTP %s max %.2fs, PHP peak %.1f MiB\n",$action,$max[$action][0],$max[$action][1]/1048576);
        }
        exit;
    }
    if (getcwd() !== '/var/www/html' || !preg_match('/^[a-f0-9]{16}$/D',getenv('TEST_PASSWORD'))) exit(1);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
    if (($argv[1] ?? '') === 'restrict') {
        $db->query("REVOKE LOCK TABLES ON opencart.* FROM 'store'@'%'");
        exit;
    }
    if (($argv[1] ?? '') !== 'setup') exit(1);
    $pass = bin2hex(random_bytes(16));
    $db->query("CREATE USER 'store'@'%' IDENTIFIED BY '$pass'");
    $db->query("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, CREATE TEMPORARY TABLES, ALTER, INDEX, DROP, TRIGGER, LOCK TABLES ON opencart.* TO 'store'@'%'");
    foreach (['config.php', 'admin/config.php'] as $file) {
        $text = str_replace(["'root'", "'" . getenv('TEST_PASSWORD') . "'"], ["'store'", "'$pass'"], file_get_contents($file), $count);
        if ($count!==2 || file_put_contents($file,$text)!==strlen($text)) throw new RuntimeException('Config setup');
    }
    file_put_contents('/usr/local/etc/php/conf.d/zz-hosting.ini', <<<'INI'
auto_prepend_file=/opt/hosting.php
memory_limit=64M
max_execution_time=30
post_max_size=4M
upload_max_filesize=2M
disable_functions=exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec
INI);
    exit;
}

require '/opt/guard.php';
if (($_GET['route'] ?? '') === 'extension/ocn_backup/module/backup.api') {
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['step','restore'], true)) return;
    if (ini_get('memory_limit')!=='64M' || ini_get('max_execution_time')!=='30' ||
        function_exists('proc_open') || function_exists('exec') || function_exists('shell_exec')) {
        throw new RuntimeException('Hosting limits not applied');
    }
    register_shutdown_function(static function () use ($action) {
        if (http_response_code()===200 && defined('DB_USERNAME') && DB_USERNAME==='store') {
            $seconds = microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'];
            file_put_contents('/tmp/hosting-metrics', "$action $seconds ".memory_get_peak_usage(true)."\n", FILE_APPEND|LOCK_EX);
        }
    });
}
