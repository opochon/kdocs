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

## Ecrans

Deux ecrans disposent d'une premiere serie apres mesuree, a revalider apres les derniers ajustements. Aucun ETAT fini n'est prononce. A reprendre dans l'ordre de la mission : Metadonnees, A traiter, Bibliotheque, Document, Tableau de bord, Recherche, puis Reglages, Mon espace, Liens partages, Workflows, Comptes, Groupes, Roles, Permissions, Journaux, Depot fichier, Corbeille, Application, Connexion.

## Porte qualite

PHPUnit : amorce bloquee sur le verrou global gedv2_test.lock (sonde LOCK_EX|LOCK_NB = VERROU_OCCUPE) ; arret de notre attente apres 180 s, aucun verrou contourne ni autre processus arrete. PHPStan : Phar::loadPhar sur F: ne revient pas en 10 s ; le meme PHAR copie temporairement sur C: annonce bien sa version et l'analyse progresse. Rejeu normal en cours depuis cette copie (a retirer apres usage). Les echecs PDF/A connus et InstallateurTest sont toleres selon decision du pilote ; aucune nouvelle regression admise. Aucun test metier ni seuil existant affaibli.

ETAT: bloque (travail en cours : ecrans et captures apres non finalises)
