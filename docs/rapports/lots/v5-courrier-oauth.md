# Lot v5-courrier-oauth

Rapport canonique, progression, réglages Entra/Google et porte qualité :
[v5-courrier-oauth](../v5-courrier-oauth.md).

Écrans : Courrier, compte de courrier ; lien localisé vers Courrier dans Dépôt surveillé
(l'entrée du menu Application existait déjà, aucun script de maquette modifié).
Courrier/compte : 0 écart final à 1280 et 1440 px ; quatre R10 restent entre le cadre
historique et celui des pages transposées (demande à la vue d'ensemble/UI).
41 tests PHP / 212 assertions, deux parcours navigateur et PHPStan verts.
Captures locales ouvertes : `var/ui/v5-courrier-oauth/`, jamais commitées.

Correction tentative 1 : le lot injectait un second `data-testid="lien-courrier"` dans la page de
maquette Application, ce qui faisait échouer le parcours navigateur existant en strict mode. Les
scripts de maquette et l'inventaire `tools/ui/maquettes.json` sont revenus à `origin/v2` ; les deux
mutations OAuth ont reçu leur charge CSRF dans la sonde de sécurité. Preuves dans le rapport canonique.

ETAT: fini
