param([ValidateSet('mysql:8.4','mariadb:11.4')]$Image='mysql:8.4')
$ErrorActionPreference='Stop'
$env:SQL_IMAGE=$Image
$env:SQL_PASS=[guid]::NewGuid().ToString('N')
$project='bksqlbeta'+[guid]::NewGuid().ToString('N').Substring(0,10)
$dc=@('compose','-p',$project,'-f',"$PSScriptRoot/sqlbeta.yaml")
try {
    docker @dc up -d --wait --pull never
    if ($LASTEXITCODE) { throw 'start' }
    docker @dc exec -T test php -d zend.exception_ignore_args=1 /test.php interrupt
    if ($LASTEXITCODE) { throw 'interrupt' }
    docker @dc stop db
    if ($LASTEXITCODE) { throw 'stop' }
    docker @dc up -d --wait --pull never db
    if ($LASTEXITCODE) { throw 'restart' }
    docker @dc exec -T test php -d zend.exception_ignore_args=1 /test.php retry
    if ($LASTEXITCODE) { throw 'retry' }
} finally {
    docker @dc down -v
    $label="label=com.docker.compose.project=$project"
    foreach ($type in 'container','volume','network') {
        $left=docker $type ls $(if ($type -eq 'container') {'-a'}) -q --filter $label
        if ($LASTEXITCODE -or $left) { throw "cleanup $project $type" }
    }
    Write-Output "$project cleaned"
    Remove-Item Env:SQL_PASS,Env:SQL_IMAGE
}
