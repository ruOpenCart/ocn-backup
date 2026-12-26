param([ValidateSet('mysql:8.4','mariadb:11.4')][string]$Engine='mariadb:11.4')
$ErrorActionPreference='Stop'
$p='bkbreak4'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE=$Engine
$env:PW_MODULES=$PSScriptRoot
$dc=@('compose','-p',$p,'-f',"$PSScriptRoot/rescue.yaml",'-f',"$PSScriptRoot/break4.yaml")
function Invoke-BreakCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Test failed for $Engine"}
}
try {
    if (!(Test-Path "$PSScriptRoot/screens/stock.tar" -PathType Leaf)) {throw 'Prepare tests/screens/stock.tar'}
    Invoke-BreakCompose up -d --pull never --wait shop
    Invoke-BreakCompose exec -T --user www-data shop php -d auto_prepend_file= -d memory_limit=64M /tests/break4.php
} finally {
    docker @dc down -v
    Remove-Item Env:TEST_PASSWORD, Env:RESCUE_CASE, Env:RESCUE_ENGINE, Env:PW_MODULES
    foreach ($obj in 'container','network','volume') {
        $flags=if ($obj -eq 'container') {'-aq'} else {'-q'}
        $left=docker $obj ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Cleanup failed for $p $obj"}
    }
    Write-Output "PASS cleanup $p"
}
