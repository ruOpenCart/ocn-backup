param([ValidateSet('8.1.34','8.2.37','8.4.29')][string]$PhpVersion='8.1.34',[switch]$HttpsOnly,[switch]$Native,[switch]$BetaServers,[switch]$SftpOnly,[switch]$MinioOnly)
if ($MinioOnly) {
    if ($HttpsOnly -or $Native -or $BetaServers -or $SftpOnly) { throw 'Use MinioOnly by itself' }
    $BetaServers=$true
}
if ($SftpOnly -and ($Native -or $BetaServers -or $HttpsOnly)) { throw 'Use SftpOnly by itself' }
if ($BetaServers) {
    $Native=$true
    if (!$PSBoundParameters.ContainsKey('PhpVersion')) { $PhpVersion='8.4.29' }
    if ($PhpVersion -eq '8.1.34') { throw 'Native SFTP and SigV4 require PHP 8.2+' }
}
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$env:VAULT_PHP=$PhpVersion
$p='bkvault'+[guid]::NewGuid().ToString('N').Substring(0,12)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','cloud.yaml','-f','vault.yaml')
if ($SftpOnly -or $MinioOnly) { $dc+=@('-f','vault_sftp.yaml') }
if ($Native) {
    $dc+=@('-f','vault_native.yaml')
    if ($BetaServers) { $dc+=@('-f','vault_beta.yaml') }
    $env:TEST_S3_SECRET=[guid]::NewGuid().ToString('N')
}
function Invoke-VaultCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p ($LASTEXITCODE)"}
}
try {
    Write-Output "$p PHP $PhpVersion"
    Invoke-VaultCompose up -d --pull never --wait shop
    Invoke-VaultCompose exec -T shop install -d -m 0700 -o www-data -g www-data /remote /kit /small /var/www/secrets /var/www/vkeys /var/www/autotrial
    if ($Native) {
        Invoke-VaultCompose exec -T shop openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -batch -days 1 -subj /CN=object -addext 'subjectAltName=DNS:object,DNS:dav' -keyout /tls/rustfs_key.pem -out /tls/rustfs_cert.pem
        Invoke-VaultCompose exec -T shop chown 10001:10001 /tls/rustfs_key.pem
        Invoke-VaultCompose exec -T shop sh -ec 'echo "curl.cainfo=/tls/rustfs_cert.pem" > /usr/local/etc/php/conf.d/vault-ca.ini'
        if ($BetaServers) {
            Invoke-VaultCompose exec -T shop sh -ec 'chown 33:33 /fault; cp /tls/rustfs_cert.pem /tls/public.crt; install -o 1001 -g 1001 -m 600 /tls/rustfs_key.pem /tls/private.key'
            if ($MinioOnly) {
                Invoke-VaultCompose up -d --pull never --wait object
            } else {
                Invoke-VaultCompose up -d --pull never --wait object openssh dav
            }
            Invoke-VaultCompose exec -T object minio --version
            Invoke-VaultCompose exec -T shop php -r 'for ($i=0;$i<60;$i++) { if (@fsockopen("object",9000)) exit; sleep(1); } exit(1);'
        } else {
            Invoke-VaultCompose up -d --pull never --wait object openssh
        }
        $scenario = if ($MinioOnly) {'minio'} else {'native'}
        Invoke-VaultCompose exec -T --user www-data shop php /tests/vault.php $scenario
        return
    }
    if ($SftpOnly) {
        Invoke-VaultCompose exec -T --user www-data shop php /tests/vault.php source sftp
    } else {
        Invoke-VaultCompose exec -T --user www-data shop openssl req -x509 -newkey rsa:2048 -nodes -batch -days 1 -subj /CN=localhost -addext subjectAltName=DNS:localhost -keyout /var/www/vkeys/ca.key -out /var/www/vkeys/ca.pem
        Invoke-VaultCompose exec -T --user www-data shop php -d curl.cainfo=/var/www/vkeys/ca.pem /tests/vault_https.php
        if ($HttpsOnly) { return }
        Invoke-VaultCompose exec -T --user www-data shop php /tests/vault.php source
    }
    Invoke-VaultCompose stop shop db
    Invoke-VaultCompose up -d --pull never --wait fresh
    Invoke-VaultCompose exec -T fresh install -d -m 0700 -o www-data -g www-data /var/www/secrets /var/www/vkeys /var/www/vault /var/www/rehearsal /var/www/html/admin /var/www/html/system/storage
    Invoke-VaultCompose exec -T --user www-data fresh php /tests/vault.php restore
} finally {
    docker @dc down -v
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:VAULT_PHP
    if ($Native) { Remove-Item Env:TEST_S3_SECRET }
    foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'}else{'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $object cleanup for $p"}
    }
    Write-Output "PASS cleanup $p"
}
