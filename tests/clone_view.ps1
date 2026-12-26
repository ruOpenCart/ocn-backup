param([ValidatePattern('^[A-Za-z0-9_-]+$')][string]$Prefix='clone')
$env:CAPTURE_PREFIX=$Prefix
$ErrorActionPreference='Stop'
$p='bkview'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$p,'-f',"$PSScriptRoot/clone_view.yaml")
foreach ($variant in 'stock','ai','re1','re2') {
    $folder="$Prefix-$variant"
    if (!(Test-Path -LiteralPath "$PSScriptRoot/screens/$folder/index.html") -or
        !(Test-Path -LiteralPath "$PSScriptRoot/screens/$folder/catalog.html")) {throw "Missing capture $variant"}
}
try {
    docker @dc run --rm --pull never renderer
    if ($LASTEXITCODE) {throw "Failed capture $p"}
} finally {
    docker @dc down -v
    Remove-Item Env:CAPTURE_PREFIX
    foreach ($kind in 'container','network','volume') {
        $flag=if($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flag --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $kind cleanup for $p"}
    }
    Write-Output "PASS cleanup $p"
}
