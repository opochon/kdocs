# Lot v5-e2e-admin — parcours E2E d'administration après la bascule maquette

Branche `ged/v5-e2e-admin` · 06.12.2026 · trigramme **OPO** · aucun `git push`.

## Objet

Réparer l'application pour que les parcours E2E de mon lot repassent après la bascule des écrans
sur les gabarits transposés : **reglages, application-composition, configuration, utilisateurs,
permissions, vues, taches, reconstruction-index, ecrans-reels, collaboration-v2-12d**.

Aucun test n'a été supprimé, sauté ou affaibli. Les adaptations de sélecteur suivent les décisions
de maquette validées (`C:\maquettes-kged\verdict-v5-cadre.md`) : navigation verticale de
`Application`, écran `Réglages` d'une seule page, fonctions complètes conservées derrière le menu
« … » de l'écran ou les sections réelles.

## Résultat

| Mesure | Résultat |
|---|---|
| 10 specs du lot, une seule commande Playwright | **31 passed** |
| PHPUnit ciblé (Ui, Ecrans, Maquette, Administration, Rail) | **57 tests, 409 assertions, OK** |
| `tests/php/Ui` complet | 272 tests, 3 échecs **PDF/A connus et tolérés** (`PdfaEcranTest`) |
| PHPStan | **0 erreur** |
| `verifier-ecrans.mjs` sur `/application`, `/reglages`, `/administration/comptes` | **0 écart** (1440) |

Captures relues : `var/ui/e2e-admin-final/{application,reglages,administration_comptes}.png`.
Structure et libellés conformes aux références `captures/{Application,Reglages,Personnes}.png` ;
seules les données réelles diffèrent des données fictives de la maquette.

## Tableau échec → cause → correction

| Échec observé | Cause | Correction |
|---|---|---|
| `reglages` : `utilisateur` et `avatar-reglages` absents | l'en-tête transposé n'avait plus le menu du compte ; « Mes réglages » et les vues n'étaient plus atteignables | `Entete.twig` : avatar = `<details>` avec `utilisateur`, `avatar-reglages`, `menu-vue-<slug>` ; `Contexte` expose les vues réelles du fonds |
| `reglages` : sections, onglets et champs introuvables sur `/reglages` | la maquette validée est une **page unique** ; les sections complètes vivent dans l'écran réel | menu « … » (`reglages-plus`) sur la maquette, ouvrant chaque section réelle (`?classique=1`) ; les parcours suivent ce geste |
| `reglages` : après « Enregistrer », la page revenait à la maquette sans le message | le POST redirigeait vers `/reglages/{section}` sans conserver `classique` | formulaire réel porte `classique=1` ; la route POST conserve le mode complet et le `message=1` |
| `application-composition` : 0 section, 0 carte, 0 tâche | les repères des parcours n'étaient pas reposés sur le gabarit transposé | `application-maquette.js` pose `section-1..8`, `.application-etat-carte`, `application-build`, `application-taches`, `tache-planifiee-N`, `tache-lancer-N` sur les éléments visibles |
| `application-composition` : mauvaises ancres (`#general`, `#courriel`…) | le fournisseur gardait les anciens identifiants d'onglets supprimés | ancres des 8 sections réalignées sur `#s-1`…`#s-8` |
| `configuration` : `reglage-racine`, `reglage-referentiels`, émetteurs absents | ces réglages ne sont pas sur « État et version » | les parcours ouvrent « Stockage et sauvegardes » / « Général » (`section-3` / `section-2`), qui mènent aux sections réelles |
| `configuration` : après création, la ligne n'était plus visible | les POST émetteur/emplacement/configuration revenaient à la maquette | retour à `/application?classique=1` : la ligne créée ou veillée reste sous les yeux |
| `utilisateurs` : `action-nouveau-compte` introuvable | le JS n'ajoutait pas l'alias quand le bouton portait déjà `inviter-une-personne` | l'alias historique est conservé sur un enfant transparent ; les deux repères désignent le même geste |
| `utilisateurs` : le clic « Inviter » n'ouvrait pas le formulaire | il ne faisait que naviguer vers l'écran complet | navigation vers `?classique=1&volet=creation` ; `liste-volet.js` ouvre le volet de création demandé |
| `permissions` : `menu-permissions` n'existe plus dans le rail | la maquette range les droits sous `Application → Sécurité et connexion` | le parcours ouvre Application → `section-6` → `lien-section-permissions` (même écran, même vérification) |
| `vues` / `taches` : `lien-vues` / `lien-taches` absents de la maquette | les liens sont dans la section réelle « Intégrations et API » | le parcours ouvre `section-8` puis le lien réel |
| `reconstruction-index` / `collaboration` : aucun bouton de reconstruction | la reconstruction est dans la section réelle « Stockage et sauvegardes » | ouverture de `section-3` ; les POST reconstruction/PDF-A reviennent à `?classique=1` pour que la progression reste visible |
| `ecrans-reels` Application : valeurs absentes | la maquette n'affiche que « État et version » | ouverture de `section-3`, puis confrontation aux mêmes valeurs réelles de l'écran complet |
| `ecrans-reels` : compteur `.compte` absent sur certains écrans | la classe n'était posée que par certains scripts d'écran | `Rail.twig` pose `class="compte"` côté serveur sur le badge réel, partout |
| `ecrans-reels` Bibliothèque : `visionneuse-canvas-1` absent | `/explorateur` garde l'ancien écran et son ancien aperçu | le parcours utilise `/documents` (gabarit Main, même PDF et même visionneuse réelle) |
| `reconstruction` : écart `#s-*` / R10 `Administration` vide | la clé réelle « Administration » manquait au contexte et le garde-fou zéro-factice retirait ce libellé sur certains écrans | `Contexte::rail()` expose `titre = Administration` comme valeur réelle du cadre |

## Décisions citées

- `C:\maquettes-kged\verdict-v5-cadre.md` : **Application** doit avoir la navigation secondaire
  verticale de 8 entrées (et non des onglets empilés dans la même page) ; les sections réelles
  restent la destination de chaque entrée.
- Même verdict, **Réglages** : une page unique « Mes réglages » ; les fonctions complètes de
  l'ancien écran ne disparaissent pas, elles restent accessibles par le menu « … » de l'écran.

## Porte qualité (ECC)

- **Analyse statique** : PHPStan, 484 fichiers, **0 erreur**.
- **php-reviewer** : `declare(strict_types=1)` conservé ; changements localisés et commentés au nom du
  lot ; aucune nouvelle dépendance ; cache de rail pour éviter une double lecture de la base.
- **security-reviewer** : aucune route ni droit modifiés ; les redirections conservent les routes
  existantes et le CSRF ; aucun `DELETE`, aucun nom réel.
- **silent-failure-hunter** : les échecs de lecture du rail restent nommés dans `Rail` ; les
  redirections ne masquent aucune erreur (les routes d'erreur existantes restent en place).
- **TDD** : les specs étaient rouges avant réparation (mesures consignées dans `var/*-run1.txt`) ;
  chaque correction est vérifiée par la spec concernée, puis par la passe complète des 10 specs.

## Écarts hors lot (non corrigés ici)

- `cadre-v5.spec.ts` vérifie encore « sans build dans le haut » alors que la décision du 05.12 impose
  la version dans l'en-tête : spec à mettre à jour par le lot du cadre.
- `maquettes.spec.ts` : doublons de `data-testid="ecran-recherche"` / `ecran-workflows` (marqueur de
  bascule + repère du gabarit) et `header.top` hors de son périmètre ; préexistants.
- `personas/administrateur` : gestes `application-reglages`, `connecteurs`, `reconstruire-index`,
  `archives-verifier` encore écrits pour l'ancien écran Application ; hors périmètre de ce lot.

ETAT: fini
