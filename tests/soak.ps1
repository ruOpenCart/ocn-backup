param([ValidatePattern('^[0-9a-fA-F]{64}$')][string]$Sha256,[switch]$Preview,[switch]$Rc140)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bksoak'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:ACCEPT_DB='mariadb:11.4'
$env:ACCEPT_PHP='8.1.34'
$env:ACCEPT_CASE=$env:ACCEPT_CORE='stock'
$env:ACCEPT_RUN=$p
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','probe5.yaml','-f','soak.yaml')
function Invoke-SoakCompose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p ($LASTEXITCODE)"}
}
$started=$false
try {
    if ($Preview -or $Rc140) {
        if (!$Sha256) {throw 'Pass the verified preview checksum'}
        $version=if ($Rc140) {'1.4.0-rc.1'} else {'1.2.0-rc.1'}
        $env:SOAK_ARCHIVE="$p.zip"
        $script='shop.cjs'
        Copy-Item "screens/$version/ocn_backup.ocmod.zip" "screens/$p.zip"
    } elseif ($Sha256) {
        $version='1.1.0-rc.1'
        $env:SOAK_ARCHIVE="$p.zip"
        $script='shop.cjs'
        Copy-Item ../ocn_backup.ocmod.zip "screens/$p.zip"
    } else {
        # Reproduce the historical STABLE.md run.
        $version='1.0.0-rc.2'
        $Sha256='2bcd986baee041cfbb75354ba79954569e59ace7b25074c588d10d7bc0029e2f'
        $env:SOAK_ARCHIVE='soak.zip'
        $script="screens/$p.cjs"
        git show 34f1e77:tests/shop.cjs | Set-Content $script -Encoding utf8
        if ($LASTEXITCODE) {throw 'Missing rc.2 test'}
    }
    $archive=(Resolve-Path "screens/$env:SOAK_ARCHIVE").Path
    if ((Get-FileHash $archive -Algorithm SHA256).Hash -ne $Sha256) {throw "Unexpected ZIP hash for $version"}
    $zip=[IO.Compression.ZipFile]::OpenRead($archive)
    try {
        $reader=[IO.StreamReader]::new($zip.GetEntry('install.json').Open())
        try { $meta=$reader.ReadToEnd() | ConvertFrom-Json } finally { $reader.Dispose() }
        if ($meta.code -cne 'ocn_backup' -or $meta.version -cne $version) {throw "Expected OCN Backup $version"}
    } finally { $zip.Dispose() }
    Write-Output "$(Get-Date -Format o) $p $version SHA256 $Sha256"
    $started=$true
    Invoke-SoakCompose up -d --pull never --wait shop
    Invoke-SoakCompose exec -T shop install -d -m 0700 -o www-data -g www-data /var/www/autotrial
    Invoke-SoakCompose run --rm --no-deps browser node $script probe
    $php=@('exec','-T','--user','www-data','shop','php')
    Invoke-SoakCompose @php /tests/probe5.php setup
    Invoke-SoakCompose @php /tests/soak.php init
    Invoke-SoakCompose @php extension/ocn_backup/system/cron.php
    Invoke-SoakCompose @php /tests/soak.php start $version
    Write-Output "$(Get-Date -Format o) Start 1440 ticks"
    $timer=[Diagnostics.Stopwatch]::StartNew()
    foreach ($minute in 1..1440) {
        $wait=60*$minute-$timer.Elapsed.TotalSeconds
        if ($wait -lt -60) {throw 'Missed heartbeat'}
        if ($wait -gt 0) {Start-Sleep -Milliseconds ([int]($wait*1000))}
        Invoke-SoakCompose @php extension/ocn_backup/system/cron.php
        if ($minute % 60 -eq 0 -and $minute -lt 1440) {
            Write-Output "$(Get-Date -Format o) Minute $minute"
            Invoke-SoakCompose @php /tests/soak.php interval $version
        }
    }
    Invoke-SoakCompose @php /tests/soak.php end $version
    Write-Output "$(Get-Date -Format o) Finished 1440 ticks"
} finally {
    if ($started) { docker @dc down -v }
    Pop-Location
    Remove-Item Env:TEST_PASSWORD, Env:SOAK_ARCHIVE
    foreach ($file in "$PSScriptRoot/screens/$p.zip","$PSScriptRoot/screens/$p.cjs") {
        if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file }
    }
    if ($started) {
      foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'}else{'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $object cleanup for $p"}
      }
      Write-Output "PASS cleanup $p"
    }
}
