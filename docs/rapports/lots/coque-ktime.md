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

## Ecrans

Aucun ecran Bootstrap n'est encore declare termine. A reprendre dans l'ordre de la mission : Metadonnees, A traiter, Bibliotheque, Document, Tableau de bord, Recherche, puis Reglages, Mon espace, Liens partages, Workflows, Comptes, Groupes, Roles, Permissions, Journaux, Depot fichier, Corbeille, Application, Connexion.

## Porte qualite

En cours. Les echecs PDF/A connus et InstallateurTest sont toleres selon decision du pilote ; aucune nouvelle regression admise. Aucun test metier ni seuil existant affaibli.

ETAT: bloque (travail en cours : ecrans et captures apres non finalises)
