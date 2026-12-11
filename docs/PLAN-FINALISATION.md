# K-GED — plan de finalisation jusqu'à la RC client (consensus du 08.12.2026)

Établi par concertation : proposition de Claude (pilote), avis de DeepCode, arbitrage par Claude Opus sur le
compte Pro, contre-arbitrage de DeepCode à l'aveugle (sans l'historique). Dossier complet :
`C:\ged-local\reprise\concertation\` (01 exigences, 02 état, 03 à 06 avis). Ce fichier fait foi.

## Objectif
Une RC déposable chez un client, propre, sans dette ni code mort, avec UN moteur de rendu (web + smartphone),
ingestion, OCR, classement, aperçus et instantanés qui fonctionnent très bien. Après la RC, à court terme :
Microsoft 365 / Google / kDrive, archivage PDF/A et destruction, OnlyOffice, CMD v4 / Studio, MCP, parité M-Files.

## Décisions tranchées
| Sujet | Décision | Qui l'emporte |
|---|---|---|
| Ordre interface | Cadre unique → feuille unique à jetons → composants responsive → écrans un par un | DeepCode, confirmé par l'arbitre |
| Pages maquette validées | Conservées (pas recomposées) ; elles deviennent du source maintenu ; aucun générateur de gabarits | Arbitre |
| Feuille unique | Classes et jetons conçus à la main, par composant (1 017 `style=`, 847 couleurs figées, 0 `var()`) — pas une conversion automatique | Contre-arbitrage |
| Écrans sans maquette | Fusion dans les écrans existants, uniquement pour les routes sans point de bascule ; `/permissions` → 301 vers `/administration/matrice` et `src/Permissions` retiré | Arbitre, table corrigée par le contre-arbitrage |
| Concepteur graphique de workflows | RC : canevas JS retiré, route qui affiche « éditeur graphique : seconde étape », moteur et données conservés, édition par liste + formulaire | Contre-arbitrage (voir « À trancher ») |
| PHPStan | Niveau 6, baseline vide (déjà le cas) : invariant ; niveau 8 après la RC | Commun |
| Code mort | 0 dans le produit ; les doublures de test rangées dans `src/` déménagent dans `tests/` (ou liste blanche justifiée) ; tri par l'outil puis jugement, jamais en bloc | Contre-arbitrage |
| Classes orphelines | Fait le 08.12 : `CodeBarres`, `GabaritTitre`, `Surcharges`, `ModeleDroits`, `MesureEmetteur` retirées du produit (aucun gain mesuré hors parité), conservées comme support sous `tests/php/*/Support/` | Arbitre + contre-arbitrage |
| Classement | Niveau 1 = configuration (LightOnOCR + LLM sur GMKtec, Tesseract en repli), mesure sur le corpus réel, réglage ; `Regles.php` gelé (aucune règle nouvelle), découpage après la RC | Commun |
| Aperçus `.msg` | Dans la RC (déjà ingéré mais jamais affiché), 3 j, en dernier, conversion mise en cache | Arbitre (inclusion), contre-arbitrage (budget, ordre) |
| Juge visuel | Diff pixel déterministe contre des captures de référence versionnées sur jeu de données fixe (pas la maquette) ; référence posée écran par écran quand on le touche ; un modèle qui voit seulement en arbitrage | Commun |
| Accès smartphone | HTTPS, redirection http→https, HSTS, cookie `Secure` ; le TOTP et le frein aux essais existent déjà | Contre-arbitrage |

## Critères de RC (mesurés sur installation neuve Linux et Windows, sur une copie du fonds réel d'Olivier)
1. **Installation** ≤ 10 min avec `docs/INSTALL.md` et tableau des prérequis ; `/sante` sans rouge ; écritures dans le fonds limitées aux dossiers techniques déclarés (`.meta.json`, `.versions`, `.apercu`, `.pdfa`, pile des pages), vérifiées par diff d'arborescence.
2. **Indexation** d'un fonds ≥ 20 000 fichiers avec reprise après coupure (chemins longs, noms Windows exotiques, fichiers verrouillés) ; recherche ≤ 1 s au 95ᵉ centile ; moteur plein texte validé sur la machine du client.
3. **Ingestion** : scan → texte → proposition ≤ 60 s/page avec la GMKtec (≤ 120 s Tesseract seul) ; dépôt depuis tout écran ; modèles joignables **sans le tunnel SSH de M1** et authentifiés.
4. **Classement** (`tools/recette/seuils.php`, sortie ≠ 0 en cas d'échec) : ≥ 50 % classés seuls sans erreur grossière, catégorie ≥ 85 %, 0 validé sans date ni émetteur, comparatif Paperless versionné, une correction devient une règle. Mesuré avec GMKtec **et** Tesseract seul.
5. **Aperçus** PDF, images, DOCX, XLSX, PPTX, ODT, EML, MSG, TXT ≤ 1,5 s depuis le cache, en ligne dans À traiter, Recherche, Documents et Fiche, à 1440 et 390 px.
6. **Instantanés** : crash-test scripté (30 % des fichiers supprimés et 10 % écrasés sur le disque) → restauration complète, SHA-256 identiques ; « qui/quand » pour tout changement fait hors application.
7. **Moteur unique** : 0 gabarit `templates/ecrans/`, 0 Bootstrap, 0 `ged.css`/`documents.css`, 0 `<style>` de page, 0 `style=""`, 0 `Bascule` ; une feuille à jetons ; thème sombre ; pas de débordement de 360 à 2560 px ; cibles tactiles ≥ 44 px ; séparateurs à bornes mémorisées ; aucun écran « bientôt » lié.
8. **Performance** : aucun écran > 1,5 s, mesuré aussi à distance sur réseau bridé (smartphone).
9. **Dette** : PHPStan 6 baseline vide ; 0 code mort produit ; 0 asset non référencé ; `composer audit` et `npm audit` vides et versionnés ; licences sans GPL ; PHPUnit complet < 10 min, zone < 90 s ; ≈ 25 parcours e2e < 5 min ; toute doc qui nomme une commande est exécutée par un test, sinon retirée.
10. **Sécurité** : `tools/banc/sonde-securite.php` vert ; test qui énumère les routes et refuse toute route sans garde ; 0 réponse 500 sans message nommé ; HTTPS/HSTS ; mise à jour RC → finale testée sans perte ; version unique (`produit.json`, tag, `/api/v1/version` expliquée).

## Organisation (révisée le 08.12 au soir)
Les durées « en jours » des avis initiaux étaient des estimations de développeur humain ; elles ne valent pas pour
des agents (L0.1 estimé 1,5 j : fait en 40 min). DeepCode reçoit des **chantiers entiers** avec tout le contexte et
la main sur la méthode, un par machine, en parallèle, chacun avec sa propre base de test :
- **M2 — chantier A, interface** (cadre unique, feuille à jetons, responsive, écrans, retrait du classique) ;
- **M3 — chantier B, classement** (porte de recette, banc sur le corpus réel, seuils, classes orphelines) ;
- **M4 — chantier C, socle Linux** (modèles exposés avec clé, Tesseract, LibreOffice, installation Linux, aperçus, instantanés) ;
- **M1 — pilote** : tests, jugement, fusion dans `v2`, instance k-ged.localhost ; un second chantier d'écrans quand le cadre est fusionné.
Chaque chantier tient son état hors dépôt (CHANTIER-ETAT.md). Prompts : `C:\ged-local\reprise\chantiers\`.

## Lots de référence (contenu des chantiers)

**Semaine 1 — Socle (lots parallèles)**
- L0.1 Dépendances : phpmailer 6 → 7.4 (version majeure, 8 avis de sécurité), tests courriel. ≈ 1,5 j.
- L0.2 Porte de recette : restauration de `tools/recette/seuils.php` et de son test (supprimés par erreur le 08.12, commit 629b7321), `SEUILS.md` aligné. Contrôle : B et C verts, A rouge nommé, rouge provoqué → sortie ≠ 0. ≈ 0,5 j.
- L0.3 Boucle de tests : horodatage par test, cause du blocage de la suite corrigée (vers `DepotFileserver\EcranDepotTest`, rapide seul → pollution d'état probable), groupes par domaine ; tri jugé du code mort (doublures vers `tests/`). Contrôle : suite < 10 min.
- L0.4 Niveau 1 : clés `OCR_VISION_*` / `IA_*` dans l'instance, Tesseract installé, GMKtec exposée proprement (sans tunnel M1, authentifiée), `.env.example` aligné. Banc sur le corpus réel d'Olivier (hors dépôt) **dès le jour 2**. Contrôle : `/sante` niveau 1 vert, banc n° 0 chiffré.
- L0.5 Références : captures de référence (thème clair) sur jeu de données fixe, versionnées ; chemins `C:/maquettes-kged` corrigés vers `_hors-depot`.

**Semaines 2 à 4 — Moteur unique (chemin critique)**
- L1.1 Cadre unique (`templates/cadre.twig`, `src/Ui/Cadre.php`) : `<head>`, thème, CSP, notifications, dépôt global, erreurs, pour tous les écrans ; fin de l'injection Bootstrap/ged.css dans les pages maquette. 3 j.
- L1.2 Feuille à jetons `kg.css` conçue par composant ; styles en ligne remplacés ; thème sombre ; aucun générateur de gabarits. 5 à 8 j (en parallèle de L1.1).
- L1.3 Composants responsive (rail → barre du bas, 3 colonnes → pile, volets plein écran, séparateur `k-split` à bornes) ; suppression de `Bascule::clientMobile`. 5 à 6 j.
- L1.4 Écrans, un lot par écran, 3 en parallèle : actions classiques portées, passes regex d'`Ecran.php` déplacées dans le `Fournisseur`, gabarit/JS/e2e classiques supprimés avec ce qu'ils rendent orphelin, un parcours e2e. Ordre : À traiter (édition des pages), Documents, Recherche, Fiche ; Instantanés, Corbeille, Archives, Journaux ; Métadonnées, Réglages, Dépôt surveillé (fusions) ; Workflows. 2 à 2,5 j par écran.
- L1.5 Retrait final : `Ecran.php`, `Ecrans.php`, `ged.js`, `widgets.js`, `liste-volet*.js`, `documents/`, Bootstrap, `ged.css`, `documents.css`, `bootstrap-ged.css`, `src/Permissions`. Contrôle : critère 7 vérifié par script.

**En parallèle (zones disjointes) puis semaine 5 — Fonctionnel**
- L2.1 Classement : mesure du 08.12 sur corpus réel — Tesseract seul 55,7 % validés sans erreur, 0 erreur grossière ; preuve structurée activable ; niveau 1 à rejouer sur M1 ; `CodeBarres`/`GabaritTitre` retirés du produit (aucun gain).
- L2.2 Aperçus : formats du critère 5, préchauffage du cache ; `.msg` en dernier (3 j).
- L2.3 Instantanés : crash-test en test répétable.
- L2.4 Agent poste (Word local → nouvelle version), partage par courriel, droits, HTTPS/HSTS.

**Semaines 6 à 8 — RC** : installations neuves Linux et Windows, critères 1 à 10, mise à jour sans perte, mesure smartphone bridée, `docs/INSTALL.md`, audits versionnés, version alignée, recette par Olivier sur ses documents, tag RC.

**Objectif de calendrier** : RC1 interne chez Olivier en fin de semaine (vendredi 11.12), installable chez un client la semaine suivante. Les machines travaillent aussi la nuit.

## À trancher par Olivier
1. **Concepteur graphique de workflows** : pour la RC, retiré (moteur et données gardés, page « seconde étape ») ou porté (31 gestes, ≈ 3 à 4 j de plus) ?
2. **Si le classement n'atteint pas 50 %** à la fin de la semaine 5 : livrer la RC en dessous du seuil, ou la décaler.

## Oracles des écrans classiques : à reporter sur le cadre unique (09.12)

Le moteur classique a été supprimé ; `?classique=1` sert désormais le cadre. Les oracles qui décrivaient
la composition de `templates/ecrans/*.twig` restent en place mais **ignorés, motif écrit** (aucun
affaiblissement silencieux) :

| Oracle | Ce qui manque au cadre |
|---|---|
| `tests/php/Recherche/EcranTest.php` (7) | composition de `maquette/pages/Recherche.twig` (extrait, semblables, erreur de base) |
| `tests/php/Apercu/PrevisualisationTest.php` (1) | fiche du cadre : source du fichier + aperçu généré |
| `tests/php/Perf/BibliothequeBorneeTest.php` (2) | borne de page et réponse à froid sur `maquette/pages/Main.twig` |
| `tests/php/Instantanes/EcranInstantanesTest.php` (5) | compteurs, filtres, onglets, audit de la composition Instantanés |
| `tests/php/Edition/EcranEditionTest.php` (2) | « ouvert par X sur POSTE » et absence de lien `kdocs://` mort sur la fiche du cadre |
| `tests/e2e/workflows.spec.ts:145` + `workflows-admin.spec.ts:20` | administration des workflows dans le cadre (`lien-admin`, installation d'un gabarit, cartes `circuit-<id>`, éditeur) |

Défaut réel relevé en chemin : `/recherche` demande une miniature pour un identifiant présent dans
l'index mais absent du disque (`/documents/1443/miniature` → 404, erreur console). L'index n'est pas
réconcilié avec le fonds — « le dossier fait foi » doit aussi valoir pour la recherche.