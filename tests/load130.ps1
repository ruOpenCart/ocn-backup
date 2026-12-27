# Isolated stock 4.1.0.4 fixture from the acceptance suite. No ports or external network.
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkload130'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$env:LOAD130_PROJECT=$p
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','load130.yaml')
function Invoke-Load130Compose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Load failed $p"}
}
$dir=$null
try {
    $version=(Get-Content ../ocn_backup.ocmod/install.json -Raw|ConvertFrom-Json).version
    if ($version -notmatch '^1\.3\.0(?:-(?:beta|rc)\.\d+)?$') {throw 'Unexpected candidate'}
    $zip=(Resolve-Path "screens/$version/ocn_backup.ocmod.zip").Path
    $hash=(Get-FileHash $zip).Hash
    if ((Get-Content "$zip.sha256" -Raw).Trim() -ne "$hash  ocn_backup.ocmod.zip") {throw 'Checksum'}
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    [IO.Compression.ZipFile]::ExtractToDirectory($zip,$dir.FullName)
    if ((Get-Content "$dir/install.json" -Raw|ConvertFrom-Json).version -ne $version) {throw 'Version'}
    Write-Output "$p $version SHA256 $hash"
    Invoke-Load130Compose up -d --pull never --wait shop
    Invoke-Load130Compose exec -T shop sh -ec 'cat /sys/fs/cgroup/cpu.max /sys/fs/cgroup/memory.max'
    Invoke-Load130Compose exec -T db sh -ec 'cat /sys/fs/cgroup/cpu.max /sys/fs/cgroup/memory.max'
    $client=@('exec','-T','--user','www-data','shop','php','-d','memory_limit=128M')
    Invoke-Load130Compose @client /tests/large.php gallery
    Invoke-Load130Compose @client /tests/load130.php seed
    Invoke-Load130Compose exec -d --user www-data shop php -d auto_prepend_file= /tests/gate.php
    Invoke-Load130Compose exec -T --user www-data shop bash -ec 'pids=(); for n in 1 2 3 4; do php -d memory_limit=128M /tests/load130.php race "$n" & pids+=($!); done; for pid in "${pids[@]}"; do wait "$pid"; done'
    Invoke-Load130Compose exec -T shop cat /handoff/paused
    Invoke-Load130Compose @client /tests/large.php restore
    Invoke-Load130Compose @client -d auto_prepend_file= /tests/benchrc.php
    Invoke-Load130Compose @client -d auto_prepend_file= /tests/load130.php compare
} finally {
    docker @dc down -v
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flag=if($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flag --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {$failed=$true}
    }
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:RESCUE_CASE,Env:RESCUE_ENGINE,Env:PW_MODULES,Env:LOAD130_PROJECT
    $root=(Resolve-Path "$PSScriptRoot/screens").Path
    if (!$failed -and $dir -and $p -match '^bkload130[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
