# Serveur de dev GEDv2 : http://127.0.0.1:8870.
# OPcache reste actif, mais `validate_timestamps=1` et `revalidate_freq=0` : chaque requête vérifie le
# fichier sur disque et recompile s'il a changé. On garde donc le code frais ET le coût de compilation
# payé une seule fois (mesuré 04.12.2026 : ~50 ms de démarrage par requête sans OPcache, ~15 ms avec).
param([int]$Port = 8870)
$racine = Split-Path $PSScriptRoot -Parent
# Numéro de build écrit une fois au démarrage (geste de déploiement) : aucune requête ne lance `git`
# (lot v3-perf). À défaut, l'en-tête retombe sur la date de produit.json, sans processus.
& php (Join-Path $racine 'tools/build.php') | Out-Null
Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue |
  ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
Start-Process -WindowStyle Hidden -FilePath php -ArgumentList `
  '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=1', `
  '-d', 'opcache.revalidate_freq=0', '-d', 'opcache.memory_consumption=128', `
  '-d', 'opcache.max_accelerated_files=20000', `
  '-S', "127.0.0.1:$Port", '-t', 'public', 'public/index.php' -WorkingDirectory $racine
Start-Sleep -Seconds 1
$sante = try { (Invoke-WebRequest "http://127.0.0.1:$Port/sante" -UseBasicParsing -TimeoutSec 10).Content } catch { "injoignable : $($_.Exception.Message)" }
Write-Host "GEDv2 : http://127.0.0.1:$Port  ·  $sante"
