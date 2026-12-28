$ErrorActionPreference = 'Stop'
$project = 'bkfaultbeta' + [guid]::NewGuid().ToString('N').Substring(0,12)
$compose = @('compose','-p',$project,'-f',"$PSScriptRoot/compose.yaml",'-f',"$PSScriptRoot/faultbeta.yaml")
try {
    docker @compose up --pull never --exit-code-from test --attach test
    if ($LASTEXITCODE) { throw 'Fault test failed' }
} finally {
    docker @compose down
    if ($LASTEXITCODE) { throw "Cleanup failed for $project" }
    foreach ($resource in @('ps -a','network ls','volume ls')) {
        $command = $resource.Split(' ')
        $remaining = docker @command --filter "label=com.docker.compose.project=$project" -q
        if ($LASTEXITCODE -or $remaining) { throw "Check $project $resource $remaining" }
    }
    Write-Host "PASS $project cleanup"
}
