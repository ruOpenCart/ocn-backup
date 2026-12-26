param([ValidateSet('re1','re2')][string]$Variant='re1',[switch]$CurrentRE2,
      [string]$BackupZip="$PSScriptRoot/../ocn_backup.ocmod.zip",
      [string]$UpdaterZip="$PSScriptRoot/screens/updater5.zip")
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:ACCEPT_DB='mariadb:11.4'
$env:ACCEPT_PHP='8.1.34'
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_CORE=if ($CurrentRE2 -and $Variant -eq 're2') {'center5re2'} else {$Variant}
$env:ACCEPT_RUN="center5-$Variant"
$env:TEST_PASSWORD = [guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES = (Resolve-Path ../../theme/build/qa/node_modules).Path
$p = 'bkcenter5' + [guid]::NewGuid().ToString('N').Substring(0,10)
$dc = @('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','center5.yaml')
function Invoke-CenterCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed $env:ACCEPT_RUN ($LASTEXITCODE)" }
}
try {
    Write-Output $env:ACCEPT_RUN
    if (!(Test-Path $UpdaterZip -PathType Leaf)) { throw 'Missing local Updater package' }
    Copy-Item -LiteralPath $UpdaterZip -Destination "screens/center5-$Variant-updater.zip"
    Write-Output (Get-FileHash "screens/center5-$Variant-updater.zip").Hash
    if ($env:ACCEPT_CORE -eq 'center5re2') {
        tar -cf screens/center5re2.tar "@../../re/dist/opencart-4.1.0.4.RE2-local.zip"
        if ($LASTEXITCODE) { throw 'Cannot prepare the local RE2 archive' }
    }
    Copy-Item -LiteralPath $BackupZip -Destination "screens/center5-$Variant.zip"
    Write-Output (Get-FileHash "screens/center5-$Variant.zip").Hash
    Invoke-CenterCompose up -d --pull never --wait shop
    if ($env:ACCEPT_CORE -eq 'center5re2') {
        docker @dc exec -T shop test -f /tmp/verified-native
        if ($LASTEXITCODE) { throw 'Bundled Updater differs from the selected ZIP. Check RE2-local and -UpdaterZip.' }
    }
    if ($Variant -eq 're1') {
        Invoke-CenterCompose exec -T shop chown www-data:www-data /handoff
        Invoke-CenterCompose exec -T -d --user www-data shop php -d auto_prepend_file= /opt/worker.php
    }
    Invoke-CenterCompose run --rm --no-deps browser node center5.cjs
    Invoke-CenterCompose exec -T --user www-data shop php /opt/center5.php audit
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
