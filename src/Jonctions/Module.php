<?php

declare(strict_types=1);

namespace Ged\Jonctions;

use Ged\Base;
use Ged\Config;
use Ged\Ingestion\Fabrique;
use Ged\Ingestion\Travaux;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\DepotFichiers;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;

/**
 * Point d'entrée autonome du secteur Jonctions, appelé automatiquement par Kernel.
 *
 * L'API d'entrée et l'appairage vérifient leur propre jeton (hors session) ; leurs routes sont déclarées
 * dans `Ged\Securite\DroitsRoutes` comme publiques au sens de la session, la porte réelle étant le jeton.
 * Les écrans (`/profil`) passent, eux, par la session normale. Depuis V2-08c, la liaison part de la GED :
 * l'ancienne route `/appairage` (poussée par CMM) redirige vers Mon profil.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $pdo = Base::pdo($config);
        $zoneApi = Fabrique::zoneTravail($config) . '/api';

        $mailer = Mailer::depuisConfig($config);
        $jetons = new Jetons($pdo);
        $droits = new DroitsDossiers($pdo);
        $dossiers = new Dossiers($pdo, $droits);
        $profil = new Profil($pdo, $mailer);
        $appairage = new Appairage($jetons, $pdo, $dossiers, $profil, $mailer, $config->get('GED_NOM', 'GEDv2'));

        $sourceApi = new SourceApi($zoneApi, new Travaux($pdo), $pdo);
        $depotDossier = new DepotDossier(new DepotFichiers($config), $zoneApi, $pdo);
        $tailleMax = (int) $config->get('API_DEPOT_MAX_OCTETS', (string) DepotApi::TAILLE_MAX_DEFAUT);
        $api = new DepotApi($jetons, $sourceApi, $pdo, $dossiers, $depotDossier, $tailleMax);
        // API REST des documents (lot ged-api-documents) : jetons liés à un compte, portées lecture/écriture.
        $apiDocuments = new DocumentsApi($config, $jetons, $sourceApi, $depotDossier, $droits, $tailleMax);
        // Compléments de l'API (lot ged-parite-api-2), même porte que DocumentsApi (ApiJeton partagé).
        $apiJeton = new ApiJeton($config, $jetons, $droits);
        $pariteApi = new PariteApi($config, $apiJeton, $mailer, $droits);
        // Abonnements webhook (parité SharePoint, lot ged-sharepoint-webhooks) : même porte jeton.
        $abonnementsApi = new AbonnementsApi($config, $apiJeton);
        // Demandes de classification (parité SharePoint Syntex, multi-agents) : même porte jeton.
        $classificationApi = new ClassificationApi($config, $apiJeton);
        $appairageApi = new AppairageApi($appairage, $jetons);
        // Verbes REST des ressources (lot ged-parite-api-3), même porte que DocumentsApi/PariteApi.
        $ressources = new RessourcesApi($config, $apiJeton);
        $ecranProfil = new EcranProfil($vue, $profil, $appairage, $jetons);
        $ecranJonctions = new EcranJonctions($jetons);

        // API sous jeton (hors session).
        $app->post('/api/v1/depots', [$api, 'deposer']);
        $app->get('/api/v1/depots/{id:[0-9]+}', [$api, 'etat']);
        $app->get('/api/v1/dossiers', [$api, 'dossiers']);
        $app->post('/api/v1/appairage/jeton', [$appairageApi, 'echanger']);
        $app->get('/api/v1/appairage/moi', [$appairageApi, 'moi']);
        $app->delete('/api/v1/appairage/moi', [$appairageApi, 'revoquer']);

        // API REST des documents (lot ged-api-documents), même porte que le dépôt : le jeton.
        $app->get('/api/v1/documents', [$apiDocuments, 'lister']);
        $app->post('/api/v1/documents', [$apiDocuments, 'deposer']);
        $app->get('/api/v1/documents/{id:[0-9]+}', [$apiDocuments, 'lire']);
        $app->post('/api/v1/documents/{id:[0-9]+}', [$apiDocuments, 'modifier']);
        $app->get('/api/v1/documents/{id:[0-9]+}/fichier', [$apiDocuments, 'fichier']);
        $app->get('/api/v1/documents/{id:[0-9]+}/versions/{numero:[0-9]+}/fichier', [$apiDocuments, 'fichierVersion']);
        $app->get('/api/v1/types', [$apiDocuments, 'types']);
        $app->get('/api/v1/etiquettes', [$apiDocuments, 'etiquettes']);
        $app->get('/api/v1/emetteurs', [$apiDocuments, 'emetteurs']);
        $app->get('/api/v1/vues', [$apiDocuments, 'vues']);
        // Compléments de parité (lot ged-parite-api-2) : même porte que l'API des documents.
        $app->get('/api/v1/champs', [$pariteApi, 'champs']);
        $app->get('/api/v1/partages', [$pariteApi, 'partages']);
        $app->get('/api/v1/statistiques', [$pariteApi, 'statistiques']);
        $app->get('/api/v1/next_asn', [$pariteApi, 'nextAsn']);
        $app->get('/api/v1/autocomplete', [$pariteApi, 'autocomplete']);
        // Abonnements webhook (parité SharePoint) : CRUD + révocation datée.
        $app->get('/api/v1/abonnements', [$abonnementsApi, 'lister']);
        $app->post('/api/v1/abonnements', [$abonnementsApi, 'creer']);
        $app->get('/api/v1/abonnements/{id:[0-9]+}', [$abonnementsApi, 'lire']);
        $app->put('/api/v1/abonnements/{id:[0-9]+}', [$abonnementsApi, 'remplacer']);
        $app->patch('/api/v1/abonnements/{id:[0-9]+}', [$abonnementsApi, 'remplacer']);
        $app->delete('/api/v1/abonnements/{id:[0-9]+}', [$abonnementsApi, 'revoquer']);
        // Demandes de classification (parité SharePoint Syntex) : l'agent demande, le fonds répond.
        $app->post('/api/v1/classification/fichier', [$classificationApi, 'fichier']);
        $app->post('/api/v1/classification/dossier', [$classificationApi, 'dossier']);
        $app->post('/api/v1/documents/selection_data', [$pariteApi, 'selectionData']);
        $app->get('/api/v1/documents/{id:[0-9]+}/metadonnees', [$pariteApi, 'metadonneesDocument']);
        $app->post('/api/v1/documents/{id:[0-9]+}/email', [$pariteApi, 'emailDocument']);
        $app->post('/api/v1/documents/email', [$pariteApi, 'emailDocuments']);
        $app->post('/api/v1/documents/bulk_edit', [$pariteApi, 'bulkEdit']);
        $app->post('/api/v1/documents/bulk_download', [$pariteApi, 'bulkDownload']);
        $app->post('/api/v1/dossiers/tester', [$pariteApi, 'dossierTester']);
        // Verbes REST des ressources et vues annexes (lot ged-parite-api-3) : même porte jeton.
        $app->get('/api/v1/etiquettes/{id:[0-9]+}', [$ressources, 'etiquetteLire']);
        $app->post('/api/v1/etiquettes', [$ressources, 'etiquetteCreer']);
        $app->put('/api/v1/etiquettes/{id:[0-9]+}', [$ressources, 'etiquetteRemplacer']);
        $app->patch('/api/v1/etiquettes/{id:[0-9]+}', [$ressources, 'etiquetteModifier']);
        $app->delete('/api/v1/etiquettes/{id:[0-9]+}', [$ressources, 'etiquetteDesactiver']);
        $app->get('/api/v1/types/{id:[0-9]+}', [$ressources, 'typeLire']);
        $app->post('/api/v1/types', [$ressources, 'typeCreer']);
        $app->put('/api/v1/types/{id:[0-9]+}', [$ressources, 'typeRemplacer']);
        $app->patch('/api/v1/types/{id:[0-9]+}', [$ressources, 'typeModifier']);
        $app->delete('/api/v1/types/{id:[0-9]+}', [$ressources, 'typeDesactiver']);
        $app->get('/api/v1/champs/{id:[0-9]+}', [$ressources, 'champLire']);
        $app->post('/api/v1/champs', [$ressources, 'champCreer']);
        $app->put('/api/v1/champs/{id:[0-9]+}', [$ressources, 'champRemplacer']);
        $app->patch('/api/v1/champs/{id:[0-9]+}', [$ressources, 'champModifier']);
        $app->delete('/api/v1/champs/{id:[0-9]+}', [$ressources, 'champDesactiver']);
        $app->get('/api/v1/vues/{id:[0-9]+}', [$ressources, 'vueLire']);
        $app->post('/api/v1/vues', [$ressources, 'vueCreer']);
        $app->put('/api/v1/vues/{id:[0-9]+}', [$ressources, 'vueRemplacer']);
        $app->patch('/api/v1/vues/{id:[0-9]+}', [$ressources, 'vueModifier']);
        $app->delete('/api/v1/vues/{id:[0-9]+}', [$ressources, 'vueDesactiver']);
        // Correspondants (registre des émetteurs) et emplacements de classement — lot ged-parite-final-1.
        $app->get('/api/v1/emetteurs/{id:[0-9]+}', [$ressources, 'emetteurLire']);
        $app->post('/api/v1/emetteurs', [$ressources, 'emetteurCreer']);
        $app->put('/api/v1/emetteurs/{id:[0-9]+}', [$ressources, 'emetteurRemplacer']);
        $app->patch('/api/v1/emetteurs/{id:[0-9]+}', [$ressources, 'emetteurModifier']);
        $app->delete('/api/v1/emetteurs/{id:[0-9]+}', [$ressources, 'emetteurDesactiver']);
        $app->get('/api/v1/emplacements', [$ressources, 'emplacementsLister']);
        $app->get('/api/v1/emplacements/{id:[0-9]+}', [$ressources, 'emplacementLire']);
        $app->post('/api/v1/emplacements', [$ressources, 'emplacementCreer']);
        $app->put('/api/v1/emplacements/{id:[0-9]+}', [$ressources, 'emplacementRemplacer']);
        $app->patch('/api/v1/emplacements/{id:[0-9]+}', [$ressources, 'emplacementModifier']);
        $app->delete('/api/v1/emplacements/{id:[0-9]+}', [$ressources, 'emplacementDesactiver']);
        $app->get('/api/v1/comptes', [$ressources, 'comptesLister']);
        $app->post('/api/v1/comptes', [$ressources, 'compteCreer']);
        $app->get('/api/v1/comptes/{id:[0-9]+}', [$ressources, 'compteLire']);
        $app->put('/api/v1/comptes/{id:[0-9]+}', [$ressources, 'compteRemplacer']);
        $app->patch('/api/v1/comptes/{id:[0-9]+}', [$ressources, 'compteModifier']);
        $app->delete('/api/v1/comptes/{id:[0-9]+}', [$ressources, 'compteDesactiver']);
        $app->get('/api/v1/groupes', [$ressources, 'groupesLister']);
        $app->post('/api/v1/groupes', [$ressources, 'groupeCreer']);
        $app->get('/api/v1/groupes/{id:[0-9]+}', [$ressources, 'groupeLire']);
        $app->put('/api/v1/groupes/{id:[0-9]+}', [$ressources, 'groupeRemplacer']);
        $app->patch('/api/v1/groupes/{id:[0-9]+}', [$ressources, 'groupeModifier']);
        $app->delete('/api/v1/groupes/{id:[0-9]+}', [$ressources, 'groupeDesactiver']);
        $app->post('/api/v1/partages', [$ressources, 'partageCreer']);
        $app->get('/api/v1/partages/{id:[0-9]+}', [$ressources, 'partageLire']);
        $app->put('/api/v1/partages/{id:[0-9]+}', [$ressources, 'partageModifier']);
        $app->patch('/api/v1/partages/{id:[0-9]+}', [$ressources, 'partageModifier']);
        $app->delete('/api/v1/partages/{id:[0-9]+}', [$ressources, 'partageSupprimer']);
        $app->get('/api/v1/documents/{id:[0-9]+}/partages', [$ressources, 'partagesDocument']);
        $app->get('/api/v1/corbeille', [$ressources, 'corbeilleLire']);
        $app->post('/api/v1/corbeille', [$ressources, 'corbeilleAction']);
        $app->get('/api/v1/taches', [$ressources, 'tachesLister']);
        $app->post('/api/v1/taches/acknowledge', [$ressources, 'tachesAccuser']);
        $app->post('/api/v1/taches/run', [$ressources, 'tachesExecuter']);
        // Statut temps réel (StatusConsumer de Paperless) : flux SSE léger, un appel court (lot final-1).
        $app->get('/api/v1/taches/statut/evenements', [$ressources, 'tachesEvenements']);
        $app->get('/api/v1/taches/{id:[0-9]+}', [$ressources, 'tacheLire']);
        $app->get('/api/v1/courriers/traites/{id:[0-9]+}', [$ressources, 'courrierTraiteLire']);
        $app->get('/api/v1/profil', [$ressources, 'profilLire']);
        $app->patch('/api/v1/profil', [$ressources, 'profilModifier']);
        $app->post('/api/v1/jetons', [$ressources, 'jetonCreer']);
        $app->get('/api/v1/preferences', [$ressources, 'preferencesLire']);
        $app->post('/api/v1/preferences', [$ressources, 'preferencesEnregistrer']);
        // Double authentification TOTP (lot ged-parite-api-4) : même porte jeton.
        $app->get('/api/v1/profil/totp', [$ressources, 'totpLire']);
        $app->post('/api/v1/profil/totp', [$ressources, 'totpActiver']);
        $app->delete('/api/v1/profil/totp', [$ressources, 'totpDesactiver']);
        $app->post('/api/v1/comptes/{id:[0-9]+}/deactivate_totp', [$ressources, 'compteDesactiverTotp']);
        // Jeton d'API par identifiants (lot ged-parite-api-4) : hors jeton, c'est la route qui le délivre.
        $app->post('/api/v1/token', [$ressources, 'jetonObtenir']);
        // État système et version installée (lot ged-parite-api-4), même porte jeton.
        $app->get('/api/v1/statut', [$ressources, 'statutSysteme']);
        $app->get('/api/v1/version', [$ressources, 'versionDistante']);
        // Configuration applicative (lecture), logo et favicon (lot ged-parite-api-4).
        $app->get('/api/v1/configuration', [$ressources, 'configurationLire']);
        $app->post('/api/v1/configuration', [$ressources, 'configurationCreer']);
        $app->put('/api/v1/configuration', [$ressources, 'configurationRemplacer']);
        $app->patch('/api/v1/configuration', [$ressources, 'configurationModifier']);
        $app->delete('/api/v1/configuration', [$ressources, 'configurationSupprimer']);
        $app->get('/favicon', [$ressources, 'favicon']);
        $app->get('/logo', [$ressources, 'logo']);

        // Écrans sous session normale : Mon profil porte l'adresse et la liste des appareils reliés.
        $app->get('/profil', [$ecranProfil, 'afficher']);
        $app->post('/profil/mail', [$ecranProfil, 'definirMail']);
        $app->get('/profil/mail/verifier', [$ecranProfil, 'verifierMail']);
        $app->post('/profil/appairage', [$ecranProfil, 'relier']);

        // Ancien parcours URL (CMM poussait l'utilisateur vers la GED) : remplacé, on redirige.
        $app->get('/appairage', static fn (Requete $q, Reponse $r): Reponse => $r->withHeader('Location', '/profil')->withStatus(302));
        $app->post('/appairage', static fn (Requete $q, Reponse $r): Reponse => $r->withHeader('Location', '/profil')->withStatus(303));
        $app->get('/application/appareils', [$ecranJonctions, 'appareils']);
        $app->post('/application/appareils/{id:[0-9]+}/revoquer', [$ecranJonctions, 'revoquerAppareil']);
    }
}
