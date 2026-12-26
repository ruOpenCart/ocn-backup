# Only synthetic data. The isolated network has no outbound access.
$ErrorActionPreference='Stop'
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path "$PSScriptRoot/../../theme/build/qa/node_modules").Path
$p='bkloss'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','cloud.yaml','-f','loss.yaml')
function Invoke-LossCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p ($LASTEXITCODE)"}
}
$php=@('exec','-T','--user','www-data','shop','php')
$browser=@('run','--rm','--no-deps','browser','node','shop.cjs')
$fresh=@('exec','-T','--user','www-data','fresh','php')
Push-Location $PSScriptRoot
try {
    Write-Output $p
    if (!(Test-Path -LiteralPath screens/stock.tar -PathType Leaf)) {throw 'Missing original store'}
    Invoke-LossCompose up -d --pull never --wait shop
    Invoke-LossCompose exec -T shop install -d -m 0700 -o www-data -g www-data /remote /kit /var/www/secrets
    Invoke-LossCompose @php /tests/archive.php
    Invoke-LossCompose @php /tests/oauth.php
    Invoke-LossCompose @browser cloud-install
    Invoke-LossCompose @php extension/ocn_backup/system/cloud.php keygen
    Invoke-LossCompose @php /tests/cloud.php interrupt
    Invoke-LossCompose @browser interrupted
    Invoke-LossCompose @php /tests/cloud.php resume
    Invoke-LossCompose @browser cloud
    # Database on tmpfs. Only the encrypted mock storage and separate kit survive.
    Invoke-LossCompose down
    $left=docker ps -aq --filter "label=com.docker.compose.project=$p"
    if ($LASTEXITCODE -or $left) {throw 'Source still exists'}
    Write-Output 'PASS both source containers removed before starting recovery'
    Invoke-LossCompose up -d --pull never --wait fresh
    Invoke-LossCompose exec -T fresh install -d -m 0700 -o www-data -g www-data /var/www/secrets /var/www/vault /var/www/rehearsal /var/www/html/admin /var/www/html/system/storage
    Invoke-LossCompose @fresh /ocn_backup.ocmod/system/cloud.php restore-key
    Invoke-LossCompose @fresh /tests/cloud.php recover
    Invoke-LossCompose @fresh /tests/loss.php
} finally {
    docker @dc down -v
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:PW_MODULES
    foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'} else {'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $object cleanup for $p"}
    }
    Write-Output "PASS cleanup $p"
}
