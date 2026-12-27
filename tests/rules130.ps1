$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=$PSScriptRoot
$p='bkrules130'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','rules130.yaml')
try {
    docker @dc up --pull never -d --wait shop
    if ($LASTEXITCODE) { throw 'setup failed' }
    docker @dc exec -T --user www-data shop php /quiet130.php
    if ($LASTEXITCODE) { throw 'writer guard failed' }
    docker @dc exec -T --user www-data shop php /rules130.php
    if ($LASTEXITCODE) { throw 'rules failed' }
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
