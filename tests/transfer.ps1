param([ValidateSet('mariadb:11.4','mysql:8.4')][string]$Image='mariadb:11.4')
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TRANSFER_PASS=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:TRANSFER_DB_IMAGE=$Image
$project='ocntransfer'+[guid]::NewGuid().ToString('N').Substring(0,12)
$dc=@('compose','-p',$project,'-f','transfer.yaml')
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
    Pop-Location
    Write-Output "PASS cleanup $project"
}
