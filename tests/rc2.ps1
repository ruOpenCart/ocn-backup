param(
    [ValidateSet('install','upgrade','rescue','wizard','services','faults')][string]$Suite,
    [ValidateSet('stock','ai','re1','re2')][string[]]$Variants=@('stock','ai','re1','re2'),
    [ValidateSet('mariadb','mysql')][string[]]$Databases=@('mariadb','mysql')
)
$ErrorActionPreference='Stop'
if (!$Suite) {throw 'Choose one suite'}
$zip=Join-Path $PSScriptRoot '../ocn_backup.ocmod.zip'
$digest=(Get-FileHash -LiteralPath $zip).Hash
Write-Output "Checking $Suite $digest"
function Invoke-CandidateCheck {
    param([string]$Name,[scriptblock]$Check)
    if ((Get-FileHash -LiteralPath $zip).Hash -ne $digest) {throw 'ZIP changed'}
    Write-Output "BEGIN $Name"
    Push-Location $PSScriptRoot
    try {
        & $Check
    } finally {
        Pop-Location
    }
    if ((Get-FileHash -LiteralPath $zip).Hash -ne $digest) {throw 'ZIP changed during test'}
    Write-Output "PASS suite $Name"
}
if ($Suite -eq 'wizard') {Copy-Item -LiteralPath $zip -Destination "$PSScriptRoot/screens/wizard.zip"}
if ($Suite -eq 'services') {
    Invoke-CandidateCheck 'hosting' {./hosting.ps1}
    Invoke-CandidateCheck 'loss' {./loss.ps1}
    Invoke-CandidateCheck 'history' {./history.ps1}
    Invoke-CandidateCheck 'probe' {./probe5.ps1 stock -Audit}
    Invoke-CandidateCheck 'point' {./point.ps1 re1}
    Invoke-CandidateCheck 'updater-re1' {./center5.ps1 re1}
    Invoke-CandidateCheck 'updater-re1-current' {./center5.ps1 re1 -UpdaterZip (Resolve-Path ./screens/updater-rc2.zip).Path}
    Invoke-CandidateCheck 'updater-re1-stable' {./center5.ps1 re1 -UpdaterZip (Resolve-Path ./screens/updater-stable.zip).Path}
    Invoke-CandidateCheck 'updater-re2' {./center5.ps1 re2 -CurrentRE2 -UpdaterZip (Resolve-Path ./screens/updater-stable.zip).Path}
    Invoke-CandidateCheck 'local-re2' {./accept.ps1 re2 8.4.29 mysql -RemovePackage -CurrentRE2}
} elseif ($Suite -eq 'faults') {
    Invoke-CandidateCheck 'process' {./break4.ps1 mysql:8.4}
    Invoke-CandidateCheck 'faults' {./rescue.ps1 faults stock mariadb:11.4}
} else {
    foreach ($variant in $Variants) {
        switch ($Suite) {
            'install' {
                foreach ($db in $Databases) {
                    foreach ($php in '8.1.34','8.4.29') {
                        Invoke-CandidateCheck "install-$variant-$db-$php" {
                            ./accept.ps1 $variant $php $db -RemovePackage:($php -eq '8.4.29')
                        }
                    }
                }
            }
            'upgrade' {
                Invoke-CandidateCheck "from-beta5-$variant" {./upgrade.ps1 $variant 8.2.37 mariadb -From beta.5}
                Invoke-CandidateCheck "from-rc1-$variant" {./upgrade.ps1 $variant 8.3.38 mysql -From rc.1}
                Invoke-CandidateCheck "from-rc2-$variant" {./upgrade.ps1 $variant 8.4.29 mysql -From rc.2}
            }
            'wizard' {
                Invoke-CandidateCheck "wizard-$variant" {
                    if ($variant -in 'ai','re2') {./wizard.ps1 $variant 8.4.29 mysql}
                    else {./wizard.ps1 $variant}
                }
            }
            'rescue' {
                Invoke-CandidateCheck "web-$variant" {
                    if ($variant -in 'stock','re2') {./rescue.ps1 web $variant mysql:8.4}
                    else {./rescue.ps1 web $variant mariadb:11.4}
                }
                Invoke-CandidateCheck "cli-$variant" {
                    $engine=if ($variant -in 're1','re2') {'mysql:8.4'} else {'mariadb:11.4'}
                    $previous=if ($variant -in 'stock','re2') {'rc.1'} else {'beta.5'}
                    ./rescue.ps1 cli $variant $engine -From $previous
                }
            }
        }
    }
}
