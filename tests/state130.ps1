# Upgrade an RC installation with real local points and mock destination transports.
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkstate130'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:VERSION_RUN=$env:ACCEPT_RUN=$p
$env:VERSION_FROM='1.3.0-rc.1'
$env:ACCEPT_DB='mariadb:11.4'
$env:ACCEPT_PHP='8.1.34'
$env:ACCEPT_CASE=$env:ACCEPT_CORE='stock'
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','version.yaml','-f','state130.yaml')
function Invoke-State130Compose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "State fixture $p failed ($LASTEXITCODE)" }
}
try {
    $rc="screens/$env:VERSION_FROM/ocn_backup.ocmod.zip"
    if ((Get-FileHash $rc).Hash -ne 'b8084c6cfe97e67aab5ebc6e8d8bf2f98914e84c3715be739052c97b73c20e1b') {throw 'Unexpected original ZIP'}
    $zip='screens/1.3.0/ocn_backup.ocmod.zip'
    $hash=(Get-FileHash $zip).Hash
    if ((Get-Content "$zip.sha256" -Raw).Trim() -ne "$hash  ocn_backup.ocmod.zip") {throw 'Unexpected target hash'}
    Write-Output "$p $env:VERSION_FROM to 1.3.0 SHA256 $hash"
    Copy-Item -LiteralPath $rc -Destination "screens/$p.zip"
    Invoke-State130Compose up --pull never -d --wait shop
    Invoke-State130Compose exec -T shop install -d -m 0700 -o www-data -g www-data /var/www/vkeys /kit /remote
    $browser=@('run','--pull','never','--rm','--no-deps','browser','node')
    $php=@('exec','-T','--user','www-data','shop','php')
    Invoke-State130Compose @browser shop.cjs schedule
    Invoke-State130Compose @php /tests/state130.php seed
    Invoke-State130Compose @php /tests/cron.php due
    Invoke-State130Compose @php extension/ocn_backup/system/cron.php
    Invoke-State130Compose @php /tests/cron.php check
    Invoke-State130Compose @php /tests/state130.php before
    Invoke-State130Compose @php /tests/version.php setup
    Invoke-State130Compose @browser version.cjs apply
    Invoke-State130Compose @php /tests/version.php audit
    Invoke-State130Compose @browser state130.cjs
    Invoke-State130Compose @php /tests/state130.php after
} finally {
    docker @dc down -v
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flags=if ($kind -eq 'container') {'-aq'} else {'-q'}
        $left=docker $kind ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { $failed=$true }
    }
    Remove-Item -LiteralPath "screens/$p.zip" -ErrorAction SilentlyContinue
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:VERSION_RUN,Env:VERSION_FROM,Env:PW_MODULES,Env:ACCEPT_PHP,Env:ACCEPT_DB,Env:ACCEPT_CASE,Env:ACCEPT_CORE,Env:ACCEPT_RUN
    if ($failed) {throw "Check cleanup for $p"}
    Write-Output "PASS cleanup $p"
}
