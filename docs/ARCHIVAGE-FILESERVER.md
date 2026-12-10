# Archivage, versions et réversibilité — « le dossier fait foi »

Principe directeur de GEDv2 face au modèle « coffre » (vault) de M-Files : **ne jamais forcer
l'abandon du serveur de fichiers**. On pose la GED sur un partage et il devient immédiatement un
système en ligne connecté — sous Windows comme sous Linux. Celui qui n'a pas accès à la GED
continue de travailler directement sur le serveur de fichiers.

## 1. Le file server reste la source de vérité
- La GED indexe un partage existant ; la base reste un index reconstructible.
- On doit pouvoir revenir à tout moment à une gestion de fichiers traditionnelle, sans migration
  monstrueuse ni renommages ingérables (le piège classique du re-migrage « dans l'autre sens »).
- Le langage et les conventions de nommage évitent toute incompatibilité avec un autre système.
  Migration Windows ↔ Linux : prévoir le rattrapage des noms de fichiers.

## 2. Scan initial et empreintes
- Premier balayage de la totalité du dépôt : une empreinte (hash) pour **tous** les fichiers.
- Permet de détecter les fichiers modifiés directement sur le serveur de fichiers (hors GED).
- Permet de retrouver un déplacement ou une suppression faite hors GED : par le hash, on retrouve
  où un fichier est parti, et on en garde une trace.
- Exemple d'usage : « le fichier x.xml n'est plus disponible » → la GED répond où il se trouve
  désormais, où était sa version précédente ; avec le journal Windows, qui l'a déplacé ; et si
  l'action a été faite depuis la GED, toute l'information est déjà là.

## 3. Versions
- Pour chaque fichier, ses versions précédentes vivent dans un dossier masqué `.<nom du fichier>`
  à côté du fichier, directement dans le système de fichiers (conservable sur le serveur ou non).
- **Mais** ce dossier masqué peut être supprimé par un malveillant : on ne laisse donc pas
  vraiment ce choix comme garantie. Les versions, les fichiers déplacés et supprimés sont aussi
  copiés dans un **dépôt séparé** (un autre repository), avec la correspondance vers l'emplacement
  d'origine sur le stockage et les métadonnées associées (extraites des fichiers au besoin par la
  GED). Le dépôt séparé est la garantie ; le dossier masqué local est le confort.
- On évite de surcharger la base de données avec le contenu des versions.

## 4. Ce que la GED apporte par-dessus le partage
- Recherche ultra-rapide, affichage des documents, et tout ce qu'une GED doit offrir.
- Pas un simple classeur filtrable : analyse des documents (expéditeur, destinataire, type de
  document), déjà produite par la chaîne de classement automatique.

_(Spécification dictée par Olivier Pochon le 13.10.2026 - à affiner en lots.)_

## 5. Pose sur un serveur existant : ce qui est réglé, ce qui reste (10.12.2026)

La doctrine ci-dessus est la bonne cible. Quatre points doivent être réglés **avant** les lots
HE-057 à HE-059. État après le lot `pose-sur-place` :

1. **Ne rien déplacer — RÉGLÉ.** Réglage `RANGEMENT` dans `.env` ou l'environnement de l'instance :
   - `RANGEMENT=sur_place` (**défaut**) : c'est le mode d'une pose sur un serveur existant.
     Corriger un type, un émetteur, une date ou un titre réécrit le `.meta.json` et l'index, **ne
     déplace ni ne renomme jamais** le fichier ; les `.meta.json` déjà présents sont relus (le dossier
     fait foi). Seules les **nouvelles arrivées** (dépôt, scanner, courrier) sont rangées
     `année/type/émetteur` par le gabarit. Un déplacement reste possible, mais seulement par un geste
     explicite de l'utilisateur (Explorateur : déplacer), qui exige le niveau `deposer` sur la
     destination (F10).
   - `RANGEMENT=gabarit` : ancien comportement, pour un fonds **neuf** entièrement géré par la GED
     (une correction de métadonnées reclasse la pièce). Toute valeur inconnue retombe sur `sur_place`.
   Preuve : `tests/php/Socle/RangementTest.php` compare le relevé complet **chemins + SHA-256** des
   documents avant et après une série de corrections (type, émetteur, date, dossier, titre) → identique,
   aucune ligne de `document_deplacements`.

2. **Fichiers techniques — RÉGLÉ pour la visibilité, OUVERT pour le dépôt parallèle.**
   Sous Windows, le point initial ne cache rien. Désormais **tout** ce que la GED crée de technique
   reçoit l'attribut caché **dès sa création** : `*.meta.json`, `.versions/` (conteneur et dossier du
   document), `.apercu/`, `.pdfa/`, `.scellement/`, `.corbeille/`, `.depot-fileserver/`,
   `.verrou-meta`. L'API est `Socle\Fichiers::cacher()` : scripts PowerShell **constants** (aucune
   donnée interpolée, chemins par variable d'environnement), appel `[System.IO.File]::SetAttributes`
   (l'API `SetFileAttributes` de Windows), lancé en **tableau d'arguments** sans shell ; les demandes
   sont groupées et soldées en fin de processus (un PowerShell par paquet). Sur un fonds **déjà posé** :
   `php tools/cacher-techniques.php [--base=<base>]` (idempotent : second passage = 0 nouvellement
   masquée). Preuves : `tests/php/Socle/CacherTechniquesTest.php`.
   **Reste ouvert** : l'attribut caché n'est pas un droit — un utilisateur qui affiche les fichiers
   cachés les voit, et un outil de sauvegarde les copie. La cible de la doctrine (dépôt parallèle
   **hors du partage** pour `.meta.json`, `.versions`, `.apercu`, `.pdfa`) n'est pas faite : elle change
   la structure du fonds et demande sa propre conception (chemins, réversibilité, restauration). Tant
   qu'elle n'est pas faite, la pose se fait avec l'attribut caché, en le disant au client.

3. **Droits du partage respectés — OUVERT.** La GED gère ses droits en base et **ne lit pas les ACL**
   du partage : un collaborateur pourrait voir dans la GED un dossier qu'il ne peut pas ouvrir sur le
   serveur. Dans une étude d'avocats, c'est rédhibitoire. Reprendre les **ACL NTFS et les groupes de
   l'AD** comme portée de lecture.

4. **Volume éprouvé — OUVERT.** Les essais portent sur 133 PDF ; un serveur de client compte des
   dizaines de milliers de fichiers Word, Excel ou FrameMaker. Le premier passage (empreintes, texte,
   aperçus) prend des heures ou des jours : **boucles courtes, reprenables, jamais silencieuses**, et
   suivi des modifications faites directement sur le partage par le **journal des modifications NTFS
   (USN)** + le journal d'audit (qui a fait quoi).

Séquence : **lecture seule d'abord chez Olivier** (compte en lecture sur `F:\DATA` ou le NAS) pour
mesurer indexation, recherche et affichage sur un vrai volume ; puis l'écriture (versions,
aller-retour Word) quand les points 1 à 3 sont réglés ; chez un client en dernier, en lecture seule.

