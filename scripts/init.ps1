$ErrorActionPreference = "Stop"

$RepoRoot = Split-Path -Parent $PSScriptRoot
Push-Location $RepoRoot

try {
    if (-not (Test-Path ".env")) {
        Write-Host "[moduvan] Creating .env from .env.example..."
        Copy-Item ".env.example" ".env"
    }

    Write-Host "[moduvan] Starting Docker Compose services..."
    docker compose up -d
    if ($LASTEXITCODE -ne 0) {
        throw "docker compose up -d failed with exit code $LASTEXITCODE"
    }

    Write-Host "[moduvan] Waiting for db and wordpress containers to become healthy..."
    $deadline = (Get-Date).AddMinutes(3)
    while ($true) {
        $dbStatus = (docker inspect --format "{{.State.Health.Status}}" (docker compose ps -q db) 2>$null).Trim()
        $wpStatus = (docker inspect --format "{{.State.Health.Status}}" (docker compose ps -q wordpress) 2>$null).Trim()

        if ($dbStatus -eq "healthy" -and $wpStatus -eq "healthy") {
            break
        }

        if ((Get-Date) -gt $deadline) {
            throw "Timed out waiting for services. db=$dbStatus wordpress=$wpStatus"
        }

        Start-Sleep -Seconds 3
    }

    Write-Host "[moduvan] Running idempotent initialization script..."
    docker compose run --rm wpcli /bin/sh /scripts/init.sh
    if ($LASTEXITCODE -ne 0) {
        throw "init.sh failed with exit code $LASTEXITCODE"
    }

    Write-Host "[moduvan] Ready! Local URL: http://localhost:8080 | Mailpit: http://localhost:8025"
}
finally {
    Pop-Location
}
