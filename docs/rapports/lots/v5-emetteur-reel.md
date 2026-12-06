# v5-emetteur-reel

Rapport détaillé : [v5-emetteur-reel](../v5-emetteur-reel.md).

**Livré** : lecture de l'émetteur durcie par cause (phrase de pied, destinataire/propriétaire, courriel transféré, bruit OCR, nom tronqué, banque, logo muet, juridiction/administration), annuaire du fonds `.ged/emetteurs.json` fusionné aux choix humains, mesure émetteur seule avant/après avec causes (`MesureEmetteur`, `tests/oracles/classement/mesurer-emetteur.php`), 15 oracles fictifs dont 10 rouges avant correction.

**Mesures** : PHPUnit Classement 372 tests / 1 359 assertions vert (2 sauts historiques), contrat Classeur 6 tests / 40 assertions vert, PHPStan 6 à 0 erreur. Proxy synthétique : `classement-eval` 66→67 justes sur 67, `classement-bruite` 56→57 sur 57, `classement-regression` 17/17 ; zéro faux après correction.

**Limite nommée** : `C:/ged-local/run/v5-classement-mesure/` est absent de cette machine ; la mesure sur les vrais documents et le seuil 85 % ne sont pas revendiqués. Aucune écriture sur l'instance ni reclassement appliqué.

ETAT: bloqué (matériel réel absent : C:/ged-local/run/v5-classement-mesure introuvable sur cette machine)
