# v5-calque : porte autonome ; ne modifie ni les références ni l'instance d'usage.
param(
    [Parameter(Mandatory)][string]$Ecrans,
    [string]$Base = 'http://127.0.0.1:8871',
    [string]$Maquettes = $env:GED_MAQUETTES,
    [string]$Sortie = 'var/ui/maquette',
    [ValidateRange(0,100)][double]$Seuil = 85,
    [string]$Zones = 'entete,rail'
)
$ErrorActionPreference = 'Stop'
try {
    if (-not $Maquettes) { throw 'Dossier de référence requis : -Maquettes ou GED_MAQUETTES' }
    & node "$PSScriptRoot/ecart-maquette.mjs" --base $Base --maquettes $Maquettes --ecrans $Ecrans --sortie $Sortie --seuil $Seuil --zones $Zones
    if ($LASTEXITCODE -ne 0) { exit 1 }
    exit 0
} catch {
    Write-Error "REFUS maquette : $_"
    exit 1
}
