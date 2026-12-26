param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',[string]$Php='8.1.34',[ValidateSet('mariadb','mysql')][string]$Engine='mariadb',[switch]$CurrentRE2,
      [ValidateSet('beta.5','rc.1','rc.2')][string]$From='rc.2')
$ErrorActionPreference='Stop'
$env:ACCEPT_DB=if($Engine -eq 'mysql'){'mysql:8.4'}else{'mariadb:11.4'}
$env:ACCEPT_PHP=$Php
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:ACCEPT_RUN="$Variant-$Engine-$Php"
if ($CurrentRE2 -and $Variant -eq 're2') {
    $env:ACCEPT_CORE='center5re2'
    $env:ACCEPT_RUN="re2local-$Engine-$Php"
}
$env:PW_MODULES=(Resolve-Path "$PSScriptRoot/../../theme/build/qa/node_modules").Path
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$p='bkupgrade'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','upgrade.yaml')
function Invoke-UpgradeCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed $env:ACCEPT_RUN ($LASTEXITCODE)" }
}
Push-Location $PSScriptRoot
try {
    Write-Output $env:ACCEPT_RUN
    $env:UPGRADE_FROM="1.0.0-$From"
    $env:UPGRADE_RUN=$p
    $tree=if ($From -eq 'beta.5') {'8e6074a:ocn_backup.ocmod'} elseif ($From -eq 'rc.1') {'620dc61:ocn_backup.ocmod'} else {'34f1e77:ocn_backup.ocmod'}
    git -C .. archive --format=zip -o "tests/screens/$p.previous.zip" $tree
    if ($LASTEXITCODE) { throw "Cannot prepare $From ZIP" }
    Copy-Item ../ocn_backup.ocmod.zip "screens/$p.current.zip"
    Invoke-UpgradeCompose up -d --pull never --wait shop
    Invoke-UpgradeCompose exec -T shop php -i | Select-String '^opcache\.(enable |validate_timestamps |revalidate_freq |file_update_protection )'
    Invoke-UpgradeCompose run --rm --no-deps browser node upgrade.cjs
    Invoke-UpgradeCompose exec -T --user www-data shop php /opt/upgrade.php
} finally {
    docker @dc down -v
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:UPGRADE_FROM,Env:UPGRADE_RUN -ErrorAction SilentlyContinue
    foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'} else {'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Write-Output "PASS cleanup $p"
}
