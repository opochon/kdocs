# Pose de K-GED chez Waelti — consigne pour la session d'administration de WAELTI-AUDITE

Statut : prête le 17.12.2026, 22 h. Aucun accès utilisateur pendant la pose. Ne jamais modifier les
droits NTFS des serveurs Waelti ; la lecture seule vient du montage côté VM.

## Ce qui est en place côté Karbonic

- Portail de diffusion : `https://www.karbonic.net/kged/` (catalogue `versions.json`, archives,
  page `admin.php` « Parc »). Version publiée : **0.7.0-rc3** (signée Ed25519, empreinte
  `fa1678e497e6498b2a0da15d65dd4221dcd1723e8013d37833e1dc2ee9272958`).
- Clé d'accès du client `waelti` et mot de passe de `admin.php` : sur M1, dans
  `C:\ged-local\secrets\portail-kged.txt` (hors dépôt). La clé se pose sur la VM en
  `/etc/kged/catalogue.cle` (0600), jamais dans un journal.
- Une ligne de test « essai-pilote » figure dans le Parc (appel de contrôle du 17.12, 21 h 52).

## Étapes, dans l'ordre

1. **WireGuard** sur la FRITZ!Box 7490 (FRITZ!OS 7.62, passerelle 192.168.1.1) : connexion
   « M4-Karbonic » pour un seul appareil ; côté M4, `AllowedIPs` limité à l'adresse de WAELTIGED01.
   Le fichier de configuration va sur M4 (`/etc/wireguard/waelti.conf`), jamais dans un dépôt.
2. **Ubuntu 24.04** sur la VM 108 WAELTIGED01 (4 vCPU, 6 Go, disques 40 + 200 Go ; ISO déjà sur le
   stockage DATA de node00) : installation minimale, SSH, adresse fixe, nom `waeltiged01`.
3. **K-GED** depuis le portail :
   ```bash
   sudo install -d -m 700 /etc/kged && sudo install -m 600 /dev/stdin /etc/kged/catalogue.cle   # coller la clé waelti
   # télécharger l'archive 0.7.0-rc3 avec la clé, vérifier l'empreinte ci-dessus, la déployer, puis :
   sudo bash tools/installer/installer-ubuntu.sh \
     --domaine=waeltiged01.waeltisa.local --base=kged_waelti \
     --catalogue-url=https://www.karbonic.net/kged/versions.json \
     --catalogue-cle-fichier=/etc/kged/catalogue.cle --maj-mode=avertir \
     --source "entreprise=//SRVRDP01/entreprise" --smb-compte=svc-ged --smb-secret=… \
     --smb-partage=//SRVRDP01/scan --smb-reception \
     --ad --ad-domaine=waeltisa.local --ad-compte=svc-ged@waeltisa.local --ad-secret-fichier=/root/svc-ged.secret \
     --ia-url=http://<M4 par le tunnel>:9091/v1 --ia-cle=…
   ```
   Lecture seule par défaut pour `--source` et `--smb-reception` (ne pas passer `--source-ecriture`
   ni `--reception-ecriture`). **Pas de CMD v4** : le découpeur interne de la GED suffit.
4. **Ménagement de node00** : indexation initiale de nuit en priorité basse (nice / ionice), pool
   PHP limité, aucun modèle d'IA local sur la VM (l'IA est celle de M4 par le tunnel).
5. **Premier instantané et première sauvegarde**, espace contrôlé avant (si trop juste : stockage
   externe, NAS SYNCHX de Waelti ou KARBONICNAS01 en SFTP, puis instantanés glissants).
6. **Contrôles** : l'instance apparaît dans le Parc (client waelti, hôte, version 0.7.0-rc3) ;
   `/proc/mounts` montre les partages en `ro` ; tentative d'écriture refusée (EROFS) ; connexion AD
   testée ; indexation qui avance sans saturer la mémoire ni le disque de node00.

## Ce qui reste en dehors de cette pose

- Découpage multipage CMD v4 : après validation de la GED seule.
- Accès des utilisateurs Waelti : après le retour d'Olivier.
