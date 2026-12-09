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

## 5. Pose sur un serveur existant : quatre préalables (relevé le 09.12.2026)

La doctrine ci-dessus est la bonne cible. En lisant le code avant une pose chez un client, quatre
points doivent être réglés **avant** les lots HE-057 à HE-059 :

1. **Ne rien déplacer.** Aujourd'hui l'ingestion range chaque pièce selon un modèle de chemin
   (`GabaritChemin`), d'où des dossiers comme « 2010/Police d'assurance/Emetteur_a_identifier ».
   Sur un serveur existant, **l'arborescence du client fait foi** : la GED doit indexer **sur
   place** et ne ranger que les nouvelles arrivées. Preuve à faire sur une vraie copie : relevé de
   l'arborescence **avant et après**, aucune différence.
2. **Fichiers techniques hors du partage.** `.meta.json`, `.versions`, `.apercu` et `.pdfa` sont
   écrits à côté des documents. Sous Linux le point initial les masque ; sous Windows **aucun
   attribut caché n'est posé** : les utilisateurs les verraient partout. Les mettre dans un
   **dépôt parallèle, hors du partage**, et laisser le partage intact.
3. **Droits du partage respectés.** La GED gère ses droits en base et **ne lit pas les ACL** du
   partage : un collaborateur pourrait voir dans la GED un dossier qu'il ne peut pas ouvrir sur le
   serveur. Dans une étude d'avocats, c'est rédhibitoire. Reprendre les **ACL NTFS et les groupes
   de l'AD** comme portée de lecture.
4. **Volume éprouvé.** Les essais portent sur 133 PDF ; un serveur de client compte des dizaines de
   milliers de fichiers Word, Excel ou FrameMaker. Le premier passage (empreintes, texte, aperçus)
   prend des heures ou des jours : **boucles courtes, reprenables, jamais silencieuses**, et suivi
   des modifications faites directement sur le partage par le **journal des modifications NTFS
   (USN)** + le journal d'audit (qui a fait quoi).

Séquence : **lecture seule d'abord chez Olivier** (compte en lecture sur `F:\DATA` ou le NAS) pour
mesurer indexation, recherche et affichage sur un vrai volume ; puis l'écriture (versions,
aller-retour Word) quand les points 1 à 3 sont réglés ; chez un client en dernier, en lecture seule.

