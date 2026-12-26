param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',[string]$Php='8.1.34',[ValidateSet('mariadb','mysql')][string]$Engine='mariadb',[switch]$CurrentRE2)
$ErrorActionPreference='Stop'
# Freeze the package once before running the matrix, even if other jobs rebuild the ZIP.
if (!(Test-Path -LiteralPath "$PSScriptRoot/screens/wizard.zip" -PathType Leaf)) {
    throw 'Copy ocn_backup.ocmod.zip to tests/screens/wizard.zip before running this matrix.'
}
Write-Output (Get-FileHash -LiteralPath "$PSScriptRoot/screens/wizard.zip" -Algorithm SHA256).Hash
Push-Location $PSScriptRoot
$env:ACCEPT_DB=if($Engine -eq 'mysql'){'mysql:8.4'}else{'mariadb:11.4'}
$env:ACCEPT_PHP=$Php
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:ACCEPT_RUN="$Variant-$Engine-$Php"
if ($CurrentRE2 -and $Variant -eq 're2') {
    $env:ACCEPT_CORE='center5re2'
    $env:ACCEPT_RUN="re2local-$Engine-$Php"
}
$env:TEST_PASSWORD = [guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES = (Resolve-Path ../../theme/build/qa/node_modules).Path
$p = 'bkwizard' + [guid]::NewGuid().ToString('N').Substring(0,10)
$dc = @('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','wizard.yaml')
function Invoke-WizardCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed $env:ACCEPT_RUN ($LASTEXITCODE)" }
}
try {
    Write-Output $env:ACCEPT_RUN
    Invoke-WizardCompose up -d --pull never --wait shop
    Invoke-WizardCompose run --rm --no-deps browser node shop.cjs schedule
    $command = @('exec','-T','--user','www-data','shop','php')
    Invoke-WizardCompose @command /tests/cron.php due
    Invoke-WizardCompose @command extension/ocn_backup/system/cron.php
    Invoke-WizardCompose @command /tests/cron.php check
    Invoke-WizardCompose run --rm --no-deps browser node wizard.cjs
} finally {
    docker @dc down -v
    Pop-Location
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq "container") { "-aq" } else { "-q" }
        $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Remove-Item Env:TEST_PASSWORD
    Write-Output "PASS cleanup $p"
}
