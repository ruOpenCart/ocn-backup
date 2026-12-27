param([ValidateSet('stock','ai','re1','re2','alpha','drill','rescue','fault','probe')][string[]]$Cases=@('stock','ai','re1','re2','alpha','drill','rescue','fault','probe'))
$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$true
Set-Location $PSScriptRoot
$env:OCN_TEST_PACKAGE='./screens/1.4.0-beta.1/ocn_backup.ocmod.zip'
$env:OCN_MONITOR_TEST='disposable'
$hash=(Get-FileHash $env:OCN_TEST_PACKAGE).Hash
$errors=@()
function Invoke-BackupBetaTest([string]$Label,[string]$Script,[string[]]$Params) {
    if ((Get-FileHash $env:OCN_TEST_PACKAGE).Hash -ne $hash -or
        (Get-FileHash screens/ocn_backup.ocmod.zip).Hash -ne $hash -or
        (Get-Content "$env:OCN_TEST_PACKAGE.sha256" -Raw).Trim() -ne "$hash  ocn_backup.ocmod.zip") {throw 'Unexpected candidate'}
    Write-Output "$(Get-Date -Format T) $Label $hash"
    $file="screens/beta140-$Label.log"
    $PSNativeCommandUseErrorActionPreference=$false
    pwsh -NoProfile -File $Script @Params *> $file
    $code=$LASTEXITCODE
    if (!(Select-String -LiteralPath $file -Pattern '^PASS cleanup ' -Quiet)) {throw "Check Docker cleanup for $Label"}
    if ($code) {$script:errors+=$Label}
    Write-Output "$(Get-Date -Format T) $Label exit $code"
}
foreach ($case in $Cases) {
    switch ($case) {
        'alpha' {Invoke-BackupBetaTest alpha version.ps1 @('stock','8.1.34','mariadb','-FromAlpha140')}
        'drill' {Invoke-BackupBetaTest drill drill130.ps1 @('stock','mariadb:11.4','-Candidate')}
        'rescue' {Invoke-BackupBetaTest rescue rescue140.ps1 @('-Preview')}
        'fault' {Invoke-BackupBetaTest fault fault130.ps1 @('mysql:8.4')}
        'probe' {Invoke-BackupBetaTest probe probe5.ps1 @('stock','8.1.34','mariadb','-Audit')}
        default {
            $parameters=if($case -in 'stock','re1') {@($case,'8.1.34','mariadb')}else{@($case,'8.4.29','mysql')}
            Invoke-BackupBetaTest "accept-$case" accept.ps1 $parameters
            Invoke-BackupBetaTest "version-$case" version.ps1 $parameters
        }
    }
}
if ($errors.Count) {throw ($errors -join ', ')}
