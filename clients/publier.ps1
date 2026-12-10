# Publication du connecteur Rust sur l'instance.
#
# Construit le binaire de production, copie `kdocs-connecteur.exe` dans le dossier de
# publication (`dist/` par defaut, hors git) et ecrit le manifeste `dist/clients.json`
# (nom, version, systeme minimal, taille, SHA-256). C'est ce manifeste que lit
# "Reglages > Appareils" (`Ged\Edition\AgentPoste::connecteur`) : sans lui, aucun lien
# n'est propose - jamais un executable dont l'identite n'est pas prouvee.
#
# Usage :
#   .\publier.ps1                 # build release + publication dans ..\dist
#   .\publier.ps1 -Destination D:\pub
#   .\publier.ps1 -SauterBuild     # republier un binaire deja construit
#
# Aucun droit administrateur. Aucune donnee client dans ce script.
# Le fichier reste volontairement en ASCII : Windows PowerShell 5.1 lit un .ps1 sans BOM
# dans la page de codes du systeme, et un accent y deviendrait illisible.

[CmdletBinding()]
param(
    [string] $Destination = '',
    [switch] $SauterBuild
)

$ErrorActionPreference = 'Stop'
# Windows PowerShell 5.1 : $PSScriptRoot est vide dans la valeur par defaut d'un parametre.
if ($Destination -eq '') { $Destination = Join-Path (Split-Path -Parent $PSScriptRoot) 'dist' }
Set-Location $PSScriptRoot

$nom = 'kdocs-connecteur.exe'
$exe = Join-Path (Join-Path $PSScriptRoot 'target\release') $nom

if (-not $SauterBuild) {
    Write-Host 'Construction du connecteur (release)...'
    cargo build --release -p kdocs-connecteur
    if ($LASTEXITCODE -ne 0) { throw 'publier : la construction release a echoue' }
}

if (-not (Test-Path -LiteralPath $exe -PathType Leaf)) {
    throw "publier : binaire absent ($exe) : lancez la construction sans -SauterBuild"
}

# La version vient du binaire lui-meme : le manifeste ne peut pas mentir sur ce qui est publie.
$sortie = (& $exe version).Trim()
if ($LASTEXITCODE -ne 0 -or -not $sortie) { throw 'publier : la version du binaire est illisible' }
$version = ($sortie -split '\s+')[-1]

if (-not (Test-Path -LiteralPath $Destination)) {
    New-Item -ItemType Directory -Path $Destination -Force | Out-Null
}

$cible = Join-Path $Destination $nom
Copy-Item -LiteralPath $exe -Destination $cible -Force

$fichier = Get-Item -LiteralPath $cible
$empreinte = (Get-FileHash -LiteralPath $cible -Algorithm SHA256).Hash.ToLowerInvariant()

$manifeste = Join-Path $Destination 'clients.json'
$donnees = [ordered]@{}
if (Test-Path -LiteralPath $manifeste -PathType Leaf) {
    try {
        $existant = Get-Content -LiteralPath $manifeste -Raw -Encoding UTF8 | ConvertFrom-Json
        foreach ($propriete in $existant.PSObject.Properties) {
            $donnees[$propriete.Name] = $propriete.Value
        }
    } catch {
        Write-Warning "manifeste existant illisible, il est remplace : $($_.Exception.Message)"
    }
}

# "ulterieur" compose sans accent litteral : le fichier reste ASCII et la sortie est correcte.
$systeme = 'Windows 10 ou ult' + [char] 0x00E9 + 'rieur (64 bits), sans droits administrateur'
$donnees['connecteur'] = [ordered]@{
    nom       = $nom
    version   = $version
    systeme   = $systeme
    taille    = [int64] $fichier.Length
    sha256    = $empreinte
    publie_le = (Get-Date).ToString('yyyy-MM-ddTHH:mm:ssK')
}

# UTF-8 SANS BOM : un BOM ferait echouer `json_decode` cote serveur.
$json = $donnees | ConvertTo-Json -Depth 6
[System.IO.File]::WriteAllText($manifeste, $json, (New-Object System.Text.UTF8Encoding($false)))

Write-Host "Connecteur publie : $cible"
Write-Host "  version   : $version"
Write-Host "  taille    : $($fichier.Length) octets"
Write-Host "  SHA-256   : $empreinte"
Write-Host "  manifeste : $manifeste"
Write-Host '"Reglages > Appareils" propose maintenant le connecteur (rechargez la page).'
