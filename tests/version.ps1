param([ValidateSet('stock','ai','re1','re2')][string]$Variant='stock',
      [string]$Php='8.1.34',[ValidateSet('mariadb','mysql')][string]$Engine='mariadb',[switch]$FromAlpha,[switch]$FromBeta,[switch]$FromAlpha130,[switch]$FromBeta130,[switch]$FromAlpha140,[switch]$FromBeta140,[switch]$FromRc140,[switch]$From141,[switch]$FromBeta150,[switch]$FromRC150)
$ErrorActionPreference='Stop'
$env:ACCEPT_DB=if($Engine -eq 'mysql'){'mysql:8.4'}else{'mariadb:11.4'}
$env:ACCEPT_PHP=$Php
$env:ACCEPT_CASE=$Variant
$env:ACCEPT_CORE=if($Variant -eq 'ai'){'stock'}else{$Variant}
$env:ACCEPT_RUN="$Variant-$Engine-$Php"
$env:TEST_PASSWORD=[guid]::NewGuid().ToString('N').Substring(0,16)
$env:PW_MODULES=(Resolve-Path "$PSScriptRoot/../../theme/build/qa/node_modules").Path
$p='bkversion'+[guid]::NewGuid().ToString('N').Substring(0,10)
$env:VERSION_RUN=$p
$dc=@('compose','-p',$p,'-f','shop.yaml','-f','accept.yaml','-f','version.yaml')
function Invoke-VersionCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Failed $env:ACCEPT_RUN ($LASTEXITCODE)" }
}
Push-Location $PSScriptRoot
try {
    $env:VERSION_FROM = if ($FromBeta130) {'1.3.0-beta.1'} elseif ($FromAlpha130) {'1.3.0-alpha.1'} elseif ($FromBeta) {'1.2.0-beta.1'} elseif ($FromAlpha) {'1.2.0-alpha.1'} else {'1.3.0'}
    $original = if ($FromBeta130) {'screens/1.3.0-beta.1/ocn_backup.ocmod.zip'} elseif ($FromAlpha130) {'screens/1.3.0-alpha.1/ocn_backup.ocmod.zip'} elseif ($FromBeta) {'screens/1.2.0-beta.1/ocn_backup.ocmod.zip'} elseif ($FromAlpha) {'screens/1.2.0-alpha.1/ocn_backup.ocmod.zip'} else {'screens/1.3.0/ocn_backup.ocmod.zip'}
    $digest = if ($FromBeta130) {'6f99a96de1685a96205bf7ffdd569495282bbb4cb313d254e8a9e7b0155896bb'} elseif ($FromAlpha130) {'4fc524e688319e75e7506ee432826d04a189c89ecf59105a5c9634fb3f3bc4c0'} elseif ($FromBeta) {'ab1b6effe89754586e16e7a83b5e7ea0c8e233205ff7e5141a57076ddfa46a8e'} elseif ($FromAlpha) {'b4b4bffe6ed86b37f4b5f265a6d8a15d4b4598328372786a9474453ff585432f'} else {'dfcc0aaf137dcacac3fb7fc6fc9a0660dab123c7fee71e071996a30fcecaf3f4'}
    if ($FromRC150) {
        $env:VERSION_FROM='1.5.0-rc.1'
        $original='screens/1.5.0-rc.1/ocn_backup.ocmod.zip'
        $digest='433cb45bd6dd04a0f59e516504564dcb1b7e9a0c134603829e2d1e939b0d3c85'
    } elseif ($FromBeta150) {
        $env:VERSION_FROM='1.5.0-beta.1'
        $original='screens/1.5.0-beta.1/ocn_backup.ocmod.zip'
        $digest='2d618d9882badbbce150571c807e2dc2cacc139ca7b1799ae815d8a0c4bdbad1'
    } elseif ($From141) {
        $env:VERSION_FROM='1.4.1'
        $original='screens/1.4.1/ocn_backup.ocmod.zip'
        $digest='3f5a4bc37c628ad4e7763d096d2a29aa359b242b2d0943db245a92911cd3f794'
    } elseif ($FromRc140) {
        $env:VERSION_FROM='1.4.0-rc.1'
        $original='screens/1.4.0-rc.1/ocn_backup.ocmod.zip'
        $digest='407775adcd5dd1fa6d08309d2e68de671e39a8058df08f7dfeb937293de4fcae'
    } elseif ($FromBeta140) {
        $env:VERSION_FROM='1.4.0-beta.1'
        $original='screens/1.4.0-beta.1/ocn_backup.ocmod.zip'
        $digest='4a3b420cc5d10e8af1ab959d3b477751d18c69fdcb63b74f34f42dac684ef469'
    } elseif ($FromAlpha140) {
        $env:VERSION_FROM='1.4.0-alpha.1'
        $original='screens/1.4.0-alpha.1/ocn_backup.ocmod.zip'
        $digest='481579f9024254b848e81f94165b5d1e7a378e58abcdd7de3a84fac8d8eb4742'
    }
    if ((Get-FileHash $original).Hash -ne $digest) {throw "Expected original $env:VERSION_FROM package"}
    Write-Output "Candidate $((Get-FileHash screens/ocn_backup.ocmod.zip).Hash)"
    Copy-Item -LiteralPath $original -Destination "screens/$p.zip"
    Write-Output "$env:ACCEPT_RUN $((Get-FileHash "screens/$p.zip").Hash)"
    Invoke-VersionCompose up -d --pull never --wait shop
    $browser=@('run','--rm','--no-deps','browser','node')
    $phpCommand=@('exec','-T','--user','www-data','shop','php')
    Invoke-VersionCompose @browser shop.cjs schedule
    Invoke-VersionCompose @phpCommand /tests/cron.php due
    Invoke-VersionCompose @phpCommand extension/ocn_backup/system/cron.php
    Invoke-VersionCompose @phpCommand /tests/cron.php check
    Invoke-VersionCompose @browser version.cjs info
    Invoke-VersionCompose @phpCommand /tests/version.php setup
    Invoke-VersionCompose @browser version.cjs apply
    Invoke-VersionCompose @phpCommand /tests/version.php audit
    Invoke-VersionCompose @browser version.cjs candidate
} finally {
    docker @dc down -v
    Remove-Item -LiteralPath "screens/$p.zip" -ErrorAction SilentlyContinue
    Pop-Location
    Remove-Item Env:TEST_PASSWORD,Env:VERSION_RUN,Env:VERSION_FROM
    foreach ($object in 'container','network','volume') {
        $flags = if ($object -eq "container") { "-aq" } else { "-q" }
        $left = docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) { throw "Check $object cleanup for $p" }
    }
    Write-Output "PASS cleanup $p"
}
