param([ValidateSet('cli','faults','web')][string]$Scenario='cli',
      [ValidateSet('legacy','stock','ai','re1','re2')][string]$Variant='legacy',
      [ValidateSet('mysql:8.4','mariadb:11.4')][string]$Engine='mysql:8.4',
      [ValidateSet('current','beta.5','rc.1','rc.2','1.1.0-beta.3')][string]$From='current')
$ErrorActionPreference = 'Stop'
$env:TEST_PASSWORD = [guid]::NewGuid().ToString('N').Substring(0,16)
$env:RESCUE_CASE = $Variant
$env:RESCUE_ENGINE = $Engine
$env:PW_MODULES = (Resolve-Path "$PSScriptRoot/../../theme/build/qa/node_modules").Path
$p=$env:OCN_PROJECT
if ($p -notmatch '^ocn-backup-214\d\d-[a-f0-9]{8}$') {throw 'Use docker/ports.php backup temp vanilla'}
foreach ($kind in 'container','network','volume') {
    $flag=if ($kind -eq 'container'){'-aq'}else{'-q'}
    $existing=docker $kind ls $flag --filter "label=com.docker.compose.project=$p"
    if ($LASTEXITCODE -or $existing) {throw "Project already used or unavailable"}
}
$dc = @('compose','-p',$p,'-f','rescue.yaml')
$shop = @('exec','-T','--user','www-data','shop')
$cli = $shop + @('php','-d','auto_prepend_file=','/opt/backup/system/recover.php')
function Invoke-RescueCompose {
    docker @dc @args
    if ($LASTEXITCODE) { throw "Test command failed ($LASTEXITCODE)" }
}
Push-Location $PSScriptRoot
try {
    Write-Output "Recovery $Scenario $Variant $Engine"
    Invoke-RescueCompose up -d --pull never --wait shop
    $writer='/opt/backup'
    if ($From -ne 'current') {
        $tree=if ($From -eq 'rc.1') {'620dc61:ocn_backup.ocmod'} elseif ($From -eq 'rc.2') {'34f1e77:ocn_backup.ocmod'} else {'8e6074a:ocn_backup.ocmod'}
        if ($From -eq '1.1.0-beta.3') { $tree='6ba959b:ocn_backup.ocmod' }
        git -C .. archive --format=tar -o "tests/screens/$p.tar" $tree
        if ($LASTEXITCODE) {throw 'Cannot prepare previous writer'}
        $writer='/tmp/previous'
        Invoke-RescueCompose @shop mkdir $writer
        Invoke-RescueCompose @shop tar -xf "/tests/screens/$p.tar" -C $writer
    }
    $copy = Invoke-RescueCompose @shop php "$writer/system/backup.php" create opencart oc_ full | ConvertFrom-Json
    if ($copy.state -ne 'done') {throw 'Snapshot failed'}
    Invoke-RescueCompose @shop php /tests/rescue_fixture.php break
    $plan = Invoke-RescueCompose @cli init $copy.id $copy.sha256 | ConvertFrom-Json
    if ($plan.newOrders -ne 1 -or $plan.schemaChanges -ne 1) { throw 'Unexpected difference report' }
    $expectedWriter=if ($From -eq '1.1.0-beta.3') {$From} else {"1.0.0-$From"}
    if ($From -ne 'current' -and $plan.version -ne $expectedWriter) {throw 'Unexpected writer'}
    Write-Output "PASS preview $($plan.tables) tables $($plan.files) files $($plan.newOrders) new order $($plan.fileChanges) modified files"
    if ($Scenario -ne 'faults') {
        Invoke-RescueCompose @shop php -d auto_prepend_file= /tests/rescue_control.php
    }
    if ($Scenario -eq 'faults') {
        $fault = @('php','-d','auto_prepend_file=','/tests/rescue_fault.php')
        foreach ($point in 'rehearse','checkpoint','before','after') {
            if ($point -eq 'checkpoint') {
                Invoke-RescueCompose @cli rehearse
                Invoke-RescueCompose @shop @fault validate
            }
            foreach ($mode in 'disk','corrupt','interrupt','mysql') {
                if ($mode -eq 'mysql') {
                    Invoke-RescueCompose exec -d --user www-data shop @fault inject $point $mode
                    for ($i=0; $i -lt 120; $i++) {
                        docker @dc @shop test -f /handoff/stop
                        if (!$LASTEXITCODE) {break}
                        Start-Sleep -Milliseconds 250
                    }
                    if ($i -eq 120) {throw 'Fault barrier timeout'}
                    Invoke-RescueCompose stop db
                    # Compose can return before the separate PHP worker has
                    # observed the closed socket and recorded its exception.
                    Invoke-RescueCompose @shop sh -ec 'for i in $(seq 1 300); do if test -f /handoff/detected; then exit 0; fi; sleep 0.1; done; echo "Missing DB error marker"; exit 1'
                    Invoke-RescueCompose up -d --pull never --wait db
                } else {
                    docker @dc @shop @fault inject $point $mode
                    $expected = if ($mode -eq 'interrupt') {86} else {0}
                    if ($LASTEXITCODE -ne $expected) { throw "Fault not detected for $point $mode" }
                }
                Invoke-RescueCompose @shop @fault check $point $mode
            }
        }
    } elseif ($Scenario -eq 'cli') {
        Invoke-RescueCompose @cli rehearse
        Invoke-RescueCompose @cli activate 1 --accept-loss --tested
        Invoke-RescueCompose @shop php /tests/rescue_fixture.php active
        Invoke-RescueCompose @cli rollback --accept-loss --tested
        Invoke-RescueCompose @shop php /tests/rescue_fixture.php rolledback
        $events=Invoke-RescueCompose @shop php -r '$rows=json_decode(file_get_contents(getenv("OCN_BACKUP_DIR")."/.restore-history.json"),true);foreach(array_slice($rows,0,2) as $row) echo $row["type"]."-".$row["state"].",";'
        if ($events -ne 'rollback-passed,switch-passed,') {throw "Invalid recovery history"}
        Write-Output 'PASS emergency switch and rollback history'
    } elseif ($Scenario -eq 'web') {
        Invoke-RescueCompose exec -d --user www-data shop sh -c 'umask 077; php -d auto_prepend_file= /opt/backup/system/recover.php serve >/handoff/key'
        Invoke-RescueCompose run --rm --no-deps -e "RESCUE_CASE=$Variant" browser node rescue.cjs
        Invoke-RescueCompose @shop php /tests/rescue_fixture.php rolledback
    }
} catch {
    docker @dc logs shop | Select-String 'Fatal|Error|failed|Warning|cannot|denied|not found' | ForEach-Object { $_.Line.Replace($env:TEST_PASSWORD,'***') -replace 'user_token=\w+','***' } | Select-Object -Last 4
    throw
} finally {
    docker @dc down -v
    if (Test-Path -LiteralPath "screens/$p.tar") { Remove-Item -LiteralPath "screens/$p.tar" }
    foreach ($object in 'container','network','volume') {
        $flags=if ($object -eq 'container') {'-aq'}else{'-q'}
        $left=docker $object ls $flags --filter "label=com.docker.compose.project=$p"
        if ($LASTEXITCODE -or $left) {throw "Check $object cleanup for $p"}
    }
    Write-Output "PASS cleanup $p"
    Remove-Item Env:TEST_PASSWORD, Env:RESCUE_ENGINE, Env:RESCUE_CASE
    Pop-Location
}
