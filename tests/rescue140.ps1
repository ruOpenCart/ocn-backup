param([ValidateSet('mariadb:11.4','mysql:8.4')][string]$Image='mariadb:11.4', [ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',[switch]$Preview)
$ErrorActionPreference='Stop'
if ($env:TRANSFER_ZIP -and $env:TRANSFER_ZIP -notmatch '^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\.zip$') { throw 'Invalid local ZIP name' }
Push-Location $PSScriptRoot
$env:TRANSFER_PASS=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:TRANSFER_DB_IMAGE=$Image
$project='bkrescue140'+[guid]::NewGuid().ToString('N').Substring(0,12)
$dc=@('compose','-p',$project,'-f','transfer.yaml','-f','rescue140.yaml')
if ($Preview) {
    $env:TRANSFER_CORE=if ($Variant -eq 'ai') {'stock'} else {$Variant}
    $env:TRANSFER_VARIANT=$Variant
    $dc+=@('-f','transfer_preview.yaml')
} elseif ($Variant -ne 'stock') {throw 'Variant fixtures require -Preview'}
try {
    docker @dc up --pull never --abort-on-container-exit --exit-code-from test --attach test
    if ($LASTEXITCODE) { throw "Transfer failed ($LASTEXITCODE)" }
} finally {
    docker @dc down -v
    if ($LASTEXITCODE) { throw "Cleanup failed $project" }
    foreach ($kind in 'container','network','volume') {
        $flags = if ($kind -eq 'container') { '-aq' } else { '-q' }
        $left = docker $kind ls $flags --filter "label=com.docker.compose.project=$project"
        if ($LASTEXITCODE -or $left) { throw "Check $kind cleanup for $project" }
    }
    Remove-Item Env:TRANSFER_PASS,Env:TRANSFER_DB_IMAGE
    if ($Preview) {Remove-Item Env:TRANSFER_CORE,Env:TRANSFER_VARIANT}
    Pop-Location
    Write-Output "PASS cleanup $project"
}
