<?php
declare(strict_types=1);

namespace OcnBackup;

/** No listeners during creation. The optional server is a separate foreground CLI command. */
final class TransferSandbox {
    private const DISABLED = 'mail,mb_send_mail,exec,shell_exec,system,passthru,popen,proc_open,pcntl_exec,dl,putenv,'
        .'curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,stream_socket_server,socket_create,socket_connect';

    private static function php(string $root): array {
        TransferClone::isolated();
        Transfer::check(!str_contains($root, ':') && !str_contains($root, "\n") && realpath($root) === $root, 'target');
        return [PHP_BINARY, '-d','auto_prepend_file=', '-d','auto_append_file=', '-d','display_errors=0', '-d','log_errors=0',
            '-d','allow_url_fopen=0','-d','allow_url_include=0','-d','sendmail_path=/bin/false','-d','opcache.enable_cli=0',
            '-d','disable_functions='.self::DISABLED.','.ini_get('disable_functions'), '-d',"open_basedir=$root:/sys/class/net:/sys/devices/virtual/net"];
    }

    public static function wrap(string $root, string $name): void {
        $path = $name === 'admin' ? 'web/admin/index.php' : 'web/index.php';
        $guard = <<<'PHP'
<?php
if (!defined('OCN_LOCAL_CLONE') || (!defined('OCN_CLONE_CHECK') && !is_file(OCN_LOCAL_CLONE.'/.ready'))
    || !in_array(PHP_SAPI, ['cli','cli-server'],true) || !is_dir('/sys/class/net/lo')
    || function_exists('mail') || function_exists('proc_open') || function_exists('curl_exec') || ini_get('allow_url_fopen')
    || getenv('OCN_TRANSFER_PASSWORD') !== false || getenv('OCN_BACKUP_DIR') !== false
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || preg_match('~(?:api|cron|payment|webhook|mail|marketplace|installer|upload|extension/ocn_)~i', $_GET['route'] ?? '')) {
    http_response_code(403);
    exit;
}
foreach (array_diff(scandir('/sys/class/net'), ['.','..','lo','bonding_masters']) as $interface) {
    if (!in_array($interface, ['erspan0','gre0','gretap0','ip6_vti0','ip6gre0','ip6tnl0','ip_vti0','sit0','tunl0'], true)
        || intval(trim(file_get_contents("/sys/class/net/$interface/flags")), 0) & 1) exit;
}
header("Content-Security-Policy: default-src 'self' data: 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");
ob_start();
require OCN_LOCAL_CLONE.'/storage/launch/__ENTRY__';
echo preg_replace('~<body[^>]*>~i', '$0<strong>OCN TEST</strong>', ob_get_clean(), 1);
PHP;
        self::write("$root/$path", str_replace('__ENTRY__',$path,$guard));
    }

    private static function write(string $file, string $data): void {
        $out = fopen($file,'xb');
        try {
            Transfer::check(chmod($file,0600) && fwrite($out,$data) === strlen($data) && fsync($out), 'disk');
        } finally {
            fclose($out);
        }
    }

    public static function smoke(string $root, string $url, string $variant, bool $search = false): void {
        $probe = <<<'PHP'
define('OCN_CLONE_CHECK', true);
define('OCN_LOCAL_CLONE', getenv('CLONE_ROOT'));
$admin = getenv('CLONE_APP') === 'admin';
$url = parse_url(getenv('CLONE_URL'));
$script = $url['path'].($admin?'admin/':'').'index.php';
$_SERVER = ['HTTP_HOST'=>'127.0.0.1'.(isset($url['port'])?':'.$url['port']:''), 'SERVER_NAME'=>'127.0.0.1',
    'SERVER_PORT'=>(string)($url['port'] ?? 80), 'HTTPS'=>'off', 'SERVER_PROTOCOL'=>'HTTP/1.1',
    'REMOTE_ADDR'=>'127.0.0.1', 'HTTP_USER_AGENT'=>'OCN Test', 'REQUEST_METHOD'=>'GET',
    'DOCUMENT_ROOT'=>getcwd(), 'PHP_SELF'=>$script,'SCRIPT_FILENAME'=>getcwd().'/index.php',
    'SCRIPT_NAME'=>$script, 'REQUEST_URI'=>$script,'QUERY_STRING'=>'','REQUEST_TIME'=>time()];
$search = getenv('CLONE_APP') === 'search';
if ($search) {
    $_GET = ['route'=>'product/search', 'search'=>'Test'];
    $_SERVER['QUERY_STRING'] = 'route=product/search&search=Test';
    $_SERVER['REQUEST_URI'] .= '?'.$_SERVER['QUERY_STRING'];
}
ob_start();
require getcwd().'/index.php';
$html = ob_get_clean();
if (defined('VERSION') && VERSION === '4.1.0.4' && in_array(http_response_code(), [false,200],true)
    && str_contains($html,'<strong>OCN TEST</strong>') && str_contains($html,'</html>')
    && ($search ? preg_match('~Test [1-9][0-9]*~',$html) === 1 : ($admin ? str_contains($html,'name="username"') && str_contains($html,'name="password"')
        : str_contains($html,'common-home')
            && (str_contains($html,'extension/ocn_theme_ai_simple/') === (getenv('CLONE_VARIANT') !== 'stock'))))) {
    echo 'OK';
}
PHP;
        foreach (($search ? ['catalog','admin','search'] : ['catalog','admin']) as $app) {
            $dir = "$root/web".($app === 'admin' ? '/admin' : '');
            $child = proc_open([...self::php($root),'-r',$probe],
                [['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes,$dir,
                ['CLONE_ROOT'=>$root,'CLONE_URL'=>$url,'CLONE_APP'=>$app,'CLONE_VARIANT'=>$variant]);
            try {
                stream_set_blocking($pipes[1],false);
                $timeout = time()+30;
                while (($status=proc_get_status($child))['running']) {
                    if (time() > $timeout) {
                        proc_terminate($child,9);
                        throw new TransferFailure('timeout');
                    }
                    usleep(20000);
                }
                Transfer::check($status['exitcode'] === 0 && stream_get_contents($pipes[1],3) === 'OK', 'clone_'.$app);
            } finally {
                fclose($pipes[1]);
                proc_close($child);
            }
        }
    }

    public static function publish(string $root, string $url): void {
        $router = <<<'PHP'
<?php
if (PHP_SAPI !== 'cli-server') exit;
define('OCN_LOCAL_CLONE', dirname(__DIR__,2));
if (!is_file(OCN_LOCAL_CLONE.'/.ready') || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:'.$_SERVER['SERVER_PORT']) {
    http_response_code(403);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if (in_array($path, ['/','/index.php','/admin/','/admin/index.php'],true)) {
    $admin = str_starts_with($path,'/admin/');
    chdir(OCN_LOCAL_CLONE.'/web'.($admin?'/admin':''));
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $admin?'/admin/index.php':'/index.php';
    $_SERVER['SCRIPT_FILENAME'] = getcwd().'/index.php';
    require getcwd().'/index.php';
    exit;
}
if (is_string($path) && preg_match('~^/[a-zA-Z0-9/_-][a-zA-Z0-9/_.-]*\.(?:css|js|png|gif|jpe?g|webp|ico|svg|woff2?|ttf)$~iD',$path)
    && !str_contains($path,'..') && realpath(OCN_LOCAL_CLONE.'/web'.$path) === OCN_LOCAL_CLONE.'/web'.$path) return false;
http_response_code(404);
PHP;
        self::write("$root/storage/launch/router.php", $router);
        self::write("$root/.ready.tmp",$url);
        Transfer::check(rename("$root/.ready.tmp","$root/.ready"),'disk');
    }

    public static function validUrl(string $url): bool {
        return preg_match('~^http://127\.0\.0\.1:([1-9][0-9]{3,4})/$~D',$url,$parts) === 1
            && (int)$parts[1] >= 1024 && (int)$parts[1] <= 65535 && !in_array((int)$parts[1],[4360,...range(4382,4390)],true);
    }

    public static function serve(string $root): int {
        Transfer::check(PHP_SAPI === 'cli' && $root !== '' && realpath($root)===$root && (fileperms($root)&0777)===0700
            && Snapshot::regularFile("$root/.ready") && Snapshot::regularFile("$root/storage/launch/router.php"), 'target');
        $url = file_get_contents("$root/.ready");
        Transfer::check(self::validUrl($url), 'port');
        $child = proc_open([...self::php($root),'-S','127.0.0.1:'.parse_url($url,PHP_URL_PORT),'-t',"$root/web","$root/storage/launch/router.php"],
            [['file','/dev/null','r'],['file','/dev/null','w'],['file','/dev/null','w']],$pipes,"$root/web",['OCN_LOCAL_TEST'=>'1']);
        try {
            while (($status=proc_get_status($child))['running']) {
                TransferClone::isolated();
                if (!Snapshot::regularFile("$root/.ready")) return 0;
                usleep(500000);
            }
            return $status['exitcode'];
        } finally {
            if (proc_get_status($child)['running']) proc_terminate($child);
            proc_close($child);
        }
    }
}
