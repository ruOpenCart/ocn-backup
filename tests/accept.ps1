param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',[string]$Php='8.1.34',[ValidateSet('mariadb','mysql')][string]$Engine='mariadb',[switch]$RemovePackage,[switch]$CurrentRE2,[switch]$Entity150,[switch]$Beta150,[switch]$Safety160,[switch]$Fields160,[switch]$Extra160,[switch]$File160,[switch]$Chain160,[switch]$S3160,[switch]$Sftp160,[switch]$Ready160)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:ACCEPT_DB=if($Engine -eq 'mysql'){'mysql:8.4'}else{'mariadb:11.4'}
$env:ACCEPT_PHP=$Php
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:ACCEPT_RUN="$Variant-$Engine-$Php"
if ($CurrentRE2 -and $Variant -eq 're2') {
    $env:ACCEPT_CORE='center5re2'
    $env:ACCEPT_RUN="re2local-$Engine-$Php"
}
$env:TEST_PASSWORD = [guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES = (Resolve-Path ../../theme/build/qa/node_modules).Path
$p = 'bkaccept' + [guid]::NewGuid().ToString('N').Substring(0,10)
if ($Fields160 -or $Extra160 -or $File160 -or $Chain160 -or $S3160 -or $Sftp160 -or $Ready160) { $Safety160=$true }
if ($Safety160) {
    $p=$env:OCN_PROJECT
    if ($p -notmatch '^ocn-backup-214\d\d-[a-f0-9]{8}$') {throw 'Use docker/ports.php backup temp vanilla'}
    $env:ACCEPT_RUN="safety160-$Variant-$Engine"
    $env:OCN_TEST_PACKAGE=(Resolve-Path screens/1.7.0-alpha.1/ocn_backup.ocmod.zip).Path
    $Beta150=$true
}
$dc = @('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml')
if ($Sftp160) {
    # Compose interpolates the entire source of the extended OpenSSH service.
    $env:TEST_S3_SECRET=[guid]::NewGuid().ToString('N')
    $dc+=@('-f','sftp160.yaml')
    $env:ACCEPT_RUN="sftp160-$Variant-$Engine"
}
function Invoke-AcceptCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed $env:ACCEPT_RUN ($LASTEXITCODE)" }
}
try {
    Write-Output $env:ACCEPT_RUN
    Invoke-AcceptCompose up -d --pull never --wait shop
    if ($env:OCN_MONITOR_TEST -eq 'disposable') {
        Invoke-AcceptCompose exec -T --user www-data shop php -r '$dir="/var/www/vault/monitor"; mkdir($dir,0700);foreach(["North"=>0,"South"=>90000,"West"=>0] as $name=>$lag){$t=time()-$lag;file_put_contents("$dir/$name.json",json_encode(["at"=>$t,"backup"=>$t-1800,"tested"=>$t-600,"startup"=>"passed","free"=>16500000000,"failed"=>$name==="West"]));}'
    }
    if ($Beta150) {
        $first=if($Safety160){'safety-first'}else{'beta-first'}
        Invoke-AcceptCompose run --rm --no-deps -e OCN_BETA_QUICK browser node shop.cjs $first
        Invoke-AcceptCompose exec -T --user www-data shop php /opt/audit.php
        Invoke-AcceptCompose exec -T shop php /tests/betastore.php maintenance
        if (!$Chain160 -and !$S3160 -and !$Sftp160 -and !$Ready160) { Invoke-AcceptCompose exec -d --user www-data shop sh -ec 'export OCN_WEBROOT=/var/www/html OCN_CORE_VERSION=4.1.0.4 OCN_DB_HOST=db OCN_DB_USER=root OCN_DB_PASSWORD="$TEST_PASSWORD"; while sleep 1; do if grep -q "pending" /var/www/vault/job.json; then php extension/ocn_backup/system/backup.php worker opencart oc_ >/dev/null || true; fi; done' }
        if ($Ready160) {
            Invoke-AcceptCompose cp ready160.php shop:/tests/ready160.php
            Invoke-AcceptCompose exec -T --user www-data shop php /tests/ready160.php passed
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs ready160 passed
            Invoke-AcceptCompose exec -T --user www-data shop php /tests/ready160.php failed
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs ready160 failed
        } elseif ($Sftp160) {
            Invoke-AcceptCompose cp sftp160.php shop:/tests/sftp160.php
            Invoke-AcceptCompose exec -T --user www-data shop php /tests/sftp160.php setup
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs sftp160 denied
            Invoke-AcceptCompose exec -T --user www-data shop php /tests/sftp160.php transfer
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs sftp160 passed
        } elseif ($S3160) {
            Invoke-AcceptCompose cp s3160.php shop:/tests/s3160.php
            Invoke-AcceptCompose cp vault_mock.php shop:/tests/vault_mock.php
            Invoke-AcceptCompose exec -T --user www-data shop php /tests/s3160.php
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs s3160
        } elseif ($Chain160) {
            Invoke-AcceptCompose cp chain160.php shop:/tests/chain160.php
            Invoke-AcceptCompose exec -T --user www-data shop php /tests/chain160.php
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs chain160
        } elseif ($File160) {
            Invoke-AcceptCompose cp file160.php shop:/tests/file160.php
            Invoke-AcceptCompose exec -T --user www-data shop php /tests/file160.php setup
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs file160
            Invoke-AcceptCompose exec -T --user www-data shop php /tests/file160.php verify
        } elseif ($Extra160) {
            Invoke-AcceptCompose cp extra160.php shop:/tests/extra160.php
            Invoke-AcceptCompose exec -T shop php /tests/extra160.php setup
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs extra
            Invoke-AcceptCompose exec -T shop php /tests/extra160.php verify
        } elseif ($Fields160) {
            Invoke-AcceptCompose cp extra160.php shop:/tests/extra160.php
            Invoke-AcceptCompose exec -T shop php /tests/extra160.php setup
            Invoke-AcceptCompose cp fields160.php shop:/tests/fields160.php
            Invoke-AcceptCompose exec -T shop php /tests/fields160.php setup
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs fields
            Invoke-AcceptCompose exec -T shop php /tests/fields160.php verify
        } else {
            Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs beta-apply
            Invoke-AcceptCompose exec -T shop php /tests/betastore.php check
        }
    } else {
        Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs
    }
    if (!$Beta150) { Invoke-AcceptCompose exec -T --user www-data shop php /opt/audit.php }
    if ($Entity150) {
        Get-Content -Raw entity_store150.php | docker @dc exec -T -e OCN_ENTITY_TEST=disposable --user www-data shop php
        if ($LASTEXITCODE) {throw 'Entity store test failed'}
    }
    if ($RemovePackage) {
        Invoke-AcceptCompose exec -T --user www-data shop sh -ec 'cd "$OCN_BACKUP_DIR"; umask 077; find . -mindepth 2 -type f -exec sha256sum {} + > /tmp/baseline; test -s /tmp/baseline'
        Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs remove-package
        Invoke-AcceptCompose exec -T --user www-data shop sh -ec 'test ! -e extension/ocn_backup/system/backup.php; cd "$OCN_BACKUP_DIR"; sha256sum --status -c /tmp/baseline'
        Write-Output 'PASS snapshot unchanged after package removal'
    }
} finally {
    docker @dc down -v
    Pop-Location
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq "container") { "-aq" } else { "-q" }
        $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Remove-Item Env:TEST_PASSWORD
    Write-Output "PASS cleanup $p"
}
