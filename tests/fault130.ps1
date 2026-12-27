param([ValidateSet('mysql:8.4','mariadb:11.4')][string]$Engine='mysql:8.4')
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkfault130'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:FAULT130_PROJECT=$p
$env:PW_MODULES=$PSScriptRoot
$env:RESCUE_CASE='stock'
$env:RESCUE_ENGINE=$Engine
$dc=@('compose','-p',$p,'-f','rescue.yaml','-f','fault130.yaml')
$shop=@('exec','-T','--user','www-data','shop')
$php=@('php','-d','memory_limit=96M','-d','auto_prepend_file=','/tests/fault130.php')
function Invoke-Fault130Compose {
    docker @dc @args
    if ($LASTEXITCODE) {throw "Failed $p ($LASTEXITCODE)"}
}
$dir=$null
try {
    $version=(Get-Content ../ocn_backup.ocmod/install.json -Raw | ConvertFrom-Json).version
    if ($version -notmatch '^1\.(?:3\.0(?:-rc\.\d+)?|4\.0-(?:beta|rc)\.1)$') {throw 'Expected release candidate'}
    $zip="screens/$version/ocn_backup.ocmod.zip"
    $hash=(Get-FileHash $zip).Hash
    if ((Get-Content "$zip.sha256" -Raw).Trim() -ne "$hash  ocn_backup.ocmod.zip") {throw 'Checksum'}
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    [IO.Compression.ZipFile]::ExtractToDirectory($zip,$dir.FullName)
    if ((Get-Content "$dir/install.json" -Raw|ConvertFrom-Json).version -ne $version) {throw 'Version'}
    Write-Output "$p $Engine $version SHA256 $hash"
    Invoke-Fault130Compose up --pull never --wait -d shop
    Invoke-Fault130Compose @shop @php seed
    Invoke-Fault130Compose @shop php /tests/rescue_fixture.php break
    Invoke-Fault130Compose @shop @php verify
    Invoke-Fault130Compose exec -d --user www-data shop @php sql
    Invoke-Fault130Compose @shop sh -ec 'for i in $(seq 1 900); do if test -f /handoff/sql-failed; then echo "SQL worker failed"; exit 1; fi; if test -f /handoff/partial; then exit 0; fi; sleep 0.2; done; exit 1'
    $dbContainer=docker @dc ps -q db
    if ($LASTEXITCODE -or !$dbContainer) {throw 'Missing disposable database'}
    $owner=docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' $dbContainer
    if ($LASTEXITCODE -or $owner -ne $p) {throw 'Unexpected database owner'}
    Invoke-Fault130Compose kill -s SIGKILL db
    Invoke-Fault130Compose @shop touch /handoff/stopped
    Invoke-Fault130Compose @shop sh -ec 'for i in $(seq 1 300); do if test -f /handoff/sql-failed; then echo "SQL worker failed"; exit 1; fi; if test -f /handoff/lost; then exit 0; fi; sleep 0.2; done; exit 1'
    Invoke-Fault130Compose up --pull never --wait -d db
    Invoke-Fault130Compose @shop @php files
    Invoke-Fault130Compose @shop @php switch
    Invoke-Fault130Compose @shop @php activate
    Invoke-Fault130Compose @shop @php recover
    Invoke-Fault130Compose @shop php /tests/rescue_fixture.php rolledback
} finally {
    docker @dc down -v
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flags=if ($kind -eq 'container') {'-aq'}else{'-q'}
        $left=docker $kind ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {$failed=$true}
    }
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:FAULT130_PROJECT,Env:PW_MODULES,Env:RESCUE_CASE,Env:RESCUE_ENGINE
    $root=(Resolve-Path "$PSScriptRoot/screens").Path
    if (!$failed -and $dir -and $p -match '^bkfault130[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
