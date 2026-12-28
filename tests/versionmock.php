<?php
declare(strict_types=1);

// Only the embedded Kit sees the transport fixture. The package still parses
// the catalog, verifies the digest and installs the archive on the isolated shop.
namespace Opencart\System\Library\Extension\OcnBackup\Kit;

if (getenv('OCN_VERSION_TEST') !== 'isolated' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(1);
// shop.sh enables the guard only after installing OpenCart and the test theme.
if (is_file('/usr/local/etc/php/conf.d/backup-guard.ini')) require '/opt/guard.php';

function curl_init(string $url): object {
    return (object)['url'=>$url];
}
function curl_setopt_array(object $handle, array $options): bool {
    $handle->writer = $options[CURLOPT_WRITEFUNCTION];
    return true;
}
function curl_exec(object $handle): bool {
    $archive = '/tmp/fixture.zip';
    $bytes = match ($handle->url) {
        'https://api.github.com/repos/ruOpenCart/ocn-backup/releases?per_page=100' =>
            json_encode([['tag_name'=>'v1.5.0-alpha.1','draft'=>false,'prerelease'=>true,
                'assets'=>[['name'=>'ocn_backup.ocmod.zip','state'=>'uploaded','digest'=>'sha256:'.hash_file('sha256',$archive)]]]], JSON_THROW_ON_ERROR),
        'https://github.com/ruOpenCart/ocn-backup/releases/download/v1.5.0-alpha.1/ocn_backup.ocmod.zip' => file_get_contents($archive),
        default => throw new \LogicException('Unexpected release request')
    };
    file_put_contents('/tmp/release-requests',str_starts_with($handle->url,'https://api.')?'C':'D',FILE_APPEND | LOCK_EX);
    return ($handle->writer)($handle,$bytes) === strlen($bytes);
}
function curl_getinfo(object $handle, int $option): int {
    if ($option !== CURLINFO_HTTP_CODE) throw new \LogicException('Unexpected option');
    return 200;
}
