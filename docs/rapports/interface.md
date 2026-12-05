# Finition Accueil et Mon espace — 05.12.2026

Périmètre : `/tableau-de-bord` et `/favoris`. Captures ET sources Accueil et MonEspace ouvertes avant correction. R19 : PARTIE ; Widgets, PropositionDocument, Vues et EspacePerso réutilisés. Routes inchangées, correspondances déjà présentes dans `tools/ui/maquettes.json`.

| Écart du verdict | Traitement |
|---|---|
| Accueil : titre et sous-titre | Corrigé : prénom du compte, date Europe/Zurich et comptes calculés. |
| Modifier la page discret à droite, crayon | Corrigé ; activation après initialisation du module pour éviter un clic sans effet. |
| Tout voir À traiter de l’en-tête | Déplacé dans le catalogue de personnalisation ; route et identifiant conservés. |
| Quatre KPI au-dessus des widgets | Corrigé : à classer, classés cette semaine, tâches, documents du fonds. État du fonds reste disponible au catalogue. |
| À classer : badge jaune et liste type/émetteur | Corrigé : badge calculé et choix de la pièce. |
| Aperçu central, proposition/confiance, Émetteur, Valider/Passer | Corrigé : proposition commune, champ modifiable, passage sans écriture. Corriger reste en mode édition ; exceptions de classement dans un volet dépliable. |
| Mes tâches de workflow à droite | Corrigé : étapes assignées et lisibles, échéance réelle, Approuver/Refuser/Ouvrir. |
| Activité avec avatars | Corrigé : événements du compte et dates relatives. |
| Récents : vignettes, titres, dates relatives | Corrigé : représentation documentaire homogène avec barre de couleur, titres provenant des documents. |
| Favoris sur Accueil | Déplacé dans Mon espace par défaut ; ajout facultatif conservé au catalogue. |
| Accueil : deux colonnes large/étroite | Corrigé : classement/workflows puis récents/activité, sous les KPI. |
| Mon espace : titre seul et commandes | Corrigé : sous-titre retiré ; Bibliothèque/Liens partagés déplacés dans la personnalisation. |
| Favoris : lignes, poignée, icône, chemin, date, étoile | Corrigé : glissement et Alt+flèches, ordre personnel conservé sur le poste ; jeux fictifs enrichis. |
| Mes vues enregistrées et Nouvelle vue à droite | Corrigé : critère et compte calculé ; les vues de recherche conservent leur texte et destination. |
| Mes documents récents pleine largeur, sept vignettes | Corrigé : documents ouverts ou modifiés par le compte, dates relatives, adaptation mobile. |
| Tout voir et menus des widgets de Mon espace | Déplacés dans le mode Modifier la page ; actions et identifiants conservés. |

## Vérifications et porte qualité

- Oracle rouge avant correction, puis vert ; contre-épreuve du badge rouge quand son identifiant est retiré, verte après restauration. Repli des indicateurs testé rouge puis vert.
- PHPUnit ciblé : **36 tests, 109 assertions**, vert.
- Suite `tests/php/Ui` : **190 tests, 913 assertions**, vert.
- PHPStan niveau 6 : **0 erreur**, baseline inchangée.
- Captures finales sur seed complet ouvertes et comparées : quatre KPI, file/aperçu/formulaire, trois tâches et activité ; favoris/vues côte à côte et sept récents en pleine largeur. Sonde avant/après captures : cinq documents à classer et douze validés, inchangés.
- Vérificateur courant : **0 écart à 1280 et 1440 px**, pour les deux routes.
- Recette navigateur : deux passes rouges conservées dans `var/finition-navigateur*.txt`. Après correction de l’initialisation, enregistrement de la disposition et retrait du favori passent. Les parcours de contenu trouvent une file vide ou quatre récents au lieu des sept semés ; une sonde de présence des deux pièces attendues précède désormais chaque test. Le nouveau rejeu attend de nouveau le verrou commun. Aucun test retiré, aucune assertion métier affaiblie.

Revue contre php-reviewer, security-reviewer et silent-failure-hunter : requêtes paramétrées, droits, échappement Twig/DOM et CSRF conservés. Aucun SQL DELETE ajouté dans src. Exceptions de lecture modifiées nommées et tracées. Données de démonstration fictives dans le seed existant.

Audit Composer : huit avis PHPMailer préexistants, dépendances inchangées. Demande au propriétaire déjà présente dans `docs/secteurs/interface.md` (lot v5-cadre, ligne 1917). La porte qualité reste rouge tant que cette dépendance n’est pas traitée.

Dernier contrôle isolé sans base : **9 tests, 12 assertions**, vert ; PHPStan final : **0 erreur**. Les 36 tests ciblés font partie des 190 tests de la suite ; les chiffres ne s’additionnent pas.

Nettoyage : instance PHP 8887 et processus de diagnostic du lot arrêtés ; navigateurs des captures et des parcours fermés par les scripts. Préparation de démonstration nettoyée (13 documents). Git add/commit refusés : index.lock hors périmètre en écriture, aucun push. Des points intermédiaires ont été conservés par le harnais externe.

ETAT: bloque (recette navigateur non verte ; huit avis Composer préexistants ; index Git en lecture seule)
