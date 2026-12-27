param([ValidateRange(0,3600)][int]$Interval=45)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=$PSScriptRoot
$p='bkcycle'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','probe5.yaml','-f','endurance.yaml')
try {
    docker @dc up --pull never -d --wait shop
    if ($LASTEXITCODE) { throw 'setup failed' }
    $hash=(Get-FileHash screens/1.3.0-beta.1/ocn_backup.ocmod.zip).Hash
    if ((Get-Content screens/1.3.0-beta.1/ocn_backup.ocmod.zip.sha256 -Raw).Trim() -ne "$hash  ocn_backup.ocmod.zip") {throw 'checksum'}
    $timer=[Diagnostics.Stopwatch]::StartNew()
    Write-Output "ZIP $hash"
    foreach ($day in 0..14) {
        $wait=$day*$Interval-$timer.Elapsed.TotalSeconds
        if ($wait -gt 0) {Start-Sleep -Milliseconds ([int]($wait*1000))}
        if ($day -eq 7) {
            docker @dc restart shop
            if ($LASTEXITCODE) {throw 'restart'}
            docker @dc up --pull never -d --wait shop
            if ($LASTEXITCODE) {throw 'health'}
            Write-Output 'PASS shop restarted'
        }
        docker @dc exec -T --user www-data shop php /tests/endurance.php $day
        if ($LASTEXITCODE) { throw "cycle $day failed" }
        Write-Output "elapsed $($timer.Elapsed.TotalSeconds)"
    }
} finally {
    docker @dc down
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:PW_MODULES
    foreach ($kind in 'container','network','volume') {
        $flags=if($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $kind cleanup for $p"}
    }
    Write-Output "PASS cleanup $p"
}
