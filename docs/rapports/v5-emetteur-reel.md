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

## 8. Correction du refus de porte — 06.12.2026

### Cause exacte

La porte a refusé `Ged\Tests\Apercu\ModuleTest` sur base neuve. Reproductible : `gedv2_test` supprimée, puis
`php vendor/bin/phpunit tests/php/Apercu/ModuleTest.php`.

Sur une base neuve, la table `documents` n'existe pas encore. `Ged\Apercu\Source::parIdParIndex()` interroge
l'index avec un marqueur positionnel `?` et une valeur liée `[1 => $id]`. La requête échoue (table absente),
l'exception est bien attrapée et le repli dossier fonctionne, mais **yiisoft/db fabrique le SQL brut pour
nommer l'erreur** : `AbstractQueryBuilder::replacePlaceholders()` lit `$placeholder[0]` sur une clé entière,
d'où l'avertissement PHP `Trying to access array offset on int`. `phpunit.xml` porte
`failOnWarning="true"` : 6 tests sur 7 déclenchaient cet avertissement, donc un échec de porte, sans
qu'aucune assertion ne soit fausse.

### Correctif

`src/Apercu/Source.php` : le marqueur devient **nommé** (`:id`, valeurs `[':id' => $id]`). C'est la parade
recommandée par `Ged\Socle\BaseYii::lies()` elle-même pour ce cas. Aucun test n'a été modifié, sauté,
affaibli ni supprimé ; la requête SQL et le repli dossier restent les mêmes.

### Preuves après correctif (base neuve, aucune table posée)

| Commande | Résultat |
|---|---|
| `php -r '… DROP DATABASE gedv2_test …'` puis `phpunit tests/php/Apercu/ModuleTest.php` | **7 tests / 22 assertions**, 0 avertissement, OK |
| `phpunit tests/php/Apercu` sur base neuve | **46 tests / 150 assertions**, 3 sauts historiques, OK |
| `phpunit tests/php/Classement tests/contrats/ClasseurGedContratTest.php` sur base neuve | **378 tests / 1 399 assertions**, 2 sauts historiques, OK |
| `phpstan analyse src/Apercu/Source.php` | **0 erreur** |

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

ETAT: bloque (mesure réelle non rejouable : C:/ged-local/run/v5-classement-mesure absent ; le refus PHPUnit est corrigé et toutes les suites du périmètre sont vertes sur base neuve)
