param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',
      [string]$Php='8.1.34',[ValidateSet('mariadb','mysql')][string]$Engine='mariadb',[switch]$FromAlpha,[switch]$FromBeta)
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
    $env:VERSION_FROM = if ($FromBeta) {'1.2.0-beta.1'} elseif ($FromAlpha) {'1.2.0-alpha.1'} else {'1.1.0'}
    $original = if ($FromBeta) {'screens/1.2.0-beta.1/ocn_backup.ocmod.zip'} elseif ($FromAlpha) {'screens/1.2.0-alpha.1/ocn_backup.ocmod.zip'} else {'screens/1.1.0/ocn_backup.ocmod.zip'}
    $digest = if ($FromBeta) {'ab1b6effe89754586e16e7a83b5e7ea0c8e233205ff7e5141a57076ddfa46a8e'} elseif ($FromAlpha) {'b4b4bffe6ed86b37f4b5f265a6d8a15d4b4598328372786a9474453ff585432f'} else {'3972d063cea784acdd463702ee5b8ace45c92fa9bb90b4cf71c74cfd19bdf859'}
    if ((Get-FileHash $original).Hash -ne $digest) {throw "Expected original $env:VERSION_FROM package"}
    Write-Output "Candidate $((Get-FileHash screens/ocn_backup.ocmod.zip).Hash)"
    Copy-Item -LiteralPath $original -Destination "screens/$p.zip"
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
    Invoke-VersionCompose @browser version.cjs candidate
} finally {
    docker @dc down -v
    Remove-Item -LiteralPath "screens/$p.zip" -ErrorAction SilentlyContinue
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:VERSION_RUN,Env:VERSION_FROM
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq "container") { "-aq" } else { "-q" }
        $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Write-Output "PASS cleanup $p"
}
