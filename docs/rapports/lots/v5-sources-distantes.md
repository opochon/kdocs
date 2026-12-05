# Lot v5-sources-distantes — rapport

Agent : DeepCode (correcteur) · Date : 05.12.2026 · Branche : `ged/v5-sources-distantes`
Secteur : `docs/secteurs/sources-distantes.md` · Documentation API : `docs/sources-distantes.md`

## 1. Ce qui est livré

1. **Interface commune** `Ged\Contrats\SourceDistante` : `lister`, `delta`, `contenu` (flux), `lien`,
   `droits`, `jetonInitial`. Trois adaptateurs l'implémentent : Microsoft Graph
   (`AdaptateurGraph`), Google Drive v3 (`AdaptateurGoogle`), kDrive Infomaniak
   (`AdaptateurKDrive`). Un quatrième fournisseur n'exigera aucune modification du synchroniseur.
2. **Indexation sans copie** : `sources_elements` (métadonnées, empreinte SHA-256, texte extrait),
   `sources_textes` (FULLTEXT MyISAM), vignette SVG bornée dans un cache LRU. Le contenu est lu en
   flux, haché, extrait, puis le fichier temporaire est supprimé dans un `finally`.
3. **Delta incrémental** : Graph `@odata.deltaLink` (jamais `nextLink`), Google
   `changes.getStartPageToken`/`changes.list` + `newStartPageToken`, kDrive `files/delta?cursor`.
   Le jeton n'est écrit qu'après traitement complet de la page ; une coupure reprend sans doublon.
   `LimiteurDebit` : `Retry-After`, backoff exponentiel avec gigue, 5 tentatives, 403/404 jamais rejoués,
   `410`/jeton refusé → reprise complète. Un verrou par source borne le parallélisme.
4. **Trois gestes** : Connecter (défaut, lecture seule), Rapatrier (quota 10 Go + 20 % de disque libre,
   refus nommé, copie locale versionnée avec `origine` dans le `.meta.json`), Envoyer en ligne
   (seule écriture, à la demande, journalisée ; refus 409 si le nom existe sans « nouvelle version »).
5. **Droits** : un élément non `lisible` n'est jamais indexé ni rendu par la recherche ; la recherche
   filtre la source du compte K-GED (administrateur excepté). « Ouvrir » pointe vers le drive.
6. **Écran Administration › Sources distantes** : sources, état, dernier delta, nombre d'éléments,
   quota de cache, journal, tâches, fiche avec aperçu et estimation « X Go à rapatrier / Y Go libres ».
   L'écran est aussi lié depuis Application et le suivi des traitements (`/taches`).
7. **Secrets** : jetons OAuth chiffrés AES-256-GCM, clé hors dépôt (`GED_SECRETS_CLE` ou fichier 0600),
   messages d'erreur nettoyés (URL, Bearer, token masqués).
8. **Tâche planifiée** : `php tools/tache.php sources-distantes` (tranche courte par source, jeton
   persistant, reprise) + section « Synchronisations de sources distantes » dans `/taches`.

## 2. Documentation officielle citée

Voir `docs/sources-distantes.md` : Graph driveItem/delta/pagination/throttling/content/permissions/webhooks/
OAuth code+PKCE/consentement administrateur ; Google files.list/fields/changes/export/quotas/backoff/OAuth ;
kDrive API v2 (files, files/delta, download, upload, OAuth). Aucun test n'appelle ces services : les
adaptateurs sont exercés sur `TransportFactice`.

## 3. Oracles et preuves

- `tests/php/SourcesDistantes/` : **36 tests, 186 assertions** (adaptateurs Graph/Google/kDrive,
  pagination opaque, delta, suppressions, 410, droits, flux, export Google Docs, multipart kDrive,
  `Retry-After`/backoff, secrets, chiffrement, indexeur 2 tranches sans doublon, élément non lisible,
  absence sans suppression, cache LRU, quota, rapatriement, envoi journalisé, recherche filtrée,
  écran, schéma idempotent, routes et PKCE).
- Oracle d'abord : les tests d'adaptateur et d'indexeur ont été écrits pour échouer sur un
  comportement absent (pagination/delta/jeton) avant d'être verts ; ils n'ont pas été affaiblis.
- Aucune suppression SQL dans `src/SourcesDistantes` (test statique) ; une disparition est `absent_le`.
- Aucun test n'appelle un vrai service : `TransportFactice` uniquement.

## 4. Écran et cadre v5

- Captures : `var/ui/sources_distantes.png`, `var/ui/sources_distantes_source_1_element_1.png`.
- Vérificateur R1–R13 : **0 écart** à 1440 px et **0 écart** à 1280 px sur `/sources-distantes`
  (après correction de la colonne « Delta » à 1280).
- Cadre commun : `layout.twig`, un seul en-tête, rail commun (R9/R10/R11), aucun style en ligne.
- Maquette de référence : `Application` (cadre et sections) ; il n'existe pas de capture
  `SourcesDistantes.png` dans `maquettes-kged`. La composition reprend le modèle SharePoint (barre de
  commandes, table, volet de détails), pas le HTML de la maquette. `tools/ui/maquettes.json` mappe
  `SourcesDistantes` → `/sources-distantes`.
- Comparaison visuelle : structure conforme (titre + phrase, un primaire, table à colonnes, volet
  fiche à droite, cache et envoi en cartes séparées) ; la capture montre une source fictive
  « OneDrive — Comptabilité » et deux pièces fictives.

## 5. Banc d'échelle — 200 000 éléments

Banc : `php tools/charge/sources-distantes.php --base=gedv2 --elements=200000 --page=2000 --pages=50`.
Doubles uniquement, base `gedv2` (dev) et dossier temporaire vidé en fin de course. Résultat versionné :
`recette/preuves/sources-distantes/charge-200k.json`.

| Mesure | Valeur |
|---|---:|
| Éléments indexés | **200 000** |
| Durée | 440,32 s (7 min 20) |
| Débit | **27 253 éléments/min** |
| Mémoire pic | **6 291 456 octets (6 Mo)** |
| Base de données (sources_*) | 69 567 488 octets (66,3 Mio) |
| Disque temporaire | **0 octet** |
| Octets par élément | **347,84 o** (métadonnées + index, hors vignette) |
| Reprise | tranche 1 : 100 000 / `en_cours` ; tranche 2 : 100 000 / `termine` ; jeton final `final` |
| Temporaires restants | **0** |

Ce passage mesure le chemin **métadonnées + reprise** (`contenu_lu=false`, `texte_indexe=false`) :
lire 200 000 contenus réels aurait dépassé le budget du banc. Le pipeline complet (flux + texte +
vignette) est mesuré ci-dessous ; il est aussi couvert par les tests unitaires.

### Pipeline complet (flux + texte + vignette)

`charge-10000.json` : 10 000 éléments, contenu lu en flux, texte indexé, vignettes activées.

| Mesure | Valeur |
|---|---:|
| Éléments indexés | **10 000** |
| Textes indexés | **10 000** |
| Durée | 91,08 s |
| Débit | **6 588 éléments/min** |
| Mémoire pic | 4 194 304 octets (4 Mo) |
| Base de données | 15 541 184 octets |
| Cache des vignettes | 5 170 000 octets (517 o/vignette) |
| Octets par élément | **2 071,12 o** (base + cache) |
| Reprise | 5 000 / `en_cours` puis 5 000 / `termine`, jeton final `final` |
| Temporaires restants | **0** |

Le cache reste très en dessous du plafond de 2 Go ; les temporaires d'extraction sont supprimés
(`fichiers_temporaires_restants = 0`).

## 6. Porte qualité

- **PHPStan** niveau 6, `src` entier : **0 erreur** (baseline inchangée, vide).
- Revue ECC : adaptateurs sans SQL, secrets jamais journalisés, erreurs nommées (pas de
  `catch (Throwable)` silencieux ; les pannes de contenu sont journalisées et n'arrêtent pas la page),
  `declare(strict_types=1)` partout, requêtes préparées.
- **PHPUnit complet** : **1 682 tests, 21 580 assertions, 0 échec, 6 sautés**, et **7 erreurs
  pré-existantes** toutes liées au moteur PDF externe (`CMD4_PYTHON` vide dans cet environnement :
  `EditeurPdfTest`, `EditionPiecesTest`, `DeplacementDroitsTest`). Aucune erreur du lot.
- Aucune ligne de code GPL copiée ; les API sont documentées, pas recopiées.

## 7. Limites assumées

- La recherche distante a son propre index ; une fusion dans `/recherche` demanderait un contrat
  commun de résultats (écrit dans les Demandes du secteur).
- Les vignettes sont des SVG de type/nom (pas de moteur d'image installé) ; le cache et l'éviction LRU
  sont réels et bornés.
- Le webhook (abonnements Graph/Drive) est documenté mais facultatif : la tâche planifiée interroge
  le delta.
- Le banc 200k mesure les métadonnées ; le pipeline complet est mesuré à 2 000 et 10 000 éléments
  pour rester dans le budget de temps, avec les mêmes composants.

## 8. Résultat final

- Source tests : 36 tests, 186 assertions, verts.
- Suite complète : 1 682 tests, 21 580 assertions, 0 échec ; 7 erreurs pré-existantes du moteur PDF
  (environnement sans `CMD4_PYTHON`), hors lot.
- PHPStan niveau 6, `src` entier : 0 erreur ; baseline inchangée.
- Écrans : R1–R13 = 0 à 1440 et 1280 ; captures `var/ui/sources_distantes*.png`.

`ETAT: fini`
