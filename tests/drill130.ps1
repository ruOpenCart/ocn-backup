param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',
      [ValidateSet('mariadb:11.4','mysql:8.4')][string]$Image='mariadb:11.4',[switch]$Candidate)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$project='bkdrill'+[guid]::NewGuid().ToString('N').Substring(0,12)
$env:TRANSFER_PASS=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:TRANSFER_DB_IMAGE=$Image
$env:TRANSFER_VARIANT=$Variant
$env:TRANSFER_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:TRANSFER_ZIP="$project.zip"
$zip=Join-Path "$PSScriptRoot/screens" $env:TRANSFER_ZIP
$dc=@('compose','-p',$project,'-f','transfer.yaml','-f','transfer_preview.yaml','-f','drill130.yaml')
try {
    if ($Candidate) {
        $version=(Get-Content ../ocn_backup.ocmod/install.json -Raw|ConvertFrom-Json).version
        if ($version -ne '1.4.0-alpha.1') {throw 'Expected 1.4.0-alpha.1'}
        Copy-Item "screens/$version/ocn_backup.ocmod.zip" $zip
        if ((Get-Content "screens/$version/ocn_backup.ocmod.zip.sha256" -Raw).Trim() -ne "$((Get-FileHash $zip).Hash)  ocn_backup.ocmod.zip") { throw 'checksum' }
    } else {
        [IO.Compression.ZipFile]::CreateFromDirectory((Resolve-Path ../ocn_backup.ocmod).Path,$zip)
    }
    docker @dc up --pull never --abort-on-container-exit --exit-code-from test --attach test
    if ($LASTEXITCODE) { throw "Drill failed ($LASTEXITCODE)" }
} finally {
    docker @dc down -v
    $failed=$LASTEXITCODE -ne 0
    foreach ($kind in 'container','network','volume') {
        $flag=if ($kind -eq 'container'){'-aq'}else{'-q'}
        $left=docker $kind ls $flag --filter "label=com.docker.compose.project=$project"
        if ($LASTEXITCODE -or $left) { $failed=$true }
    }
    Pop-Location
    Remove-Item Env:TRANSFER_PASS,Env:TRANSFER_DB_IMAGE,Env:TRANSFER_VARIANT,Env:TRANSFER_CORE,Env:TRANSFER_ZIP
    if (Test-Path -LiteralPath $zip) {Remove-Item -LiteralPath $zip}
    if ($failed) {throw "Check cleanup $project"}
    Write-Output "PASS cleanup $project"
}
