param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',[string]$Php='8.1.34',[ValidateSet('mariadb','mysql')][string]$Engine='mariadb',[switch]$Audit,[switch]$CurrentRE2)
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
$p=$env:OCN_PROJECT
if ($p -notmatch '^ocn-backup-214\d\d-[a-f0-9]{8}$') { throw 'Use docker/ports.php backup temp vanilla' }
$env:OCN_TEST_PACKAGE=(Resolve-Path screens/1.6.0-alpha.1/ocn_backup.ocmod.zip).Path
$env:ACCEPT_RUN="probe160-$Variant-$Engine"
$dc = @('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','probe5.yaml')
function Invoke-AcceptCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed $env:ACCEPT_RUN ($LASTEXITCODE)" }
}
try {
    Write-Output $env:ACCEPT_RUN
    Invoke-AcceptCompose up -d --pull never --wait shop
    Invoke-AcceptCompose exec -T shop install -d -m 0700 -o www-data -g www-data /var/www/autotrial
    Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs probe
    $probeCommand=@('exec','-T','--user','www-data','shop','php')
    Invoke-AcceptCompose @probeCommand /tests/probe5.php setup
    foreach ($mode in 'first','skip','deny','occupied','recovered') {
        Invoke-AcceptCompose @probeCommand extension/ocn_backup/system/cron.php
        Invoke-AcceptCompose @probeCommand /tests/probe5.php $mode
        if ($mode -eq 'first') {Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs probe-ok}
        if ($mode -eq 'deny') {Invoke-AcceptCompose run --rm --no-deps browser node shop.cjs probe-failed}
    }
    if ($Audit) { Invoke-AcceptCompose @probeCommand /tests/security5.php }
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
