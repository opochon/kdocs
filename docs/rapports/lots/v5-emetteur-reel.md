# v5-emetteur-reel

Rapport détaillé : [v5-emetteur-reel](../v5-emetteur-reel.md).

**Livré** : lecture de l'émetteur durcie par cause (phrase de pied, destinataire/propriétaire, courriel transféré, bruit OCR, nom tronqué, banque, logo muet, juridiction/administration), annuaire du fonds `.ged/emetteurs.json` fusionné aux choix humains, mesure émetteur seule avant/après avec causes (`MesureEmetteur`, `tests/oracles/classement/mesurer-emetteur.php`), 15 oracles fictifs dont 10 rouges avant correction.

**Mesures** : PHPUnit Classement 372 tests / 1 359 assertions vert (2 sauts historiques), contrat Classeur 6 tests / 40 assertions vert, PHPStan 6 à 0 erreur. Proxy synthétique : `classement-eval` 66→67 justes sur 67, `classement-bruite` 56→57 sur 57, `classement-regression` 17/17 ; zéro faux après correction.

**Limite nommée** : `C:/ged-local/run/v5-classement-mesure/` est absent de cette machine ; la mesure sur les vrais documents et le seuil 85 % ne sont pas revendiqués. Aucune écriture sur l'instance ni reclassement appliqué.

## Correction du refus de porte (06.12.2026)

Le refus `Ged\Tests\Apercu\ModuleTest` sur base neuve venait de `src/Apercu/Source.php` : la requête d'index
utilisait un marqueur positionnel `?` avec une clé entière `[1 => $id]`. Quand la table `documents` manque
(base neuve), yiisoft/db fabrique le SQL brut de l'erreur et déclenche l'avertissement PHP
`Trying to access array offset on int` ; `failOnWarning="true"` en faisait un échec, alors que l'exception
était attrapée et que le repli dossier fonctionnait. Le marqueur est devenu nommé (`:id`). **Aucun test n'a
été modifié ni affaibli.**

Preuves sur base neuve : `Apercu\ModuleTest` 7/7 (22 assertions, 0 avertissement) ; `tests/php/Apercu`
46/46 (150 assertions, 3 sauts) ; `tests/php/Classement` + contrat Classeur 378/378 (1 399 assertions,
2 sauts) ; PHPStan 0 erreur. L'outil `mesurer-emetteur.php` a été rejoué de bout en bout sur une copie
synthétique hors dépôt (avant 1/2, après 2/2, porte franchie), ce qui valide son format d'entrée.

ETAT: bloque (mesure réelle non rejouable : C:/ged-local/run/v5-classement-mesure absent ; le refus PHPUnit est corrigé et toutes les suites du périmètre sont vertes sur base neuve)
