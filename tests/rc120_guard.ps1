param([ValidateSet('mariadb:11.4','mysql:8.4','both')][string]$Image='both')
$ErrorActionPreference='Stop'
$images = if ($Image -eq 'both') { 'mariadb:11.4','mysql:8.4' } else { $Image }
Push-Location $PSScriptRoot
try {
    foreach ($engine in $images) {
        $env:GUARD_PASS = [guid]::NewGuid().ToString('N')
        $env:GUARD_IMAGE = $engine
        $project = 'ocnrcguard'+[guid]::NewGuid().ToString('N').Substring(0,12)
        $dc = @('compose','-p',$project,'-f','rc120_guard.yaml')
        try {
            docker @dc up --pull never --abort-on-container-exit --exit-code-from test --attach test
            if ($LASTEXITCODE) { throw "Guard test failed for $engine ($LASTEXITCODE)" }
        } finally {
            docker @dc down -v
            $failed = $LASTEXITCODE -ne 0
            foreach ($kind in 'container','network','volume') {
                $flags = if ($kind -eq 'container') { '-aq' } else { '-q' }
                $left = docker $kind ls $flags --filter "label=com.docker.compose.project=$project"
                if ($LASTEXITCODE -or $left) { $failed = $true }
            }
            if ($failed) { throw "Check cleanup for $project" }
            Write-Output "PASS cleanup $project"
        }
    }
} finally {
    Remove-Item Env:GUARD_PASS,Env:GUARD_IMAGE -ErrorAction SilentlyContinue
    Pop-Location
}
