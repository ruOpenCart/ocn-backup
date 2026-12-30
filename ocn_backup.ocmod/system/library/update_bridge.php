<?php
declare(strict_types=1);
namespace OcnBackup;

// Implemented by a trusted installer outside the package being replaced.
// It owns the durable rollback directory, installer registration and recovery after power loss.
interface IndependentInstaller {
    public function installed(): string;
    public function preserve(string $expected): string;
    public function install(string $zip,string $sha256,string $target): void;
    public function rollback(string $receipt): void;
}

final class UpdateBridge {
    public static function apply(Engine $engine, IndependentInstaller $installer, string $zip, string $hash,
        string $from, string $to, string $point, string $digest): void {
        if (!stream_is_local($zip) || !is_file($zip) || is_link($zip)
            || !preg_match('/^\d+\.\d+\.\d+$/D',$to) || !version_compare($to,$from,'>')
            || !hash_equals($hash,hash_file('sha256',$zip))) throw new \RuntimeException('package');
        $archive=new \ZipArchive();
        if ($archive->open($zip,\ZipArchive::CHECKCONS)!==true) throw new \RuntimeException('zip');
        try {
            $raw=$archive->getFromName('install.json',65537);
            if (!$raw || strlen($raw)>65536) throw new \RuntimeException('manifest');
            $meta=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            if (($meta['code']??'')!=='ocn_backup' || ($meta['version']??'')!==$to
                || !in_array($from,$meta['ocn_schema']['from']??[],true)) throw new \RuntimeException('version');
        } finally { $archive->close(); }
        $engine->whileIdle(static function () use ($engine,$installer,$from,$to,$zip,$hash,$point,$digest) {
            if ($installer->installed()!==$from) throw new \RuntimeException('changed');
            $engine->assertTestedPoint($point,$digest);
            $receipt=$installer->preserve($from);
            if ($receipt==='') throw new \RuntimeException('rollback');
            try {
                $installer->install($zip,$hash,$to);
                if ($installer->installed()!==$to) throw new \RuntimeException('registry');
                $engine->assertTestedPoint($point,$digest);
            } catch (\Throwable $e) {
                $installer->rollback($receipt);
                if ($installer->installed()!==$from) throw new \RuntimeException('rollback');
                throw $e;
            }
        });
    }
}
