param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',
      [string]$Php='8.1.34',[ValidateSet('mariadb','mysql')][string]$Engine='mariadb')
$ErrorActionPreference='Stop'
$env:ACCEPT_DB=if($Engine -eq 'mysql'){'mysql:8.4'}else{'mariadb:11.4'}
$env:ACCEPT_PHP=$Php
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:ACCEPT_RUN="$Variant-$Engine-$Php"
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path "$PSScriptRoot/../../theme/build/qa/node_modules").Path
$p='bkversion'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:VERSION_RUN=$p
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','version.yaml')
function Invoke-VersionCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed $env:ACCEPT_RUN ($LASTEXITCODE)" }
}
Push-Location $PSScriptRoot
try {
    if ((Get-FileHash screens/previous110rc1.zip).Hash -ne '4f26e47e55cfaeb6bca9d32597a523c3ed592837f50abd2bfaffa3290075a773') {throw 'Wrong RC package'}
    Write-Output "Stable $((Get-FileHash ../ocn_backup.ocmod.zip).Hash)"
    Copy-Item -LiteralPath screens/previous110rc1.zip -Destination "screens/$p.zip"
    Write-Output "$env:ACCEPT_RUN $((Get-FileHash "screens/$p.zip").Hash)"
    Invoke-VersionCompose up -d --pull never --wait shop
    $browser=@('run','--rm','--no-deps','browser','node')
    $phpCommand=@('exec','-T','--user','www-data','shop','php')
    Invoke-VersionCompose @browser shop.cjs schedule
    Invoke-VersionCompose @phpCommand /tests/cron.php due
    Invoke-VersionCompose @phpCommand extension/ocn_backup/system/cron.php
    Invoke-VersionCompose @phpCommand /tests/cron.php check
    Invoke-VersionCompose @browser version.cjs info
    Invoke-VersionCompose @phpCommand /tests/version.php setup
    Invoke-VersionCompose @browser version.cjs apply
    Invoke-VersionCompose @phpCommand /tests/version.php audit
    Invoke-VersionCompose @browser version.cjs stable
} finally {
    docker @dc down -v
    Remove-Item -LiteralPath "screens/$p.zip" -ErrorAction SilentlyContinue
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:VERSION_RUN
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq "container") { "-aq" } else { "-q" }
        $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Write-Output "PASS cleanup $p"
}
