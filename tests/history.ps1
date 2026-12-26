$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path ../../theme/build/qa/node_modules).Path
$p='history'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','history.yaml')
function Invoke-HistoryTest {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed ($LASTEXITCODE)" }
}
$php=@('exec','-T','--user','www-data','shop','php')
$browser=@('run','--rm','--no-deps','browser','node','shop.cjs')
$shopuser=@('exec','-T','--user','www-data','shop')
try {
    Invoke-HistoryTest run --rm --no-deps gitseed
    Invoke-HistoryTest up -d --pull never --wait shop
    Invoke-HistoryTest @php /tests/history_filter.php
    Invoke-HistoryTest @php /tests/history_git.php
    Invoke-HistoryTest @php /tests/history.php seed
    Invoke-HistoryTest @browser history-before
    Invoke-HistoryTest @php /tests/history.php change
    Invoke-HistoryTest @browser history-after
    Invoke-HistoryTest @php /tests/history.php verify
    Invoke-HistoryTest @shopuser sh -c 'cd /var/www/vault/.history/history.git && /tools/git fsck && test -z "$(/tools/git remote)" && test "$(/tools/git rev-list --count HEAD)" = 2 && ! /tools/git log -p --all | grep -q SYNTHETIC_HISTORY_SECRET'
} finally {
    docker @dc down -v
    Pop-Location
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq 'container') { '-aq' } else { '-q' }
        $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Remove-Item Env:TEST_PASSWORD
    Write-Output "PASS cleanup $p"
}
