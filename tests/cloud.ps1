param([ValidateSet('recovery','queue','expiry')][string]$Scenario='recovery')
$ErrorActionPreference='Stop'
Set-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$p='cloud'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','cloud.yaml')
function Invoke-CloudTest {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed ($LASTEXITCODE)" }
}
$php=@('exec','-T','--user','www-data','shop','php')
$browser=@('run','--rm','--no-deps','browser','node','shop.cjs')
$fresh=@('exec','-T','--user','www-data','fresh','php')
try {
    Invoke-CloudTest up -d --pull never --wait shop
    Invoke-CloudTest exec -T shop install -d -m 0700 -o www-data -g www-data /remote /kit /var/www/secrets /var/www/autotrial
    if ($Scenario -ne 'recovery') {
        Invoke-CloudTest @php "/tests/cloud_$Scenario.php"
        return
    }
    Invoke-CloudTest @php /tests/cloud_reconnect.php
    Invoke-CloudTest @php /tests/archive.php
    Invoke-CloudTest @php /tests/oauth.php
    Invoke-CloudTest @browser cloud-install
    Invoke-CloudTest @php extension/ocn_backup/system/cloud.php keygen
    Invoke-CloudTest @php /tests/cloud.php interrupt
    Invoke-CloudTest @browser interrupted
    Invoke-CloudTest @php /tests/cloud.php resume
    Invoke-CloudTest @browser cloud
    Invoke-CloudTest stop shop db
    Invoke-CloudTest up -d --pull never --wait fresh
    Invoke-CloudTest exec -T fresh install -d -m 0700 -o www-data -g www-data /var/www/secrets /var/www/vault /var/www/rehearsal /var/www/html/admin /var/www/html/system/storage
    Invoke-CloudTest @fresh /ocn_backup.ocmod/system/cloud.php restore-key
    Invoke-CloudTest @fresh /tests/cloud.php recover
} finally {
    docker @dc down -v
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq 'container') { '-aq' } else { '-q' }
        $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Remove-Item Env:TEST_PASSWORD
    Write-Output "PASS cleanup $p"
}
