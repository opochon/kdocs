# Contrôle des trois clients : mise en forme, lint, tests.
# Sort 0 seulement si les trois passent.
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

cargo fmt --all -- --check
if ($LASTEXITCODE -ne 0) { throw 'clients : formatage non conforme (cargo fmt --all)' }

cargo clippy --all-targets -- -D warnings
if ($LASTEXITCODE -ne 0) { throw 'clients : clippy refuse (warnings traités en erreurs)' }

cargo test --all
if ($LASTEXITCODE -ne 0) { throw 'clients : tests en échec' }

Write-Host 'clients : formatage, clippy et tests verts'
