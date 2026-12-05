# v5-calque : serveur de recette au premier plan ; Ctrl+C le termine.
param([Parameter(Mandatory)][string]$Base, [Parameter(Mandatory)][string]$Fonds)
$ErrorActionPreference = 'Stop'
$racine = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent
if (-not (Test-Path -LiteralPath "$Fonds/.maquette/manifest.json")) { throw 'Jeu non préparé : lancer php bin/ged demo:maquette en premier' }
$code = 'require $argv[1]; Ged\Ui\DemoMaquette::verifierDestination($argv[2], $argv[3]); echo json_encode(Ged\Ui\DemoMaquette::environnement($argv[2], $argv[3]), JSON_THROW_ON_ERROR);'
$json = & php -r $code "$racine/vendor/autoload.php" $Base $Fonds
if ($LASTEXITCODE -ne 0) { throw 'Destination maquette refusée' }
$variables = $json | ConvertFrom-Json
$precedent = @{}
try {
    foreach ($p in $variables.PSObject.Properties) {
        $precedent[$p.Name] = [Environment]::GetEnvironmentVariable($p.Name, 'Process')
        [Environment]::SetEnvironmentVariable($p.Name, [string]$p.Value, 'Process')
    }
    Push-Location $racine
    try { & php -S 127.0.0.1:8871 -t public public/index.php } finally { Pop-Location }
} finally {
    foreach ($cle in $precedent.Keys) { [Environment]::SetEnvironmentVariable($cle, $precedent[$cle], 'Process') }
}
