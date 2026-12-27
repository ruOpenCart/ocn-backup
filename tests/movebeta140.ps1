param([ValidateSet('mariadb:11.4','mysql:8.4')][string]$Database='mariadb:11.4',
    [ValidateSet('8.1.34','8.4.29')][string]$Php='8.1.34',[string]$Version='1.4.0-beta.1')
$ErrorActionPreference='Stop'
if ($Version -notmatch '^\d+\.\d+\.\d+(-[a-z]+\.\d+)?$') { throw 'Invalid version' }
Push-Location $PSScriptRoot
$p='bkmovebeta140'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:MOVE_PROJECT=$p
$env:MOVE_SOURCE_PASS=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:MOVE_TARGET_PASS=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:MOVE_DB_IMAGE=$Database
$env:MOVE_PHP=$Php
$env:MOVE_PW=(Resolve-Path '../../theme/build/qa/node_modules').Path
$env:MOVE_ZIP="$Version/ocn_backup.ocmod.zip"
$zip="screens/$env:MOVE_ZIP"
$env:MOVE_SHA=(Get-FileHash $zip).Hash.ToLowerInvariant()
$dc=@('compose','-p',$p,'-f','movebeta140.yaml')
function Invoke-MoveBeta140 {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p"}
}
try {
    if ((Get-Content "$zip.sha256" -Raw).Trim() -cne "$env:MOVE_SHA  ocn_backup.ocmod.zip") {throw 'Checksum'}
    Write-Output "$p $Database PHP $Php ZIP $env:MOVE_SHA"
    New-Item -ItemType Directory -Path "screens/$p" | Out-Null
    try {
        Invoke-MoveBeta140 up -d --pull never --wait destination
    } finally {
        docker @dc logs --no-log-prefix origin destination | Select-String '^(PASS|FAIL)' | ForEach-Object Line
    }
    Invoke-MoveBeta140 run --rm --no-deps --pull never -T client
    foreach ($service in 'origin','destination') {
        Invoke-MoveBeta140 exec -T --workdir /var/www/html $service php /move.php audit
    }
    foreach ($step in 'before','after','rollback') {
        Copy-Item -LiteralPath "screens/$p/$step.png" -Destination "../screens/movebeta140-$step.png"
    }
} finally {
    docker @dc down -v
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flags=if($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {$failed=$true}
    }
    Remove-Item Env:MOVE_SOURCE_PASS,Env:MOVE_TARGET_PASS,Env:MOVE_DB_IMAGE,Env:MOVE_PHP,Env:MOVE_ZIP,Env:MOVE_SHA,Env:MOVE_PW,Env:MOVE_PROJECT
    Pop-Location
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
