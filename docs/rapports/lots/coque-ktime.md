# Coque et écrans au standard K-Time — 02.12.2026

PROPRIETAIRE: templates/, public/assets/, src/Ui/, tests/e2e/ (secteur Interface).
PARTAGE: docs/rapports/lots/coque-ktime.md, docs/secteurs/interface.md.
ACCEPTATION: règles 1–7 de la mission ; captures 1920×1080 et 1366×768, clair/sombre, examinées ; PHPUnit et PHPStan verts à chaque étape ; juge indépendant.
VERIFS: oracle coque-ktime, suites PHPUnit et Playwright existantes, PHPStan niveau 6, revue ECC.
RETOUR: revert du commit de l’étape concernée ; aucune mutation des données documentaires.

R19 — système visuel
- local : templates/layout.twig, templates/ecrans/, public/assets/css/ged.css, public/assets/js/ged.js ; helpers et fixtures tests/e2e existants.
- git/ailleurs : historique courant 2a6a4e6 ; composants PHP et CSS K-Time sous C:/ktmain/k-time-web.
- réutilisable : logique, routes, visionneuse, navigation Rail et data-testid GED ; cotes, typographie et grammaire des composants K-Time.
- VERDICT : PARTIE.
- action : adapter ces contrats à Twig, sans réécrire le métier.

## Préconditions
- Branche constatée : ged/coque-ktime ; arbre initial propre. Aucun push.
- Serveur isolé sur 127.0.0.1:8093 ; GET /connexion : HTTP 200, titre « Connexion · K-GED ».
- Connexion réussie sur la copie autorisée ; ni kged_local ni C:/ged-local/derniere modifiés.
- Captures et résultats détaillés : C:/ged-local/run/coque, exclusivement hors dépôt.
- PowerShell ne peut pas traverser le parent F:/DATA/DEVELOPPEMENT ; cmd.exe avec WorkingDirectory fonctionne. Node : options preserve-symlinks nécessaires à la résolution des modules.

## Porte qualité
En cours : référence, captures avant, oracle indépendant avant traitement.

## Reprise du tour 2 — 02.12.2026

- Lecture du rapport et de git log : HEAD 2a6a4e6, aucun commit coque du premier passage. La sauvegarde du pilote est conservée.
- Réutilisation des jetons, fontes locales, composants et oracle du premier passage ; aucune reprise des captures avant déjà présentes (60 fichiers).
- Corrections de rendu nommées par PHPUnit : import des macros dans les blocs Twig embarqués, remplacement du filtre `min` inexistant, contexte des vues absent sur une fiche.
- Deuxième contrôle visuel : colonnes de bibliothèque trop étroites, administrations encore brutes, aide et filtres de recherche dispersés, file À traiter trop haute. Ces captures intermédiaires sont ROUGES ; elles ont été remplacées par la série après courante.
- La bibliothèque conserve toute la largeur de ses colonnes ; le détail s'ouvre à droite à la sélection. À traiter présente une ligne par pièce avec aperçu et classement à droite. Recherche utilise la même liste, y compris dossier et pages. Les trois écrans lisent les compléments en une requête bornée, sans texte OCR.
- Les comptes/groupes/permissions partagent formulaire et panneau ; Rôles, Journaux et Corbeille partagent la liste avec pied fixe. Métadonnées sépare types/champs, listes et étiquettes par des onglets fixes. Application conserve une seule navigation latérale.
- Les captures réelles restent hors dépôt. Aucun intitulé ni contenu documentaire réel n'est recopié dans ce rapport.

## Contrôle visuel par écran

Chaque ligne désigne quatre captures `C:/ged-local/run/coque/<écran>-apres-<1920x1080|1366x768>-<clair|sombre>.png`, à comparer aux références `ktime-liste`, `ktime-fiche`, `ktime-reglages` et `ktime-tableau-de-bord` du même dossier. Les chiffres R1–R7 renvoient aux sept règles de la mission. Les caractères tronqués sont disponibles au survol ; un papier documentaire peut rester clair dans le thème sombre.

| Écran | Référence | Règles respectées dans la série examinée | Écart encore ouvert |
|---|---|---|---|
| bibliotheque | liste | R1 Plex locale 12–13 px ; R2 aides en icône ; R3 menu unique/ruban ; R4 sélection étroite, colonnes utiles, tête/pied fixes ; R5 détail à droite sur sélection ; R6 surfaces thématiques ; R7 arbre réglable, libellés sur plusieurs lignes sans ascenseur horizontal | Rejouer après restauration du compteur des vues et du lien Déposer. |
| a-traiter | liste + fiche | R1 grille et cotes par nature ; R2 aides par icône ; R3 menu unique ; R4 une ligne par pièce, colonnes titre/date/émetteur/type/dossier/pages, total en pied de file ; R5 aperçu et formulaire à droite, chacun défile ; R6 thèmes ; R7 sans objet | Dernier élargissement de la colonne Pages à recapturer. |
| document | fiche | R1 densité ; R2 messages métier conservés, aide sobre ; R3 ruban unique, nouvelle version dans un panneau ; R4 sans objet ; R5 aperçu et onglets hors défilement ; R6 thèmes ; R7 sans objet | Rejeu de la nouvelle structure d'envoi de version dans les deux parcours existants. |
| tableau-de-bord | tableau-de-bord | R1 densité ; R2 états vides courts ; R3 navigation locale en double retirée ; R4 titre de pièce cliquable sur sa ligne ; R5 sans objet ; R6 thèmes ; R7 sans objet | Aucun écart visuel constaté. |
| reglages | reglages | R1 grille bornée et cases de 16 px collées aux libellés, nombre de 112 px ; R2 pas de paragraphe d'aide sous champ ; R3 sections en onglets ; R4 sans objet ; R5 onglets séparés du corps ; R6 thèmes ; R7 sans objet | Aucun écart visuel constaté. |
| recherche | liste | R1 filtres en champs de grille, dates/nombres courts ; R2 aide en icône ; R3 barre unique ; R4 lignes avec colonnes utiles, pied unique, lien de similarité dans le titre ; R5 sans objet ; R6 thèmes ; R7 sans objet | Rejeu global en cours. |
| comptes | liste + fiche | R1 champs bornés, labels au-dessus ; R2 aide mot de passe en icône ; R3 Créer dans le ruban ; R4 table et total en pied ; R5 formulaire à droite ; R6 thèmes ; R7 sans objet | Aucun écart visuel constaté. |
| groupes | liste + fiche | R1 même grille que Comptes ; R2 sans aide prolixe ; R3 ruban ; R4 table et pied ; R5 panneau droit ; R6 thèmes ; R7 sans objet | Aucun écart visuel constaté. |
| roles | liste | R1 densité ; R2 sans objet ; R3 ruban ; R4 lignes rôle/code, total en pied ; R5 sans objet ; R6 thèmes ; R7 sans objet | Aucun écart visuel constaté. |
| permissions | liste + fiche | R1 cases jointes, champs bornés ; R2 aide en icône ; R3 Créer au ruban ; R4 conditions/cibles/état, pas de colonne Actions ; R5 formulaire à droite ; R6 thèmes ; R7 sans objet | Aucun écart visuel constaté sur l'état vide de la copie. Le semis doit exercer des règles. |
| metadonnees | liste + fiche | R1 champs par nature ; R2 aides en icône ; R3 un menu et trois onglets de référentiels ; R4 types en lignes, gestes dans l'état ; R5 panneaux de classe à droite ; R6 thèmes ; R7 sans objet | Rejouer les onglets Listes/Étiquettes avec leurs données synthétiques et les gestes existants. |
| journaux | liste | R1 filtre numérique court ; R2 sans aide sous champ ; R3 une barre ; R4 tête fixe, corps seul défilant, horodatage/action/auteur/contexte/source, total en bas ; R5 sans objet ; R6 thèmes ; R7 sans objet | Aucun écart visuel constaté. |
| depot-fichier | liste | R1 densité ; R2 aide en icône ; R3 commandes à icône au-dessus du libellé ; R4 journal à tête et pied fixes ; R5 sans objet ; R6 thèmes ; R7 sans objet | Aucun écart visuel constaté sur l'état sans écart de la copie. |
| corbeille | liste | R1 densité ; R2 aide en icône ; R3 ruban ; R4 titre/chemin/date/auteur, restauration rattachée au titre, total unique en pied ; R5 sans objet ; R6 thèmes ; R7 sans objet | Rejouer le geste Restaurer sur le semis. |
| application | reglages | R1 lignes alignées et formulaires de référentiels bornés ; R2 aides par icône ; R3 seconde navigation latérale retirée ; R4 sans objet ; R5 liens de section hors corps défilant ; R6 thèmes ; R7 sans objet | Rejouer les référentiels et les ancres de section sur le semis. |

## Porte qualité — mesures du tour 2

- PHPStan niveau 6 : `[OK] No errors` (`var/phpstan-final.log`), baseline inchangée.
- Oracle initial `coque-ktime.spec.ts` : **20 passed**, clair/sombre × 1920/1366. Sa preuve rouge du premier passage reste `C:/ged-local/run/coque/oracle-rouge-avant.log`. Le rejeu final devra inclure le dernier état de la file et des tableaux.
- Le délai de fin de Playwright venait de l'arrêt automatique des serveurs PHP Windows, pas des assertions : arrêt explicite des deux serveurs démarrés par ce rejeu, puis code de sortie 0. Les nouveaux rejeux utilisent deux serveurs lancés séparément et la même configuration sans son lanceur de serveurs.
- PHPUnit complet avant correction d'environnement : **1014 tests, 18120 assertions, 5 erreurs, 25 échecs, 8 avertissements, 2 sauts**. Python pointait vers un exécutable externe non accessible et INGESTION_PDFA était désactivé dans le .env d'instance. Aucun attendu n'est modifié pour absorber ces erreurs.
- PHPUnit Interface après isolement de Python et activation PDF/A pour les tests : **52 tests, 245 assertions, 2 échecs**. Les deux causes sont `output_intent_srgb` dans la conversion PDF/A, hors gabarits. La suite complète a également montré le nettoyage de schéma de `InstallateurTest::viderBase` en erreur de clé étrangère.
- Revue ECC : requête paramétrée et bornée, IDs convertis en entiers, texte OCR non chargé pour les colonnes ; aucune sortie `raw` ajoutée ; méthodes et données POST existantes conservées ; les aides déplacées gardent leur contenu accessible. Aucun constat critique/élevé nouveau relevé dans le diff PHP. Jugement indépendant encore requis.
- Rejeu Playwright de régression : **122 cas**, en cours dans la copie isolée sur F:. Les parcours d'envoi de version doivent ouvrir le nouveau panneau avant d'envoyer le fichier ; les assertions d'archivage, restauration, refus de scellement restent inchangées.
- Les dépendances et la copie de vérification sont sur F:, aucun paquet volumineux supplémentaire sur C:.

## Demandes nécessaires avant clôture

Le périmètre Interface interdit de corriger silencieusement les secteurs Ingestion/Socle. Autorisation demandée via question asynchrone pour traiter les blocages PDF/A et nettoyage d'installateur dans un lot séparé. Aucun commit de livraison n'est créé tant que la condition PHPUnit verte de la mission n'est pas remplie ou explicitement adaptée par le pilote.

ETAT: bloque (validation finale et commits en cours ; PHPUnit PDF/A et installateur hors secteur)
