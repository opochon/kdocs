# Coffre local chiffré — décision du 09.12.2026 (deuxième point)

Statut : **arrêtée**. Remplace la partie « module cfapi » de `decision-acces-poste.md` et la ligne
HE-059 telle qu'écrite le 09.12 au matin. Ce qui reste valable de la note du matin : WebDAV écarté,
la lettre SMB existe au bureau, pas d'extension navigateur, politique `AutoLaunch`.

## Ce qui est demandé

1. **Le chiffrement est le nôtre**, pas celui du poste (BitLocker).
2. **Licence LGPL** (Dokany), pas la licence commerciale de WinFsp.
3. **Primaire** : le plugin ouvre le document dans Office, enregistre **localement et versionné même
   hors ligne** ; le document de travail **disparaît une fois resynchronisé**.
4. **Secondaire, à préparer sans doublon** : un montage réseau équivalent OneDrive, en **lettre ou en
   dossier** — lettre pour un accès natif et propre, dossier très conciliant (reprise de
   synchronisation). Paranoïa assumée : **fichiers chiffrés**, **effacement à distance**.

## La conséquence en une ligne

Chiffrement maison + Office + rien en clair sur le disque ⇒ il faut un **système de fichiers qui
déchiffre à la lecture et chiffre à l'écriture** (Dokan). cfapi ne convient plus : un placeholder
hydraté est un fichier NTFS en clair, que Word lit directement.

`PDOKAN_OPTIONS::MountPoint` accepte une lettre (`M:\`) **ou** un dossier NTFS existant
(`C:\K`), et `UNCName` expose un nom réseau. Les deux modes demandés sortent donc du **même** code.

## Un cœur, deux profils

| Élément | Rôle |
|---|---|
| **Cœur `Coffre`** | conteneur chiffré par document + système de fichiers Dokan (LGPL). Une seule implémentation, deux profils de montage. |
| **Profil « travail »** (primaire) | ne monte que les documents en cours d'édition, dans `C:\K\T` (ou une lettre choisie). Purge après synchronisation. |
| **Profil « fonds »** (secondaire) | monte l'arbre accessible, en lettre ou en dossier, avec cache chiffré et reprise. |

Aucun job en doublon : le profil « fonds » n'est pas un second produit, c'est le même coffre monté
plus large.

## Le coffre

- Chiffrement **par blocs** (AES-256-GCM), **une clé par version** de document, emballée par une
  **clé d'appareil** elle-même protégée par DPAPI (déjà en place pour le jeton).
- Le conteneur est **notre format**, versionné : aucune dépendance à EFS, BitLocker ou à un format
  tiers.
- **Effacement à distance = crypto-effacement** : détruire la clé d'appareil rend le conteneur
  illisible, sans réécrire le disque. La commande s'exécute **à la prochaine connexion** (voir plus bas).
- Révocation d'un appareil : le serveur refuse le jeton, le poste ne déchiffre plus rien.

## Vie du document de travail (primaire)

1. `kdocs://` → téléchargement → écriture **chiffrée** dans le coffre → montage du seul document.
2. Word ouvre un chemin local ; chaque `Ctrl+S` crée une **version locale chiffrée** et un envoi.
3. Hors ligne : les versions s'empilent localement ; au retour du réseau, rejeu **dans l'ordre**,
   version de base conservée, jamais d'écrasement.
4. **Après fermeture d'Office et confirmation de l'empreinte par le serveur**, le document disparaît
   du coffre. Jamais pendant qu'Office tient le fichier : Word échouerait à enregistrer.
5. Coupure, redémarrage, agent tué : la version locale chiffrée est la reprise ; les copies de
   secours COM restent la garantie du travail jamais enregistré.

## Paranoïa : ce que ça implique vraiment

- **Rien en clair sur le disque** ne vaut que si Office n'écrit pas ailleurs. Word et Excel écrivent
  dans `%TEMP%` et dans le dossier de récupération automatique : c'est le trou principal, à fermer
  par politique (chemins temporaires et récupération redirigés vers `C:\K`) et à prouver par oracle.
- **L'effacement à distance n'est pas instantané** hors ligne : il s'applique au prochain contact.
  Un poste volé et jamais reconnecté garde ce qu'il a déjà déchiffré. C'est une limite du modèle, à
  écrire dans la fiche client, pas à masquer.
- Le journal local et la file d'envoi sont chiffrés comme le reste : pas de nom de document en clair
  dans un fichier de travail.

## Ce que le chiffrement ne couvre pas

Le **fonds sur le serveur reste lisible** : c'est la règle « le dossier fait foi » et l'indexation
(OCR, aperçus) en dépend. Le chiffrement est **côté poste** : cache, documents de travail, journal.
Si le chiffrement devait couvrir le serveur, le dossier ne ferait plus foi et la GED perdrait sa
réversibilité — ce n'est pas la décision.

## Licences et distribution

- **Dokany** : DLL, pilote et fournisseur réseau sous **LGPL** ; outils MIT. Le banc du dépôt admet la
  LGPL (`tools/banc/licences.php` ne refuse que `GPL-2`/`GPL-3`).
- Obligations : liaison dynamique (DLL livrée à part), notices de licence, bibliothèque remplaçable.
- **WinFsp écarté** : GPLv3, ou 3 000 USD (individu) / 6 000 USD (équipe ≤ 10 développeurs, CA
  ≤ 10 M) par 3 ans.
- Le pilote s'installe en administrateur ; le déploiement se fait en SYSTEM par l'outil de parc.

## Risques techniques à traiter dans le lot

1. **Délai Dokan** : 15 secondes par défaut avant abandon et démontage. Un premier accès à un gros
   fichier doit précharger, pas faire attendre le pilote.
2. **Sémantique Office** : verrous par plage, oplocks, remplacement par fichier temporaire. À prouver
   sur Word, Excel et PowerPoint réels.
3. **Purge** : ne jamais retirer un document pendant qu'il est ouvert, même si l'envoi est confirmé.
4. **`%TEMP%`** : redirection et contrôle, sinon le chiffrement est décoratif.

## Oracles

1. Office sur la lettre SMB existante (bureau) : ouvrir, enregistrer, verrou, deux postes.
2. `kdocs://` sans confirmation : origine autorisée, autre origine refusée.
3. Gros fichier (200 Mo) depuis le coffre.
4. Conflit : même pièce ouverte par deux chemins ; version parallèle, rien d'écrasé.
5. Antivirus et indexeur Windows : parcourir `C:\K` n'hydrate pas tout le fonds.
6. Chemin de 250 caractères dans `C:\K`.
7. **Rien en clair** : recherche du contenu du document dans `C:\K`, `%TEMP%` et le dossier de
   récupération, pendant et après l'édition.
8. **Hors ligne** : deux `Ctrl+S` réseau coupé, redémarrage, reprise, ordre conservé.
9. **Purge** : disparition après synchronisation, jamais pendant l'ouverture.
10. **Effacement à distance** : commande reçue, clé détruite, conteneur illisible, jeton révoqué.

## Points ouverts

- **Périmètre du chiffrement** : local seulement (proposé ici), ou serveur aussi ? Le second choix
  contredit « le dossier fait foi ».
- **Lettre ou dossier par défaut** pour le profil « travail ».
- **Format du conteneur** : notre propre format versionné, à spécifier avant la première ligne.
