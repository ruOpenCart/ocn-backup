# Uses the stock.tar fixture from the stock 4.1.0.4 acceptance tests.
# beta5 / rc1 verify a full restore of the final point. pair -Runs 2
# measures A:B then B:A on the same fixture, including verification.
param([ValidateSet('beta5','rc1','pair')][string]$Source='beta5',[ValidateRange(1,5)][int]$Runs=3)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$p='bkbenchrc'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:BENCHRC_SOURCE=$p
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','benchrc.yaml')
function Invoke-BenchCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p $Source"}
}
try {
    $dir = New-Item -ItemType Directory -Path "screens/$p"
    if ($Source -ne 'rc1') {
        git -C .. archive --format=tar -o "tests/screens/$p.tar" '8e6074a:ocn_backup.ocmod'
        if ($LASTEXITCODE) {throw 'git archive'}
        tar -xf "screens/$p.tar" -C $dir
        if ($LASTEXITCODE) {throw 'tar'}
    } else {
        Copy-Item -Path ../ocn_backup.ocmod/* -Destination $dir -Recurse
    }
    Write-Output "$p $Source"
    (Get-Content "$dir/install.json" -Raw|ConvertFrom-Json).version
    if ($Source -eq 'pair') {
        $candidate=New-Item -ItemType Directory -Path "$dir/rc1"
        Copy-Item -Path ../ocn_backup.ocmod/* -Destination $candidate -Recurse
        (Get-Content "$candidate/install.json" -Raw|ConvertFrom-Json).version
    }
    Invoke-BenchCompose up -d --pull never --wait shop
    $client=@('exec','-T','--user','www-data','shop','php','-d','memory_limit=128M')
    Invoke-BenchCompose exec -T shop bash -ec 'sha256sum /opt/backup/system/library/{engine,files,file_index}.php; sed "s/random_bytes(96)/str_repeat(chr(65),96)/g" /tests/large.php >/tmp/load.php'
    if ($Source -eq 'pair') {
        Invoke-BenchCompose exec -T shop bash -ec 'sha256sum /opt/backup/rc1/system/library/{engine,files,file_index}.php; sed "s|/opt/backup|/opt/backup/rc1|g" /tmp/load.php >/tmp/rc1.php'
    }
    $seed = [Diagnostics.Stopwatch]::StartNew()
    Invoke-BenchCompose @client /tmp/load.php gallery
    $seed.Stop()
    Write-Output "Gallery + SQL seed (including docker compose exec) $($seed.ElapsedMilliseconds) ms"
    for($i=1; $i -le $Runs; $i++) {
        $sequence = if ($Source -ne 'pair') { $Source } elseif ($i%2) { 'beta5','rc1' } else { 'rc1','beta5' }
        foreach ($version in $sequence) {
            Write-Output "Capture $version $i"
            Invoke-BenchCompose exec -T shop cat /proc/loadavg
            Invoke-BenchCompose exec -T --user www-data shop sh -ec 'if test -e /handoff/paused; then unlink /handoff/paused; fi'
            Invoke-BenchCompose exec -d --user www-data shop php -d auto_prepend_file= /tests/gate.php
            if ($Source -eq 'pair' -and $version -eq 'rc1') {
                Invoke-BenchCompose @client -d auto_prepend_file=/opt/backup/rc1/system/guard.php /tmp/rc1.php beta
            } else {
                Invoke-BenchCompose @client /tmp/load.php beta
            }
            Invoke-BenchCompose exec -T shop cat /handoff/paused
            Invoke-BenchCompose exec -T --user www-data shop php -d auto_prepend_file= -d memory_limit=8M /tests/index.php
        }
    }
    # Paired runs isolate timing. Separate beta5 and rc1 runs test both restores.
    if ($Source -ne 'pair') {
        Invoke-BenchCompose @client /tmp/load.php restore
        Invoke-BenchCompose @client -d auto_prepend_file= /tests/benchrc.php
    }
} finally {
    docker @dc down -v
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:RESCUE_CASE,Env:RESCUE_ENGINE,Env:PW_MODULES,Env:BENCHRC_SOURCE
    foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'}else{'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Write-Output "PASS cleanup $p"
}
