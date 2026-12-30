param([ValidateSet('stock','ai','re1','re2','re5','re6')][string]$Variant='stock',[string]$Php='8.5.14',[ValidateSet('mariadb:11.4','mysql:8.4')][string]$Database='mysql:8.4')
$ErrorActionPreference='Stop'
$p=$env:OCN_PROJECT
if($p -notmatch '^ocn-backup-214\d\d-[a-f0-9]{8}$'){throw 'Use docker/ports.php'}
Set-Location $PSScriptRoot
$env:ACCEPT_DB=$Database
$env:ACCEPT_PHP=$Php
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:ACCEPT_RUN=$p
$env:OCN_TEST_PACKAGE=(Resolve-Path ../ocn_backup.ocmod.zip).Path
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','beta160.yaml')
function Invoke-BetaCompose {
    docker @dc @args
    if($LASTEXITCODE){throw "Failed $Variant"}
}
function Get-BetaResources {
    foreach($kind in 'container','volume','network'){
        docker $kind ls -q --filter "label=com.docker.compose.project=$p" $(if($kind -eq 'container'){'--all'})
        if($LASTEXITCODE){throw 'Inventory'}
    }
}
if(Get-BetaResources){throw 'Project occupied'}
if($Variant -in 're5','re6'){$env:ACCEPT_CORE="beta160-$Variant"}
try {
    Invoke-BetaCompose up -d --pull never --wait --wait-timeout 130 shop
    Invoke-BetaCompose run --rm --no-deps browser node shop.cjs beta160-before
    Invoke-BetaCompose exec -T --user www-data shop php /opt/updater.php
    Invoke-BetaCompose exec -T --user www-data shop php /opt/beta.php
    Invoke-BetaCompose run --rm --no-deps browser node shop.cjs beta160-after
    Invoke-BetaCompose exec -T --user www-data shop php /opt/upgrade.php
    Invoke-BetaCompose exec -T --user www-data shop php /opt/beta.php rollback
    Invoke-BetaCompose run --rm --no-deps browser node shop.cjs beta160-rollback
} finally {
    if(Get-BetaResources){
        docker @dc down -v
        if($LASTEXITCODE -or (Get-BetaResources)){throw "Cleanup $p"}
    }
    Write-Output "Clean $p"
}
