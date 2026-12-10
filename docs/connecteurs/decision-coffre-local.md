# Coffre local et document de travail — décision du 09.12.2026 (révisée)

Statut : **arrêtée**, remplace la version « tout chiffré » du même jour. Ce qui reste de la version
précédente : Dokany (LGPL) pour le mode monté, WinFsp écarté, cfapi écarté si le cache doit rester
chiffré.

## Ce qui est demandé

1. Le document ouvert depuis la GED — **téléchargé ou via le plugin** — reste **en clair**.
2. **Chaque enregistrement crée une version.**
3. Un **auto-enregistrement régulier, toutes les 5 minutes**.
4. Le chiffrement est **le nôtre**, pas celui du poste (BitLocker).
5. **Secondaire, à préparer sans doublon** : montage en lettre ou en dossier, reprise de
   synchronisation, cache chiffré, effacement à distance.

## Ce que ça change

- **Le chemin primaire n'a plus besoin de système de fichiers.** L'agent existant suffit : `kdocs://`,
  dossier `Travail`, version à chaque enregistrement, file d'envoi persistante. Aucun pilote, aucune
  montée de volume pour ouvrir un document.
- **Dokan reste pour le mode monté** (secondaire) : c'est lui qui déchiffre à la volée si le cache
  doit être chiffré.
- **La promesse « rien en clair sur le disque » tombe** pour le document ouvert. C'est un choix
  explicite : pendant l'édition, le fichier est lisible sur le poste. Il s'écrit, il ne se sous-entend
  pas. La fenêtre d'exposition se termine à la purge.

## Vie du document de travail (primaire)

1. `kdocs://` (ou téléchargement) → le document est écrit **en clair** dans
   `%LOCALAPPDATA%\K-Docs\Travail\<id>\`.
2. Word l'ouvre comme un fichier local. Rien de spécial côté Office.
3. **`Ctrl+S` → une version** (déjà en place).
4. **Toutes les 5 minutes → une version marquée « auto »**, prise sur une copie
   (`SaveCopyAs`, ou `WordOpenXML` pour Word) : l'état « enregistré » du document n'est pas modifié,
   donc « fermer sans enregistrer » reste possible. La copie locale de secours tient jusqu'à la
   confirmation de l'empreinte par le serveur.
5. **Fermeture d'Office + dernière version confirmée → purge** du document de travail. Jamais
   pendant que le fichier est ouvert : Word échouerait à enregistrer.
6. Hors ligne : les versions s'empilent, la file d'envoi les rejoue **dans l'ordre**, avec la version
   de base ; jamais d'écrasement.
7. Crash ou fermeture sans enregistrer : la dernière version « auto » et la copie de secours sont
   récupérables depuis la fiche et l'icône de barre des tâches.

## L'écart exact avec le code actuel

| Élément | Aujourd'hui | À faire |
|---|---|---|
| Intervalle des copies de secours | 2 min (`ServiceSecours.Intervalle`) | 5 min |
| Nature de la copie périodique | copie de secours, **pas** une version | version marquée « auto » |
| Purge du document de travail | **inexistante** (seul l'instantané est supprimé après confirmation) | purger après fermeture + confirmation |
| Version à chaque enregistrement | en place | aucune |

## Chiffrement : ce qui reste, et où

- **Documents de travail : en clair** (décidé ici). Ils sont supprimés à la purge.
- **Cache et montage secondaire : chiffrés** (Dokany + notre format), sinon la paranoïa du mode
  nomade n'a plus d'objet. Un cache chiffré interdit cfapi : un placeholder hydraté est un fichier
  NTFS en clair.
- **Clé d'appareil** : emballée par DPAPI, comme le jeton aujourd'hui.
- **Effacement à distance** : purge du `Travail`, du cache, puis destruction de la clé d'appareil
  (crypto-effacement). S'applique **au prochain contact** : un poste volé et jamais reconnecté garde
  ce qu'il a déjà ouvert. Limite du modèle, à écrire au client.

## Licences

- **Dokany** : DLL, pilote et fournisseur réseau sous **LGPL**, outils MIT ; admise par
  `tools/banc/licences.php` (seules `GPL-2`/`GPL-3` sont refusées). Obligations : liaison dynamique,
  notices, bibliothèque remplaçable.
- **WinFsp** écarté : GPLv3 ou 3 000 / 6 000 USD par 3 ans.

## Risques à traiter

1. **Purge** : ne jamais retirer un document pendant qu'il est ouvert, même si l'envoi est confirmé.
2. **Auto-version** : 12 versions par heure et par document ouvert. Prévoir un marquage `auto` et une
   compaction (garder la dernière de la session + les enregistrements de l'utilisateur).
3. **Copie de secours et auto-version sont deux mécanismes** : les fusionner, ou l'utilisateur verra
   deux historiques différents pour le même document.
4. **Dokany** : 15 secondes de délai par défaut avant abandon et démontage — précharger, ne jamais
   faire attendre le pilote.
5. **`%TEMP%`** : reste un trou pour le mode monté (Office écrit hors du volume) ; sans objet pour le
   document de travail en clair, qui est déjà lisible par conception.

## Oracles

1. `Ctrl+S` après une modification → version, contenu identique à celui du document de travail ;
   `Ctrl+S` sans changement → **zéro delta**, aucune version, journal à l'appui (l'empreinte de
   contenu ignore les métadonnées d'enregistrement du paquet).
2. Auto-version à 5 min : version marquée `auto`, document toujours « non enregistré » côté Word,
   « fermer sans enregistrer » fonctionne encore.
3. Hors ligne : deux enregistrements, redémarrage, reprise, ordre conservé, rien d'écrasé.
4. Purge : disparition après fermeture et confirmation ; jamais pendant l'ouverture.
5. Crash sans enregistrement : dernière auto-version et copie de secours récupérables.
6. Conflit : même pièce ouverte par deux chemins → version parallèle.
7. Chemin de 250 caractères dans le dossier de travail.
8. Antivirus et indexeur : parcourir le cache du montage n'hydrate pas tout le fonds.
9. Effacement à distance : commande reçue, `Travail` et cache purgés, clé détruite, jeton révoqué.

## Points ouverts

- **Auto-version ou simple copie de secours ?** La note propose la version marquée `auto` (historique
  complet, récupérable, compacté). L'autre choix garde le comportement actuel.
- **Fréquence** : 5 min fixe, ou réglable par instance ?
- **Rétention** des versions auto : seuils et compaction fixés dans `clients-et-versions.md`.

## Ce qui est implémenté (HE-059, 09.12.2026)

Le **mode monté secondaire** a sa place dans l'Explorateur, sans promesse en l'air :

- `src/Coffre/CoffreLocal.php` : sonde **réelle** de Dokany (service `Dokan1`/`Dokan2` ou
  `dokanctl.exe`), état persisté dans le registre du fonds (`.ged/coffre.json`), cible validée
  (lettre `X:` ou dossier absolu), documents de travail listés avec leur taille et leur date réelles ;
- `GET /coffre` (écran `ecran-coffre`), `POST /coffre/monter`, `POST /coffre/demonter` — sous
  `application:administrer` et CSRF ; entrée de rail « Coffre local » ;
- un montage **sans Dokany est refusé** avec sa cause (« installez-le avant de monter le coffre ») :
  l'écran n'affiche jamais une lettre qui n'existerait pas ;
- oracles : `tests/php/Coffre/CoffreLocalTest.php` (5 tests) — refus sans pilote, cible invalide,
  persistance de l'état, liste réelle des documents, repères de l'écran.

Reste à faire côté pilote (hors code web) : le montage effectif du volume par Dokany et le **cache
chiffré** ; ils s'exécutent hors requête, comme la prise d'instantané.
