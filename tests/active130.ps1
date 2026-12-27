# Disposable OpenCart 4.1.0.4. The only HTTP endpoint listens on container loopback.
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkactive130'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$env:LOAD130_PROJECT=$p
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','load130.yaml')
function Invoke-Active130Compose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p"}
}
$dir=$null
try {
    $zip=(Resolve-Path 'screens/1.3.0/ocn_backup.ocmod.zip').Path
    $sha=(Get-FileHash $zip).Hash
    if ((Get-Content "$zip.sha256" -Raw).Trim() -ne "$sha  ocn_backup.ocmod.zip") {throw 'Checksum'}
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    [IO.Compression.ZipFile]::ExtractToDirectory($zip,$dir.FullName)
    if ((Get-Content "$dir/install.json" -Raw|ConvertFrom-Json).version -ne '1.3.0') {throw 'Version'}
    Write-Output "$p 1.3.0 SHA256 $sha"
    Invoke-Active130Compose up -d --pull never --wait shop
    Invoke-Active130Compose exec -T --user www-data --env OCN_BACKUP_QUIET_CHECK=1 shop php -d auto_prepend_file= -d memory_limit=128M /tests/active130.php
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
    if (!$failed -and $dir -and $p -match '^bkactive130[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
