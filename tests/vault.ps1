param([ValidateSet('8.1.34','8.2.37','8.4.29')][string]$PhpVersion='8.1.34',[switch]$HttpsOnly)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$env:VAULT_PHP=$PhpVersion
$p='bkvault'+[guid]::NewGuid().ToString('N').Substring(0,12)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','cloud.yaml','-f','vault.yaml')
function Invoke-VaultCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p ($LASTEXITCODE)"}
}
try {
    Write-Output "$p PHP $PhpVersion"
    Invoke-VaultCompose up -d --pull never --wait shop
    Invoke-VaultCompose exec -T shop install -d -m 0700 -o www-data -g www-data /remote /kit /small /var/www/secrets /var/www/vkeys /var/www/autotrial
    Invoke-VaultCompose exec -T --user www-data shop openssl req -x509 -newkey rsa:2048 -nodes -batch -days 1 -subj /CN=localhost -addext subjectAltName=DNS:localhost -keyout /var/www/vkeys/ca.key -out /var/www/vkeys/ca.pem
    Invoke-VaultCompose exec -T --user www-data shop php -d curl.cainfo=/var/www/vkeys/ca.pem /tests/vault_https.php
    if ($HttpsOnly) { return }
    Invoke-VaultCompose exec -T --user www-data shop php /tests/vault.php source
    Invoke-VaultCompose stop shop db
    Invoke-VaultCompose up -d --pull never --wait fresh
    Invoke-VaultCompose exec -T fresh install -d -m 0700 -o www-data -g www-data /var/www/secrets /var/www/vkeys /var/www/vault /var/www/rehearsal /var/www/html/admin /var/www/html/system/storage
    Invoke-VaultCompose exec -T --user www-data fresh php /tests/vault.php restore
} finally {
    docker @dc down -v
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:VAULT_PHP
    foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'}else{'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $object cleanup for $p"}
    }
    Write-Output "PASS cleanup $p"
}
