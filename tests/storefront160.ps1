param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',
      [ValidateSet('mariadb:11.4','mysql:8.4')][string]$Image='mariadb:11.4',[switch]$BetaQuick)
$ErrorActionPreference='Stop'
Push-Location $PSScriptRoot
$project=$env:OCN_PROJECT
if ($project -notmatch '^ocn-backup-214\d\d-[a-f0-9]{8}$') {throw 'Use docker/ports.php backup temp vanilla'}
$env:TRANSFER_PASS=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:TRANSFER_DB_IMAGE=$Image
$env:TRANSFER_FOCUS=if($BetaQuick){'beta160'}else{''}
$env:TRANSFER_VARIANT=$Variant
$env:TRANSFER_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:TRANSFER_ZIP='1.7.0-alpha.1/ocn_backup.ocmod.zip'
$dc=@('compose','-p',$project,'-f','transfer.yaml','-f','transfer_preview.yaml','-f','storefront160.yaml')
try {
    $reports=@{}
    docker @dc up --pull never --abort-on-container-exit --exit-code-from test --attach test --no-color | ForEach-Object {
        Write-Output $_
        if ($_ -match '(\{"state".+\})$') {
            $row=$Matches[1] | ConvertFrom-Json
            if ($row.storefront -eq 'passed' -or $row.reason -eq 'catalog') { $reports[$row.storefront]=$row }
        }
    }
    if ($LASTEXITCODE) { throw "Drill failed ($LASTEXITCODE)" }
    foreach ($site in $(if($BetaQuick){'passed'}else{'passed','failed'})) {
        if (!$reports[$site]) {throw 'No isolated probe report'}
        $reports[$site] | ConvertTo-Json | Set-Content "screens/storefront160-$site.json" -Encoding utf8
    }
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
    if ($failed) {throw "Check cleanup $project"}
    Write-Output "PASS cleanup $project"
}
