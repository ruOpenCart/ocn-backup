param([switch]$Baseline)
# Disposable OpenCart 4.1.0.4. The only HTTP endpoint listens on container loopback.
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkactive140'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$env:LOAD130_PROJECT=$p
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','load130.yaml','-f','active140.yaml')
function Invoke-Active140Compose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p"}
}
$dir=$null
try {
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    if ($Baseline) {
        $zip=(Resolve-Path 'screens/1.3.0/ocn_backup.ocmod.zip').Path
        $sha=(Get-FileHash $zip).Hash
        if ($sha -ne 'dfcc0aaf137dcacac3fb7fc6fc9a0660dab123c7fee71e071996a30fcecaf3f4') {throw 'Checksum'}
        [IO.Compression.ZipFile]::ExtractToDirectory($zip,$dir.FullName)
    } else {
        Copy-Item -Path '../ocn_backup.ocmod/*' -Destination $dir.FullName -Recurse
    }
    Write-Output "$p $((Get-Content "$dir/install.json" -Raw|ConvertFrom-Json).version)"
    Invoke-Active140Compose up -d --pull never --wait shop
    if (!$Baseline) {
        Invoke-Active140Compose exec -T --user www-data shop php /tests/files.php
        Invoke-Active140Compose exec -T --user www-data shop php /tests/chain140.php
    }
    Invoke-Active140Compose exec -T --user www-data shop php -d auto_prepend_file= -r 'require "/opt/backup/system/guard.php";if (!is_file("/srv/large-vault/.admission")) exit(1);'
    Invoke-Active140Compose exec -d --user www-data shop php -d auto_prepend_file= /tests/gate.php
    Invoke-Active140Compose exec -T --user www-data --env OCN_BACKUP_QUIET_CHECK=1 shop php -d auto_prepend_file= -d memory_limit=128M /tests/active130.php
    Invoke-Active140Compose exec -T shop cat /handoff/paused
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
    if (!$failed -and $dir -and $p -match '^bkactive140[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
