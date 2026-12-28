<?php
declare(strict_types=1);

use OcnBackup\Files;

require (getenv('OCN_LARGE_TEST') === 'isolated' ? '/opt/backup' : __DIR__ . '/../ocn_backup.ocmod') . '/system/library/files.php';

function expect(bool $ok): void {
    if (!$ok) {
        throw new LogicException('Unexpected file snapshot result');
    }
}

function reject(callable $operation): void {
    try {
        $operation();
    } catch (RuntimeException $e) {
        return;
    }
    throw new LogicException('Expected rejection');
}

$base = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'ocn-files-' . bin2hex(random_bytes(8));
expect(mkdir($base, 0700));
try {
    foreach (['web/admin', 'web/system/storage', 'vault', 'restore', 'first', 'second'] as $dir) {
        expect(mkdir("$base/$dir", 0700, true));
    }
    $web = realpath("$base/web");
    $vault = realpath("$base/vault");
    $service = new Files($web, realpath("$web/system/storage"), realpath("$web/admin"), $vault);
    $items = [
        'index.php' => 'a', 'admin/config.php' => 'b', 'extension/foo/mod.php' => 'c',
        'system/library/cache/test.php' => '', 'system/library/session/test.php' => '',
        'catalog/view/example.twig' => 'd', 'catalog/language/ru-ru/module.php' => 'e',
        'system/storage/upload/data' => 'f', 'image/1.jpg' => 'g', 'system/storage/logs/list' => 'h',
        'system/storage/vendor/index' => 'i', 'image/sub/2.jpg' => 'j', 'image/3.jpg' => 'k',
        'image/cache/empty' => '-', 'system/storage/session/data' => '-', 'system/storage/backup/old' => '-'
    ];
    foreach ($items as $path => $data) {
        if (!is_dir(dirname("$web/$path"))) {
            mkdir(dirname("$web/$path"), 0700, true);
        }
        file_put_contents("$web/$path", $data);
    }
    $groups = ['core', 'configs', 'extensions', 'themes', 'languages', 'documents', 'images', 'logs'];
    $preview = $service->preview($groups);
    expect($preview['count'] === 13 && $preview['bytes'] === 11 && count($preview['groups']) === 8);
    $publish = function ($id, $parent = '') use ($service, $groups, $vault, $web) {
        mkdir("$vault/.$id", 0700);
        $files = $service->capture($id, $groups, $parent);
        $service->unchanged($id,$files);
        $check = fn() => $service->unchanged($id,$files);
        $leaf = "$web/image/sub/2.jpg";
        $mtime = filemtime($leaf);
        file_put_contents($leaf,'z');
        touch($leaf,$mtime);
        reject($check);
        unlink($leaf);
        reject($check);
        file_put_contents($leaf,'j');
        $added = "$web/image/new.jpg";
        file_put_contents($added,'j');
        reject($check);
        unlink($added);
        if (DIRECTORY_SEPARATOR === '/') {
            expect(symlink($leaf,$added));
            reject($check);
            unlink($added);
            expect(link($leaf,"$vault/alias"));
            reject($check);
            unlink("$vault/alias");
        }
        $index = "$vault/.$id/files.ndjson";
        $original = file_get_contents($index);
        file_put_contents($index,'!'.substr($original,1));
        reject($check);
        file_put_contents($index,$original);
        $check();
        file_put_contents("$vault/.$id/manifest.json", json_encode(compact('id', 'files'), JSON_THROW_ON_ERROR));
        $service->verify($id, $files, true);
        expect(rename("$vault/.$id", "$vault/$id"));
        return $files;
    };
    $one = str_repeat('1', 32);
    $two = str_repeat('2', 32);
    $three = str_repeat('3', 32);
    $a = $publish($one);
    file_put_contents("$web/image/1.jpg", 'x');
    reject(fn() => $service->unchanged($one,$a,false));
    unlink("$web/image/3.jpg");
    $b = $publish($two, $one);
    expect($b['deleted'] === 1 && $b['stored_bytes'] === 1);
    $records = iterator_to_array(Files::entries(realpath("$vault/$two"),$b,true));
    expect(array_key_exists('web/image/3.jpg',$records) && $records['web/image/3.jpg'] === null);
    $point = ['id'=>$two,'files'=>$b];
    $before = ['id'=>$one,'files'=>$a];
    $diff = $service->browse($point,$before,'',0);
    expect($diff['matched']===2 && $diff['counts']['changed']===1 && $diff['counts']['removed']===1);
    expect($service->browse($point,$point,'',0)['matched']===0);
    reject(fn()=>$service->openItem($point,hash('sha256','web/admin/config.php'),false));
    reject(fn()=>$service->openItem($point,'../admin/config.php',true));
    [$stream,$name]=$service->openItem($point,hash('sha256','web/image/sub/2.jpg'),false);
    expect(stream_get_contents($stream)==='j' && $name==='2.jpg');
    fclose($stream);
    echo "PASS file diff, restricted config, inherited image and traversal rejection\n";
    $c = $publish($three, $two);
    expect($c['stored_bytes'] === 0);
    $service->restore($one, $a, realpath("$base/first"));
    $service->restore($two, $b, realpath("$base/second"));
    expect(file_get_contents("$base/second/web/image/1.jpg") === 'x'
        && file_get_contents("$base/second/web/image/sub/2.jpg") === 'j'
        && !file_exists("$base/second/web/image/3.jpg"));
    $service->restore($three, $c, realpath("$base/restore"));
    expect(file_get_contents("$base/first/web/image/3.jpg") === 'k'
        && is_file("$base/restore/web/system/library/cache/test.php")
        && is_file("$base/restore/web/system/library/session/test.php")
        && is_dir("$base/restore/storage/session")
        && is_dir("$base/restore/web/image/cache")
        && file_get_contents("$base/restore/web/image/1.jpg") === 'x'
        && file_get_contents("$base/restore/web/image/sub/2.jpg") === 'j'
        && file_get_contents("$base/restore/storage/vendor/index") === 'i'
        && !file_exists("$base/restore/web/image/3.jpg"));
    reject(fn() => $service->restore($three, $c, realpath("$base/restore")));
    foreach (['web/../escape', '/etc/passwd', 'web/x\\y', 'web//x'] as $path) {
        $bad = $a;
        $bad['entries'] = iterator_to_array(Files::entries(realpath("$vault/$one"),$a));
        unset($bad['index']);
        $bad['deleted'] = [];
        $bad['entries'][$path] = $bad['entries']['web/index.php'];
        reject(fn() => $service->verify($one, $bad, false));
    }
    $bad = $c;
    $bad['parent'] = $three;
    reject(fn() => $service->verify($three, $bad, false));
    $index = "$vault/$two/files.ndjson";
    $original = file_get_contents($index);
    $lines = file($index);
    expect(!isset($b['entries']) && count($lines) === $b['count'] + 1);
    foreach ([substr($original,0,-1), $original.$lines[0], implode('', array_reverse($lines))] as $changed) {
        file_put_contents($index, $changed);
        reject(fn() => $service->verify($three,$c,false));
        $bad = $b;
        $bad['index']['sha256'] = hash('sha256',$changed);
        $bad['index']['bytes'] = strlen($changed);
        reject(fn() => $service->verify($two,$bad,false));
    }
    file_put_contents($index,$original);
    $service->verify($three,$c,false);
    // Reproduce an inline beta.2 parent and verify a new streaming child.
    $legacy = $a;
    $legacy['entries'] = iterator_to_array(Files::entries(realpath("$vault/$one"),$a));
    $legacy['deleted'] = [];
    unset($legacy['index']);
    $manifest = file_get_contents("$vault/$one/manifest.json");
    file_put_contents("$vault/$one/manifest.json", json_encode(['id'=>$one,'files'=>$legacy],JSON_THROW_ON_ERROR));
    $four = str_repeat('4',32);
    $d = $publish($four,$one);
    expect($d['deleted'] === 1 && $d['stored_bytes'] === 1);
    file_put_contents("$vault/$one/manifest.json",$manifest);
    echo "PASS NDJSON checksum, truncation, duplicate, order, legacy parent\n";
    if (DIRECTORY_SEPARATOR === '/') {
        expect(symlink("$base/restore", "$web/image/link"));
        reject(fn() => $service->preview($groups));
        unlink("$web/image/link");
        expect(link("$vault/$one/manifest.json", "$base/alias"));
        reject(fn() => $service->verify($three, $c, false));
        unlink("$base/alias");
        $service->verify($three, $c, false);
    }
    $retry = str_repeat('5',32);
    mkdir("$vault/.$retry",0700);
    $object = "$vault/.$retry/files/" . \OcnBackup\ImagePack::name();
    file_put_contents("$web/image/0.jpg", 'abcde');
    $service->capture($retry,['images']);
    foreach (['abc'=>3,'abX'=>0,'abcde'.str_repeat('?',500)=>5] as $prefix=>$expected) {
        file_put_contents($object,$prefix);
        unlink("$vault/.$retry/files.ndjson");
        $retryMeta = $service->capture($retry,['images'],'',function ($count,$bytes) use ($expected) {
            expect($count >= 2 && $bytes === $expected);
        });
        $service->verify($retry,$retryMeta,true);
    }
    echo "PASS partial, changed, stale image pack\n";
    file_put_contents("$vault/$one/files/" . \OcnBackup\ImagePack::name(), 'z');
    reject(fn() => $service->verify($three, $c, false));
    file_put_contents("$vault/$two/manifest.json", '{}');
    reject(fn() => $service->verify($three, $c, false));
    expect(rename("$vault/$three", "$vault/.$three"));
    $service->remove($three);
    expect(!is_dir("$vault/.$three/files") && is_file("$vault/.$three/manifest.json"));
    echo "PASS files, exclusions, second scan, chain, tombstone, recovery, paths, corruption, cleanup\n";
} finally {
    $iterator = new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($iterator, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            unlink($entry->getPathname());
        } else {
            rmdir($entry->getPathname());
        }
    }
    rmdir($base);
}
