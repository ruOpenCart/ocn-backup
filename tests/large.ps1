param([ValidateSet('alpha8','beta','beta1')][string]$Source='beta',[ValidateSet('mysql:8.4','mariadb:11.4')][string]$Engine='mariadb:11.4',[switch]$Gallery)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE=$Engine
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$p='bklarge'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','large.yaml')
function Invoke-LargeCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $Source $Engine"}
}
try {
    Invoke-LargeCompose up -d --pull never --wait shop
    $seed=if($Gallery){'gallery'}else{'seed'}
    foreach ($stage in $seed,$Source,'restore') {
        if ($stage -eq $Source) {
            Invoke-LargeCompose exec -d --user www-data shop php -d auto_prepend_file= /tests/gate.php
        }
        Invoke-LargeCompose exec -T --user www-data shop php -d memory_limit=128M /tests/large.php $stage
        if ($stage -eq $Source) { Invoke-LargeCompose exec -T shop cat /handoff/paused }
        if ($Gallery -and $stage -eq 'beta') {
            Invoke-LargeCompose exec -T --user www-data shop php -d auto_prepend_file= -d memory_limit=8M /tests/index.php
        }
    }
} finally {
    docker @dc down -v
    Pop-Location
    Remove-Item Env:TEST_PASSWORD
    foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'}else{'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Write-Output "PASS cleanup $p"
}
