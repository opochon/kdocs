# Liste et grille de documents

Modules : `ui/colonnes.js`, `ui/preferences.js` et consommateur `documents/documents.js`.
`COLONNES_PAR_TYPE` décrit des profils `{cle, libelle, alignement?}`. `configurerColonnes(table, schema)`
réordonne les cellules `data-colonne`, masque les colonnes hors profil, conserve cases et menus techniques.
Facture : Émetteur, N° · titre, Date, Montant CHF aligné à droite, Statut. Le numéro peut être inclus
au titre ; aucune valeur absente n'est inventée. Les écrans suivants fournissent leur propre profil.
Documents accepte `data-type-dossier` explicite ; à défaut, un dossier homogène de factures utilise Facture.
Colonnes choisies : clé `ged-colonnes:<compte>:documents:<type>`. Les autres listes gardent leur clé historique.
La bascule Liste/Vignettes et la taille S/M/L utilisent `preferences('dossier:'+chemin)` : compte ET dossier.
Les trois tailles conservent de vraies images, de dimensions croissantes. Pas de sélection persistée.
Oracles : cadre-v5, profils réels et mémoire entre deux dossiers et deux utilisateurs.
