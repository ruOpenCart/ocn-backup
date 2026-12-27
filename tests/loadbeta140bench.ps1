$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkloadbeta140'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:BETA140_PROJECT=$p
$dc=@('compose','-p',$p,'-f','loadbeta140bench.yaml')
$dir=$null
try {
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    docker @dc run --pull never --rm -T test
    if ($LASTEXITCODE) {throw 'Benchmark'}
} finally {
    docker @dc down -v
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flag=if($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flag --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {$failed=$true}
    }
    Pop-Location
    Remove-Item Env:BETA140_PROJECT
    $root=(Resolve-Path "$PSScriptRoot/screens").Path
    if (!$failed -and $dir -and $p -match '^bkloadbeta140[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
