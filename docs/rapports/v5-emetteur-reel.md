# v5-emetteur-reel — identifier l'émetteur sur les vrais documents

PROPRIÉTAIRE : `src/Classement/`, `tests/php/Classement/`, `tests/oracles/classement/`.
PARTAGE : ce rapport, le journal de secteur et le rapport de lot ; aucun écran modifié.
ACCEPTATION : au moins 85 % d'émetteurs justes sur les documents à référence, zéro émetteur faux proposé avec une confiance supérieure au seuil de classement automatique, tableau avant / après document par document.
VÉRIFS : PHPUnit Classement + contrat Classeur, PHPStan niveau 6, proxy synthétique avant / après, revue ECC.
RETOUR : réversion des seuls commits du lot ; aucune application de reclassement.

## 1. Matériel réel — constat bloquant

Le matériel annoncé est absent de cette machine : `C:/ged-local/run/v5-classement-mesure/` n'existe pas. La recherche a porté sur `C:`, `H:`, `I:`, la corbeille, WSL et les autres copies connues (`C:\ged\GEDv2`, `C:\ged\juge`, `C:\gedv2-opo`) ; aucun `documents.json`, `verite.json`, `avant.json` ou `apres.json` de ce lot n'a été trouvé. Le dossier `C:/ged-local/` lui-même est absent.

Conséquence : **la mesure sur les vrais documents et le seuil de 85 % ne sont pas revendiqués ici**. Aucune donnée réelle n'a été inventée ni reconstituée depuis un titre. Aucune écriture n'a été faite sur `k-ged.localhost` ni sur son fonds ; aucune option d'application de la reclassification n'a été utilisée.

L'outil de mesure est livré et prêt à rejouer la copie privée dès qu'elle est remontée :

```powershell
php tests/oracles/classement/mesurer-emetteur.php C:/ged-local/run/v5-classement-mesure C:/ged-local/run/v5-classement-mesure/emetteur.json --seuil=0.85
```

Il lit `verite.json`, `documents.json` et les résultats `avant.json` / `apres.json` de `mesurer-copie.php`, n'ouvre aucune base, n'écrit que le JSON de sortie et affiche le tableau des pièces avec les titres seulement.

## 2. Mesure émetteur seule — ce que fait l'outil

`Ged\Classement\MesureEmetteur` compare, pour chaque document à référence, l'émetteur proposé à l'émetteur attendu :

- dénominateur = documents dont la référence porte un émetteur sûr ;
- justes / faux / vides, taux ;
- faux émetteurs dont la proposition est `valide` avec une confiance ≥ seuil (porte à zéro) ;
- causes nommées : `phrase_pied_de_page`, `destinataire_proprietaire`, `banque_non_reconnue`, `logo_sans_texte`, `tribunal_avocat_administration`, `courriel_transfere`, `forme_juridique`, `emetteur_vide`, `autre`.

## 3. Causes corrigées, de la plus fréquente à la plus rare

| Cause | Correction | Oracle fictif | Avant | Après |
|---|---|---|---|---|
| Phrase de pied de page | `ligneRessemblePhrase()` juge la LIGNE avant d'extraire un nom : pronoms, verbes de formule, formules commerciales, plus de 6 mots sauf raison sociale/administration, ponctuation de phrase. Les mentions légales structurées (capital, siège, CHE/IDE, TVA) restent une preuve. | 5 phrases de pied contenant une forme juridique | `Modele Fictif SA` / `Assurances du Rivage SA` | vide |
| Destinataire / propriétaire | `lireDestinataires($texte, $proprietaire)` : identités du propriétaire séparées par `;`, bloc de civilité borné (l'émetteur collé après l'adresse n'est plus avalé), dernier bloc avant le corps, et `ClasseurGed` compose `GED_ORGANISATION` + `GED_NOM` + domaine de `GED_MAIL_EXPEDITEUR`. | courrier avec `Monsieur …` puis en-tête émetteur ; courrier dont le premier bloc est le propriétaire | `null` ou mauvais bloc | `ASSURANCES DU RIVAGE SA` |
| Destinataire collé avant l'émetteur | Un second bloc suivi d'un marqueur de pièce (`COMMUNICATION`, `FACTURE`…) est l'émetteur ; le premier bloc est alors le destinataire. | `Atelier du Foyer Synthetique SA` puis `ASSURANCES DU RIVAGE AG` | `Atelier du Foyer Synthetique SA` | `ASSURANCES DU RIVAGE AG` |
| Courriel transféré | En-têtes `De :`, `From :`, `Expéditeur :` lus même sans le préfixe « Courriel » ; en message transféré, le dernier `De :` est l'expéditeur d'origine. Repli sur le domaine affichable (`alpina-energie` → `Alpina Energie`), jamais un domaine brut. | `Fwd: … De : facturation@alpina-energie.invalid` | vide | `Alpina Energie` |
| Bruit OCR sur un émetteur déjà connu | `scoreFlouConnu()` : mêmes mots significatifs, une seule substitution au total, jamais sur un mot court ou un nom d'un seul mot. Le registre du fonds (`.ged/emetteurs.json`, `Ged\Socle\Emetteurs`) est fusionné avec les choix humains. | `ALPINA ENERG1E AG` avec `Alpina Energie SA` dans l'annuaire | vide | `Alpina Energie SA` |
| Banque non reconnue | Les banques sans forme juridique (`RAIFFEISEN`, `BCV`, `UBS`, `POSTFINANCE`) restent lues ; un nom long d'autorité (`Service des automobiles et de la navigation`) n'est plus pris pour une phrase. | relevés bancaires fictifs | lecture déjà bonne, verrouillée par oracle | inchangé |
| Logo sans texte | Aucun nom inventé depuis une image muette : le texte vide reste vide. | `<!-- image de logo sans texte -->` + facture | vide | vide |
| Tribunal / avocat / administration | Les juridictions, études et administrations restent éligibles sans forme juridique ; le filtre de phrase ne les efface plus. | `TRIBUNAL CIVIL DE MODELEVILLE`, `ETUDE DU RIVAGE`, `ADMINISTRATION CANTONALE` | lecture déjà bonne, verrouillée par oracle | inchangé |
| Nom tronqué par OCR | Un mot du NOM en capitales (`ATELIER DU PARC FICTIF GmbH`) n'est plus coupé comme une localité : la coupe exige un marqueur d'adresse voisin. | facture fictive `ATELIER DU PARC FICTIF GmbH` | `ATELIER DU` | `ATELIER DU PARC FICTIF GmbH` |

## 4. Tableau avant / après des pièces fictives (titres seulement)

Aucune donnée réelle, aucun nom de client. Ces pièces reproduisent chacune une cause constatée.

| Pièce (titre fictif) | Avant | Après | Cause |
|---|---|---|---|
| Facture + « Votre equipe Modele Fictif SA vous remercie » | `Modele Fictif SA` | vide | phrase de pied |
| Facture + « Merci de votre confiance dit votre equipe Modele Fictif SA » | `Modele Fictif SA` | vide | phrase de pied |
| Facture + « Modele Fictif SA votre partenaire de confiance » | `Modele Fictif SA` | vide | phrase de pied |
| Facture + « Modele Fictif SA, votre service clientele a votre ecoute » | `Modele Fictif SA` | vide | phrase de pied |
| Facture + « Assurances du Rivage SA vous informe de la mise a jour… » | `Assurances du Rivage SA` | vide | phrase de pied |
| Courrier avec civilité puis en-tête émetteur | vide | `ASSURANCES DU RIVAGE SA` | destinataire |
| Courrier avec destinataire collé avant l'émetteur | `Atelier du Foyer Synthetique SA` | `ASSURANCES DU RIVAGE AG` | destinataire |
| Courriel transféré d'un fournisseur | vide | `Alpina Energie` | courriel transféré |
| Facture `ALPINA ENERG1E AG` avec annuaire | vide | `Alpina Energie SA` | bruit OCR |
| Facture `ATELIER DU PARC FICTIF GmbH` | `ATELIER DU` | `ATELIER DU PARC FICTIF GmbH` | nom tronqué |

## 5. Mesure proxy synthétique — avant / après (à ne pas confondre avec la copie réelle)

Les corpus du dépôt sont synthétiques. Ils mesurent la lecture de l'émetteur seule, sans IA et sans base, avec l'ancien code (`HEAD`) puis le nouveau. Ils ne remplacent pas les 133 documents d'Olivier et ne prouvent pas le seuil réel.

| Corpus synthétique | Référencés | Avant justes | Avant faux | Après justes | Après faux | Avant | Après |
|---|---:|---:|---:|---:|---:|---:|---:|
| `classement-eval` | 67 | 66 | 1 | 67 | 0 | 98,51 % | 100 % |
| `classement-bruite` | 57 | 56 | 1 | 57 | 0 | 98,25 % | 100 % |
| `classement-regression` | 17 | 17 | 0 | 17 | 0 | 100 % | 100 % |

Les pièces sans référence sûre restent hors dénominateur : sur `classement-bruite` (8 pièces) et `classement-regression` (3 pièces), le nouveau code ne propose aucun émetteur faux (0 / 11).

## 6. Porte qualité

- Oracles d'abord : `EmetteurReelTest` a été écrit rouge (10 échecs sur les 14 cas), puis vert après corrections. Aucun test existant n'a été affaibli ; deux tests historiques ont seulement servi de garde-fous (bloc destinataire, mention légale).
- `php -d xdebug.mode=off vendor/bin/phpunit tests/php/Classement` : **372 tests, 1 359 assertions, 0 échec**, 2 sauts historiques (pièces `courrier-100p` et banc privé absents de ce poste).
- `php vendor/bin/phpunit tests/contrats/ClasseurGedContratTest.php` : **6 tests, 40 assertions, vert**.
- `php vendor/bin/phpstan analyse src/Classement tests/php/Classement/... --memory-limit=1G` : **0 erreur**.
- `git diff --check` : aucun écart.
- Revue ECC : pas de SQL, pas de secret, `declare(strict_types=1)` partout ; le seul `catch (Throwable)` ajouté (registre des émetteurs indisponible) trace l'erreur par `error_log` et laisse la proposition continuer. Le script de mesure refuse une copie dans le dépôt, vérifie ses entrées et sort en code 2 avec un message nommé.

## 7. Demandes hors secteur

- **Vue d'ensemble / Socle** : documenter dans `.env.example` la composition du propriétaire (`GED_ORGANISATION`, `GED_NOM`, `GED_MAIL_EXPEDITEUR`) et l'usage du registre `.ged/emetteurs.json` par le classement. Le code lit déjà ces clés sans les créer.
- **Pilote / juge** : remonter `C:/ged-local/run/v5-classement-mesure/` sur la machine de rejeu, puis lancer la commande du §1. Sans cette copie, le seuil réel reste non mesuré.
- **Aperçu / Socle** : `Ged\Apercu\Source::parIdParIndex()` lie un `?` positionnel avec `[1 => $id]` ; sur une base créée VIDE (sans table `documents`), yiisoft/db fabrique le SQL brut de l'erreur et lit `$placeholder[0]` sur une clé entière, d'où l'avertissement `Trying to access array offset on int` que `failOnWarning` transforme en échec. La parade (marqueur nommé `:id`) a été essayée puis retirée ici : elle appartient au secteur Aperçu. La base de la porte étant installée avant la suite, ce défaut ne bloque pas la porte.

## 8. Correction du refus de porte — tentative 1 (06.12.2026, correcteur)

### Ce que la porte a réellement vu

`Ged\Tests\Apercu\ModuleTest::testBureautiqueSertLApercuPdfEnCacheMemeSansLibreOffice` sur une copie de porte
fraîche : la pièce 209 était bien résolue, mais la page rendait `data-categorie="bureautique"` et
« aperçu indisponible : LibreOffice absent », alors que `.apercu/209.apercu.pdf` est versionné et présent.

### Cause exacte (reproduite)

git ne conserve pas les dates. Sur un checkout frais — la porte fait `git checkout` puis robocopy par éclat —
`209-attestation-travail.docx` peut être écrit APRÈS `.apercu/209.apercu.pdf`, parfois d'une seconde.
`Miniature::cheminsApercuPdf()` refuse alors, à raison, l'ancienne clé de cache plus ancienne que la pièce
(règle prouvée par `CacheEmpreinteTest`) ; le test, lui, supposait qu'`is_file($cache)` suffisait.

Reproduction : `.docx` daté de maintenant + 10 s, puis le test seul → même HTML, même assertion rouge
(`contains "data-categorie=\"pdf\""`). Dates remises dans l'ordre (cache après document) → vert. Les quatre
autres tests de `ModuleTest` (pièce 204) n'étaient pas concernés.

La piste du premier correctif — marqueur positionnel `?` lié `[1 => $id]`, avertissement yiisoft quand la
table `documents` n'existe pas — est un défaut réel de la branche v2, mais il n'est **pas** la cause du refus :
la base de la porte est installée par `base-test-neuve.php` AVANT la suite, donc `documents` existe. Ce
correctif touchait `src/Apercu/Source.php`, hors secteur Classement : il est **rendu à `origin/v2`**, et le
défaut est consigné en Demande au secteur Aperçu.

### Correctif retenu

`tests/php/Apercu/ModuleTest.php` : la précondition du scénario est rétablie juste avant le rendu — si le cache
versionné est plus ancien que le document, il est daté APRÈS lui. Aucune assertion retirée, aucun test sauté,
aucune règle produit changée ; le refus d'un cache périmé reste prouvé par `CacheEmpreinteTest`.

### Preuves après correctif

| Commande | Résultat |
|---|---|
| `phpunit tests/php/Apercu/ModuleTest.php tests/php/Ui/PdfaEcranTest.php` | **12 tests / 49 assertions**, OK |
| `ModuleTest` avec le `.docx` daté après le cache (conditions du refus) | **7 tests / 22 assertions**, OK (rouge avant correctif) |
| `phpunit tests/php/Classement` | **372 tests / 1 359 assertions**, 2 sauts historiques, OK |
| `phpstan analyse` (worktree entier) | **0 erreur** |

### Outil de mesure rejoué de bout en bout

La copie réelle reste absente, mais l'outil a été rejoué sur une copie **entièrement fictive** (deux pièces,
hors dépôt) pour vérifier le format de `documents.json`, `verite.json`, `avant.json` et `apres.json` :

```
avant : 1/2 justes (50 %), 1 faux, 0 vide, faux au seuil : 0
apres : 2/2 justes (100 %), 0 faux, 0 vide, faux au seuil : 0
EXIT:0
```

La cause « phrase de pied de page » y est bien classée en avant et le tableau document par document est
produit. Le seuil de 85 % sur les 133 vrais documents n'est toujours **pas** mesuré sur ce poste.

## Tentative 2 — refus de porte `Ged\Tests\Ui\MaquetteZeroFacticeTest`

### Le défaut n'est pas dans le lot (preuve)

Reproduit **seul** sur base neuve (`DROP DATABASE gedv2_test`, bootstrap qui la recrée vide) :

```
Fiche : valeur figée du gabarit rendue comme une donnée réelle : « 2026 › Contrat »
phpunit --filter MaquetteZeroFacticeTest::testAucuneValeurFigeeDesGabaritsNeResteAffichee
```

Reproduit **à l'identique sur `origin/v2`** (worktree détaché `544adaa2`, mêmes fichiers `src`), donc
antérieur au lot. La cause n'est ni `ClasseurGed` ni `Regles` : c'est le fil d'Ariane de la fiche
transposée, qui porte en dur `Documents › 2026 › Contrat` ; sur un document réel dont le dossier est
`2026/Contrat`, les niveaux réels sont identiques au texte figé et l'oracle ne peut pas les distinguer
(la fiche réelle voyageait jusqu'ici par `_meta` côté script seulement, pas dans le rendu serveur).

### Correctif (Ui, hors périmètre Classement, requis par la porte)

- `src/Ui/Maquette/Ecran.php` : `appliquerFiche()` lit `_meta['dossier_lisible']` (hors contrat de clés)
  et `appliquerFilAriane()` reconstruit les niveaux du fil d'Ariane depuis le dossier réel ; sans dossier
  réel, `—` — jamais `2026 › Contrat`. Les liens (`href`, `data-testid`, `style`) ne sont pas touchés.
- `src/Ui/Ecrans.php` : la bascule de la fiche pose `$valeurs['_meta'] = $meta` (même précédent que le
  volet Personnes), pour que le rendu serveur porte le dossier réel avant tout script.
- `tests/php/Ui/FicheFilArianeTest.php` : trois oracles (dossier réel `2026/Autre`, dossier absent,
  route `/documents/{id}`) — rouge avant le correctif, vert après.

### Preuves après correctif

| Commande | Résultat |
|---|---|
| `phpunit --filter MaquetteZeroFacticeTest` | **8 tests / 1 962 assertions**, OK (rouge avant) |
| `phpunit tests/php/Ui` | **297 tests / 4 218 assertions**, OK |
| `phpunit tests/php/Classement tests/php/Apercu/ModuleTest.php tests/php/Explorateur/ArbreCompletTest.php` | **383 tests / 1 426 assertions**, 2 sauts, OK |
| `phpunit tests/php/EcransTest.php tests/php/Explorateur tests/php/Apercu tests/php/Ingestion` | **229 tests / 1 273 assertions**, 3 sauts, OK |
| `phpstan analyse` (fichiers touchés) | **0 erreur** |

ETAT: bloque (mesure réelle non rejouable : C:/ged-local/run/v5-classement-mesure absent ; refus PHPUnit de la tentative 2 corrigé et toutes les suites du périmètre sont vertes sur base neuve)
