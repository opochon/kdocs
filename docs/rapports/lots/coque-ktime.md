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
- Ajout du controleur DOM tools/ui/regles.mjs : mesure R1–R8 sans modifier le DOM, quatre combinaisons taille/theme, sortie JSON et code non nul en cas d'infraction. La capture apres n'est produite que si la mesure est verte. Contre-epreuves et integration e2e en cours.

## Mesures intermediaires

- Historique consulte par lecture du journal HEAD, sans commande Git : ca139ba (socle Bootstrap), ff78489 (point pilote 11:48), 11ce03a (point pilote 12:48). Aucune action sur Git par cet agent.
- Metadonnees : 51 infractions initiales a 1920 clair ; zero dans les quatre dimensions/themes et dans les onglets Listes/Etiquettes apres reprise. Actions des types, valeurs et etiquettes en offcanvas ; controles et tables dans templates/composants ; champs bornes ; aucun style en ligne. Captures apres produites, seconde serie en cours apres resserrement de la grille.
- A traiter : liste en table, selection par icone (donnees POST hors des lignes), trois cartes de bilan, apercu et fiche avec pied fixe. La sonde a revele un debordement interne de 5 700 px, corrige par un cadre flex borne ; root scrollHeight = clientHeight = 716 px a 1366x768. Deux summary de visionneuse etaient a 38 px, alignes sur 30 px. Zero infraction dans les quatre vues ; apercu rendu avant capture, pas une capture de chargement.
- Contre-epreuves R1–R8 : 8 passed (2.1s), fichier contre-epreuves-regles.log hors depot. Le mutant R6 initial ne debordait pas reellement : remplace par un champ effectivement pleine largeur ; attendu conserve.
- Garde-fou source tools/ui/garde.mjs : quatre contre-epreuves vertes (style, primitive, classe inconnue, selecteur d'ecran). Les deux gabarits repris passent le garde-fou local. Garde-fou complet encore rouge sur les ecrans restants ; branche dans tests/e2e/regles-bootstrap.spec.ts.
- Retrait de 24 regles CSS anciennes inutilisees ou parties de selecteurs de A traiter ; aucun selecteur d'ecran ajoute.

## Ecrans — serie produite, examen final encore en cours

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

ETAT: bloque (garde-fou global, revue des 76 captures et portes PHP encore a terminer)
