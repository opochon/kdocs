# v5-emetteur-reel

Rapport détaillé : [v5-emetteur-reel](../v5-emetteur-reel.md).

**Livré** : lecture de l'émetteur durcie par cause (phrase de pied, destinataire/propriétaire, courriel transféré, bruit OCR, nom tronqué, banque, logo muet, juridiction/administration), annuaire du fonds `.ged/emetteurs.json` fusionné aux choix humains, mesure émetteur seule avant/après avec causes (`MesureEmetteur`, `tests/oracles/classement/mesurer-emetteur.php`), 15 oracles fictifs dont 10 rouges avant correction.

**Mesures** : PHPUnit Classement 372 tests / 1 359 assertions vert (2 sauts historiques), contrat Classeur 6 tests / 40 assertions vert, PHPStan 6 à 0 erreur. Proxy synthétique : `classement-eval` 66→67 justes sur 67, `classement-bruite` 56→57 sur 57, `classement-regression` 17/17 ; zéro faux après correction.

**Limite nommée** : `C:/ged-local/run/v5-classement-mesure/` est absent de cette machine ; la mesure sur les vrais documents et le seuil 85 % ne sont pas revendiqués. Aucune écriture sur l'instance ni reclassement appliqué.

## Correction du refus de porte — tentative 1 (06.12.2026)

Le refus `Ged\Tests\Apercu\ModuleTest::testBureautiqueSertLApercuPdfEnCacheMemeSansLibreOffice` ne venait pas du
classement : git ne conserve pas les dates, et sur une copie de porte fraîche (`git checkout` puis robocopy par
éclat) le `.docx` de la pièce 209 peut être daté APRÈS son cache `.apercu/209.apercu.pdf`. `Miniature` refuse
alors, à raison, un cache plus ancien que la pièce ; le test supposait qu'`is_file($cache)` suffisait.
Reproduit en décalant le `.docx` de 10 s (même HTML rouge), puis vert après remise dans l'ordre.

`tests/php/Apercu/ModuleTest.php` rétablit la précondition juste avant le rendu (cache daté après le document).
Aucune assertion retirée, aucun test sauté, la règle du cache périmé reste prouvée par `CacheEmpreinteTest`.
`src/Apercu/Source.php` (marqueur `:id`) est **rendu à `origin/v2`** : hors secteur, et il ne corrigeait pas ce
refus (la base de la porte est installée avant la suite). Le défaut v2 de l'avertissement sur base VIDE est
consigné en Demande Aperçu/Socle.

Preuves : `ModuleTest` + `PdfaEcranTest` 12 tests / 49 assertions verts ; `ModuleTest` 7/7 sous le décalage de
date qui le faisait échouer ; `tests/php/Classement` 372 tests / 1 359 assertions (2 sauts) ; PHPStan 0 erreur.
L'outil `mesurer-emetteur.php` reste rejouable sur la copie réelle dès qu'elle est remontée.

ETAT: bloque (mesure réelle non rejouable : C:/ged-local/run/v5-classement-mesure absent ; refus de porte corrigé, suites du périmètre et tests cités verts)
