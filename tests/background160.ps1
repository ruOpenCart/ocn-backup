param([ValidateSet('mariadb:11.4','mysql:8.4')][string]$Engine='mariadb:11.4',[string]$Php='8.1.34')
$ErrorActionPreference='Stop'
$p=$env:OCN_PROJECT
if ($p -notmatch '^ocn-backup-214\d\d-[a-f0-9]{8}$') { throw 'Use docker/ports.php backup temp vanilla' }
Set-Location $PSScriptRoot
$env:ACCEPT_DB=$Engine
$env:ACCEPT_PHP=$Php
$env:ACCEPT_CASE=$env:ACCEPT_CORE='stock'
$env:ACCEPT_RUN='bg160'
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','background160.yaml')
$label="label=com.docker.compose.project=$p"
function Get-BackgroundResources {
    foreach ($kind in 'container','volume','network') {
        docker $kind ls -q --filter $label $(if($kind -eq 'container'){'--all'})
        if ($LASTEXITCODE) { throw 'Inventory' }
    }
}
if (Get-BackgroundResources) { throw 'Occupied project' }
try {
    docker @dc up -d --pull never --wait shop
    if ($LASTEXITCODE) { throw 'Startup' }
    docker @dc exec -T --user www-data shop php -d auto_prepend_file= /opt/test.php
    if ($LASTEXITCODE) { throw 'Acceptance' }
} finally {
    if (Get-BackgroundResources) {
        docker @dc down -v
        if ($LASTEXITCODE -or (Get-BackgroundResources)) { throw "Cleanup $p" }
    }
    Write-Output "Clean $p"
}
