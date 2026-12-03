# Coque Bootstrap — continuation du 03.12.2026

PROPRIETAIRE: templates/, public/assets/, src/Ui/, tests/e2e/, tools/ui/ (mission explicite).
PARTAGE: docs/rapports/lots/coque-ktime.md, docs/secteurs/interface.md.
ACCEPTATION: tous les ecrans, quatre captures apres examinees par ecran, zero infraction R1–R8, aucune regression fonctionnelle ; juge independant.
VERIFS: bootstrapiser.php --verifier, tools/ui/regles.mjs, PHPUnit, PHPStan, e2e, revue ECC.
RETOUR: revert par le pilote des changements du lot ; aucune mutation documentaire par les controles visuels.

## Reprise et R19

R19 : PARTIE. Bootstrap 5.3.9 et son pont sont deja poses par le pilote ; pas de nouvelle installation ni de reprise du premier habillage. Le rapport anterieur est absent de ce checkout apres le rebase : historique lu dans C:/ged-local/run/coque/reference-passe1/docs/rapports/lots/coque-ktime.md et coque-ktime-tour3.md. Cette reference concerne l'ancienne interface, pas une validation Bootstrap.

Aucune commande Git executee, conformement a la decision explicite du pilote (commits par le pilote toutes les 30 minutes et a la fin). Les captures restent hors depot. PowerShell ne peut pas traverser le parent F:/DATA/DEVELOPPEMENT ; les acces absolus aux fichiers fonctionnent, Node peut choisir directement le cwd. Ne pas retenter les permissions .git.

## Travail de cette continuation

- Connexion de controle au vhost Wamp demande : reussie ; /metadonnees HTTP 200.
- Capture rouge examinee : metadonnees-rouge-bootstrap.png. Formulaires tronques dans les quatre panneaux, boutons texte et champs dans les lignes, aides et titres disparates.
- Ajout du controleur DOM tools/ui/regles.mjs : mesure R1–R8 sans modifier le DOM, quatre combinaisons taille/theme, sortie JSON et code non nul en cas d'infraction. La capture apres n'est produite que si la mesure est verte. Contre-epreuves et integration e2e terminees (voir bilan final).

## Mesures intermediaires

- Historique consulte par lecture du journal HEAD, sans commande Git : ca139ba (socle Bootstrap), ff78489 (point pilote 11:48), 11ce03a (point pilote 12:48). Aucune action sur Git par cet agent.
- Metadonnees : 51 infractions initiales a 1920 clair ; zero dans les quatre dimensions/themes et dans les onglets Listes/Etiquettes apres reprise. Actions des types, valeurs et etiquettes en offcanvas ; controles et tables dans templates/composants ; champs bornes ; aucun style en ligne. Captures apres produites, seconde serie en cours apres resserrement de la grille.
- A traiter : liste en table, selection par icone (donnees POST hors des lignes), trois cartes de bilan, apercu et fiche avec pied fixe. La sonde a revele un debordement interne de 5 700 px, corrige par un cadre flex borne ; root scrollHeight = clientHeight = 716 px a 1366x768. Deux summary de visionneuse etaient a 38 px, alignes sur 30 px. Zero infraction dans les quatre vues ; apercu rendu avant capture, pas une capture de chargement.
- Contre-epreuves R1–R8 : 8 passed (2.1s), fichier contre-epreuves-regles.log hors depot. Le mutant R6 initial ne debordait pas reellement : remplace par un champ effectivement pleine largeur ; attendu conserve.
- Garde-fou source tools/ui/garde.mjs : quatre contre-epreuves vertes (style, primitive, classe inconnue, selecteur d'ecran). Les deux gabarits repris passent le garde-fou local. Garde-fou complet encore rouge sur les ecrans restants ; branche dans tests/e2e/regles-bootstrap.spec.ts.
- Retrait de 24 regles CSS anciennes inutilisees ou parties de selecteurs de A traiter ; aucun selecteur d'ecran ajoute.

## Ecrans — 76 captures finales examinees

Les chemins sont C:/ged-local/run/coque/<ecran>-apres-<taille>-<theme>.png. Chaque serie vise 1920x1080 et 1366x768, clair et sombre. Les nombres ci-dessous sont issus des fichiers de captures et des JSON du controleur ; ils ne remplacent pas l'examen visuel ni la recette fonctionnelle.

| Ecran | Captures | Infractions DOM mesurees |
|---|---:|---:|
| metadonnees | 4/4 | 0 |
| a-traiter | 4/4 | 0 |
| bibliotheque | 4/4 | 0 |
| document | 4/4 | 0 |
| tableau-de-bord | 4/4 | 0 |
| recherche | 4/4 | 0 |
| reglages | 4/4 | 0 |
| espace-perso | 4/4 | 0 |
| liens-partages | 4/4 | 0 |
| workflows | 4/4 | 0 |
| comptes | 4/4 | 0 |
| groupes | 4/4 | 0 |
| roles | 4/4 | 0 |
| permissions | 4/4 | 0 |
| journaux | 4/4 | 0 |
| depot-fichier | 4/4 | 0 |
| corbeille | 4/4 | 0 |
| application | 4/4 | 0 |
| connexion | 4/4 | 0 |

- Coque : navbar et nav-pills ; rail scrollable sur ordinateur, offcanvas sous 992 px. Ouverture/fermeture testee a 900 px, retour du rail a 1366 px : vert.
- Bibliotheque : liste pleine largeur et detail offcanvas apres selection explicite. Selection de lignes hors des cellules, barre de masse conservee, arbre imbrique lisible avec noms complets au survol. Le petit booleen de rendu est dans src/Ui/Ecrans.php, sans changement du Socle.
- Fiche : titre, nom, check-out, archivage, PDF/A et tous les onglets conserves dans le panneau droit ; la nouvelle version est un offcanvas. Les conditions d'origine de scellement et de nouvelle version sont conservees autour des formulaires deplaces.
- Recherche : filtres a gauche, tableau avec extraits et similaires, vue en offcanvas. Recherche active reelle et ouverture de la vue : zero infraction.
- Application : cinq onglets (Ingestion, Stockage, IA, Connecteurs, Referentiels), toutes les actions de reprise et de configuration conservees. Deux ancres mortes (s-5 et s-6) sont remplacees par les routes Comptes et Metadonnees, avec leurs data-testid.
- Administration et espace : Comptes, Groupes, Roles, Permissions, favoris, recents et liens partages en tableaux Bootstrap. Etats et actions POST conserves.
- Connexion et refus : composants Bootstrap et meme initialisation clair/sombre que la coque.
- Les variantes ouvertes (detail, selection, recherche active, vue, sept onglets de fiche, nouvelle version, type) sont exercees sans soumettre de POST. Une collision avec le compteur historique data-selection a ete corrigee : le nouveau comportement utilise data-ged-selection. Une fausse mesure du champ fichier de taille nulle a ete corrigee par le critere de visibilite (surface et opacite).
- Garde-fou global : encore rouge sur 15 gabarits secondaires et droits-dossier, ainsi que le CSS ancien. Ces gabarits entrent dans la fin de ce lot pour que la porte puisse rester globale. Aucun ETAT fini a ce stade.

## Porte qualite

PHPUnit : amorce bloquee sur le verrou global gedv2_test.lock (sonde LOCK_EX|LOCK_NB = VERROU_OCCUPE) ; arret de notre attente apres 180 s, aucun verrou contourne ni autre processus arrete. PHPStan : Phar::loadPhar sur F: ne revient pas en 10 s ; le meme PHAR copie temporairement sur C: annonce bien sa version et l'analyse progresse. Rejeu normal arrete apres 300 s sans verdict (log : phpstan-bootstrap-local.log) ; aucune erreur assimilee a un vert. La copie temporaire doit etre retiree apres le diagnostic. Les echecs PDF/A connus et InstallateurTest sont toleres selon decision du pilote ; aucune nouvelle regression admise. Aucun test metier ni seuil existant affaibli.


### Fin du tour 2 — controles en cours

- Garde-fou source global : VERT ; quatre contre-epreuves vertes, dont un selecteur CSS invente (liste blanche de coque). Les 15 gabarits secondaires, droits-dossier et le designer emploient les composants. ged.css reduit aux jetons et a la coque ; widgets generiques fonctionnels dans le pont Bootstrap.
- Bootstrapiser --verifier : code 0. Parse Twig : 55 gabarits, oracle echappement/radio/attributs : vert. Tests R1–R8 : 8/8 passes.
- PHPStan final : code 0, [OK] No errors (phpstan-final.log et phpstan-final-code.json, hors depot). Le verrou PHPUnit reste occupe lors de la nouvelle sonde.
- Parcours de detail, selection de masse, recherche active, sauvegarde de vue ouverte, sept onglets de fiche, nouvelle version et metadonnees : zero infraction ; aucune soumission metier sur la base deployee.
- Bootstrap Icons 1.13.1 : sprite SVG local, licence MIT conservee ; provenance/integrite npm documentees dans vendor.
- Regeneration des 76 captures apres nettoyage CSS ; revue visuelle finale en cours.


## Bilan final de ce tour

Les 19 ecrans du tableau ont leurs quatre captures apres, examinees en 19 planches comparatives (clair/sombre et deux tailles). Aucun fichier de capture n'est dans le depot. Les dimensions PNG et empreintes SHA-256 sont dans C:/ged-local/run/coque/revue-finale.json. Le manifeste DOM consolide est C:/ged-local/run/coque/regles-tous.json : 76 mesures, zero infraction ; les onglets de chaque ecran sont controles aussi.

Retouches issues de la revue visuelle : onglets de fiche en retour a la ligne pour rester tous visibles a 1366 px ; libelle Corriger maintenu dans le pied A traiter. Les huit captures concernees ont ete regenerees, recontrolees et reexaminees. Les cartes, champs bornes, en-tetes et boutons sont coherents dans les deux themes ; les listes longues defilent dans leur carte. Les etats vides de favoris, partages, permissions et corbeille correspondent au fonds present au moment du controle. Leur recette avec mutations doit etre rejouee sur gedv2_test.

Designer : ajout d'un etat temporaire, annulation puis confirmation de son retrait, zoom et ajustement testes dans le navigateur ; aucun POST, aucune sauvegarde de circuit. Zero erreur JavaScript et zero infraction DOM. La premiere sonde cliquait pendant la transition Bootstrap : l'oracle attend desormais la fin d'ouverture de la modale avant le clic. Palette non retractable verticalement (boutons de meme hauteur), aide du canevas en tooltip. Capture complementaire workflows-editeur-apres-1366x768-clair.png examinee.

### Porte qualite — verdicts disponibles

- Bootstrapiser --verifier : code 0. Garde-fou global : code 0 (ecrans, connexion, securite, layout et erreur). Quatre contre-epreuves source : vert ; CSS de coque en liste blanche, un selecteur invente rend la porte rouge.
- Playwright : huit contre-epreuves R1–R8 repassees, 8/8 (2,4 s au dernier rejeu). Le controle produit sur Wamp et les parcours sans ecriture sont verts. La suite fonctionnelle complete e2e n'est PAS declaree verte. Les tests de selection et permissions ont ete adaptes aux icones/offcanvas, en conservant les assertions metier ; assertions checked ajoutees apres selection.
- Twig : 55 gabarits parses ; oracle echappement, attributs conditionnels, radio et boutons actifs : vert. Syntaxe JavaScript des trois fichiers produit et trois outils : vert.
- PHPStan niveau configure : analyse complete code 0, [OK] No errors, phpstan-final.log et phpstan-final-code.json hors depot. Copie temporaire du PHAR retiree.
- Composer audit --locked --no-plugins --no-scripts : code 0, aucun avis ni paquet abandonne. Execute sur copies identiques de composer.json/lock sur C: car Composer ne peut pas traverser le parent F: ; aucune installation ni modification de dependance PHP. PHAR temporaire telecharge depuis getcomposer.org, SHA-256 verifie puis retire. Log composer-audit-final.json hors depot (avertissement cache non inscriptible, audit execute sans cache).
- Revue selon php-reviewer, security-reviewer, silent-failure-hunter : aucun constat critique/eleve introduit trouve. Le seul changement PHP produit est le booleen d'ouverture explicite du panneau Bibliotheque ; pas de nouvelle requete SQL ni droit ni connexion. Attributs et libelles restent echappes par Twig ; formulaires, CSRF, actions et conditions de scellement conserves. Pas de nouveau raw ou catch avalant une erreur. Valeur de couleur strictement #RRGGBB ; choix de texte noir/blanc par contraste. Le controleur echoue explicitement en cas HTTP/session/apercu absent, sans capture verte de substitution. Cette autorevue ne remplace pas le juge independant.
- PHPUnit : toujours bloque AVANT execution sur gedv2_test.lock ; derniere sonde LOCK_EX|LOCK_NB : OCCUPE. Le verrou n'a ete ni contourne ni supprime, aucun processus tiers arrete. Aucun verdict PHPUnit complet, ni comparaison des echecs avec origin/v2, ne peut etre affirme. Les 14 echecs PDF/A et InstallateurTest restent toleres selon la decision du pilote, mais cela ne prouve pas l'absence d'un nouvel echec. La suite e2e complete exige aussi le fonds de test partage.

### Livraison au pilote

Aucune commande Git executee et aucun push. Fichiers prepares pour les commits ui: ... (OPO) du pilote, selon sa decision explicite ; aucun commit effectue par l'agent. Tous les ecrans du tableau disposent de leurs preuves visuelles finales. A rejouer des liberation du verrou : PHPUnit et suite fonctionnelle e2e sur gedv2_test, puis jugement independant. La cloture complete du lot reste conditionnee a ces verdicts ; il ne reste pas de capture manquante parmi les 19 ecrans demandes.

ETAT: bloque (verrou gedv2_test.lock : PHPUnit et e2e complets non valides)
