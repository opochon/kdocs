# Seuils de mise en production K-GED

> Une seule commande mesure les trois seuils d'Olivier. Elle imprime un tableau, écrit un JSON et
> **sort en erreur (code ≠ 0) dès qu'un seuil échoue**. Aucun seuil n'est déclaré « réussi » sans
> mesure : un rapport absent, illisible ou sans la donnée demandée donne `non_mesure`, jamais un vert.

```bash
DB_NAME=gedv2_test APP_ENV=test php tools/recette/seuils.php --base=http://127.0.0.1:8871
```

Pour vérifier la commande sans navigateur (contrôle de la porte, sans lancer les cinq passes) :

```bash
printf '{"ecrans":{"/a-traiter":{"statut":200,"duree_ms":300,"ecarts":[]}}}' > /tmp/ecrans.json
DB_NAME=gedv2_test APP_ENV=test php tools/recette/seuils.php --passes=1 \
  --ecrans-json=/tmp/ecrans.json --sortie=/tmp/seuils.json
```

La commande sort `0` seulement si A, B et C sont mesurés et passés ; `1` si un seuil échoue ou
n'est pas mesurable ; `2` sur une option inconnue ou une écriture impossible.

Sans `GED_UI_COMPTE`, la commande mesure avec le compte `mesure-ecrans@gedv2.test` que
`tests/e2e/preparer-ecrans.php` dote du rôle RBAC `administrateur` — `testeur@` n'a pas
`archivage:consulter`, et `/archives` répondrait 403. Sur une instance déployée, poser
`GED_UI_COMPTE` (et `GED_UI_MOT_DE_PASSE`) : la valeur explicite n'est jamais remplacée.

- `--base=URL` : serveur d'écrans à mesurer (défaut `http://127.0.0.1:8871`).
- `--ecrans=LISTE` : écrans du rail (défaut : tableau de bord, À traiter, bibliothèque, recherche,
  métadonnées, réglages, application, journaux, corbeille, workflows, archives, comptes, groupes,
  rôles, permissions, fiche `/documents/3`).
- `--ecrans-json=FICHIER` : relit une sortie déjà produite par `tools/ui/verifier-ecrans.mjs` sans
  relancer le navigateur.
- `--sortie=FICHIER` : rapport JSON (défaut `var/recette/seuils.json`, jamais versionné).
- `--passes=N` : nombre de passes de mesure des écrans (défaut **5**) ; le temps jugé est la **médiane
  par écran**, les écarts R1..R9 sont cumulés sans doublon (un écart vu une seule fois reste un
  écart, voir « C — pourquoi une médiane » plus bas).
- `--json` : imprime aussi le JSON sur la sortie standard.

## Les trois seuils

| Id | Seuil | Mesure | Ce qui le rend « non mesuré » |
|---|---|---|---|
| A | **≥ 50 % des nouveaux documents classés seuls, sans erreur grossière** | dernier rapport du banc : `docs/rapports/banc-paperless.json` s'il existe, sinon `docs/rapports/banc-paperless.md` (dernière ligne `K-GED` du tableau principal) | aucun rapport exploitable ; taux illisible ; erreurs grossières non publiées |
| B | **0 document validé sans date ni émetteur** | requête sur la base : `documents` au statut `valide`, vivants, dont `date_document` ou `emetteur` est vide, **hors exceptions explicites** | base illisible |
| C | **0 écart R1..R9 sur tous les écrans du rail, et rendu ≤ 1 500 ms** | sortie du vérificateur `tools/ui/verifier-ecrans.mjs` (`ecarts` par écran, `duree_ms`) | vérificateur sans sortie, écran en timeout, statut inattendu |

### A — classement seul

Le taux lu est le « Validé seul / appliqué auto » publié par le dernier banc. Le seuil exige **en
plus** zéro erreur grossière. Un rapport markdown qui ne publie pas le nombre de validations fausses
isolé ne suffit pas : tant que ce nombre n'est pas publié (directement, ou via un JSON du banc), A
reste `non_mesure` même si le taux dépasse 50 %. C'est volontaire : on ne transforme jamais une
absence de preuve en réussite.

Depuis le 08.12.2026, `docs/rapports/banc-paperless.json` publie la mesure du **corpus réel** (banc
n° 0) : mode Tesseract seul, `valides_seuls_pourcent` et `valides_faux` explicites. Le détail et la
méthode sont dans `docs/rapports/banc-paperless.md` ; la preuve structurée hors IA est activée par
`CLASSEMENT_PREUVE_STRUCTUREE=1` (sinon le classeur suggère sans valider, comportement V2-03).

Schéma JSON accepté (facultatif) : `docs/rapports/banc-paperless.json`, avec les clés
`valides_seuls_pourcent` et `valides_faux` (ou `taux_valides_seuls` /
`taux_classes_seuls_sans_erreur_grossiere` — ancien nom `taux_classement_seul` — et
`erreurs_grossieres` / `validations_fausses`), à n'importe quelle profondeur.

### B — validations incomplètes, exceptions explicites

La validation d'une pièce est **refusée par le serveur et par l'écran** si la date ou l'émetteur
manque. L'utilisateur peut l'assumer explicitement avec les cases « sans date » et « émetteur
inconnu » : la décision est inscrite dans le `.meta.json` du document sous
`exceptions_validation` (une entrée `{champ, motif, auteur, le}` par exception) **et** tracée au
journal d'audit (`validation_exception`). Le seuil B exclut exactement ces exceptions explicites :
un oubli reste compté, un choix assumé et tracé ne l'est pas.

> La base interrogée est celle de `DB_NAME` (config + environnement). Pour la recette de test :
> `DB_NAME=gedv2_test` ; pour une instance déployée : `DB_NAME=kged_<nom>`.

### C — écrans du rail et temps

Le seuil lit la sortie du vérificateur d'écrans (R1 à R9, mesurés sur le DOM rendu après
`networkidle` + 1,5 s). Deux conditions :

1. **0 écart** R1..R9 au total ;
2. **rendu ≤ 1 500 ms** par écran, mesuré par `duree_ms` = navigation → événement `load`, sans les
   attentes de stabilisation du vérificateur. Un refus de droits (403) est une réponse normale du
   rail : ses règles sont mesurées, sa durée n'est pas comptée. Un timeout ou un statut inattendu
   rend le seuil `non_mesure`/`échec`.

Pour couvrir **tous** les écrans du rail, y compris `/archives` (permission `archivage:consulter` que
le compte `testeur@gedv2.test` n'a pas), la commande mesure avec le compte préparé par
`tests/e2e/preparer-ecrans.php` (`mesure-ecrans@gedv2.test`, rôle RBAC `administrateur`). C'est le
**défaut** depuis la passe 11 ; on peut le poser explicitement, ou choisir un autre compte :

```bash
GED_UI_COMPTE=mesure-ecrans@gedv2.test GED_UI_MOT_DE_PASSE='MotDePasse-Test-2026!' \
  php tools/recette/seuils.php --base=http://127.0.0.1:8871
```

Le temps se mesure sur une machine calme : `php -S` est mono-processus et la charge d'autres agents
fait monter la durée sans qu'aucun écran ne soit en cause. La mesure de référence sous charge reste
la couche 6 du harness (p95 lecture < 1 500 ms) ; ce seuil-ci mesure le rendu écran par écran.

### C — pourquoi une médiane, et non une navigation isolée (passe 6, 04.12.2026)

Une seule navigation ne mesure pas l'écran : elle mesure la machine. Mesuré cinq fois de suite sur le
même code, le 04.12.2026, pendant que d'autres agents faisaient tourner leurs tests :

| Écran | Cinq passes consécutives (ms) | Médiane |
|---|---|---:|
| `/permissions` | 280 · 289 · 324 · 1144 · 1999 | 324 |
| `/application` | 704 · 764 · 1045 · 1891 · 2282 | 1045 |

Le seuil juge donc la **médiane par écran sur cinq passes** (`--passes=N` pour en changer). Ce qui
n'est jamais moyenné : les écarts R1..R9 (un écart vu une seule fois reste un écart, dédoublonné pour
ne pas être compté cinq fois) et les mesures impossibles (`erreur`, statut hors 200/403). Un écran
réellement lent est lent à chaque passe et reste refusé. Le rapport fusionné publié dans
`var/recette/ecrans.json` garde `durees_ms` (les cinq mesures, vérifiables) à côté de `duree_ms`
(la médiane jugée). Oracle : `tests/php/Recette/SeuilsEcransTest.php` (12 tests) — il éprouve la
fusion dans les deux sens (pic isolé ignoré, lenteur constante refusée, écart unique conservé,
mesure impossible conservée), l'analyse des arguments (`--passes`, option inconnue, aide), le
compte de mesure RBAC par défaut, et l'exécution réelle de la commande sans navigateur.

---

### Cause mesurée du temps, puis corrigée (passes 2 et 3, 04.12.2026)

Le dépassement n'était **pas** la charge de la machine. Deux chargements de schéma yiisoft/db à chaque
requête en étaient la cause, mesurés puis supprimés :

1. **RBAC** : la première vérification de permission d'une requête construisait le schéma
   (`Droits::permissionsPourCompte()` → `MigrationDroits::managerRbac()`), soit ~0,7 s par table RBAC
   et **~2,1 s par requête** (2 129 / 2 182 / 1 995 ms sur trois processus neufs). `managerRbac()` lit
   désormais la présence des trois tables en **une** sonde `information_schema` (~13 ms) ; le refus
   nommé d'une table absente est conservé (oracle `ManagerRbacPresenceTest`).
2. **Workflows** : `/workflows` rafraîchissait le schéma à chaque requête
   (`getTableSchema($table, true)` dans `Ecran` et `Moteur`), **~2,6 s** par page. Les deux appellent
   `Workflows\Schema::tablesPresentes()`, une sonde `information_schema` (~13 ms), même refus nommé
   (oracle `SchemaPresenceTest`).

Mesure après correction, compte RBAC `mesure-ecrans@gedv2.test`, serveur `APP_ENV=test` (le cache de
schéma persistant y est volontairement désactivé) : `/a-traiter` 2 699 → 335 ms, `/tableau-de-bord`
2 356 → 372 ms, `/documents/3` 2 140 → 381 ms, `/workflows` 2 639 → 347 ms ; **16 écrans, 0 écart,
rendu max 946 ms**. Le seuil C passe. Avec le compte synthétique `testeur@gedv2.test` (permissions de
session, sans RBAC), les écrans rendaient déjà 0,4–1,1 s. Rejeu de la passe 4 du lot `v4-coherence` :
**0 écart, rendu max 991 ms** sur les mêmes 16 écrans (B : 0 document ; A : 6,9 %, inchangé).

Le vérificateur compte une **mesure impossible** (navigation en erreur, timeout) comme **un écart** :
une absence de mesure ne vaut jamais « 0 écart ».

> Seuil A : il reste `echec` au 04.12.2026 (6,9 % de validations seules publiées par le banc
> Paperless, seuil 50 %). C'est un écart **métier** de classement, pas un défaut de cette commande :
> le code de sortie reste `1`, à juste titre, tant que le classement ne progresse pas.

## Sortie JSON

```json
{
  "date": "2026-12-04T17:40:59+00:00",
  "base": "http://127.0.0.1:8871",
  "base_donnees": "gedv2_test",
  "seuils": {
    "a": {"libelle": "...", "seuil": "≥ 50 %", "mesure": "6.9 %", "statut": "echec", "detail": "...", "source": "..."},
    "b": {"libelle": "...", "seuil": "= 0", "mesure": "0 document(s)", "statut": "reussi", "detail": "...", "source": "..."},
    "c": {"libelle": "...", "seuil": "0 écart · ≤ 1500 ms", "mesure": "0 écart(s) · 1200 ms", "statut": "reussi", "detail": "...", "source": "..."}
  },
  "reussi": false
}
```

`statut` vaut `reussi`, `echec` ou `non_mesure`. `reussi` (global) n'est vrai que si les trois
seuils sont `reussi`. Le code de sortie suit ce booléen : `0` = production possible, `1` = un seuil
manque, `2` = erreur d'outil (option inconnue, écriture impossible).
