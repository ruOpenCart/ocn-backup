$ErrorActionPreference='Stop'
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path "$PSScriptRoot/../../theme/build/qa/node_modules").Path
$p='bkhosting'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f',"$PSScriptRoot/shop.yaml",'-f',"$PSScriptRoot/hosting.yaml")
function Invoke-HostingCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw 'Hosting verification failed'}
}
try {
    Invoke-HostingCompose up -d --pull never --wait shop
    Invoke-HostingCompose run --rm --no-deps browser node shop.cjs
    Invoke-HostingCompose exec -T --user www-data shop php -d auto_prepend_file= /opt/audit.php
    Invoke-HostingCompose exec -T shop php -d auto_prepend_file= /opt/hosting.php metrics
    Invoke-HostingCompose exec -T shop php -d auto_prepend_file= /opt/hosting.php restrict
    Invoke-HostingCompose run --rm --no-deps browser node hosting.cjs
} finally {
    docker @dc down -v
    Remove-Item Env:TEST_PASSWORD, Env:PW_MODULES
    foreach ($obj in 'container','network','volume') {
        $flags=if ($obj -eq 'container') {'-aq'} else {'-q'}
        $left=docker $obj ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Cleanup failed for $p $obj"}
    }
    Write-Output "PASS cleanup $p"
}
