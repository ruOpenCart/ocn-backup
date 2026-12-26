<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || !is_file('/core.tar') || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(1);
require '/ocn_backup.ocmod/system/library/history.php';
$history = new OcnBackup\History(getcwd(),getcwd().'/admin',getenv('OCN_BACKUP_DIR'));
$dir = 'catalog/view/template/history_sample';
$path = "$dir/shipping.twig";
function checkHistory(bool $ok, string $text): void {
    if (!$ok) throw new LogicException($text);
}
switch ($argv[1]) {
case 'seed':
    mkdir($dir,0700);
    file_put_contents($path, "<section class=\"delivery\">\n  <h2>Доставка</h2>\n  <p>Срок доставки — 5 дней</p>\n  <p>Стоимость уточнит менеджер</p>\n</section>");
    file_put_contents("$dir/obsolete.twig","<p>Старая форма</p>");
    file_put_contents("$dir/hidden.js", "const apiKey = 'SYNTHETIC_HISTORY_SECRET';");
    file_put_contents('system/storage/upload/hidden.php','SYNTHETIC_HISTORY_SECRET');
    file_put_contents("$dir/hidden.twig","a\0SYNTHETIC_HISTORY_SECRET");
    break;
case 'change':
    file_put_contents($path, "<section class=\"delivery\">\n  <h2>Доставка</h2>\n  <p>Срок доставки — 2 дня</p>\n  <p>Бесплатно при заказе от 3 000 ₽</p>\n  <a href=\"/delivery\">Подробнее</a>\n</section>");
    unlink("$dir/obsolete.twig");
    file_put_contents("$dir/pickup.twig",'<button>Самовывоз</button>');
    file_put_contents("$dir/markup.twig",'<script>window.historyUnsafe = 1</script>');
    break;
case 'verify':
    $root = getenv('OCN_BACKUP_DIR').'/.history';
    $revs = $history->status()['revisions'];
    foreach ($revs as $item) {
        echo json_encode(array_intersect_key($item, array_flip(['timing','gitMs','files','skipped','bytes','gitBytes','added','modified','deleted']))), PHP_EOL;
        $map = json_decode(file_get_contents("$root/index/".$item['id'].'.json'),true);
        foreach ($map as $name=>$digest) {
            checkHistory(!str_starts_with(basename($name),'hidden.') && !str_contains($name,'/storage/') && !str_contains($name,'config.php'), 'Excluded path');
            $raw = file_get_contents("$root/objects/$digest");
            checkHistory(hash('sha256',$raw)===$digest && !str_contains($raw,'SYNTHETIC_HISTORY_SECRET') && !str_contains($raw,getenv('TEST_PASSWORD')), 'Leak');
        }
    }
    checkHistory(count($revs)===2 && $revs[0]['modified']===1 && $revs[0]['added']===2 && $revs[0]['deleted']===1,'Counters');
    $hash = hash_file('sha256',$path);
    $blob = "$root/objects/$hash";
    $old = file_get_contents($blob);
    try {
        file_put_contents($blob,'tamper');
        $rejected=false;
        try { $history->diff($revs[0]['id'],$revs[1]['id'],$path); } catch (RuntimeException) { $rejected=true; }
        checkHistory($rejected,'Digest');
    } finally {
        file_put_contents($blob,$old);
    }
    putenv('OCN_HISTORY_GIT=0');
    $rejected=false;
    try { $history->capture(true); } catch (RuntimeException) { $rejected=true; }
    checkHistory($rejected,'Git opt-in');
    putenv('OCN_GIT_BIN=/tools/missing');
    checkHistory(!$history->status()['gitAvailable'], 'Missing Git binary');
    $plain=$history->capture(false)['revisions'][0];
    checkHistory(!$plain['commit'] && $plain['modified']===0 && $plain['added']===0 && $plain['deleted']===0,'Plain snapshot');
    file_put_contents($path, str_repeat("длинная строка\n",500));
    $large=$history->capture(false)['revisions'][0];
    $diff=$history->diff($large['id'],$plain['id'],$path);
    checkHistory($diff['truncated'] && count($diff['lines'])<=400, 'Unbounded diff');
    $safe=$history->diff($revs[0]['id'],$revs[1]['id'],$path);
    checkHistory(!$safe['truncated'] && str_contains(json_encode($safe),'3 000'), 'Read from live tree');
    echo "PASS SHA only, disabled Git, secret exclusion, digest verification and identical files\n";
}
