param([switch]$CaptureOnly)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$p='bkmillion'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','million.yaml')
function Invoke-MillionCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p"}
}
try {
    Write-Output "Million PNG, project $p"
    Invoke-MillionCompose up -d --pull never --wait shop
    Invoke-MillionCompose exec -T shop sh -ec 'grep -E "^(MemAvailable|MemTotal|SwapFree):" /proc/meminfo; cat /proc/loadavg'
    Invoke-MillionCompose exec -T shop bash -ec 'df -h /srv; df -i /srv; test "$(df --output=iavail /srv | tail -1)" -ge 2400000; test "$(df --output=avail -k /srv | tail -1)" -ge 18874368; sed "s|/opt/backup|/tmp/candidate|g" /tests/large.php >/tmp/million-load.php; cp -R /opt/backup /tmp/candidate; sha256sum /tmp/candidate/system/library/{files,file_index,image_pack}.php'
    $php=@('exec','-T','--user','www-data','shop','php','-d','memory_limit=128M')
    Invoke-MillionCompose @php /tests/large.php gallery
    Invoke-MillionCompose @php /tests/million.php extend
    Invoke-MillionCompose exec -d --user www-data shop php -d auto_prepend_file= /tests/gate.php
    $stages = if ($CaptureOnly) { 'beta' } else { 'beta','restore' }
    foreach ($stage in $stages) {
        Invoke-MillionCompose @php /tmp/million-load.php $stage
        if ($stage -eq 'beta') { Invoke-MillionCompose exec -T shop cat /handoff/paused }
        Invoke-MillionCompose exec -T shop df -k /srv
    }
    Invoke-MillionCompose @php /tests/million_verify.php files
    if ($CaptureOnly) {
        Invoke-MillionCompose @php /tests/million_verify.php audit
    } else {
        Invoke-MillionCompose @php /tests/million.php audit
    }
} finally {
    docker @dc down -v
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:RESCUE_CASE,Env:RESCUE_ENGINE,Env:PW_MODULES
    foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'}else{'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $object cleanup for $p"}
    }
    Write-Output "PASS cleanup $p"
}
