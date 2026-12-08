# Secteur INSTANTANÉS — états datés de la bibliothèque et traçabilité « qui a fait quoi »

Agent : DeepCode · Juge : à désigner · Lot en cours : v5-instantanes

## Mission
Donner à l'administrateur un état de la bibliothèque à un instant t, savoir qui a modifié, ajouté,
renommé, déplacé ou supprimé un fichier directement dans le système de fichiers (partage, Explorateur),
et restaurer un fichier ou un dossier à son emplacement d'origine. Les mécanismes système et leurs
références officielles sont décrits dans `docs/instantanes.md`.

## Chemins (seuls modifiables par ce secteur)
- `src/Instantanes/`
- `tests/php/Instantanes/`
- `templates/ecrans/instantanes.twig`
- `public/assets/css/instantanes.css`
- `public/assets/js/ui/instantanes.js`
- `tools/instantanes/`
- `docs/instantanes.md`, `docs/secteurs/instantanes.md`, `docs/rapports/lots/v5-instantanes.md`

## Contrats et dépendances
- Lecture du fonds par le chemin configuré `STORAGE_ROOT` ; les instantanés vivent hors du fonds dans
  `INSTANTANES_ROOT` (défaut `var/instantanes`) pour ne jamais polluer la bibliothèque.
- Journal d'audit : `Ged\Securite\JournalAudit` (ajout seul), fichier `SECURITE_DOSSIER/audit.ndjson`.
- Restauration d'un document indexé : `Ged\Socle\DepotFichiers::remplacerContenu()` crée une nouvelle
  version (aucun écrasement silencieux). Si le fichier n'est pas indexé, sauvegarde locale puis écriture
  atomique.
- Aucun `DELETE` SQL sur une donnée utilisateur ; la rétention marque, elle n'efface pas.
