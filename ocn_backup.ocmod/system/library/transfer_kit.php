<?php
declare(strict_types=1);

namespace OcnBackup;

use Opencart\System\Library\Extension\OcnBackup\Kit\Package;
use ZipArchive;

/** Copy only release CLI dependencies, never the installed extension or store. */
final class TransferKit {
    private const REQUIRED = [
        'install.json', 'system/backup.php', 'system/recover.php', 'system/guard.php',
        'system/library/engine.php','system/library/kit/package.php','system/library/cli/transfer.php',
        'system/library/transfer_kit.php','system/library/rescue_view.php','system/library/transfer_drill.php','system/library/cli/vault.php',
        'system/library/licenses/LICENSE','system/library/licenses/LICENSE.ru.txt','README.txt'
    ];

    public static function run(string $hash, bool $pack): array {
        $root = (string)getenv('OCN_RESCUE_DIR');
        $web = (string)getenv('OCN_WEBROOT');
        Transfer::check(PHP_OS_FAMILY === 'Linux' && preg_match('/^[a-f0-9]{64}$/D',$hash) === 1, 'kit_hash');
        Transfer::check(is_dir($root) && realpath($root) === $root && (fileperms($root) & 0777) === 0700
            && $root !== '/' && is_dir($web) && realpath($web) === $web, 'kit_dir');
        foreach ([$web,getenv('OCN_STORAGE'),getenv('OCN_BACKUP_DIR'),getenv('OCN_VAULT_KEYS'),
            getenv('OCN_VAULT_KIT'),getenv('OCN_VAULT_DIR'),getenv('OCN_CLOUD_DIR'),getenv('OCN_CLOUD_AUTH_DIR'),
            getenv('OCN_TRANSFER_DIR'),getenv('OCN_RECOVERY_KIT'),getenv('OCN_RESTORE_DIR'),getenv('OCN_PROBE_DIR')] as $path) {
            if (!$path) continue;
            $path = realpath($path);
            Transfer::check($path && !str_starts_with("$root/", "$path/") && !str_starts_with("$path/", "$root/"), 'kit_overlap');
        }
        $dir = fopen($root,'rb');
        try {
            Transfer::check(flock($dir, ($pack ? LOCK_EX : LOCK_SH) | LOCK_NB), 'busy');
            if ($pack) {
                Transfer::check(count(scandir($root)) === 2, 'kit_occupied');
                $hash = self::build($root, $hash);
            }
            return self::verify($root, $hash);
        } finally {
            fclose($dir);
        }
    }

    private static function allowed(string $path): bool {
        return in_array($path, self::REQUIRED, true)
            || preg_match('~^system/library/(?:(?:cli|kit)/)?[a-z][a-z0-9_]*\.php$~D', $path) === 1
                && basename($path) !== 'config.php'
            || $path === 'system/library/kit/kit.json';
    }

    private static function write(string $root, string $path, string $data): string {
        $parent = dirname("$root/$path");
        if (!is_dir($parent)) Transfer::check(mkdir($parent,0700,true), 'kit_folder');
        Transfer::check(realpath($parent) === $parent, 'kit_folder');
        $handle = fopen("$root/$path", 'xb');
        try {
            Transfer::check(fwrite($handle,$data) === strlen($data) && fsync($handle), 'disk');
        } finally {
            fclose($handle);
        }
        return hash('sha256',$data);
    }

    private static function build(string $root, string $expected): string {
        $source = (string)getenv('OCN_RESCUE_ZIP');
        Transfer::check(Snapshot::regularFile($source) && filesize($source) <= 33554432
            && hash_equals($expected, hash_file('sha256',$source)), 'kit_zip');
        $zip = new ZipArchive();
        Transfer::check($zip->open($source, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'kit_zip');
        $files = [];
        $size = 0;
        try {
            Transfer::check($zip->numFiles <= 1024, 'kit_zip');
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $path = $stat['name'];
                if (!self::allowed($path) || $path === 'README.txt') continue;
                $size += $stat['size'];
                Transfer::check(!isset($files[$path]) && $stat['size'] <= 4194304 && $size <= 16777216, 'kit_zip');
                $data = $zip->getFromIndex($i);
                Transfer::check(is_string($data) && strlen($data) === $stat['size'], 'kit_zip');
                $files[$path] = $data;
            }
        } finally {
            $zip->close();
        }
        $files['README.txt'] = self::guide();
        Transfer::check(!array_diff(self::REQUIRED,array_keys($files)) && hash_equals($expected,hash_file('sha256',$source))
            && $files['install.json'] === file_get_contents(Package::current()->root().'/install.json'), 'kit_release');
        Transfer::check(disk_free_space($root) > $size + 16777216,'disk');
        ksort($files);
        $manifest = '';
        foreach ($files as $path=>$data) $manifest .= self::write($root,$path,$data)."  $path\n";
        return self::write($root,'SHA256SUMS',$manifest);
    }

    private static function verify(string $root, string $hash): array {
        $sums = "$root/SHA256SUMS";
        Transfer::check(Snapshot::regularFile($sums) && filesize($sums) <= 262144
            && hash_equals($hash, hash_file('sha256',$sums)), 'kit_manifest');
        $pending = [];
        foreach (file($sums, FILE_IGNORE_NEW_LINES) as $line) {
            Transfer::check(preg_match('/^([0-9a-f]{64})  (.+)$/D',$line,$match) === 1
                && self::allowed($match[2]) && !isset($pending[$match[2]]), 'kit_entry');
            $pending[$match[2]] = $match[1];
        }
        $total = count($pending);
        Transfer::check(!array_diff(self::REQUIRED,array_keys($pending)), 'kit_incomplete');
        $pending['SHA256SUMS'] = $hash;
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $file) {
            $path = substr($file->getPathname(),strlen($root)+1);
            Transfer::check(!$file->isLink() && !($file->getPerms() & 0077), 'kit_permissions');
            if ($file->isDir()) {
                Transfer::check(in_array($path, ['system','system/library','system/library/cli','system/library/kit',
                    'system/library/licenses'], true), 'kit_directory');
                continue;
            }
            Transfer::check(isset($pending[$path]) && Snapshot::regularFile($file->getPathname())
                && hash_equals($pending[$path], hash_file('sha256',$file->getPathname())), 'kit_file');
            unset($pending[$path]);
        }
        $package = Package::load($root);
        Transfer::check(!$pending && $package->version() === Package::current()->version()
            && $package->code() === 'ocn_backup','kit_release');
        return ['state'=>'verified','package'=>$package->version(),'files'=>$total,'manifest_sha256'=>$hash];
    }

    private static function guide(): string {
        return Notice::text('ru')."\n".Notice::text('en')."\n\n".<<<'GUIDE'
OCN Backup · Linux CLI · OpenCart 4.1.0.4 · PHP 8.1+ mysqli, proc_open · install.json
Сначала сверьте SHA256SUMS с независимой квитанцией. Не запускайте PHP до сверки.
First compare SHA256SUMS with a separately stored receipt. Do not run PHP until verified.
  sha256sum SHA256SUMS
  sha256sum -c SHA256SUMS
Снимок, его ID и SHA-256 манифеста, ключи и пароли хранятся отдельно.
Keep the snapshot, ID, manifest SHA-256, keys and credentials separate.
Используйте отдельную машину без сети, пустую БД той же версии и закрытые каталоги.
Use an offline machine, a fresh database of the same version and private directories.
Создайте пустые каталоги для путей исходного магазина. Не нужны действующие конфиги.
Create empty placeholders for the old store layout. Live configuration is unnecessary.
Не записывайте файлы в комплект. Задайте OCN_WORK как путь к отдельному пустому закрытому каталогу.
Keep the kit read-only. Set OCN_WORK to a separate empty private working directory.
  KIT="$PWD"
  umask 077
  cd "${OCN_WORK:?Set OCN_WORK}" || exit 1
  mkdir -m 700 -p layout/admin layout/system/storage vault target
  export OCN_WEBROOT="$PWD/layout" OCN_BACKUP_DIR="$PWD/vault" OCN_TRANSFER_DIR="$PWD/target"
Укажите исходные OCN_DB_DATABASE, OCN_PREFIX и новые OCN_TRANSFER_HOST (localhost),
OCN_TRANSFER_DATABASE, OCN_TRANSFER_USER, OCN_TRANSFER_PASSWORD через закрытое окружение.
Provide the source database name and prefix, then new target credentials above via private
environment. Target grants only SELECT, INSERT, CREATE, UPDATE, DELETE, REFERENCES.
Поместите полную точку с родителями в vault. Для зашифрованной копии сначала расшифруйте её.
Place a complete point with parents in vault. For encrypted archives first use the separate
vault key and vault open procedure. Verify archive instructions kept offline with the key.
Графический мастер без запуска PHP магазина. Укажите OCN_RESCUE_ID и OCN_RESCUE_SHA256.
Offline wizard without executing store PHP. Set OCN_RESCUE_ID and OCN_RESCUE_SHA256.
  php "$KIT/system/recover.php" rescue
Откройте http://127.0.0.1:8797/ и введите разовый ключ. Либо используйте CLI ниже.
Open http://127.0.0.1:8797/ and enter the one-time key. Alternatively use the CLI below.
  php "$KIT/system/backup.php" transfer wizard
Выберите move, введите ID, SHA-256, URL. Проверьте план перед APPLY. Не меняйте DNS автоматически.
Choose move, enter ID, SHA-256 and URL. Review the plan before APPLY. No automatic DNS changes.
Непроверенный код не запускайте. При сбое повторяйте только на новой пустой цели.
Only restore trusted shop code. On failure always retry with a new empty target.
GUIDE;
    }
}
