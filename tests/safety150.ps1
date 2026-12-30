param([ValidateSet('mariadb:11.4','mysql:8.4')][string]$Engine='mariadb:11.4')
$ErrorActionPreference='Stop'
$p=$env:OCN_PROJECT
if ($p -notmatch '^ocn-backup-214\d\d-[a-f0-9]{8}$') { throw 'Use docker/ports.php backup temp vanilla' }
$dc=@('compose','-p',$p,'-f',"$PSScriptRoot/safety150.yaml")
$env:ENTITY_DB=$Engine
$env:ENTITY_PASSWORD=[guid]::NewGuid().ToString('N')
try {
    docker @dc up --pull never --abort-on-container-exit --exit-code-from check --attach check
    if ($LASTEXITCODE) { throw "Safety test failed $p" }
} finally {
    docker @dc down
    if ($LASTEXITCODE) { throw "Cleanup failed $p" }
    $label="label=com.docker.compose.project=$p"
    $left=docker ps -aq --filter $label
    if ($LASTEXITCODE -or $left) { throw "Check containers $p" }
    $left=docker network ls -q --filter $label
    if ($LASTEXITCODE -or $left) { throw "Check networks $p" }
    $left=docker volume ls -q --filter $label
    if ($LASTEXITCODE -or $left) { throw "Check volumes $p" }
    Remove-Item Env:ENTITY_PASSWORD,Env:ENTITY_DB
    Write-Output "Cleaned $p"
}
