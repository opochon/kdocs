# Lot v5-partage-courriel — rapport de lot

Rapport détaillé : [`docs/rapports/v5-partage-courriel.md`](../v5-partage-courriel.md).

- Écrans : dialogue « Partager » (Fiche, Documents, Recherche), onglet « Par moi » de Partages.
- Écarts R1–R13 après recomposition : **0** sur `/documents`, `/recherche`, `/documents/27`,
  `/partages-avec-moi` et `/partages-avec-moi?onglet=par-moi`.
- Tests : EspacePartage 18/18, Ui 170/170 (5 sautés), Jonctions 51/51, Corbeille 5/5 ; PHPStan 0 sur les
  fichiers du lot. Suite complète : 16 rouges hors lot (moteur PDF/PyMuPDF absent, un vecteur de parité,
  deux oracles PDO).
- Commits : `3d61a68` (service et courriels), `9459a37` (dialogues et onglet Par moi), puis documentation.
- Demandes hors secteur : Jonctions (HTML facultatif du `Mailer`), Interface/Sécurité (dialogue commun et
  permissions des quatre routes) — blocs additifs et localisés, détaillés dans le rapport principal.

ETAT: fini
