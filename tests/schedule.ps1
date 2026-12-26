param([switch]$Regression)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD = [guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES = (Resolve-Path ../../theme/build/qa/node_modules).Path
$p = 'schedule' + [guid]::NewGuid().ToString('N').Substring(0,10)
$dc = @('compose','-p',$p,'-f','shop.yaml')
$php = @('exec','-T','--user','www-data','shop','php')
function Invoke-ScheduleCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed ($LASTEXITCODE)" }
}
try {
    Invoke-ScheduleCompose up -d --pull never --wait shop
    if ($Regression) {
        Invoke-ScheduleCompose run --rm --no-deps browser node shop.cjs
        Invoke-ScheduleCompose @php /opt/audit.php
    } else {
        Invoke-ScheduleCompose run --rm --no-deps browser node shop.cjs schedule
        Invoke-ScheduleCompose @php /tests/cron.php due
        Invoke-ScheduleCompose @php extension/ocn_backup/system/cron.php
        Invoke-ScheduleCompose @php /tests/cron.php check
        Invoke-ScheduleCompose @php /tests/month.php
        Invoke-ScheduleCompose run --rm --no-deps browser node shop.cjs report
        Invoke-ScheduleCompose @php /tests/cron.php removed
    }
} finally {
    docker @dc down -v
    Pop-Location
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq "container") { "-aq" } else { "-q" }; $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Remove-Item Env:TEST_PASSWORD
    Write-Output "PASS cleanup $p"
}
