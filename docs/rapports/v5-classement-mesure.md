# v5-classement-mesure

PROPRIETAIRE : src/Classement/, tests/php/Classement/, tests/oracles/classement/.
PARTAGE : ce rapport et journal de lot ; aucun écran modifié.
ACCEPTATION : au moins 50 % des 133 documents classés seuls avec type, émetteur et année vérifiés ; zéro erreur grossière et zéro validation sans date ou émetteur.
VERIFS : PHPUnit Classement, banc sur copie privée, PHPStan niveau 6, revue ECC.
RETOUR : réversion des seuls commits du lot ; aucune application de reclassement.

## R19

- Local : `ClasseurGed`, `Regles`, `Corrections`, `Evaluation`, `Reclassement`, `tools/mesure-classement.php`, `tools/classement/reclasser.php`.
- Git/ailleurs : les lots v5 et les jugements R2 sont présents à la base `4164300f`. Documentation fonctionnelle Paperless consultée localement (`docs/advanced_usage.md`, matching et apprentissage hors boîte de réception), aucune ligne de code copiée.
- Verdict : PARTIE. Réutiliser le classeur, les corrections et le rangement ; compléter la mesure avec une vérité partielle et des inconnus explicites. Ne jamais utiliser le mode d'application de `reclasser.php`.

## Journal en cours — 06.12.2026

- Consignes transverses, boîtes, secteur Classement, qualité et règles d'écrans lus. Boîtes hors racines autorisées en écriture : pas de modification.
- Fonds source : 133 métadonnées lisibles, 4 `valide`, 129 `a_controler`, 131 textes. Les fichiers cachés de même nom sont inaccessibles ; ils ne sont pas des documents supplémentaires.
- L'ancienne copie `C:/ged-local/mesure/fonds` ne contient que 131 documents : elle ne convient pas à cette recette.
- Les données réelles, les extraits et la vérité nominative restent exclusivement hors dépôt, dans `C:/ged-local/run/v5-classement-mesure`.
- Copie, mesure avant et après, corrections et références partielles disponibles. Vérifications finales en cours.


## Mesure sur la copie privée

| Mesure | Instance observée par Olivier | Branche avant correctifs | Après, mêmes réponses IA figées |
|---|---:|---:|---:|
| Documents | 133 | 133 | 133 |
| Classés seuls et vérifiés | 4 (constat utilisateur) | 57 | 67 |
| Taux | 3,01 % | 42,86 % | **50,38 %** |
| À contrôler | 129 | 76 | 66 |
| Erreurs grossières parmi les validations mesurées | non mesuré | 0 | 0 |
| Validés sans date ou émetteur | non mesuré | 0 | 0 |
| Validés sans référence complète | non mesuré | 0 | 0 |

La branche contient déjà des correctifs absents de l'instance : les 53 validations supplémentaires du premier rejeu ne sont pas attribuées à ce lot. Le gain propre à ce diff est de **10 documents**. Le seuil reste celui d'Olivier, 50 %, et le dénominateur reste 133, y compris les textes manquants et les vérités inconnues.

Référence indépendante des réponses du classeur : 86 pièces référencées, dont 81 complètement et 5 partiellement ; 47 sans référence sûre. Les quatre documents déjà validés ont été vérifiés contre leur texte. Les autres références reposent sur les titres, raisons sociales imprimées et libellés de dates explicites relus dans les copies. Aucun attendu n'est obtenu depuis une réponse IA ; aucun attendu de mesure n'est appris par le modèle. Les 67 validations ont toutes une référence complète.

Les données comprennent des fragments issus de découpes antérieures et quelques pièces fictives déjà présentes sur l'instance. Deux pièces n'ont aucun texte. Le cas « 10 relevés Raiffeisen de 2024 » ne correspond pas tel quel à dix en-têtes Raiffeisen dans cette copie : ne pas attribuer de banque ou d'année sur la seule description. Les relevés lisibles ont leur propre référence ; les fragments restent inconnus. Le procès-verbal MAT est daté en 2025, avec sa catégorie laissée à confirmer ; un numéro de dossier ne devient jamais une date.

Sauvegarde SQL copiée : `kged_local-20261206-1107-avant-4164300.sql`. Il s'agit d'une sauvegarde existante, pas d'un dump transactionnel contemporain du parcours du fonds. Le harnais recharge uniquement ses trois tables de mémoire dans des **tables temporaires propres à la connexion** de `gedv2_test`. Aucune connexion à la base déployée n'est ouverte. Les métadonnées du fonds figé restent la source documentaire de cette mesure. Le manifeste SHA256 est vérifié avant et après ; la transaction du classeur est en lecture seule et annulée à la fin.

- SQL SHA256 : `8508cacf1070d6869fe4e47e9414cac98da26510cf74e866c5e929890d56a4e9`.
- Vérité SHA256 : `303a439f0ddcfe3cd1d5e6ee39f2d416dd72810b471d6f3f4468cff9d2bdf2e3`.
- Preuves nominatives hors dépôt : `documents.json`, `verite.json`, `avant.json`, `apres.json`, `ia/` et `copie.json`, sous `C:/ged-local/run/v5-classement-mesure`.

## Causes corrigées

- Émetteur : une marque extraite indépendamment de l'en-tête ou du domaine peut corroborer la même marque proposée par l'IA, même sans suffixe juridique. Concordance exacte après neutralisation des seules formes juridiques ; propriétaire, destinataires et phrases de pied de page restent exclus. Aucune liste d'enseignes réelles n'est ajoutée au code.
- Date : balises Markdown autour de « du … » neutralisées ; références de dossier exclues ; date précédant son libellé lue ; libellé « Date facture » reconnu et colonne conservée jusqu'à sa valeur. Une date de commande ne remplace plus la date d'émission mieux qualifiée.
- Type : « Date du contrat » ne titre pas une facture ; un renvoi vers les CGV en ligne ne fait pas un contrat ; confirmation de réception de commande reconnue comme confirmation.
- Rangement : réutilisation de `Reclassement::cheminPrevu`, année issue de la date documentaire, puis type et émetteur. Le résultat publie `dossier_derive` ; aucune application ni déplacement n'existe dans le harnais.
- Corrections humaines, correspondances et apprentissage existants réutilisés sans modification et sans apprentissage depuis la vérité du banc.

## Reproduction

Pour créer une copie neuve hors dépôt, sans écriture dans la source :

```powershell
python tests/oracles/classement/copier-fonds.py <fonds-source> <sauvegarde.sql> <copie-privee-neuve>
```

Renseigner la référence privée `verite.json`, par identifiant de `documents.json` : `type`, `emetteur`, `date`, `source` décrivant la preuve lue ; omettre les champs douteux. Conserver les réponses IA initiales dans `ia/`. Le premier passage avec `--ia` contacte le fournisseur configuré et fige les réponses ; les rejeux sans cette option ne contactent aucun fournisseur. Aucune option d'application n'est acceptée.

```powershell
php tests/oracles/classement/mesurer-copie.php C:/ged-local/run/v5-classement-mesure C:/ged-local/run/v5-classement-mesure/rejeu.json
```

Code 0 = seuil franchi et aucune erreur grossière / validation incomplète / validation inconnue ; code 1 = seuil ou sûreté non franchi ; code 2 = mesure impossible. La vérité partielle ne compte jamais comme une réussite. Une différence de jour dans la bonne année reste visible dans les écarts, conformément au seuil grossier type/émetteur/année.

## Pièces restant à contrôler

Le tableau ne contient aucune donnée nominative. `apres.json` privé porte, document par document, proposition complète, confiance, date, dossier, référence et écarts. Les identifiants renvoient au manifeste figé, pas aux identifiants de l'index déployé.

| Pièce | Référence | Cause du contrôle |
|---|---|---|
| D001 | partielle (type, date inconnus) | Divergence de type entre IA et texte |
| D002 | partielle (type, date inconnus) | Divergence de type entre IA et texte |
| D003 | absente | Type sans indice corroborant |
| D006 | absente | Type absent de la nomenclature active |
| D007 | absente | Type absent de la nomenclature active |
| D017 | complète | IA indisponible |
| D023 | complète | Divergence de type entre IA et texte |
| D024 | complète | Divergence de type entre IA et texte |
| D025 | absente | Type sans indice corroborant |
| D027 | complète | IA indisponible |
| D033 | complète | IA indisponible |
| D036 | absente | Type sans indice corroborant |
| D037 | absente | Type sans indice corroborant |
| D038 | absente | Type sans indice corroborant |
| D039 | complète | Émetteur absent ou non corroboré |
| D044 | complète | IA indisponible |
| D049 | complète | IA indisponible |
| D052 | absente | Émetteur absent ou non corroboré |
| D053 | absente | Émetteur absent ou non corroboré |
| D054 | absente | Type sans indice corroborant |
| D057 | complète | Émetteur absent ou non corroboré |
| D058 | absente | Divergence de type entre IA et texte |
| D059 | absente | Divergence de type entre IA et texte |
| D060 | absente | IA indisponible |
| D063 | partielle (type inconnus) | Type sans indice corroborant |
| D071 | complète | IA indisponible |
| D075 | absente | Émetteur absent ou non corroboré |
| D076 | absente | Divergence de type entre IA et texte |
| D080 | absente | Divergence de type entre IA et texte |
| D081 | absente | Divergence de type entre IA et texte |
| D082 | complète | IA indisponible |
| D083 | complète | IA indisponible |
| D084 | absente | Type sans indice corroborant |
| D085 | absente | Émetteur absent ou non corroboré |
| D086 | absente | Divergence de type entre IA et texte |
| D088 | complète | Type absent de la nomenclature active |
| D102 | absente | Type sans indice corroborant |
| D103 | absente | Type sans indice corroborant |
| D104 | absente | Type sans indice corroborant |
| D105 | absente | Type sans indice corroborant |
| D106 | absente | Sous-type sans preuve propre |
| D107 | absente | Type sans indice corroborant |
| D108 | absente | Type sans indice corroborant |
| D109 | partielle (emetteur inconnus) | Émetteur absent ou non corroboré |
| D110 | absente | Sous-type sans preuve propre |
| D111 | absente | Type sans indice corroborant |
| D112 | absente | Type sans indice corroborant |
| D113 | absente | Type sans indice corroborant |
| D114 | absente | Type sans indice corroborant |
| D115 | absente | Type absent de la nomenclature active |
| D116 | absente | Type sans indice corroborant |
| D117 | absente | Type sans indice corroborant |
| D118 | absente | Type sans indice corroborant |
| D119 | absente | Émetteur absent ou non corroboré |
| D121 | absente | Type sans indice corroborant |
| D122 | absente | IA indisponible |
| D123 | absente | Date absente ou non corroborée |
| D124 | absente | Émetteur absent ou non corroboré |
| D125 | absente | Émetteur absent ou non corroboré |
| D127 | complète | Émetteur absent ou non corroboré |
| D128 | absente | Type sans indice corroborant |
| D129 | absente | Divergence de type entre IA et texte |
| D130 | absente | Émetteur absent ou non corroboré |
| D131 | absente | IA indisponible |
| D132 | absente | Type sans indice corroborant |
| D133 | partielle (emetteur inconnus) | Émetteur absent ou non corroboré |

## Porte qualité

- Oracles d'extraction montrés rouges avant chaque correction, puis 10 tests / 21 assertions verts. Cas fictifs uniquement.
- PHPUnit Classement + contrats : **358 tests / 1 392 assertions**, sans échec, avec deux oracles historiques initialement non exécutés faute d'artefacts. Artefacts ensuite retrouvés : pièces du corpus fictif généré (`var/banc/courrier-100p-pieces.json`, copie de l'artefact existant du dépôt principal) et référence privée `C:/ged-local/banc/reference.json`. Les deux oracles ont été **rejoués sans saut : 11 tests / 26 assertions**, avec les autres tests de leur fichier.
- Portabilité du détecteur de noms : `GED_REFERENCE_CLASSEMENT` permet de fournir la référence privée sans modifier `HOME`. Les assertions et le seuil zéro nom du banc restent identiques. Commande : `$env:GED_REFERENCE_CLASSEMENT='C:/ged-local/banc/reference.json'; php vendor/bin/phpunit tests/php/Classement/OracleCourrier100pTest.php tests/php/Classement/ReglesV5Test.php --display-skipped`.
- Comparateur : **8 tests / 39 assertions**, dont seuil exact, dénominateur intégral, champs inconnus, source obligatoire, faux émetteur, fausse année, date civile invalide (rouge puis vert), doublon d'identifiant. Le huitième cas a été ajouté après le passage complet ; son fichier a été rejoué vert. Aucun test n'a été affaibli.
- PHPStan niveau 6 sur `src` et sur le comparateur + harnais explicitement : **0 erreur**. `git diff --check` sans écart.
- Contre-épreuves réelles du harnais : année volontairement fausse → code 1 / une erreur grossière ; référence retirée → code 1 / une validation inconnue ; SHA de copie altéré → code 2. Entrées restaurées à l'octet après chaque contre-épreuve.
- Rejeu final après les tests : **67/133**, zéro erreur grossière, zéro validation incomplète ou inconnue ; également **zéro écart de date exacte** parmi les 67. Résultats identiques octet pour octet, SHA256 `e630677212013bc1bcbeb865522cdc1ba1c49c49097aaf7df06d6b5dc3a96833`.
- Revue ECC : vérifications de source explicite, dénominateur intégral, absence de correspondance floue dans la mesure, manifeste, sauvegarde et chemins privés ; résultats ne pouvant écraser les entrées. Aucune donnée réelle, nom d'enseigne du corpus ou secret ajouté au code produit.
- Aucun écran modifié : captures, maquettes et portes visuelles sans objet pour ce diff. Aucun serveur ni navigateur lancé.
- Le juge désigné par le secteur reste distinct de l'auteur. Ce rapport ne tient pas lieu de son verdict.
- Les processus lancés pour le lot sont terminés. Le second passage complet, devenu redondant après les rejeux ciblés, a été interrompu pendant l'attente du verrou ; les processus des autres lots n'ont pas été arrêtés.

ETAT: fini
