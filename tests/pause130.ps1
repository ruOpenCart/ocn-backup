# Single fixture and private fresh storage per run. Order ABBA balances warmup effects.
param([ValidateRange(0,1800)][int]$WaitRcSeconds=0)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkpause130'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$env:LOAD130_PROJECT=$p
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','load130.yaml')
function Invoke-PauseCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p"}
}
function Expand-PauseRelease([string]$version, [string]$dest) {
    $zip=(Resolve-Path "screens/$version/ocn_backup.ocmod.zip").Path
    $hash=(Get-FileHash $zip).Hash
    if ((Get-Content "$zip.sha256" -Raw).Trim() -ne "$hash  ocn_backup.ocmod.zip") {throw 'Checksum'}
    [IO.Compression.ZipFile]::ExtractToDirectory($zip,$dest)
    if ((Get-Content "$dest/install.json" -Raw|ConvertFrom-Json).version -ne $version) {throw 'Version'}
    Write-Output "$p $version SHA256 $hash"
}
$dir=$null
try {
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    Expand-PauseRelease '1.3.0-beta.1' $dir.FullName
    Invoke-PauseCompose up -d --pull never --wait shop
    Invoke-PauseCompose exec -T shop sh -ec 'cat /sys/fs/cgroup/cpu.max /sys/fs/cgroup/memory.max'
    Invoke-PauseCompose exec -T db sh -ec 'cat /sys/fs/cgroup/cpu.max /sys/fs/cgroup/memory.max'
    $client=@('exec','-T','--user','www-data','shop','php','-d','memory_limit=128M')
    Invoke-PauseCompose @client /tests/large.php gallery
    Invoke-PauseCompose @client /tests/load130.php seed
    foreach ($run in 'beta1','rc1','rc2','beta2') {
        $module='/opt/backup'
        if ($run -eq 'rc1') {
            $deadline=(Get-Date).AddSeconds($WaitRcSeconds)
            while (!(Test-Path 'screens/1.3.0-rc.1/ocn_backup.ocmod.zip.sha256') -and (Get-Date) -lt $deadline) {
                Start-Sleep -Seconds 3
            }
            Expand-PauseRelease '1.3.0-rc.1' (Join-Path $dir.FullName 'rc')
        }
        if ($run.StartsWith('rc')) { $module+='/rc' }
        Write-Output "$(Get-Date -Format o) $run"
        $vault="/srv/large-vault/$run"
        $runner=@('exec','-T','--user','www-data','--env',"OCN_BACKUP_DIR=$vault",'shop')
        Invoke-PauseCompose @runner mkdir -m 0700 $vault
        Invoke-PauseCompose @runner php -d memory_limit=128M -d "auto_prepend_file=$module/system/guard.php" /tests/pause130.php $run
    }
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
    if (!$failed -and $dir -and $p -match '^bkpause130[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
