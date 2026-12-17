<?php

declare(strict_types=1);

namespace Ged\Securite;

/**
 * Registre unique des permissions HTTP. Une route absente de cette liste est interdite :
 * cela évite qu'une nouvelle fonctionnalité devienne publique par oubli.
 */
final class DroitsRoutes
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        // Structure comparable des workflows (dépassement M-Files) : lecture seule.
        'GET /api/v1/workflows/structure' => 'workflows:lire',
        'GET /api/v1/workflows/structure/{id:[0-9]+}' => 'workflows:lire',
        // Autocomplétion de la recherche globale : mêmes droits que la recherche.
        'GET /api/v1/recherche/suggestions' => 'documents:lire',
        // Dépôt temporaire (dépassement M-Files, POST /files) : un identifiant vaut une écriture.
        'POST /api/v1/depot-temporaire' => 'documents:deposer',
        // Coffre local (HE-059) : le mode monte est une administration du poste.
        'GET /coffre' => 'application:administrer',
        'POST /coffre/monter' => 'application:administrer',
        'POST /coffre/demonter' => 'application:administrer',
        'POST /coffre/configuration' => 'application:administrer',
        'GET /instantanes' => 'application:administrer',
        // Lot v5-instantanes (secteur Instantanes) : gestes d'administration de la bibliothèque.
        // Lignes hors secteur (Securite), signalées dans docs/secteurs/instantanes.md.
        'POST /instantanes/prendre' => 'application:administrer',
        'POST /instantanes/relever' => 'application:administrer',
        'POST /instantanes/retention' => 'application:administrer',
        'POST /instantanes/planifier' => 'application:administrer',
        'POST /instantanes/restaurer' => 'application:administrer',
        'POST /instantanes/audit/configurer' => 'application:administrer',
        'POST /instantanes/audit/verifier' => 'application:administrer',
        'GET /instantanes/apercu' => 'application:administrer',
        'GET /instantanes/fichier' => 'application:administrer',
        'GET /instantanes/rapport.csv' => 'application:administrer',
        'GET /modeles' => 'documents:lire',
        'GET /aide' => 'session:active',
        'GET /' => 'documents:lire',
        'GET /a-traiter' => 'documents:traiter',
        'POST /a-traiter/{id:[0-9]+}/valider' => 'documents:traiter',
        // V2-12a : retouche de pièce dans À traiter (pivoter, scinder, fusionner, retirer, annuler).
        'POST /a-traiter/{id:[0-9]+}/pages/tourner' => 'documents:traiter',
        'POST /a-traiter/{id:[0-9]+}/pages/scinder' => 'documents:traiter',
        'POST /a-traiter/{id:[0-9]+}/pages/fusionner' => 'documents:traiter',
        'POST /a-traiter/{id:[0-9]+}/pages/retirer' => 'documents:traiter',
        'POST /a-traiter/{id:[0-9]+}/pages/annuler' => 'documents:traiter',
        // Bilan d'import (lot v5-traiter-import) : consultation personnelle du bilan, gestes de
        // doublon sous le même droit que la file.
        'GET /imports' => 'documents:lire',
        'POST /imports/{id:[0-9]+}/doublon' => 'documents:traiter',
        // Interface V2-10a (mobile) : dépôt par photo de l'écran « Déposer » — même chaîne d'ingestion
        // que le dépôt de bureau : la décision V2-13 l'ouvre à l'Utilisateur.
        'GET /deposer' => 'documents:deposer',
        'POST /deposer' => 'documents:deposer',
        // Lot v3-depot-partout : destination du dépôt pour l'écran courant (voile + bouton « Nouveau »).
        // Lecture seule ; le handler revalide la permission de dépôt et l'ACL du dossier visé avant
        // toute écriture. Ligne hors secteur, signalée dans docs/secteurs/interface.md.
        'GET /depot/contexte' => 'documents:lire',
        'GET /bibliotheque' => 'documents:lire',
        // Explorateur de documents (lot explorateur, 03-12-2026) : mêmes droits que la Bibliothèque ;
        // le périmètre ACL de chaque document est posé par les services du secteur. Lignes hors secteur,
        // signalées dans docs/secteurs/recherche-apercu.md.
        'GET /documents' => 'documents:lire',
        'GET /explorateur' => 'documents:lire',
        'GET /explorateur/arbre' => 'documents:lire',
        // Lot v4-documents-fluent : arbre complet en une réponse, et accès du dossier/document.
        'GET /explorateur/arbre-complet' => 'documents:lire',
        'GET /explorateur/acces' => 'documents:lire',
        'GET /explorateur/document/{id:[0-9]+}/acces' => 'documents:lire',
        'POST /explorateur/acces' => 'dossiers:gerer',
        'GET /explorateur/categories' => 'documents:lire',
        'GET /explorateur/liste' => 'documents:lire',
        'GET /explorateur/dossiers' => 'documents:lire',
        'GET /explorateur/jeton' => 'documents:lire',
        // Lien « droits du dossier » de l'écran Documents : le serveur ne rend l'URL que si le compte
        // peut gérer les droits ; la lecture suffit à demander, la décision reste côté service.
        'GET /explorateur/dossier-droits' => 'documents:lire',
        'GET /explorateur/document/{id:[0-9]+}' => 'documents:lire',
        'GET /explorateur/document/{id:[0-9]+}/versions' => 'documents:lire',
        // Menu contextuel unique (lot dc-contextuel) : contenu du menu et propriétés d'un objet.
        'GET /explorateur/menu' => 'documents:lire',
        'GET /explorateur/proprietes' => 'documents:lire',
        // Bibliothèque Documents, gestes d'écriture (lot v2-documents) : créer un dossier, déplacer,
        // renommer, mettre à la corbeille. Même niveau que la fiche (Modifier) ; le service revérifie
        // le droit « modifier » du dossier source et cible. Lignes hors secteur, signalées.
        'POST /explorateur/dossier' => 'documents:modifier',
        'POST /explorateur/deplacer' => 'documents:modifier',
        'POST /explorateur/renommer' => 'documents:modifier',
        'POST /explorateur/supprimer' => 'documents:modifier',
        // Copie vers un dossier et clonage dans le même dossier (lot dc-contextuel).
        'POST /explorateur/copier' => 'documents:modifier',
        'POST /explorateur/cloner' => 'documents:modifier',
        // Lot « une seule bibliothèque » : demander la fabrication d'une vignette absente est un geste
        // de LECTURE (le job court produit l'artefact, rien du fonds n'est modifié). Ligne hors secteur.
        'POST /explorateur/miniatures' => 'documents:lire',
        'GET /recherche' => 'recherche:lire',
        'GET /documents/{id:[0-9]+}' => 'documents:lire',
        'POST /documents/{id:[0-9]+}/versions' => 'documents:modifier',
        // Famille M-Files nº 5 (lot ged-mfiles-fiche-1, secteur Fiche) : titre d'objet, nom de fichier,
        // verrouillage / check-out — gestes d'édition, permission Modifier.
        'POST /documents/{id:[0-9]+}/titre' => 'documents:modifier',
        'POST /documents/{id:[0-9]+}/nom-fichier' => 'documents:modifier',
        'POST /documents/{id:[0-9]+}/verrou' => 'documents:modifier',
        // Lot v5-documents (secteur Fiche) : extraction / réintégration d'un Word et écran de conflit.
        // Trancher un conflit est un geste d'édition ; consulter l'écran est un geste de lecture.
        'POST /documents/{id:[0-9]+}/extraire' => 'documents:modifier',
        'POST /documents/{id:[0-9]+}/extraire/annuler' => 'documents:modifier',
        'POST /documents/{id:[0-9]+}/reintegrer' => 'documents:modifier',
        'GET /documents/{id:[0-9]+}/conflit' => 'documents:lire',
        'GET /documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}' => 'documents:lire',
        'POST /documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}' => 'documents:modifier',
        'GET /documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}/copie' => 'document.voir',
        'GET /documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}/comparaison' => 'documents:lire',
        // V2-12c : restaurer vN cree une nouvelle version (jamais d'ecrasement), vue depuis Recherche, lot.
        'POST /documents/{id:[0-9]+}/versions/{numero:[0-9]+}/restaurer' => 'documents:modifier',
        'POST /recherche/vue' => 'documents:lire',
        // Lot DC-recherche : recherches personnelles (récents et enregistrées), bornées au compte
        // de la session. Retirer une recherche enregistrée l'archive sans suppression physique.
        'POST /recherche/enregistrer' => 'recherche:lire',
        'POST /recherche/enregistrees/{id:[0-9]+}/archiver' => 'recherche:lire',
        'POST /a-traiter/valider-lot' => 'documents:traiter',
        // V2-12d : notes et liens relevent du role Utilisateur (droit de dossier Lecture, voir GardeCentrale).
        'POST /documents/{id:[0-9]+}/notes' => 'documents:lire',
        'POST /documents/{id:[0-9]+}/liens' => 'documents:lire',
        // Famille M-Files nº 2 (lot ged-mfiles-relations-1) : relations typées de la fiche, même droit
        // de lecteur que les notes et les liens. Ligne hors secteur, signalée dans docs/secteurs/relations.md.
        'POST /documents/{id:[0-9]+}/relations' => 'documents:lire',
        // Partage interne (et sa revocation) : geste de lecteur ; le controleur verifie que le destinataire
        // lit deja le dossier. Le lien externe a sa route propre ci-dessous.
        'POST /documents/{id:[0-9]+}/partages' => 'documents:lire',
        // Lien externe (creation et revocation) : geste propre, reserve au Manager ; jusqu'a V2-13 seul
        // l'administrateur (permission '*') porte documents:partager-externe.
        'POST /documents/{id:[0-9]+}/partages/externe' => 'documents:partager-externe',
        'GET /partages-avec-moi' => 'documents:lire',
        // Lot ged-mfiles-espace-1 : espace personnel (favoris, récemment consultés) et liens de partage.
        // Épingler/retirer un favori est un geste de LECTEUR sur le document ; la révocation d'un lien
        // externe garde le droit du partage externe. Lignes signalées hors secteur (Sécurité).
        'GET /favoris' => 'documents:lire',
        'POST /documents/{id:[0-9]+}/favori' => 'documents:lire',
        'POST /documents/{id:[0-9]+}/favori/retirer' => 'documents:lire',
        'POST /favoris/{id:[0-9]+}/retirer' => 'documents:lire',
        'GET /liens-partages' => 'documents:lire',
        'POST /liens-partages/{id:[0-9]+}/revoquer' => 'documents:partager-externe',
        'POST /liens-partages/cle/{jeton:[A-Za-z0-9_-]+}/revoquer' => 'documents:partager-externe',
        // Lot v5-partage-courriel : le dialogue commun partage par adresse. La route est un geste de
        // LECTEUR ; le service exige en plus `documents:partager-externe` dès qu'un destinataire est
        // externe (aucun contournement par la seule présence du dialogue).
        'POST /partages-courriels' => 'documents:lire',
        'GET /partages-courriels/adresses' => 'documents:lire',
        'POST /partages-courriels/{id:[0-9]+}/renvoyer' => 'documents:lire',
        'POST /partages-courriels/{id:[0-9]+}/revoquer' => 'documents:lire',
        // Lien externe : seules ces deux routes sont publiques ; le controleur verifie le jeton hache.
        'GET /partages/{jeton:[A-Za-z0-9_-]+}' => 'publique:partage-externe',
        'GET /partages/{jeton:[A-Za-z0-9_-]+}/fichier' => 'publique:partage-externe',
        'POST /application/reconstruction-index' => 'application:administrer',
        'POST /application/reconstruction-index/{id:[0-9]+}/tranche' => 'application:administrer',
        // Lot ged-pdfa-1 : rattrapage des copies d'archivage PDF/A du fonds (même droit que la reconstruction).
        'POST /application/pdfa-rattrapage' => 'application:administrer',
        'POST /application/pdfa-rattrapage/{id:[0-9]+}/tranche' => 'application:administrer',
        // Lot v5-apercu-office : rattrapage des aperçus Office (même droit que les autres tâches d'installation).
        'POST /application/apercus-rattrapage' => 'application:administrer',
        'POST /application/apercus-rattrapage/{id:[0-9]+}/tranche' => 'application:administrer',
        // Lot ged-parite-final-1 : référentiels (émetteurs, emplacements) et configuration applicative
        // modifiables depuis l'écran Application (même droit que les autres réglages d'installation).
        'POST /application/emetteur' => 'application:administrer',
        'POST /application/emplacement' => 'application:administrer',
        'POST /application/sources' => 'application:administrer',
        'POST /application/configuration' => 'application:administrer',
        // Archivage V2-09b : lecture séparée, scellement irréversible et vérification du fonds.
        'POST /documents/{id:[0-9]+}/sceller' => 'archivage:sceller',
        'GET /documents/{id:[0-9]+}/apercu' => 'document.voir',
        'GET /documents/{id:[0-9]+}/apercu/fichier' => 'document.voir',
        'GET /documents/{id:[0-9]+}/fichier' => 'document.voir',
        // Fiche document (lot ui-fiche) : téléchargement d'une version archivée, même droit de lecture.
        'GET /documents/{id:[0-9]+}/versions/{numero:[0-9]+}/fichier' => 'document.voir',
        // Copie d'archivage PDF/A-2b (lot ged-pdfa-1) : même droit de lecture que le document.
        'GET /documents/{id:[0-9]+}/pdfa' => 'document.voir',
        'GET /documents/{id:[0-9]+}/miniature' => 'document.voir',
        // Objets MULTI-FICHIERS (lot multi-fichiers) : télécharger une PIÈCE de l'objet est un geste
        // de lecture (même droit que le document) ; ajouter ou retirer une annexe est un geste
        // d'édition (même droit que l'ajout d'une version).
        'GET /documents/{id:[0-9]+}/pieces/{nom:[^/]+}' => 'document.voir',
        'POST /documents/{id:[0-9]+}/pieces' => 'documents:modifier',
        'POST /documents/{id:[0-9]+}/pieces/{nom:[^/]+}/retirer' => 'documents:modifier',
        'GET /workflows' => 'workflows:lire',
        // Lot ged-parite-modele-1 : administration des workflows (modèle Paperless), réservée à `workflow.gerer`.
        'GET /workflows/admin' => 'workflow.gerer',
        'POST /workflows/admin' => 'workflow.gerer',
        'GET /workflows/admin/{id:[0-9]+}' => 'workflow.gerer',
        'POST /workflows/admin/{id:[0-9]+}' => 'workflow.gerer',
        'POST /workflows/admin/{id:[0-9]+}/basculer' => 'workflow.gerer',
        // Workflows V2-06b : catalogue, éditeur graphique et enregistrement du dessin (lignes signalées
        // hors secteur, à commiter par le juge).
        'GET /workflows/catalogue' => 'workflows:lire',
        'GET /workflows/circuits/{id:[0-9]+}/editeur' => 'workflows:lire',
        'POST /workflows/circuits' => 'workflow.gerer',
        'POST /workflows/circuits/{id:[0-9]+}' => 'workflow.gerer',
        'POST /workflows/regles' => 'workflow.gerer',
        'POST /workflows/regles/{id:[0-9]+}/basculer' => 'workflow.gerer',
        'POST /workflows/gabarits/{nom}' => 'workflow.gerer',
        'POST /workflows/essai' => 'workflow.gerer',
        'POST /workflows/evenements' => 'workflow.executer',
        'POST /workflows/transitions' => 'workflow.transition',
        'GET /application' => 'application:administrer',
        'GET /sources/sante' => 'application:administrer',
        // Lot v5-sauvegarde (secteur Sauvegarde) : sauvegarde, rétention, planification et
        // restauration depuis l'écran Application. Lignes hors secteur (Sécurité), signalées
        // dans docs/secteurs/sauvegarde.md.
        'POST /application/sauvegarde/lancer' => 'application:administrer',
        'POST /application/sauvegarde/tester' => 'application:administrer',
        'POST /application/sauvegarde/configurer' => 'application:administrer',
        'POST /application/sauvegarde/planifier' => 'application:administrer',
        'POST /application/sauvegarde/restaurer' => 'application:administrer',
        'POST /application/sauvegarde/restaurer-document' => 'application:administrer',
        // Canal de mise à jour (lot dc-maj) : vérifier, appliquer, revenir et régler la fenêtre.
        'POST /application/mise-a-jour/verifier' => 'application:administrer',
        'POST /application/mise-a-jour/appliquer' => 'application:administrer',
        'POST /application/mise-a-jour/revenir' => 'application:administrer',
        'POST /application/mise-a-jour/reglages' => 'application:administrer',
        // Lot v5-sources-distantes : écran Administration › Sources distantes (lecture pour les
        // porteurs de `sources:consulter`, gestes de connexion/copie pour l'administration).
        'GET /sources-distantes' => 'sources:consulter',
        'GET /administration/sources-distantes' => 'sources:consulter',
        'GET /sources-distantes/recherche' => 'sources:consulter',
        'GET /sources-distantes/etat' => 'sources:consulter',
        'GET /sources-distantes/oauth' => 'application:administrer',
        'GET /sources-distantes/connexion/{type:[a-z]+}' => 'application:administrer',
        // Slim expose le motif sans la contrainte de caractères dans getPattern() : alias explicite.
        'GET /sources-distantes/connexion/{type}' => 'application:administrer',
        'POST /sources-distantes/connecter' => 'application:administrer',
        'GET /sources-distantes/elements/{id:[0-9]+}' => 'sources:consulter',
        'GET /sources-distantes/elements/{id:[0-9]+}/ouvrir' => 'sources:consulter',
        'GET /sources-distantes/elements/{id:[0-9]+}/contenu' => 'sources:consulter',
        'GET /sources-distantes/elements/{id:[0-9]+}/apercu' => 'sources:consulter',
        'POST /sources-distantes/{id:[0-9]+}/synchroniser' => 'application:administrer',
        'POST /sources-distantes/{id:[0-9]+}/tranche' => 'application:administrer',
        'POST /sources-distantes/{id:[0-9]+}/rapatrier' => 'application:administrer',
        'POST /sources-distantes/{id:[0-9]+}/envoyer' => 'application:administrer',
        'POST /sources-distantes/{id:[0-9]+}/deconnecter' => 'application:administrer',
        'POST /sources-distantes/cache/vider' => 'application:administrer',
        // Lot ged-parite-modele-2 (secteur Ingestion) : administration du courrier (comptes, règles,
        // journal), réservée aux administrateurs comme le reste d'Application. Lignes signalées hors secteur.
        'GET /courrier' => 'application:administrer',
        // Ingestion — v5-courrier-oauth.
        'GET /courrier/oauth' => 'application:administrer',
        'GET /courrier/comptes/{id:[0-9]+}/connecter' => 'application:administrer',
        'POST /courrier/comptes/{id:[0-9]+}/connecter' => 'application:administrer',
        'POST /courrier/comptes/{id:[0-9]+}/revoquer' => 'application:administrer',
        'POST /courrier/comptes' => 'application:administrer',
        'GET /courrier/comptes/{id:[0-9]+}' => 'application:administrer',
        'POST /courrier/comptes/{id:[0-9]+}' => 'application:administrer',
        'POST /courrier/comptes/{id:[0-9]+}/basculer' => 'application:administrer',
        'POST /courrier/comptes/{id:[0-9]+}/tester' => 'application:administrer',
        'POST /courrier/comptes/{id:[0-9]+}/traiter' => 'application:administrer',
        'POST /courrier/regles' => 'application:administrer',
        'GET /courrier/regles/{id:[0-9]+}' => 'application:administrer',
        'POST /courrier/regles/{id:[0-9]+}' => 'application:administrer',
        'POST /courrier/regles/{id:[0-9]+}/basculer' => 'application:administrer',
        'POST /courrier/journal/purger' => 'application:administrer',
        'GET /administration/comptes' => 'application:administrer',
        'POST /administration/comptes' => 'application:administrer',
        'GET /administration/groupes' => 'application:administrer',
        'POST /administration/groupes' => 'application:administrer',
        'GET /administration/roles' => 'application:administrer',
        'GET /administration/matrice' => 'application:administrer',
        'POST /administration/roles' => 'application:administrer',
        // R7 : réglages de l'annuaire Active Directory, dans « Personnes et groupes ».
        'GET /administration/annuaire' => 'application:administrer',
        'POST /administration/annuaire' => 'application:administrer',
        // Lot v2-admin-acces : adresses courtes de lecture des écrans « Personnes et groupes ».
        // Les routes historiques `/administration/...` restent déclarées et servies.
        'GET /comptes' => 'application:administrer',
        'GET /groupes' => 'application:administrer',
        'GET /roles' => 'application:administrer',
        // Lot ged-mfiles-permissions-1 : règles de permission dynamiques (écran de gestion). Aucune
        // autre permission touchée ; la bascule est une mutation sous CSRF comme les comptes/groupes.
        'GET /permissions' => 'application:administrer',
        'POST /permissions/regles' => 'application:administrer',
        'POST /permissions/regles/{id:[0-9]+}/basculer' => 'application:administrer',
        'GET /dossiers/{id:[0-9]+}/droits' => 'dossiers:gerer',
        'POST /dossiers/{id:[0-9]+}/droits' => 'dossiers:gerer',
        'GET /archives' => 'archivage:consulter',
        'POST /archives/verifier' => 'archivage:consulter',
        // Lot v5-destruction : proposition, destruction en lot, durées et procès-verbal sont des
        // actes d'ADMINISTRATION. La lecture de l'onglet est en plus verrouillée dans la route.
        'POST /archives/destruction' => 'application:administrer',
        'POST /archives/durees' => 'application:administrer',
        'GET /archives/destructions/{id:[A-Za-z0-9_-]+}/pv.pdf' => 'application:administrer',
        // DepotFileserver (famille archivage / versions, lot ged-mfiles-oracle-1) : la veille et
        // l'export touchent tout le fonds, réservés à l'administration. Lignes signalées hors secteur.
        'GET /depot-fileserver' => 'application:administrer',
        'POST /depot-fileserver/deposer' => 'application:administrer',
        'POST /depot-fileserver/scanner' => 'application:administrer',
        'POST /depot-fileserver/verifier' => 'application:administrer',
        // Lot restauration-depot : restaurer un contenu du dépôt séparé ÉCRIT dans le fonds.
        'POST /depot-fileserver/restaurer' => 'application:administrer',
        'POST /depot-fileserver/exporter' => 'application:administrer',
        'POST /depot-fileserver/source' => 'application:administrer',
        'POST /depot-fileserver/veille' => 'application:administrer',
        // Socle V2-04 : bibliothèque réelle, vues enregistrées, écran métadonnées de l'administrateur.
        'GET /metadonnees' => 'application:administrer',
        'POST /metadonnees/type' => 'application:administrer',
        'POST /metadonnees/champ' => 'application:administrer',
        'POST /metadonnees/etiquette' => 'application:administrer',
        'POST /metadonnees/emetteur' => 'application:administrer',
        // Lot v5-suggestion-regles : règles de classement explicites (Classement, écran Métadonnées).
        'POST /metadonnees/regle-classement' => 'application:administrer',
        // Lot DC-apprentissage : écran d'administration « Apprentissage » (analyse d'arborescence,
        // règles proposées, validation / modification / refus). Ligne hors secteur, signalée.
        'GET /apprentissage' => 'application:administrer',
        'POST /apprentissage/analyser' => 'application:administrer',
        'POST /apprentissage/regle/{id:[A-Za-z0-9_-]+}/valider' => 'application:administrer',
        'POST /apprentissage/regle/{id:[A-Za-z0-9_-]+}/modifier' => 'application:administrer',
        'POST /apprentissage/regle/{id:[A-Za-z0-9_-]+}/refuser' => 'application:administrer',
        // Lot ged-mfiles-classes-1 (famille M-Files nº 1) : listes de valeurs nommées et définition
        // portable des classes. Lignes hors secteur, signalées dans docs/secteurs/classes-metadonnees.md.
        'POST /metadonnees/liste' => 'application:administrer',
        'POST /metadonnees/liste/valeur' => 'application:administrer',
        'POST /metadonnees/definition' => 'application:administrer',
        'POST /metadonnees/correspondance' => 'application:administrer',
        // Lot ged-parite-modele-3 : suivi des tâches et administration des vues enregistrées.
        // Lignes hors secteur (Securite), signalées dans docs/secteurs/socle.md.
        // « /taches » est lisible par tout compte qui peut lire les documents : il n'y voit QUE ses
        // propres étapes de workflow (l'écran masque les files d'exploitation aux non-administrateurs).
        'GET /taches' => 'documents:lire',
        'POST /taches/{id:[0-9]+}/accuser' => 'application:administrer',
        'GET /vues' => 'documents:lire',
        'POST /vues' => 'documents:lire',
        'POST /vues/{id:[0-9]+}' => 'documents:lire',
        'POST /bibliotheque/vue' => 'documents:lire',
        // Lot ged-parite-ecrans-1 (Interface) : tableau de bord, journaux (admin), corbeille (admin,
        // restauration seule — GEDv2 ne supprime jamais), réglages de l'utilisateur et accès par numéro
        // d'archive. Lignes hors secteur (Securite), signalées dans docs/secteurs/interface.md.
        'GET /tableau-de-bord' => 'documents:lire',
        // Accueil à widgets (lot v3-accueil) : chaque widget charge SON contenu borné par une route
        // JSON ; la disposition est enregistrée par utilisateur avec le même droit de lecture.
        'GET /tableau-de-bord/widget/{widget:[a-z-]+}' => 'documents:lire',
        'POST /tableau-de-bord/disposition' => 'documents:lire',
        'GET /favoris/widget/{widget:[a-z-]+}' => 'documents:lire',
        'POST /favoris/disposition' => 'documents:lire',
        'GET /journaux' => 'application:administrer',
        'GET /journaux/export.csv' => 'application:administrer',
        'POST /journaux/verifier' => 'application:administrer',
        'GET /corbeille' => 'application:administrer',
        'POST /corbeille/{id:[0-9]+}/restaurer' => 'application:administrer',
        // Lot v5-admin : la purge est un geste EXPLICITE d'administrateur (jamais automatique).
        'POST /corbeille/{id:[0-9]+}/purger' => 'application:administrer',
        'GET /reglages' => 'documents:lire',
        'GET /reglages/{section:[a-z-]+}' => 'documents:lire',
        'POST /reglages' => 'documents:lire',
        // Point 6b : mémoriser SA page d'ouverture. Le choix est personnel, borné par la liste
        // `Reglages::PAGES_ACCUEIL`, et n'ouvre aucune donnée d'autrui.
        'POST /reglages/page-accueil' => 'documents:lire',
        // Lot dc-essentiel : état replié/déplié du groupe Administration du rail, personnel au
        // compte connecté (comme les autres préférences d'interface).
        'POST /reglages/rail-administration' => 'documents:lire',
        // Écran Documents : mémoriser SON mode d'aperçu (« à droite » ou « par-dessus »). Choix
        // personnel, sans effet sur les données ; la route rend le jeton CSRF renouvelé.
        'POST /documents/apercu-mode' => 'documents:lire',
        // Lot v5-edition-poste : « Réglages › Appareils reliés » (agent local K-Docs). Le code
        // d'appairage et la révocation passent par la session normale et le CSRF central. L'écran
        // lui-même est déclaré : une route enregistrée ne doit jamais dépendre du seul résolveur par
        // motif (`/reglages/{section}`) pour trouver sa permission.
        'GET /reglages/appareils' => 'documents:lire',
        'GET /reglages/appareils/agent' => 'documents:lire',
        'GET /reglages/appareils/connecteur' => 'documents:lire',
        'POST /reglages/appareils/appairage' => 'documents:lire',
        'POST /reglages/appareils/{id:[0-9]+}/revoquer' => 'documents:lire',
        'GET /asn' => 'documents:lire',
        'GET /asn/{id:[0-9]+}' => 'documents:lire',
        // Lot ged-parite-masse : modification en masse. La permission globale est vérifiée ici ; le
        // niveau `modifier` sur CHAQUE dossier est vérifié par le service, document par document.
        'POST /bibliotheque/masse' => 'documents:modifier',
        'POST /bibliotheque/masse/{id:[0-9]+}/tranche' => 'documents:modifier',
        'POST /documents/champ' => 'documents:traiter',
        // API d'entrée sous jeton d'application (secteur Jonctions) : pas de session, donc « publique »
        // au sens de la garde ; la porte réelle est le jeton vérifié par le secteur (V2-08a, signalé).
        'POST /api/v1/depots' => 'publique:api-depot',
        'GET /api/v1/depots/{id:[0-9]+}' => 'publique:api-depot-suivi',
        // Jonctions V2-08b — appairage (sections 1, 2) : la porte des routes `publique:` est le jeton
        // d'appairage vérifié dans le secteur ; les écrans passent, eux, par la session normale.
        'GET /api/v1/appairage/moi' => 'publique:api-appairage-moi',
        'DELETE /api/v1/appairage/moi' => 'publique:api-appairage-moi',
        'POST /api/v1/appairage/jeton' => 'publique:api-appairage',
        'GET /api/v1/dossiers' => 'publique:api-dossiers',
        // API REST des documents (lot ged-api-documents, secteur Jonctions) : jetons LIÉS À UN COMPTE,
        // portées `documents_lecture` / `documents_ecriture` ; la porte réelle est le jeton vérifié par
        // le secteur. Lignes signalées hors secteur, à commiter par le juge.
        'GET /api/v1/documents' => 'publique:api-documents-lecture',
        'POST /api/v1/documents' => 'publique:api-documents-ecriture',
        'GET /api/v1/documents/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'POST /api/v1/documents/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'GET /api/v1/documents/{id:[0-9]+}/fichier' => 'publique:api-documents-lecture',
        'GET /api/v1/documents/{id:[0-9]+}/versions/{numero:[0-9]+}/fichier' => 'publique:api-documents-lecture',
        'GET /api/v1/types' => 'publique:api-documents-lecture',
        'GET /api/v1/etiquettes' => 'publique:api-documents-lecture',
        'GET /api/v1/emetteurs' => 'publique:api-documents-lecture',
        'GET /api/v1/vues' => 'publique:api-documents-lecture',
        // Compléments de parité (lot ged-parite-api-2) : même porte (jeton lié à un compte). Lignes
        // hors secteur (Securite), signalées dans docs/lots/ged-parite-api-2.md.
        'GET /api/v1/champs' => 'publique:api-documents-lecture',
        'GET /api/v1/partages' => 'publique:api-documents-lecture',
        'GET /api/v1/statistiques' => 'publique:api-documents-lecture',
        'GET /api/v1/next_asn' => 'publique:api-documents-lecture',
        'GET /api/v1/autocomplete' => 'publique:api-documents-lecture',
        // Abonnements webhook (parité SharePoint, lot ged-sharepoint-webhooks) : lecture et écriture
        // sous la même porte jeton, la création d'une URL de livraison étant en plus réservée à un
        // administrateur dans le contrôleur (anti-SSRF).
        'GET /api/v1/abonnements' => 'publique:api-documents-lecture',
        'POST /api/v1/abonnements' => 'publique:api-documents-ecriture',
        'GET /api/v1/abonnements/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'PUT /api/v1/abonnements/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/abonnements/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/abonnements/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        // Demandes de classification (parité SharePoint Syntex, multi-agents) : LECTURE calculée par
        // le fonds ; la porte est le jeton (documents_lecture), les droits du compte s'appliquent.
        'POST /api/v1/classification/fichier' => 'publique:api-documents-lecture',
        'POST /api/v1/classification/dossier' => 'publique:api-documents-lecture',
        'POST /api/v1/documents/selection_data' => 'publique:api-documents-lecture',
        'GET /api/v1/documents/{id:[0-9]+}/metadonnees' => 'publique:api-documents-lecture',
        'POST /api/v1/documents/{id:[0-9]+}/email' => 'publique:api-documents-lecture',
        'POST /api/v1/documents/email' => 'publique:api-documents-lecture',
        'POST /api/v1/documents/bulk_edit' => 'publique:api-documents-ecriture',
        'POST /api/v1/documents/bulk_download' => 'publique:api-documents-lecture',
        'POST /api/v1/dossiers/tester' => 'publique:api-documents-ecriture',
        // Édition depuis le poste (lot ged-edition-serveur, F13) : API sous jeton d'appareil (hors
        // session), la porte réelle est le jeton vérifié dans le secteur ; et la route de session qui
        // récupère une copie de secours en nouvelle version.
        'GET /api/v1/edition/documents/{id:[0-9]+}' => 'publique:api-edition',
        'GET /api/v1/edition/documents/{id:[0-9]+}/fichier' => 'publique:api-edition',
        'POST /api/v1/edition/documents/{id:[0-9]+}/versions' => 'publique:api-edition',
        'POST /api/v1/edition/documents/{id:[0-9]+}/ouverture' => 'publique:api-edition',
        'POST /api/v1/edition/documents/{id:[0-9]+}/signal' => 'publique:api-edition',
        'POST /api/v1/edition/documents/{id:[0-9]+}/fermeture' => 'publique:api-edition',
        'POST /api/v1/edition/documents/{id:[0-9]+}/secours' => 'publique:api-edition',
        'GET /api/v1/edition/documents/{id:[0-9]+}/secours' => 'publique:api-edition',
        'POST /documents/{id:[0-9]+}/secours/recuperer' => 'documents:modifier',
        'GET /appairage' => 'documents:traiter',
        'POST /appairage' => 'documents:traiter',
        // Jonctions V2-08c — la liaison part de la GED : Mon profil (adresse vérifiée, « Relier »,
        // appareils reliés avec révocation). L'ancienne route /appairage redirige vers /profil.
        'GET /profil' => 'documents:traiter',
        'POST /profil/mail' => 'documents:traiter',
        'GET /profil/mail/verifier' => 'documents:traiter',
        'POST /profil/appairage' => 'documents:traiter',
        'GET /application/appareils' => 'documents:traiter',
        'POST /application/appareils/{id:[0-9]+}/revoquer' => 'documents:traiter',
        'GET /sante' => 'publique:sante',
        'GET /connexion' => 'publique:connexion',
        'POST /connexion' => 'publique:connexion',
        // SSO Windows (Kerberos/SPNEGO) : la route est publique côté GED car la porte réelle est
        // Apache mod_auth_gssapi ; sans marqueur serveur posé par le module, REMOTE_USER est ignoré.
        'GET /connexion/sso' => 'publique:connexion',
        // Assistant d'installation web : public UNIQUEMENT tant qu'aucune installation n'existe.
        // Le contrôleur refuse ensuite (403 nommé) ; l'AD s'active ensuite dans l'administration.
        'GET /installation' => 'publique:installation',
        'POST /installation' => 'publique:installation',
        'POST /deconnexion' => 'session:active',
        // Lot ged-parite-api-3 (Jonctions) : verbes REST des ressources et vues annexes, sous la même
        // porte jeton que DocumentsApi. Lignes hors secteur (Securite), signalées dans
        // docs/lots/ged-parite-api-3.md (rubrique « Lignes hors secteur »).
        'GET /api/v1/etiquettes/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'POST /api/v1/etiquettes' => 'publique:api-documents-ecriture',
        'PUT /api/v1/etiquettes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/etiquettes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/etiquettes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        // Correspondants (registre des émetteurs) et emplacements de classement — lot ged-parite-final-1.
        'GET /api/v1/emetteurs/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'POST /api/v1/emetteurs' => 'publique:api-documents-ecriture',
        'PUT /api/v1/emetteurs/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/emetteurs/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/emetteurs/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'GET /api/v1/emplacements' => 'publique:api-documents-lecture',
        'GET /api/v1/emplacements/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'POST /api/v1/emplacements' => 'publique:api-documents-ecriture',
        'PUT /api/v1/emplacements/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/emplacements/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/emplacements/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'GET /api/v1/types/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'POST /api/v1/types' => 'publique:api-documents-ecriture',
        'PUT /api/v1/types/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/types/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/types/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'GET /api/v1/champs/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'POST /api/v1/champs' => 'publique:api-documents-ecriture',
        'PUT /api/v1/champs/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/champs/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/champs/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'GET /api/v1/vues/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'POST /api/v1/vues' => 'publique:api-documents-ecriture',
        'PUT /api/v1/vues/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/vues/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/vues/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'GET /api/v1/comptes' => 'publique:api-documents-lecture',
        'POST /api/v1/comptes' => 'publique:api-documents-ecriture',
        'GET /api/v1/comptes/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'PUT /api/v1/comptes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/comptes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/comptes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'GET /api/v1/groupes' => 'publique:api-documents-lecture',
        'POST /api/v1/groupes' => 'publique:api-documents-ecriture',
        'GET /api/v1/groupes/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'PUT /api/v1/groupes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/groupes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/groupes/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'POST /api/v1/partages' => 'publique:api-documents-ecriture',
        'GET /api/v1/partages/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'PUT /api/v1/partages/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/partages/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/partages/{id:[0-9]+}' => 'publique:api-documents-ecriture',
        'GET /api/v1/documents/{id:[0-9]+}/partages' => 'publique:api-documents-lecture',
        'GET /api/v1/corbeille' => 'publique:api-documents-lecture',
        'POST /api/v1/corbeille' => 'publique:api-documents-ecriture',
        'GET /api/v1/taches' => 'publique:api-documents-lecture',
        'POST /api/v1/taches/acknowledge' => 'publique:api-documents-ecriture',
        'POST /api/v1/taches/run' => 'publique:api-documents-ecriture',
        // Statut temps réel (StatusConsumer de Paperless) en flux SSE léger (lot ged-parite-final-1).
        'GET /api/v1/taches/statut/evenements' => 'publique:api-documents-lecture',
        'GET /api/v1/taches/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'GET /api/v1/courriers/traites/{id:[0-9]+}' => 'publique:api-documents-lecture',
        'GET /api/v1/profil' => 'publique:api-documents-lecture',
        'PATCH /api/v1/profil' => 'publique:api-documents-ecriture',
        'POST /api/v1/jetons' => 'publique:api-documents-ecriture',
        'GET /api/v1/preferences' => 'publique:api-documents-lecture',
        'POST /api/v1/preferences' => 'publique:api-documents-ecriture',
        // Double authentification TOTP (lot ged-parite-api-4) : porte jeton, hors session.
        'GET /api/v1/profil/totp' => 'publique:api-documents-lecture',
        'POST /api/v1/profil/totp' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/profil/totp' => 'publique:api-documents-ecriture',
        'POST /api/v1/comptes/{id:[0-9]+}/deactivate_totp' => 'publique:api-documents-ecriture',
        // Obtention d'un jeton d'API par identifiants (lot ged-parite-api-4) : route publique au sens
        // de la session (elle délivre le jeton), porte réelle = l'authentification vérifiée dans le secteur.
        'POST /api/v1/token' => 'publique:api-token',
        // État système (administrateur) et version installée (tout jeton) — lot ged-parite-api-4.
        'GET /api/v1/statut' => 'publique:api-documents-lecture',
        'GET /api/v1/version' => 'publique:api-documents-lecture',
        // Configuration applicative (lecture) et logo/favicon (publics) — lot ged-parite-api-4.
        'GET /api/v1/configuration' => 'publique:api-documents-lecture',
        'POST /api/v1/configuration' => 'publique:api-documents-ecriture',
        'PUT /api/v1/configuration' => 'publique:api-documents-ecriture',
        'PATCH /api/v1/configuration' => 'publique:api-documents-ecriture',
        'DELETE /api/v1/configuration' => 'publique:api-documents-ecriture',
        'GET /favicon' => 'publique:favicon',
        'GET /logo' => 'publique:app-logo',
    ];

    /** @return array<string, string> Routes et permissions que la sonde offensive doit couvrir. */
    public static function declarees(): array
    {
        return self::PERMISSIONS;
    }

    public static function permissionPour(string $methode, string $chemin): ?string
    {
        $cle = strtoupper($methode) . ' ' . $chemin;
        if (isset(self::PERMISSIONS[$cle])) {
            return self::PERMISSIONS[$cle];
        }

        // Widgets d'accueil (lot v3-accueil) : le nom du widget est concret dans le chemin.
        if (preg_match('#^/(tableau-de-bord|favoris)/widget/[a-z-]+$#', $chemin, $trouve) === 1) {
            return self::PERMISSIONS['GET /' . $trouve[1] . '/widget/{widget:[a-z-]+}'];
        }

        // Verbes REST des ressources (lot ged-parite-api-3) : identifiant concret dans le chemin. La
        // route est servie par `Ged\Jonctions\RessourcesApi`, la porte réelle étant le jeton.
        if (preg_match('#^/api/v1/(etiquettes|types|champs|vues|comptes|groupes|emetteurs|emplacements|abonnements)/[0-9]+$#', $chemin, $ressource) === 1) {
            return self::PERMISSIONS[strtoupper($methode) . ' /api/v1/' . $ressource[1] . '/{id:[0-9]+}'] ?? null;
        }
        // Désactivation TOTP d'un compte (lot ged-parite-api-4) : identifiant concret dans le chemin.
        if (strtoupper($methode) === 'POST' && preg_match('#^/api/v1/comptes/[0-9]+/deactivate_totp$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /api/v1/comptes/{id:[0-9]+}/deactivate_totp'];
        }
        if (preg_match('#^/api/v1/partages/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS[strtoupper($methode) . ' /api/v1/partages/{id:[0-9]+}'] ?? null;
        }
        if (strtoupper($methode) === 'GET' && preg_match('#^/api/v1/documents/[0-9]+/partages$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /api/v1/documents/{id:[0-9]+}/partages'];
        }
        if (strtoupper($methode) === 'GET' && preg_match('#^/api/v1/taches/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /api/v1/taches/{id:[0-9]+}'];
        }
        if (strtoupper($methode) === 'GET' && preg_match('#^/api/v1/courriers/traites/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /api/v1/courriers/traites/{id:[0-9]+}'];
        }
        // Structure des workflows (dépassement M-Files) : identifiant de circuit concret dans le chemin.
        if (strtoupper($methode) === 'GET' && preg_match('#^/api/v1/workflows/structure/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /api/v1/workflows/structure/{id:[0-9]+}'] ?? null;
        }

        // Courrier (lot ged-parite-modele-2) : compte ou règle paramétré, et ses gestes.
        if (preg_match('#^/courrier/(?:comptes|regles)/[0-9]+(?:/(?:basculer|tester|traiter|connecter|revoquer))?$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /courrier/comptes/{id:[0-9]+}'];
        }

        if (strtoupper($methode) === 'GET' && preg_match('#^/documents/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /documents/{id:[0-9]+}'];
        }
        // Lot v5-documents : extraction, réintégration et conflit (identifiant concret dans le chemin).
        if (preg_match('#^/documents/[0-9]+/(extraire|extraire/annuler|reintegrer)$#', $chemin, $action) === 1) {
            return self::PERMISSIONS[strtoupper($methode) . ' /documents/{id:[0-9]+}/' . $action[1]] ?? null;
        }
        if (strtoupper($methode) === 'GET' && preg_match('#^/documents/[0-9]+/conflit$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /documents/{id:[0-9]+}/conflit'];
        }
        if (preg_match('#^/documents/[0-9]+/conflit/[a-f0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS[strtoupper($methode) . ' /documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}'] ?? null;
        }
        if (strtoupper($methode) === 'GET' && preg_match('#^/documents/[0-9]+/conflit/[a-f0-9]+/(copie|comparaison)$#', $chemin, $conflit) === 1) {
            return self::PERMISSIONS['GET /documents/{id:[0-9]+}/conflit/{conflit:[a-f0-9]+}/' . $conflit[1]] ?? null;
        }
        // Fiche de l'explorateur : identifiant concret dans le chemin (lot explorateur, 03-12-2026).
        if (strtoupper($methode) === 'GET' && preg_match('#^/explorateur/document/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /explorateur/document/{id:[0-9]+}'];
        }
        // Accès d'un document (lot v4-documents-fluent) : onglet « Accès » du volet de détails.
        if (strtoupper($methode) === 'GET' && preg_match('#^/explorateur/document/[0-9]+/acces$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /explorateur/document/{id:[0-9]+}/acces'];
        }
        // Historique des versions de la bibliothèque : identifiant concret dans le chemin.
        if (strtoupper($methode) === 'GET' && preg_match('#^/explorateur/document/[0-9]+/versions$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /explorateur/document/{id:[0-9]+}/versions'];
        }

        // Lien externe V2-12d (jeton seul, aucune session).
        if (strtoupper($methode) === 'GET' && preg_match('#^/partages/[A-Za-z0-9_-]+(/fichier)?$#', $chemin, $m) === 1) {
            return self::PERMISSIONS['GET /partages/{jeton:[A-Za-z0-9_-]+}' . ($m[1] ?? '')];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/documents/[0-9]+/partages/externe$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /documents/{id:[0-9]+}/partages/externe'];
        }
        // Espace personnel & liens de partage (lot ged-mfiles-espace-1) : identifiant/cle concret dans le chemin.
        if (strtoupper($methode) === 'POST' && preg_match('#^/documents/[0-9]+/favori(?:/retirer)?$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /documents/{id:[0-9]+}/favori' . (str_ends_with($chemin, '/retirer') ? '/retirer' : '')];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/favoris/[0-9]+/retirer$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /favoris/{id:[0-9]+}/retirer'];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/liens-partages/[0-9]+/revoquer$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /liens-partages/{id:[0-9]+}/revoquer'];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/liens-partages/cle/[A-Za-z0-9_-]+/revoquer$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /liens-partages/cle/{jeton:[A-Za-z0-9_-]+}/revoquer'];
        }
        // Lot v5-partage-courriel : renvoi et révocation d'un partage par courriel.
        if (strtoupper($methode) === 'POST' && preg_match('#^/partages-courriels/[0-9]+/(renvoyer|revoquer)$#', $chemin, $m) === 1) {
            return self::PERMISSIONS['POST /partages-courriels/{id:[0-9]+}/' . $m[1]];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/documents/[0-9]+/(notes|liens|relations|partages)$#', $chemin, $m) === 1) {
            return self::PERMISSIONS['POST /documents/{id:[0-9]+}/' . $m[1]];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/application/reconstruction-index/[0-9]+/tranche$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /application/reconstruction-index/{id:[0-9]+}/tranche'];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/application/pdfa-rattrapage/[0-9]+/tranche$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /application/pdfa-rattrapage/{id:[0-9]+}/tranche'];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/application/apercus-rattrapage/[0-9]+/tranche$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /application/apercus-rattrapage/{id:[0-9]+}/tranche'];
        }

        // Suivi d'un travail de l'API d'entrée (identifiant numérique, route sous jeton).
        if (strtoupper($methode) === 'GET' && preg_match('#^/api/v1/depots/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /api/v1/depots/{id:[0-9]+}'];
        }

        // Lot DC-apprentissage : gestes sur une règle apprise (identifiant stable dans le chemin).
        if (strtoupper($methode) === 'POST'
            && preg_match('#^/apprentissage/regle/[A-Za-z0-9_-]+/(valider|modifier|refuser)$#', $chemin, $action) === 1) {
            return self::PERMISSIONS['POST /apprentissage/regle/{id:[A-Za-z0-9_-]+}/' . $action[1]] ?? null;
        }

        if (strtoupper($methode) === 'GET') {
            if (preg_match('#^/dossiers/[0-9]+/droits$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /dossiers/{id:[0-9]+}/droits'];
            }
            foreach (['/apercu', '/apercu/fichier', '/fichier', '/pdfa', '/miniature'] as $suffixe) {
                if (preg_match('#^/documents/[0-9]+' . preg_quote($suffixe, '#') . '$#', $chemin) === 1) {
                    return self::PERMISSIONS['GET /documents/{id:[0-9]+}' . $suffixe];
                }
            }
            // Fiche document (lot ui-fiche) : téléchargement d'une version archivée.
            if (preg_match('#^/documents/[0-9]+/versions/[0-9]+/fichier$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /documents/{id:[0-9]+}/versions/{numero:[0-9]+}/fichier'];
            }
            // Objet multi-fichiers : téléchargement d'une PIÈCE nommée (nom concret dans le chemin).
            if (preg_match('#^/documents/[0-9]+/pieces/[^/]+$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /documents/{id:[0-9]+}/pieces/{nom:[^/]+}'];
            }
            // Ouvre l'éditeur graphique d'un circuit (Workflows V2-06b).
            if (preg_match('#^/workflows/circuits/[0-9]+/editeur$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /workflows/circuits/{id:[0-9]+}/editeur'];
            }
            // Édition d'un workflow du modèle Paperless (lot ged-parite-modele-1).
            if (preg_match('#^/workflows/admin/[0-9]+$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /workflows/admin/{id:[0-9]+}'];
            }
        }

        // Routes de Workflows paramétrées (une bascule de règle, un gabarit nommé).
        if (strtoupper($methode) === 'POST') {
            // Tranche d'une modification en masse (lot ged-parite-masse).
            if (preg_match('#^/bibliotheque/masse/[0-9]+/tranche$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /bibliotheque/masse/{id:[0-9]+}/tranche'];
            }
            if (preg_match('#^/dossiers/[0-9]+/droits$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /dossiers/{id:[0-9]+}/droits'];
            }
            // Bascule d'une règle de permission dynamique (lot ged-mfiles-permissions-1).
            if (preg_match('#^/permissions/regles/[0-9]+/basculer$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /permissions/regles/{id:[0-9]+}/basculer'];
            }
            if (preg_match('#^/documents/[0-9]+/versions$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /documents/{id:[0-9]+}/versions'];
            }
            if (preg_match('#^/documents/[0-9]+/versions/[0-9]+/restaurer$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /documents/{id:[0-9]+}/versions/{numero:[0-9]+}/restaurer'];
            }
            // Objet multi-fichiers : ajout d'une annexe, retrait d'une annexe (nom concret).
            if (preg_match('#^/documents/[0-9]+/pieces$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /documents/{id:[0-9]+}/pieces'];
            }
            if (preg_match('#^/documents/[0-9]+/pieces/[^/]+/retirer$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /documents/{id:[0-9]+}/pieces/{nom:[^/]+}/retirer'];
            }
            if (preg_match('#^/documents/[0-9]+/sceller$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /documents/{id:[0-9]+}/sceller'];
            }
            // Famille M-Files nº 5 (secteur Fiche) : titre, nom de fichier, verrou (identifiant concret).
            if (preg_match('#^/documents/[0-9]+/(titre|nom-fichier|verrou)$#', $chemin, $m) === 1) {
                return self::PERMISSIONS['POST /documents/{id:[0-9]+}/' . $m[1]];
            }
            if (preg_match('#^/a-traiter/[0-9]+/pages/(tourner|scinder|fusionner|retirer|annuler)$#', $chemin, $m) === 1) {
                return self::PERMISSIONS['POST /a-traiter/{id:[0-9]+}/pages/' . $m[1]];
            }
            if (preg_match('#^/imports/[0-9]+/doublon$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /imports/{id:[0-9]+}/doublon'];
            }
            if (preg_match('#^/a-traiter/[0-9]+/valider$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /a-traiter/{id:[0-9]+}/valider'];
            }
            // Enregistre le dessin d'un circuit (Workflows V2-06b ; la création exacte est déjà reconnue).
            if (preg_match('#^/workflows/circuits/[0-9]+$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /workflows/circuits/{id:[0-9]+}'];
            }
            if (preg_match('#^/workflows/regles/[0-9]+/basculer$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /workflows/regles/{id:[0-9]+}/basculer'];
            }
            // Administration d'un workflow Paperless : activer puis enregistrer (lot ged-parite-modele-1).
            if (preg_match('#^/workflows/admin/[0-9]+/basculer$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /workflows/admin/{id:[0-9]+}/basculer'];
            }
            if (preg_match('#^/workflows/admin/[0-9]+$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /workflows/admin/{id:[0-9]+}'];
            }
            // Suivi des traitements et vues enregistrées (lot ged-parite-modele-3).
            if (preg_match('#^/taches/[0-9]+/accuser$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /taches/{id:[0-9]+}/accuser'];
            }
            if (preg_match('#^/vues/[0-9]+$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /vues/{id:[0-9]+}'];
            }
            if (preg_match('#^/workflows/gabarits/[A-Za-z0-9_]+$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /workflows/gabarits/{nom}'];
            }
            // Révocation d'un appareil relié (Jonctions V2-08b).
            if (preg_match('#^/application/appareils/[0-9]+/revoquer$#', $chemin) === 1) {
                return self::PERMISSIONS['POST /application/appareils/{id:[0-9]+}/revoquer'];
            }
        }

        // API d'édition (F13) : identifiant numérique dans le chemin, route sous jeton d'appareil.
        if (preg_match('#^/api/v1/edition/documents/[0-9]+(?:/(?:fichier|versions|ouverture|signal|fermeture|secours))?$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /api/v1/edition/documents/{id:[0-9]+}'];
        }
        // Récupération d'une copie de secours depuis la fiche (session + CSRF, droit modifier).
        if (strtoupper($methode) === 'POST' && preg_match('#^/documents/[0-9]+/secours/recuperer$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /documents/{id:[0-9]+}/secours/recuperer'];
        }

        // API REST des documents (lot ged-api-documents) : identifiant (et numéro de version) dans le chemin.
        if (strtoupper($methode) === 'GET') {
            if (preg_match('#^/api/v1/documents/[0-9]+/versions/[0-9]+/fichier$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /api/v1/documents/{id:[0-9]+}/versions/{numero:[0-9]+}/fichier'];
            }
            if (preg_match('#^/api/v1/documents/[0-9]+/fichier$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /api/v1/documents/{id:[0-9]+}/fichier'];
            }
            // Lot ged-parite-api-2 : fiche fichier d'un document (identifiant concret dans le chemin).
            if (preg_match('#^/api/v1/documents/[0-9]+/metadonnees$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /api/v1/documents/{id:[0-9]+}/metadonnees'];
            }
            if (preg_match('#^/api/v1/documents/[0-9]+$#', $chemin) === 1) {
                return self::PERMISSIONS['GET /api/v1/documents/{id:[0-9]+}'];
            }
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/api/v1/documents/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /api/v1/documents/{id:[0-9]+}'];
        }
        // Lot ged-parite-api-2 : envoi d'un document par courriel (identifiant concret dans le chemin).
        if (strtoupper($methode) === 'POST' && preg_match('#^/api/v1/documents/[0-9]+/email$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /api/v1/documents/{id:[0-9]+}/email'];
        }

        // Lot ged-parite-ecrans-1 (Interface) : routes d'écran paramétrées (section de réglages, numéro
        // d'archive, restauration d'une pièce de la corbeille).
        if (strtoupper($methode) === 'GET' && preg_match('#^/reglages/[a-z-]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /reglages/{section:[a-z-]+}'];
        }
        // Lot v5-edition-poste : téléchargement de l'agent et gestes d'appairage/révocation.
        if (strtoupper($methode) === 'GET' && $chemin === '/reglages/appareils/agent') {
            return self::PERMISSIONS['GET /reglages/appareils/agent'];
        }
        if (strtoupper($methode) === 'GET' && $chemin === '/reglages/appareils/connecteur') {
            return self::PERMISSIONS['GET /reglages/appareils/connecteur'];
        }
        if (strtoupper($methode) === 'POST' && $chemin === '/reglages/appareils/appairage') {
            return self::PERMISSIONS['POST /reglages/appareils/appairage'];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/reglages/appareils/[0-9]+/revoquer$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /reglages/appareils/{id:[0-9]+}/revoquer'];
        }
        if (strtoupper($methode) === 'GET' && preg_match('#^/asn/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /asn/{id:[0-9]+}'];
        }
        if (strtoupper($methode) === 'POST' && preg_match('#^/corbeille/[0-9]+/(restaurer|purger)$#', $chemin) === 1) {
            $nom = str_ends_with($chemin, '/purger')
                ? 'POST /corbeille/{id:[0-9]+}/purger'
                : 'POST /corbeille/{id:[0-9]+}/restaurer';

            return self::PERMISSIONS[$nom];
        }
        // Lot v5-destruction : le procès-verbal est un identifiant concret dans le chemin.
        if (strtoupper($methode) === 'GET'
            && preg_match('#^/archives/destructions/[A-Za-z0-9_-]+/pv\.pdf$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /archives/destructions/{id:[A-Za-z0-9_-]+}/pv.pdf'];
        }

        // Lot v5-sources-distantes : routes paramétrées de l'écran et des gestes.
        if (strtoupper($methode) === 'GET' && preg_match('#^/sources-distantes/connexion/[a-z]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /sources-distantes/connexion/{type:[a-z]+}'];
        }
        if (strtoupper($methode) === 'GET' && preg_match('#^/sources-distantes/elements/[0-9]+$#', $chemin) === 1) {
            return self::PERMISSIONS['GET /sources-distantes/elements/{id:[0-9]+}'];
        }
        if (strtoupper($methode) === 'GET'
            && preg_match('#^/sources-distantes/elements/[0-9]+/(ouvrir|contenu|apercu)$#', $chemin, $trouve) === 1) {
            return self::PERMISSIONS['GET /sources-distantes/elements/{id:[0-9]+}/' . $trouve[1]];
        }
        if (strtoupper($methode) === 'POST'
            && preg_match('#^/sources-distantes/[0-9]+/(synchroniser|tranche|rapatrier|envoyer|deconnecter)$#', $chemin, $trouve) === 1) {
            return self::PERMISSIONS['POST /sources-distantes/{id:[0-9]+}/' . $trouve[1]] ?? null;
        }
        // Lot DC-recherche : retrait d'une recherche enregistrée (identifiant concret dans le chemin).
        if (strtoupper($methode) === 'POST'
            && preg_match('#^/recherche/enregistrees/[0-9]+/archiver$#', $chemin) === 1) {
            return self::PERMISSIONS['POST /recherche/enregistrees/{id:[0-9]+}/archiver'];
        }

        return null;
    }

    public static function estPublique(string $permission): bool
    {
        return str_starts_with($permission, 'publique:');
    }

    /** L'aperçu a son vocabulaire de route, mais ne crée pas une permission supplémentaire. */
    public static function permissionCanonique(string $permission): string
    {
        return $permission === 'document.voir' ? 'documents:lire' : $permission;
    }

    /** Niveau ACL requis par une route documentaire ; null si elle n'adresse pas encore de document. */
    public static function niveauDossierPour(string $methode, string $chemin): ?string
    {
        if (preg_match('#^/documents/[0-9]+/sceller$#', $chemin) === 1) {
            return 'gerer';
        }
        if (preg_match('#^/documents/[0-9]+/(?:notes|liens|relations|partages)(?:/externe)?$#', $chemin) === 1) {
            return 'lire';
        }
        if (preg_match('#^/dossiers/[0-9]+/droits$#', $chemin) === 1) {
            return 'gerer';
        }
        // Onglet « Accès » d'un document (lot v4-documents-fluent) : lecture du document.
        if (preg_match('#^/explorateur/document/[0-9]+/acces$#', $chemin) === 1) {
            return 'lire';
        }
        if (preg_match('#^/documents/[0-9]+/(?:versions(?:/[0-9]+/restaurer)?)$#', $chemin) === 1) {
            return 'modifier';
        }
        // Espace personnel (lot ged-mfiles-espace-1) : épingler/retirer un favori n'exige que la LECTURE.
        if (preg_match('#^/documents/[0-9]+/favori(?:/retirer)?$#', $chemin) === 1) {
            return 'lire';
        }
        if (preg_match('#^/documents/[0-9]+(?:/|$)#', $chemin) === 1) {
            return strtoupper($methode) === 'GET' || strtoupper($methode) === 'HEAD' ? 'lire' : 'modifier';
        }

        return null;
    }
}
