# Reclasser une instance — commande v3

La commande relit les documents **existants** d'une instance avec les règles de classement v3
(type, émetteur, date, titre) et met à jour, si nécessaire, les métadonnées et le rangement
`année/type/émetteur`.

## Dry-run par défaut

```bash
php tools/classement/reclasser.php
```

Aucune écriture : la commande affiche, document par document, les changements prévus et le chemin
de rangement prévu. C'est la commande à lancer d'abord sur une instance.

## Application

```bash
php tools/classement/reclasser.php --appliquer
```

Écrit les métadonnées (`titre`, `type`, `emetteur`, `date`, `montant`, `étiquettes`, `classement`,
`statut`) et déplace le document dans le rangement cohérent avec le type retenu. Le fichier n'est
jamais supprimé ; le déplacement passe par `DepotFichiers::mettreAJour`, qui déplace le document,
son `.meta.json` et ses versions, tient le journal d'audit et met à jour l'index de recherche.

Sur un serveur existant (`RANGEMENT=sur_place`), l'arborescence du client fait foi et rien ne bouge
— SAUF pour une pièce que la GED avait elle-même posée sous `Emetteur_a_identifier` : ce dossier
neutre n'est pas un choix du client, et la pièce suit désormais son émetteur connu.

`--appliquer` vérifie l'opération en fin de course : mêmes fichiers, mêmes empreintes SHA-256
(hors `.meta.json` et fichiers techniques), et **zéro** pièce à émetteur connu encore sous
`Emetteur_a_identifier`. Les compteurs `fichiers_avant`, `fichiers_apres`, `empreintes_identiques`,
`deplaces` et `restants_avec_emetteur` sortent aussi en JSON. Un échec de cet oracle fait sortir en
erreur, comme une pièce illisible.

Options :

- `--json` : sortie machine (compte + détail par document).
- `--auteur=OPO` : auteur inscrit dans le journal d'audit (défaut `reclassement`).
- `--ia` : rejeu de contrôle avec le moteur local. Par défaut, AUCUNE requête réseau : seules les
  règles jouent, ce qui rend le reclassement déterministe et rejouable.
- `--aide` : rappel de l'usage.

## Garanties

- **Aucune exclusion, aucune suppression.** Tous les documents vivants sont examinés.
- Un reclassement ne RÉTROGRADE pas une pièce déjà validée (`statut = valide`) : sans IA, le
  classeur ne peut pas re-valider et la repasser en « à contrôler » n'apprendrait rien. Un état
  comptable interne (grand livre) fait exception et reste à contrôler.
- `--appliquer` publie l'oracle du fonds : nombre de fichiers avant/après, empreintes SHA-256
  identiques (hors `.meta.json` et fichiers techniques), et `restants_avec_emetteur` = 0.
- Un document dont le classement a été validé par un humain (`classement.source = humain`) est
  conservé tel quel et compté « choix humain conservé ».
- Une erreur sur une pièce (texte absent, fichier introuvable) est nommée et n'interrompt pas les
  autres documents ; le code de sortie vaut 1 s'il reste au moins une erreur.
- Le texte vient du `.meta.json` ; à défaut, il est relu du PDF par `pdftotext -layout`, le même
  lecteur que l'ingestion (`-layout` conserve la disposition physique, `-enc UTF-8` fixe l'encodage).
- Le rangement prévu en dry-run est celui que l'application écrit : le dépôt et la simulation
  partagent la même garde (`Regles::emetteurPeutNommerDossier`) — un émetteur crédible nomme son
  dossier (Credit Agricole, Leroy Merlin, Jumbo), une phrase ou un libellé de service ne le nomme
  jamais (repli `Emetteur_a_identifier`).
- **Un titre existant lisible n'est jamais remplacé par un repli générique** (« Contrat 2016-04-27 »,
  « Autre 2022-03-04 »). On ne remplace que « 005 », une référence seule, ou un nom de fichier brut
  (`scan001`, `IMG_2024`). Un nom de fichier LISIBLE est un vrai titre et reste tel quel.
- **Un émetteur existant crédible n'est jamais effacé** : raison sociale, forme juridique
  (Sàrl/SA/AG/GmbH/SNC…), nom propre ou marque. Seules les phrases (verbe, longueur, pied de page)
  peuvent être remplacées par une lecture meilleure ou effacées.
- **Un émetteur non identifié n'empêche pas le rangement** : la pièce est cherchée dans son lot
  (`origine.lot`, plusieurs pages du même fichier source) ; l'émetteur lu sur une autre pièce du lot
  s'applique. `Emetteur_a_identifier` ne reste que si le lot n'en porte aucun.
- **Un type absent de la nomenclature n'est jamais rabattu vers « Autre ».** Le type lu est conservé,
  la pièce reste à contrôler, et le rapport publie `types_a_ajouter` (console et JSON). Les types
  manquants se posent par « Poser les types », qui ajoute sans renommer ni supprimer les existants.
- Le rapport publie les compteurs `titres_conserves`, `emetteurs_conserves`, `emetteurs_par_lot` et
  `emetteur_a_identifier` ; aucun nom de document ni contenu réel n'est écrit dans le dépôt.
- **La mesure `emetteur_a_identifier` porte sur TOUTES les pièces examinées**, y compris celles dont
  les métadonnées ne changent pas, les choix humains conservés et les pièces en erreur (qui gardent
  leur chemin actuel). Une pièce déjà bien typée mais sans émetteur reste comptée sous le dossier
  neutre ; restreindre le compteur aux pièces modifiées sous-estimait le taux. Le chemin prévu est
  calculé par `Reclassement::cheminPrevu` : une phrase ou une valeur vide ne crée jamais de dossier.

## Banc d'évaluation (mesure, pas de production)

```bash
php tools/classement/evaluer.php                  # règles seules + IA simulée
php tools/classement/evaluer.php --sortie=avant    # nomme les preuves
php tools/classement/generer-corpus.php            # régénère les 69 PDF synthétiques
```

Le banc vit dans `tests/corpus/classement-eval/` (PDF synthétiques, `attendu.json`). Il mesure
l'exactitude du type, de l'émetteur, de la date et du titre, la matrice de confusion des types, le
taux de documents classés sans contrôle, le nombre d'erreurs parmi ceux-ci et leur **taux**. Une
erreur de validation seule couvre les quatre champs publiés : type, émetteur, date **et titre** ; un
titre purement numérique (« 005 ») ou réduit à sa seule référence (« NET-2026-0087 », « AP-401 »)
est donc compté comme une erreur, jamais comme un succès. Le test
`tests/php/Classement/EvaluationClassementTest.php` et la porte CLI `tools/classement/evaluer.php`
partagent la même règle (`Ged\Classement\Evaluation::porte`) et figent les cibles : type ≥ 90 %,
émetteur ≥ 85 %, date ≥ 90 %, aucun titre purement numérique, **titre exact (casse/accents
neutralisés) ≥ 90 %**, 0 erreur et 0 % d'erreur parmi les documents classés sans contrôle. Le taux de
classé sans contrôle ne doit pas descendre sous sa mesure d'avant le lot (32/65).

Le corpus garde les mises en page qui ont fait échouer la lecture sur le papier réel : facture en
colonnes dont le titre vit dans une cellule, mot coupé en fin de ligne, CGV longue sur plusieurs
pages, lettre portant à la fois l'en-tête de l'expéditeur et le bloc du destinataire. Un test
(`testLeBancCouvreLesMisesEnPageReelles`) empêche de les retirer : sans elles, le 100 % mesurerait un
corpus trop propre.
