param([ValidateSet('stock','ai','re1','re2','stable','drill','rescue','fault','probe','variants')][string[]]$Cases=@('stock','ai','re1','re2','stable','drill','rescue','fault','probe','variants'))
$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$true
Set-Location $PSScriptRoot
$env:OCN_TEST_PACKAGE='./screens/1.4.0-rc.1/ocn_backup.ocmod.zip'
$env:OCN_MONITOR_TEST='disposable'
$hash=(Get-FileHash $env:OCN_TEST_PACKAGE).Hash
$errors=@()
function Invoke-BackupRcTest([string]$Label,[string]$Script,[string[]]$Params) {
    if ((Get-FileHash $env:OCN_TEST_PACKAGE).Hash -ne $hash -or
        (Get-FileHash screens/ocn_backup.ocmod.zip).Hash -ne $hash -or
        (Get-Content "$env:OCN_TEST_PACKAGE.sha256" -Raw).Trim() -ne "$hash  ocn_backup.ocmod.zip") {throw 'Unexpected candidate'}
    Write-Output "$(Get-Date -Format T) $Label $hash"
    $file="screens/rc140-$Label.log"
    $PSNativeCommandUseErrorActionPreference=$false
    pwsh -NoProfile -File $Script @Params *> $file
    $code=$LASTEXITCODE
    if (!(Select-String -LiteralPath $file -Pattern '^PASS cleanup ' -Quiet)) {throw "Check Docker cleanup for $Label"}
    if ($code) {$script:errors+=$Label}
    Write-Output "$(Get-Date -Format T) $Label exit $code"
}
foreach ($case in $Cases) {
    switch ($case) {
        'stable' {Invoke-BackupRcTest stable version.ps1 @('stock','8.1.34','mariadb')}
        'drill' {Invoke-BackupRcTest drill drill130.ps1 @('stock','mariadb:11.4','-Candidate')}
        'rescue' {Invoke-BackupRcTest rescue rescue140.ps1 @('-Preview')}
        'fault' {Invoke-BackupRcTest fault fault130.ps1 @('mysql:8.4')}
        'variants' {
            foreach ($variant in 'ai','re1','re2') {
                $engine=if($variant -eq 're1') {'mariadb:11.4'}else{'mysql:8.4'}
                Invoke-BackupRcTest "drill-$variant" drill130.ps1 @($variant,$engine,'-Candidate')
                Invoke-BackupRcTest "rescue-$variant" rescue140.ps1 @($engine,$variant,'-Preview')
            }
        }
        'probe' {Invoke-BackupRcTest probe probe5.ps1 @('stock','8.1.34','mariadb','-Audit')}
        default {
            $parameters=if($case -in 'stock','re1') {@($case,'8.1.34','mariadb')}else{@($case,'8.4.29','mysql')}
            Invoke-BackupRcTest "accept-$case" accept.ps1 $parameters
            Invoke-BackupRcTest "version-$case" version.ps1 ($parameters + @('-FromBeta140'))
        }
    }
}
if ($errors.Count) {throw ($errors -join ', ')}
