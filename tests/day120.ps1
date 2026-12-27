# Exercise a simulated date boundary, not 24 hours of continuous uptime.
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkday120'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:ACCEPT_DB='mariadb:11.4'
$env:ACCEPT_PHP='8.1.34'
$env:ACCEPT_CASE=$env:ACCEPT_CORE='stock'
$env:ACCEPT_RUN=$p
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$env:OCN_TEST_PACKAGE='./screens/1.2.0/ocn_backup.ocmod.zip'
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','probe5.yaml','-f','day120.yaml')
function Invoke-DayCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p ($LASTEXITCODE)"}
}
$started=$false
try {
    $hash=(Get-FileHash $env:OCN_TEST_PACKAGE).Hash
    if ((Get-Content "$env:OCN_TEST_PACKAGE.sha256" -Raw).Trim() -ne "$hash  ocn_backup.ocmod.zip") { throw 'Unexpected checksum' }
    Write-Output "$p 1.2.0 SHA256 $hash (simulated day)"
    $started=$true
    Invoke-DayCompose up -d --pull never --wait shop
    Invoke-DayCompose exec -T shop install -d -m 0700 -o www-data -g www-data /var/www/autotrial
    Invoke-DayCompose run --rm --no-deps browser node shop.cjs probe
    $php=@('exec','-T','--user','www-data','shop','php')
    $cron='extension/ocn_backup/system/cron.php'
    Invoke-DayCompose @php /tests/probe5.php setup
    Invoke-DayCompose @php /tests/soak.php init
    Invoke-DayCompose @php /tests/day120.php yesterday
    Invoke-DayCompose @php -d auto_prepend_file=/tests/day120.php $cron
    Invoke-DayCompose @php /tests/soak.php start 1.2.0
    Invoke-DayCompose @php /tests/day120.php today
    Invoke-DayCompose @php $cron
    Invoke-DayCompose @php /tests/soak.php end 1.2.0
    Invoke-DayCompose @php /tests/day120.php repeat
    Invoke-DayCompose @php $cron
    Invoke-DayCompose @php /tests/day120.php check
    Invoke-DayCompose @php /tests/soak.php end 1.2.0
} finally {
    if ($started) { docker @dc down }
    Pop-Location
    Remove-Item Env:TEST_PASSWORD, Env:OCN_TEST_PACKAGE
    if ($started) {
        foreach ($object in 'container','network','volume') {
            $flags=if ($object -eq 'container') {'-aq'}else{'-q'}
            $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
            if ($LASTEXITCODE -or $left) {throw "Check $object cleanup for $p"}
        }
        Write-Output "PASS cleanup $p"
    }
}
