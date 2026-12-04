# Revue indépendante v5-cadre

Juge : agent oracle_cadre, auteur des oracles uniquement, aucune modification du produit.
Référence de départ : `646ce9cc`. Référent : demande v5-cadre et maquettes externes Entete, Rail, Main.
Grilles lues : ECC php-reviewer, security-reviewer, silent-failure-hunter.

## Vérifications rejouées

- Six premiers parcours live : 6 verts, 46,1 s (cadre, Nouveau, sélection, mémoire des vues, volets et onglets).
- Deux oracles additionnels de sélection globale : 2 rouges avant correction, « Tout le résultat filtré »
  reste coché après pageshow et après navigation vers le dossier parent.
- Rejeu après correction : ces deux oracles passent, 22,9 s.
- Parcours d'administration adapté : 1 vert, 56,7 s, assertions métier conservées.
- Parcours des vues enregistrées relocalisées dans le menu du compte : 1 vert, 33,7 s ; les vrais liens
  sont suivis, la facture apparaît et le contrat reste absent. La préparation crée maintenant l'affectation
  RBAC attendue du compte réel ; le parcours attend la fin du JSON avant ses assertions inchangées.
- Lecture des changements PHP, Twig, CSS et JavaScript : routes nouvelles protégées par la garde centrale,
  sorties Twig échappées, requête de compteur paramétrée, aucune mutation métier ajoutée.
- Vignettes : réutilisation du vrai cache serveur `.apercu`, permission de lecture sur la route ;
  génération hors requête conservée. Cinq vrais PDF fictifs et préparation de leurs miniatures présents.
- Comparaison ouverte : `var/ui/v5-apres/documents.png` et maquette `captures/Main.png`.
  La capture de racine établit le cadre et les commandes ; elle ne prouve pas les colonnes Facture ni l'aperçu.
- PHPUnit Ui 99 tests / 527 assertions et PHPStan zéro : résultats communiqués par l'implémenteur,
  non rejoués pendant la capture active sur la base partagée.

## Constats à corriger

### Élevé — sélection globale survivant au changement de contexte

`public/assets/js/documents/documents.js`, `pageshow`, `naviguer`, `nombreViseMasse` : vider le Set ne
réinitialise pas la case `data-masse-tout-resultat`. La barre de sélection devient vide mais la mutation
de masse peut toujours viser le résultat entier, y compris celui du nouveau dossier.
Correction : une seule fonction de remise à zéro du Set, de la case globale et de ses états, appelée
par Annuler, pageshow et toute navigation de dossier. Les deux oracles rouges sont dans `cadre-v5.spec.ts`.
**Corrigé et rejoué vert** : `annulerSelection()` sert aussi au remplacement de la liste.

### Élevé — parcours existants incompatibles avec les contrôles déplacés

- `tests/e2e/ecrans-reels.spec.ts:230` et `:232` attendent `menu-vue-*` dans le rail ; ces repères
  disparaissent sans être réexposés dans le menu Vues. Conserver les repères dans la nouvelle destination
  et maintenir le parcours qui prouve le filtrage effectif de la vue enregistrée.
- `tests/e2e/parite-masse.spec.ts:213` clique `menu-groupes` directement depuis l'accueil ; la nouvelle
  navigation demande d'ouvrir Personnes et groupes d'abord. Adapter ce parcours sans retirer ses assertions.
- `tests/e2e/depot-partout.spec.ts:238` attend un sélecteur de dossier via `depot-global-dossier`, qui
  désigne désormais Nouveau dossier. Le geste d'import avec arborescence doit rester accessible et testé,
  avec ses repères conservés ; distinguer création de dossier vide et import d'un dossier existant.
**Corrigé** : les vues et leurs repères sont réexposés dans le menu du compte ; le parcours de filtrage
réel est vert. Personnes et groupes mène à Groupes, parcours d'administration vert. L'import d'un dossier
conserve `depot-global-dossier` et son filechooser ; Nouveau dossier utilise son propre repère.

### Moyen — priorité persistante d'une ancienne URL d'affichage

`restaurerPresentation()` lit `affichage` dans l'URL à chaque navigation interne, avant son remplacement.
Une arrivée avec `?affichage=vignettes` impose donc Vignettes au dossier suivant malgré une préférence Liste.
Consommer l'affichage explicite au démarrage ou synchroniser l'URL lors du choix utilisateur.
**Corrigé à la relecture** : affichage explicite transmis seulement au démarrage, puis retiré de l'URL
après choix manuel. Les préférences des autres dossiers ne sont plus forcées par une ancienne URL.

### Moyen — artefacts de test et preuve visuelle finale

Les commits intermédiaires contiennent des fichiers E2E semés et des caches `.apercu` générés ; les retirer
du diff livré, en gardant le corpus de démonstration demandé. Compléter la preuve visuelle avec un dossier
Facture réellement peuplé et son volet ouvert, puis les vignettes réelles.

## Limites de la porte

L'attente du chargement complet avant mesure peut être allongée si son timeout fait explicitement échouer
le vérificateur. Cela ne prouve pas le budget utilisateur de 1,5 s. Les délais constatés des widgets sur
le serveur de test mono-processus et les avis composer préexistants doivent rester visibles au rapport.

VERDICT PRODUIT : aucun constat élevé du diff encore ouvert après corrections et rejeux ci-dessus.
VERDICT LIVRAISON : non prononcé tant que la porte complète, le nettoyage du diff et la comparaison
visuelle du dossier Facture avec vrais aperçus ne sont pas versés au rapport principal.
