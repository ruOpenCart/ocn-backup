param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',
      [ValidateSet('mariadb:11.4','mysql:8.4')][string]$Image='mariadb:11.4',
      [ValidateSet('8.1.34','8.4.29')][string]$Php='8.1.34')
$ErrorActionPreference='Stop'
$project='bkcold130'+[guid]::NewGuid().ToString('N').Substring(0,12)
$dc=@('compose','-p',$project,'-f','cold130.yaml')
$version=(Get-Content "$PSScriptRoot/../ocn_backup.ocmod/install.json" -Raw|ConvertFrom-Json).version
if ($version -notmatch '^1\.3\.0(?:-(?:beta|rc)\.\d+)?$') {throw 'Expected 1.3.0 package'}
$zip="$PSScriptRoot/screens/$version/ocn_backup.ocmod.zip"
$hash=(Get-FileHash -LiteralPath $zip).Hash.ToLowerInvariant()
if ((Get-Content "$zip.sha256" -Raw).Trim() -cne "$hash  ocn_backup.ocmod.zip") {throw 'Candidate checksum'}
Push-Location $PSScriptRoot
$env:COLD_IMAGE=$Image
$env:COLD_SOURCE=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:COLD_REPLACEMENT=[guid]::NewGuid().ToString('N')
$env:COLD_PHP=$Php
$env:COLD_VARIANT=$Variant
$env:COLD_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:COLD_RELEASE=$version
$env:COLD_SHA=$hash
try {
    Write-Output "Testing $Variant / $Image / $Php / $hash"
    docker @dc up --pull never --wait -d original
    if ($LASTEXITCODE) {throw 'Original database'}
    $output=docker @dc run --pull never --rm -T save
    if ($LASTEXITCODE) {
        $output | Where-Object {$_ -notmatch '^RECEIPT'} | ForEach-Object { $_.Replace($env:COLD_SOURCE,'***') }
        throw 'Creating recovery media'
    }
    $receipt=@($output | Where-Object {$_ -cmatch '^RECEIPT [a-f0-9]{64}:[a-f0-9]{32}:[a-f0-9]{64}$'})
    if ($receipt.Count -ne 1) {throw 'No independent receipt'}
    $env:COLD_AUTH=$receipt[0].Substring(8)
    docker @dc rm --stop --force original
    if ($LASTEXITCODE) {throw 'Remove original'}
    $left=docker container ls -aq --filter "label=com.docker.compose.project=$project"
    if ($LASTEXITCODE -or $left) {throw 'Source system still present'}
    Write-Output 'PASS original database and store removed before starting replacement'
    docker @dc up --pull never --wait -d replacement
    if ($LASTEXITCODE) {throw 'Replacement database'}
    docker @dc run --pull never --rm -T restore
    if ($LASTEXITCODE) {throw 'Recovery on fresh server failed'}
} finally {
    docker @dc down -v
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flag=if ($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flag --filter "label=com.docker.compose.project=$project"
        if ($LASTEXITCODE -or $left) { $failed=$true }
    }
    Pop-Location
    Remove-Item Env:COLD_IMAGE,Env:COLD_SOURCE,Env:COLD_REPLACEMENT,Env:COLD_PHP,Env:COLD_VARIANT,Env:COLD_CORE,Env:COLD_RELEASE,Env:COLD_SHA,Env:COLD_AUTH -ErrorAction SilentlyContinue
    if ($failed) {throw "Check cleanup $project"}
    Write-Output "PASS cleanup $project"
}
