# Lot v5-socle-bascule — bascule générique des écrans sur les gabarits transposés

Agent : DeepCode (correcteur, trigramme OPO). Date : 05.12.2026.
Branche : `ged/v5-socle-bascule`. Aucun `git push`.

## Journal de travail

- Lu : `AGENTS.md`, `boite/tous.md`, `boite/ged.md`, `docs/maquette/BRANCHEMENT.md`,
  `tools/ui/transposer.py`, `tools/ui/ecart-maquette.mjs`, `src/Ui/Maquette/*`,
  routes d'écran de `Ui`, `Explorateur`, `Fiche`, `Archivage`, `Instantanes`,
  `DepotFileserver`, `Socle`.
- Constat confirmé : seuls Journaux, Corbeille (Ui/Module), Main/Pieces
  (Explorateur/Module) et Conflit (Fiche/Module) consultaient le Registre ;
  Main recopiait son propre `<header>` et son propre `<nav aria-label="Menu principal">`.
- Oracle d'abord : `MaquetteBasculeTest` et `MaquetteSocleBasculeTest` écrits
  avant les corrections ; les tests existants n'ont pas été adaptés.

## A. Point de bascule unique

Nouveau `Ged\Ui\Maquette\Bascule` :

```php
Bascule::repondre($rep, $req, '<Ecran>', $config): ?Reponse
```

- rend le gabarit transposé si `Registre::fournisseur('<Ecran>')` existe **et**
  que `templates/maquette/pages/<Ecran>.twig` est présent ;
- rend `null` sinon : la route poursuit exactement l'ancien écran ;
- `Bascule::arme('<Ecran>')` indique si l'écran basculerait aujourd'hui.

Routes branchées sur ce point (une ligne par route, aucune logique dupliquée) :

| Route | Écran |
|---|---|
| `/journaux` | Journaux |
| `/corbeille` | Corbeille |
| `/documents` (`?ecran=pieces`) | Main / Pieces |
| `/documents/{id}/conflit[/{jeton}]` | Conflit (jeton résolu AVANT la bascule) |
| `/tableau-de-bord` | Accueil |
| `/favoris` | MonEspace |
| `/a-traiter` (sauf `?etat=1`, sondage JSON) | ATraiter |
| `/recherche` | Recherche |
| `/documents/{id}` | Fiche |
| `/workflows` | Workflows |
| `/application` | Application |
| `/imports` | BilanImport |
| `/reglages[/{section}]` | Reglages |
| `/partages-avec-moi` | Partages |
| `/metadonnees` | Metadonnees |
| `/archives` | Archives |
| `/instantanes` | Instantanes |
| `/depot-fileserver` | DepotSurveille |

Les écrans d'administration (`/administration/comptes` → `Personnes`,
`/administration/matrice` → `MatricePermissions`) appellent aussi le point unique :
enregistrer leur fournisseur au Registre suffit, sans retoucher `Securite\Module`.
Les fournisseurs eux-mêmes restent écrits par les lots admin1/admin2, en parallèle.
Aucun fournisseur d'écran n'a été créé par ce lot.

## B. En-tête et rail communs

`tools/ui/transposer.py` :

- détecte tout `<header>…</header>` et tout `<nav … aria-label="Menu principal">…</nav>`
  recopiés dans une page et les remplace par
  `{% include 'composants/Entete.twig' … %}` / `{% include 'composants/Rail.twig' … %}` ;
- `Main` passe son arbre Documents au rail commun
  (`_inc[1]|merge({'arbre': tree})`) ; le bloc Bibliothèque est marqué
  `data-rail-biblio`, donc exclu de la comparaison du cadre commun (R10) ;
- le rail commun porte `data-testid="menu"`, l'élément actif par
  `aria-current="page"` + feuille du composant (aucun style actif en ligne),
  la section Administration repliée en `<details>`, et plus de « Mes réglages »
  en pied (il vit dans le menu du compte) ;
- l'en-tête commun porte `class="top"` et `data-testid="entete"` (R11 / e2e).

Vérification : `rg '<header|aria-label="Menu principal"' templates/maquette/pages/`
ne rend plus rien. Le test `MaquetteSocleBasculeTest` le vérifie sur les 21 pages.

Régénération ciblée : `composants/Entete.twig`, `composants/Rail.twig`,
`pages/Main.twig`, `contrat.json` (entrée Main) et `valeurs/Main.json`.
L'échelle `Pieces` (0.668235) est conservée ; les gabarits déjà branchés
(Journaux, Corbeille, Conflit) restent inchangés.

## C. Gestes paramétrables

Le transposeur dérive une clé stable `<ecran>.<libellé>` et écrit, avec la
valeur de la maquette en repli :

- `href`, `action`, `method`, `name`, `id`, `data-testid`, jeton CSRF ;
- formulaire POST sans jeton : ajout du champ caché `csrf` ;
- une valeur déjà `{{ … }}` n'est jamais réécrite.

La carte `gestes` est un global Twig posé par `Ecran` : elle reste visible dans
les inclusions `with … only` (Entete, Rail). Convention et exemple Journaux :
`docs/maquette/BRANCHEMENT.md`, section « Gestes ».

## D. Version dans l'en-tête

Le bloc `{% if build is defined %}…{{ build.libelle }}…{% endif %}` est injecté
par le transposeur : régénérer `Entete.twig` ne perd plus la version. `title`
porte `build.titre` (version complète).

## E. Mesure

`node tools/ui/ecart-maquette.mjs --ecrans Journaux,Corbeille,Main
--reference F:/DATA/DEVELOPPEMENT/_hors-depot/maquettes-kged/reference-1600
--captures var/ui/apres-final` :

| Écran | En-tête | Rail | Corps | Volet | Verdict |
|---|---:|---:|---:|---:|---|
| Journaux | 88,2 % | 94,3 % | 88,6 % | 89,6 % | ≥ 85 % |
| Corbeille | 88,2 % | 94,6 % | 88,4 % | 86,3 % | ≥ 85 % |
| Main | 86,4 % | 86,1 % | 86,6 % | 87,4 % | ≥ 85 % |

`OK : toutes les zones ≥ 85 %`. Main a désormais le même en-tête et le même
rail que Journaux (composants communs), avec la Bibliothèque de Documents dans
le rail ; captures `var/ui/apres-final/{Main,Journaux,Corbeille}.png` comparées
aux références.

Règles de composition `tools/ui/verifier-ecrans.mjs` sur les routes réelles
(serveur 8871, compte `testeur@gedv2.test`) :

```
0 écart(s)  /documents
0 écart(s)  /journaux
0 écart(s)  /corbeille
TOTAL 0
```

R10/R11 supposaient un en-tête `header.top` et un rail dont l'état actif est
neutralisable : c'est la raison du passage à `aria-current` + feuille du
composant, et du marquage `data-rail-biblio` de la Bibliothèque de Documents.

## Passe 3 — régénération des pages non branchées (05.12, après recalage)

Le recalage a conservé le point de bascule, les composants communs et les
gestes du transposeur, mais les **16 pages non branchées** n'avaient pas été
régénérées : leur HTML restait celui d'avant la convention « Gestes ». Un
fournisseur enregistré au Registre aurait donc rendu un écran dont les liens,
boutons et champs restaient figés — le constat n°2 du lot subsistait pour ces
écrans.

- Oracle d'abord : `MaquetteSocleBasculeTest::testLesPagesSansFournisseurExposentLeursGestesAuFuturFournisseur`
  vérifie que toute page générée hors les cinq écrans branchés expose la carte
  `gestes`. Il était **rouge** sur l'arbre avant régénération (ATraiter ne
  contenait aucun `gestes[`), **vert** après.
- Régénération ciblée `python tools/ui/transposer.py <sources> templates/maquette
  --ecrans ATraiter,Accueil,Application,Archives,BilanImport,Concepteur,DepotSurveille,Fiche,Instantanes,Metadonnees,MonEspace,Partages,Personnes,Recherche,Reglages,Workflows` :
  16 pages, 85 lignes remplacées. Les cinq écrans branchés à la main
  (`Journaux`, `Corbeille`, `Main`, `Conflit`, `Pieces`) sont **intacts**.
- Aucune page ne recopie d'en-tête ni de rail (test inchangé, toujours vert) ;
  l'en-tête commun porte toujours la version après régénération.
- Les 21 pages se rendent avec des valeurs vides : `21 pages, 0 erreur(s)`.
- Mesure E rejouée après régénération, identique au tableau ci-dessus
  (`OK : toutes les zones ≥ 85 %`) ; l'en-tête rendu de Main est **identique
  octet pour octet** à celui de Journaux (même inclusion, même `_inc[0]`), le
  rail est le même composant avec la Bibliothèque de Documents en plus
  (`data-rail-biblio`) et l'élément actif porté par `aria-current`.
- `docs/maquette/BRANCHEMENT.md` : l'exemple « Gestes » sur Journaux est
  désormais exact (clés réellement dérivées `journaux.exporter-csv`,
  `journaux.verifier-lintegrite`, `journaux.ouvrir-le-document`, clé
  `entete.recherche-globale`) et la commande de régénération ciblée est
  documentée.

Commits de la passe : `4b56c575` (pages + test), `d2f15de1` (documentation).

## Tests

- Nouveaux : `tests/php/Ui/MaquetteBasculeTest.php` (bascule avec/sans
  fournisseur, `arme`, repli puis remplacement d'un geste, y compris dans
  l'inclusion Entete), `tests/php/Ui/MaquetteSocleBasculeTest.php`
  (aucune page avec en-tête/rail en dur, composants communs, version, rail,
  rendu avec valeurs vides, gestes exposés par les pages non branchées) et
  `tests/php/Ui/MaquetteTransposeurTest.php` (transposition d'une maquette
  d'essai). **13 tests, 139 assertions, vert** (rejoué par le correcteur).
- `tests/php/Ui` + `tests/php/EcransTest.php` + `tests/php/Fiche/ModuleTest.php`
  + `tests/php/Explorateur` : **272 tests, 1 706 assertions, vert.**
- Modules touchés : `tests/php/Archivage`, `Instantanes`, `DepotFileserver` :
  **117 tests, 516 assertions, 2 sautés (environnement), vert.**
- Métadonnées : **30 tests, 86 assertions, vert.**
- PHPStan sur les fichiers changés : `[OK] No errors`.
- E2E : `documents-v5.spec.ts` **5/5** ; `maquettes.spec.ts` **12/12** ;
  `cadre-v5.spec.ts` **11/12**. L'unique échec est préexistant et porte sur
  `/tableau-de-bord` (ancien en-tête `templates/partiels/entete.twig` qui
  affiche `build.libelle`), pas sur un écran transposé. Il illustre la
  contradiction entre la règle commune « sans numéro de build dans l'en-tête »
  et la consigne D de ce lot (« afficher la version, déjà présente dans Ecran ») :
  la consigne D a été suivie ; retirer le build de l'ANCIEN en-tête est hors
  périmètre et reste une demande pour le lot du cadre.

## Correctif nécessaire hors périmètre

`public/assets/js/ui/main-maquette.js` : le bloc historique qui réordonnait le
menu et retirait son premier `<div>` (qui est désormais l'arbre) est neutralisé
quand le rail est déjà le composant commun (`nav.rail`). Sans cette garde, le
rail commun serait réordonné et l'arbre perdu au chargement. La fonction
vérifiée (arbre, sélection, volet, fil d'Ariane) ne change pas ; `documents-v5`
reste vert.

## Reste / demandes hors secteur

- Écrire les fournisseurs `Personnes` / `MatricePermissions` dans les lots
  admin1/admin2 : leurs routes appellent déjà `Bascule::repondre`, il ne reste
  que l'enregistrement au Registre.
- Décider du numéro de build dans l'ancien en-tête (`templates/partiels/entete.twig`)
  pour clore l'écart R/e2e préexistant, sans réintroduire de divergence avec le
  nouvel en-tête transposé.
- Une transposition COMPLÈTE depuis les sources hors dépôt de cette machine
  réécrit les gestes au gabarit standard : relire le diff avant de copier un
  écran déjà paramétré à la main (Journaux, Corbeille, Conflit).

## Passe correcteur — refus de la porte d'acceptation (05.12)

**Cause du refus** : `git status` portait `M templates/maquette/pages/Journaux.twig`,
un reste non commité de la passe « Gestes » : la ligne du lien d'export rendait son
`data-testid` paramétrable (`gestes['journaux.exporter-csv'].testid`, repli
`journaux-exporter`). Ce n'était pas un affaiblissement de test mais le geste attendu
par `MaquetteBasculeTest::testLHabillageDuneRoutePeutGarderLAncienEcranOuAjouterSesMarqueurs`
(habillage d'écran sur Journaux). La ligne a été committée (`78edd7b1`) ; l'arbre est
propre et la ligne n'a pas été retirée.

**Rejeu complet par le correcteur, arbre propre :**

- `php vendor/bin/phpunit tests/php/Ui` : 240 tests, 1 572 assertions ; seuls les
  3 échecs PDF/A connus (`PdfaEcranTest`, tolérés par la mission) restent rouges.
- Les 3 tests du lot (`MaquetteBasculeTest`, `MaquetteSocleBasculeTest`,
  `MaquetteTransposeurTest`) : **13 tests, 139 assertions, vert**.
- `phpstan analyse` sur les 13 fichiers PHP changés : `[OK] No errors`.
- Mesure `ecart-maquette.mjs` rejouée : Journaux 88,2/94,3/88,6/89,6 ;
  Corbeille 88,2/94,6/88,4/86,3 ; Main 86,4/86,1/86,6/87,4 — `OK : toutes les
  zones ≥ 85 %`.
- En-tête rendu de Main et de Journaux : blocs **identiques** (2 755 octets) ;
  même composant `Rail` pour les deux, la Bibliothèque de Documents en plus dans
  `data-rail-biblio`.
- `verifier-ecrans.mjs` sur les routes réelles (serveur 8871, compte
  `testeur@gedv2.test`) : `0 écart(s) /journaux`, `0 écart(s) /corbeille`,
  `0 écart(s) /documents`, `TOTAL 0`. Captures relues et comparées aux
  références : même en-tête, même rail, même composition.
- Régénération de contrôle dans `var/maquette-regen` : `composants/Entete.twig`
  et `composants/Rail.twig` sont **identiques octet pour octet** à l'arbre ;
  seules les pages branchées à la main diffèrent (elles portent leur câblage
  fournisseur, cf. « Passe 3 »).
- Nettoyage : un attribut de requête `ged.document` posé par la route Fiche
  n'était lu par personne ; retiré (la route ne fait plus que préparer `$id`
  puis appeler la bascule).

ETAT: fini
