param([ValidateSet('mysql:8.4','mariadb:11.4')][string]$Engine='mysql:8.4',[ValidateRange(0,60)][int]$Minutes=0)
$ErrorActionPreference='Stop'
$p='loadsql'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:LOADSQL_DB=$Engine
$env:LOADSQL_MINUTES="$Minutes"
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=$PSScriptRoot
$dc=@('compose','-p',$p,'-f',"$PSScriptRoot/shop.yaml",'-f',"$PSScriptRoot/loadsql.yaml")
try {
    docker @dc up --pull never --wait -d db
    if ($LASTEXITCODE) { throw 'Database failed' }
    docker @dc run --rm --no-deps --pull never shop
    if ($LASTEXITCODE) { throw 'Load test failed' }
} finally {
    docker @dc down -v
    Remove-Item Env:TEST_PASSWORD, Env:LOADSQL_DB, Env:LOADSQL_MINUTES, Env:PW_MODULES
    foreach ($obj in 'container','network','volume') {
        $flags=if ($obj -eq 'container') {'-aq'} else {'-q'}
        $left=docker $obj ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Cleanup failed for $p $obj"}
    }
    Write-Output "PASS cleanup $p"
}
