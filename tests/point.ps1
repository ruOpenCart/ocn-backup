param([ValidateSet('re1','re2')][string]$Variant='re1')
$ErrorActionPreference='Stop'
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE=$Variant
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$p='bkpoint'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f',"$PSScriptRoot/rescue.yaml",'-f',"$PSScriptRoot/point.yaml")
try {
    docker @dc up -d --pull never --wait shop
    if ($LASTEXITCODE) {throw 'Shop failed'}
    docker @dc exec -T --user www-data shop php -d auto_prepend_file= /tests/point.php
    if ($LASTEXITCODE) {throw 'Point check failed'}
} finally {
    docker @dc down -v
    Remove-Item Env:TEST_PASSWORD,Env:RESCUE_CASE,Env:RESCUE_ENGINE,Env:PW_MODULES
    foreach ($obj in 'container','network','volume') {
        $flags=if ($obj -eq 'container') {'-aq'}else{'-q'}
        $left=docker $obj ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $p cleanup"}
    }
    Write-Output "PASS cleanup $p"
}
