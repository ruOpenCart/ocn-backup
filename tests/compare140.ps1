$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$p='bkcompare140'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:GROUP140=$p
$dc=@('compose','-p',$p,'-f','compare140.yaml')
$dir=$null
try {
    $zip=(Resolve-Path 'screens/1.3.0/ocn_backup.ocmod.zip').Path
    if ((Get-FileHash $zip).Hash -ne 'dfcc0aaf137dcacac3fb7fc6fc9a0660dab123c7fee71e071996a30fcecaf3f4') {throw 'Baseline'}
    $dir=New-Item -ItemType Directory -Path "screens/$p"
    [IO.Compression.ZipFile]::ExtractToDirectory($zip,$dir.FullName)
    docker @dc run --rm --pull never -T perf
    if ($LASTEXITCODE) {throw 'Benchmark'}
} finally {
    docker @dc down
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flag=if($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flag --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {$failed=$true}
    }
    Pop-Location
    Remove-Item Env:GROUP140
    $root=(Resolve-Path "$PSScriptRoot/screens").Path
    if (!$failed -and $dir -and $p -match '^bkcompare140[a-f0-9]{12}$' -and (Resolve-Path -LiteralPath $dir.FullName).Path -eq (Join-Path $root $p)) {
        Remove-Item -LiteralPath $dir.FullName -Recurse -Force
    }
    if ($failed) {throw "Check cleanup $p"}
    Write-Output "PASS cleanup $p"
}
