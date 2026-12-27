param([ValidateSet(1,50)][int]$GB=1,[switch]$Native)
$ErrorActionPreference='Stop'
if ($Native -and $GB -ne 1) {throw 'The native volume is limited to the 1 GB rehearsal'}
Push-Location $PSScriptRoot
$p='bkloadbeta140'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:BETA140_PROJECT=$p
$env:BETA140_SIZE=$GB
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE='mariadb:11.4'
$env:PW_MODULES=$PSScriptRoot
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','loadbeta140.yaml')
if ($Native) {$dc+=@('-f','loadbeta140native.yaml')}
$dir=$null
try {
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    if ([IO.DriveInfo]::new([IO.Path]::GetPathRoot($dir.FullName)).AvailableFreeSpace -lt (2*$GB*1000000000L+50000000000L)) {throw 'Space'}
    $null=New-Item -ItemType Directory -Path "$dir/bulk"
    $zip=(Resolve-Path 'screens/1.4.0-beta.1/ocn_backup.ocmod.zip').Path
    $sha=(Get-FileHash $zip).Hash.ToLowerInvariant()
    if ($sha -ne '4a3b420cc5d10e8af1ab959d3b477751d18c69fdcb63b74f34f42dac684ef469') {throw 'Candidate checksum'}
    [IO.Compression.ZipFile]::ExtractToDirectory($zip,"$dir/package")
    if ((Get-Content "$dir/package/install.json" -Raw|ConvertFrom-Json).version -ne '1.4.0-beta.1') {throw 'Version'}
    Write-Output "$p $GB GB $sha"
    docker @dc up -d --pull never --wait shop
    if ($LASTEXITCODE) {throw 'Shop'}
    docker @dc exec -T --user www-data shop php -d memory_limit=128M /tests/loadbeta140.php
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
    Remove-Item Env:BETA140_PROJECT,Env:BETA140_SIZE,Env:TEST_PASSWORD,Env:RESCUE_CASE,Env:RESCUE_ENGINE,Env:PW_MODULES
    $root=(Resolve-Path "$PSScriptRoot/screens").Path
    if (!$failed -and $dir -and $p -match '^bkloadbeta140[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
