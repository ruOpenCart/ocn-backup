param([ValidateSet('stock','ai','re1','re2','re5','re6')][string]$Variant='stock',[switch]$Bridge,[switch]$StableTheme,[string]$Php='8.5.14',[ValidateSet('mariadb:11.4','mysql:8.4')][string]$Database='mysql:8.4')
$ErrorActionPreference='Stop'
$p=$env:OCN_PROJECT
if($p -notmatch '^ocn-backup-214\d\d-[a-f0-9]{8}$'){throw 'Use docker/ports.php'}
Set-Location $PSScriptRoot
$env:ACCEPT_DB=$Database
$env:ACCEPT_PHP=$Php
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_THEME=(Resolve-Path ../../theme/dist/ocn_theme_ai_simple.ocmod.zip).Path
if($StableTheme){
    $env:ACCEPT_THEME=(Resolve-Path screens/ai-1.6.0/ocn_theme_ai_simple.ocmod.zip).Path
    if((Get-FileHash $env:ACCEPT_THEME).Hash -ne '800f307f2be875c67a1ce06c1b5ff4dd5a9998f73f74e07a78893547b6e9c2e0'){throw 'Stable theme digest'}
}
$env:ACCEPT_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:ACCEPT_RUN=$p
$env:UPGRADE_FROM=if($Variant -eq 're5'){'1.5.0'}else{'1.6.0'}
$env:OCN_TEST_PACKAGE=(Resolve-Path "screens/$env:UPGRADE_FROM/ocn_backup.ocmod.zip").Path
$priorHash=if($env:UPGRADE_FROM -eq '1.6.0'){'3a3f7f9e6981caa0398885730130666efe99bc1885ee17b17e58033d8f8591cd'}else{'279c722abdbe77a245226af1f996600d9f6093bd2b4ad3c22f3084fb03436a97'}
if((Get-FileHash -LiteralPath $env:OCN_TEST_PACKAGE -Algorithm SHA256).Hash -ne $priorHash){throw 'Previous ZIP digest'}
$target='screens/1.7.0/ocn_backup.ocmod.zip'
if((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash -ne (Get-Content -LiteralPath "$target.sha256" -Raw).Split(' ')[0]){throw 'Target digest'}
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','beta160.yaml')
if($Bridge){
    if($Variant -ne 'stock'){throw 'Bridge requires stock'}
    if((Get-FileHash screens/1.7.0-rc.1/ocn_backup.ocmod.zip).Hash -ne 'ee2080e73fc7d93acebbe34d0d8af4710f7d29d72c6d1ffe311412f008963910'){throw 'RC digest'}
    $dc+=@('-f','bridge170.yaml')
}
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
    if($Bridge){
        Invoke-BetaCompose exec -T --user www-data shop php /opt/bridge170.php
        return
    }
    if($Variant -eq 'stock'){
        Invoke-BetaCompose exec -T --user www-data shop php /opt/alpha170.php
        Invoke-BetaCompose run --rm --no-deps browser node shop.cjs group170
        Invoke-BetaCompose exec -T --user www-data shop php /opt/alpha170.php resume
    }
    Invoke-BetaCompose exec -T --user www-data shop php /opt/beta.php rollback
    Invoke-BetaCompose run --rm --no-deps browser node shop.cjs beta160-rollback
} finally {
    if(Get-BetaResources){
        docker @dc down -v
        if($LASTEXITCODE -or (Get-BetaResources)){throw "Cleanup $p"}
    }
    Write-Output "Clean $p"
}
