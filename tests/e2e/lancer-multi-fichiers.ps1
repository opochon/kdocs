# Lance le parcours Playwright des objets multi-fichiers, un lot à la fois (même verrou que
# phpunit-verrou.ps1 / e2e-verrou.ps1 : C:\ged-wt\phpunit.lock), avec la configuration du lot.
#
# Pourquoi sa propre configuration : `vendor/` et `node_modules/` sont partagés avec le dépôt principal,
# et leurs cartes de classes figent des chemins absolus vers F:\DATA\DEVELOPPEMENT\GEDv2 ; la
# configuration commune ferait donc tourner le serveur sur le code de `main`, pas sur celui de cette
# copie. `tests/e2e/serveur-lot.php` ramène l'autoload ici (même correctif que `tests/bootstrap.php`).
#
# Usage : powershell -NoProfile -File tests/e2e/lancer-multi-fichiers.ps1
#         ($env:GED_PORT_TESTS pour choisir un autre port que 8891)

$verrou = 'C:\ged-wt\phpunit.lock'
$flux = $null
$debut = Get-Date
while ($null -eq $flux) {
    try {
        $flux = [System.IO.File]::Open($verrou, 'OpenOrCreate', 'ReadWrite', 'None')
    } catch {
        if (((Get-Date) - $debut).TotalMinutes -gt 30) { Write-Error 'verrou PHPUnit occupé depuis 30 min'; exit 3 }
        Start-Sleep -Seconds 5
    }
}
try {
    $octets = [System.Text.Encoding]::UTF8.GetBytes("$(Get-Location) $(Get-Date -Format o)")
    $flux.SetLength(0); $flux.Write($octets, 0, $octets.Length); $flux.Flush()

    if (-not $env:GED_PORT_TESTS) { $env:GED_PORT_TESTS = '8891' }
    $racine = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
    Set-Location $racine
    & npx playwright test --config=tests/e2e/playwright-multi-fichiers.config.ts tests/e2e/multi-fichiers.spec.ts
    $code = $LASTEXITCODE
} finally {
    $flux.Close()
}
exit $code
