$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$true
if (!$IsWindows) {throw 'Requires NTFS and PHP x64'}
$root=(Resolve-Path -LiteralPath "$PSScriptRoot/screens").Path
$name='sparse140-'+[guid]::NewGuid().ToString('N')
$base=(New-Item -ItemType Directory -Path (Join-Path $root $name)).FullName
try {
    foreach ($folder in 'web/admin','web/system','storage','vault') {
        New-Item -ItemType Directory -Path (Join-Path $base $folder)|Out-Null
    }
    $item="$base/web/system/volume.bin"
    $null=New-Item -ItemType File -Path $item
    fsutil.exe sparse setflag $item
    if (!((Get-Item -LiteralPath $item).Attributes.HasFlag([IO.FileAttributes]::SparseFile))) {throw 'Sparse flag'}
    $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($base))
    foreach ($size in 50000000000L,100000000000L) {
        $before=$drive.AvailableFreeSpace
        if ($before -lt 16000000000L) {throw 'Free space'}
        $file=[IO.File]::OpenWrite($item)
        try {$file.SetLength($size)} finally {$file.Dispose()}
        if (!((Get-Item -LiteralPath $item).Attributes.HasFlag([IO.FileAttributes]::SparseFile)) -or $drive.AvailableFreeSpace -lt $before-1000000000L) {throw 'Allocation'}
        $ranges=fsutil.exe sparse queryrange $item
        if ($ranges) {throw "Nonempty ranges $ranges"}
        php -r 'require $argv[1];$base=$argv[2];$files=new OcnBackup\Files(realpath("$base/web"),realpath("$base/storage"),realpath("$base/web/admin"),realpath("$base/vault"));$plan=$files->preview(["core"]);if(PHP_INT_SIZE!==8 || $plan["bytes"]!==(int)$argv[3] || $plan["count"]!==1 || $plan["groups"]["core"]["bytes"]!==$plan["bytes"]) exit(1);echo json_encode($plan),"\n";' "$PSScriptRoot/../ocn_backup.ocmod/system/library/files.php" $base $size
        Write-Output "PASS Files::preview $size logical bytes, no allocated file ranges"
    }
} finally {
    if ($name -match '^sparse140-[a-f0-9]{32}$' -and (Resolve-Path -LiteralPath $base).Path -eq (Join-Path $root $name) -and !(Get-Item -LiteralPath $base).LinkType) {
        Remove-Item -LiteralPath $base -Recurse -Force
    }
    if (Test-Path -LiteralPath $base) {throw 'Fixture cleanup'}
    Write-Output 'PASS sparse cleanup'
}
