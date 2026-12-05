# Lot v5-brancher-accueil

## Journal de travail — 05.12.2026

- Consignes transverses, boîtes tous/GED, BRANCHEMENT, fournisseurs Journaux/Corbeille et tests lus.
- R19 : PARTIE. Réutiliser Widgets (propositions, ACL, compteurs, workflows, activité), EspacePerso et Vues ; aucun second moteur de données.
- Cartographie déjà présente : Accueil → `/tableau-de-bord`, MonEspace → `/favoris` dans `tools/ui/maquettes.json`.
- Constat préalable : les deux gabarits générés gardent des liens `*.dc.html`, des boutons sans contrat d'action ni data-testid. Accueil contient en dur le prénom, la date et le compteur 12. Les formes des lignes ne portent aucun identifiant ni URL de document. `Ecran::scripts()` ne charge aucun JS pour ces écrans.
- Travail en cours : fournisseurs conformes aux clés existantes et tests comparés au JavaScript de référence. Bascule retenue jusqu'à résolution des actions : activer les gabarits en l'état retirerait les fonctions actuelles.

## Demande hors secteur

Le transposeur doit rendre variables les textes de données et les destinations/actions, avec identifiants de documents, formulaires CSRF, data-testid et états vides/erreurs. Le chargeur commun doit accepter les scripts de ces deux écrans. Aucun gabarit généré ne sera corrigé à la main.

ETAT: bloqué: contrat généré incomplet pour une bascule sans perte de fonctions (travail en cours)
