param([Parameter(Mandatory)][ValidatePattern('^[0-9a-fA-F]{64}$')][string]$ExpectedSha256,
      [ValidateSet('bulk','gallery')][string]$Mode='bulk')
$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$false
Push-Location $PSScriptRoot
$p='bkloadrc140'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:RC140_PROJECT=$p
$env:RC140_MODE=$Mode
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','loadrc140.yaml')
if ($Mode -eq 'gallery') {$dc+=@('-f','loadrc140native.yaml')}
$dir=$null
try {
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    $minimum=if ($Mode -eq 'gallery') {8000000000L} else {260000000000L}
    if ([IO.DriveInfo]::new([IO.Path]::GetPathRoot($dir.FullName)).AvailableFreeSpace -lt $minimum) {throw 'Space'}
    $null=New-Item -ItemType Directory -Path "$dir/bulk"
    $zip=(Resolve-Path 'screens/1.4.0-rc.1/ocn_backup.ocmod.zip').Path
    $sha=(Get-FileHash $zip).Hash.ToLowerInvariant()
    if ($sha -ne $ExpectedSha256) {throw 'Candidate checksum'}
    [IO.Compression.ZipFile]::ExtractToDirectory($zip,"$dir/package")
    if ((Get-Content "$dir/package/install.json" -Raw|ConvertFrom-Json).version -ne '1.4.0-rc.1') {throw 'Version'}
    Write-Output "$p $Mode $sha"
    docker @dc up -d --pull never --wait shop
    if ($LASTEXITCODE) {throw 'Shop'}
    docker @dc exec -T --user www-data shop php -d memory_limit=128M /tests/loadrc140.php
    if ($LASTEXITCODE) {throw 'Cycle'}
} finally {
    docker @dc down -v
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flag=if($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flag --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {$failed=$true}
    }
    Pop-Location
    Remove-Item Env:RC140_PROJECT,Env:RC140_MODE,Env:TEST_PASSWORD,Env:RESCUE_CASE,Env:RESCUE_ENGINE,Env:PW_MODULES
    $root=(Resolve-Path "$PSScriptRoot/screens").Path
    if (!$failed -and $dir -and !(Get-Item -LiteralPath $dir.FullName).LinkType -and $p -match '^bkloadrc140[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed -or ($dir -and (Test-Path -LiteralPath $dir.FullName))) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
