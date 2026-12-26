param([ValidateSet('re1','re2')][string]$Variant='re1',[switch]$CurrentRE2)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:ACCEPT_DB='mariadb:11.4'
$env:ACCEPT_PHP='8.1.34'
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_CORE=if ($CurrentRE2 -and $Variant -eq 're2') {'re2local'} else {$Variant}
$env:ACCEPT_RUN="center4-$env:ACCEPT_CORE"
$env:TEST_PASSWORD = [guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES = (Resolve-Path ../../theme/build/qa/node_modules).Path
$p = 'bkcenter' + [guid]::NewGuid().ToString('N').Substring(0,10)
$dc = @('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','center4.yaml')
function Invoke-CenterCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed $env:ACCEPT_RUN ($LASTEXITCODE)" }
}
try {
    Write-Output $env:ACCEPT_RUN
    if (!(Test-Path screens/updater4.zip -PathType Leaf)) { throw 'Missing local Updater package' }
    Copy-Item ../ocn_backup.ocmod.zip "screens/center4-$Variant.zip"
    Invoke-CenterCompose up -d --pull never --wait shop
    Invoke-CenterCompose run --rm --no-deps browser node center4.cjs
    Invoke-CenterCompose exec -T --user www-data shop php /opt/center4.php audit
} finally {
    docker @dc down -v
    Pop-Location
    Remove-Item Env:TEST_PASSWORD
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq "container") { "-aq" } else { "-q" }
        $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Write-Output "PASS cleanup $p"
}
