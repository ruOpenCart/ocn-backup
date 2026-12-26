$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bknotify'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:NOTIFY_RUN=$p
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','auto_history.yaml')
function Invoke-NotifyCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p ($LASTEXITCODE)"}
}
try {
    [IO.Compression.ZipFile]::CreateFromDirectory((Resolve-Path '../ocn_backup.ocmod').Path,"$PSScriptRoot/screens/$p.zip")
    $demo=[IO.Compression.ZipFile]::Open("$PSScriptRoot/screens/$p-demo.zip",'Create')
    try {
        $entries=@{'install.json'='{"name":"History fixture","version":"1.0.0","author":"Test","link":"https://example.test/"}';'catalog/controller/demo.php'='<?php echo 1;';'catalog/controller/config.php'='<?php // synthetic-secret';'catalog/controller/payment.php'='<?php $api_key = "synthetic-secret";'}
        foreach($path in $entries.Keys) {
            $entry=$demo.CreateEntry($path).Open()
            try { $entry.Write([Text.Encoding]::UTF8.GetBytes($entries[$path])) }
            finally { $entry.Dispose() }
        }
    } finally {$demo.Dispose()}
    Invoke-NotifyCompose up -d --pull never --wait shop
    $browser=@('run','--rm','--no-deps','browser','node','auto_history.cjs')
    $php=@('exec','-T','--user','www-data','shop','php')
    Invoke-NotifyCompose @browser install
    Invoke-NotifyCompose @php /tests/auto_history.php installed
    Invoke-NotifyCompose @php /tests/notify.php
    Invoke-NotifyCompose @php extension/ocn_backup/system/backup.php notify status
    Invoke-NotifyCompose @browser uninstall
    Invoke-NotifyCompose @php /tests/auto_history.php removed
} finally {
    docker @dc down -v
    foreach ($name in "$p.zip","$p-demo.zip") {
        if (Test-Path -LiteralPath "screens/$name") {Remove-Item -LiteralPath "screens/$name"}
    }
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:NOTIFY_RUN
    foreach($resource in 'container','network','volume'){
        $flags=if($resource -eq 'container'){'-aq'}else{'-q'}
        $left=docker $resource ls $flags --filter "label=com.docker.compose.project=$p"
        if($LASTEXITCODE -or $left){throw "Check $resource cleanup for $p"}
    }
    Write-Output "PASS cleanup $p"
}
