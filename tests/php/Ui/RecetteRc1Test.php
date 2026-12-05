<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Ui\Depot;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracles de la recette K-GED 0.7.0-rc1 (02-12-2026) : chaque défaut constaté à l'écran a son test,
 * écrit rouge avant le correctif. Les rendus passent par les vrais gabarits (`Vue`) ; les pages qui
 * portent une route passent par le vrai `Kernel` (SAPI cli, garde court-circuitée comme les autres
 * oracles unitaires).
 */
final class RecetteRc1Test extends TestCase
{
    /**
     * Base neuve = l'installation minimale des écrans de la recette. Sans ce socle, une classe lancée
     * SEULE sur une base vide rendait deux échecs d'isolation (et dix erreurs si la base n'existait
     * pas) : `/administration/*` répondait 503 faute de tables RBAC, et `/recherche?q=…` affichait
     * l'aide faute de `recherche_textes`. Ces installations sont idempotentes et ne retirent aucune
     * assertion : l'oracle reste le rendu réel des routes, pas un mock.
     */
    protected function setUp(): void
    {
        $racine = dirname(__DIR__, 3);
        $config = new Config($racine);
        Base::assurerBase($config);
        $pdo = Base::pdo($config);
        SchemaSocle::installer($pdo);
        SchemaSecurite::installer($pdo);
        RbacSchema::installer(BaseYii::connexion($config));
        SchemaRecherche::installer($pdo);
    }

    private function html(string $gabarit, array $donnees): string
    {
        return (new Vue(dirname(__DIR__, 3) . '/templates'))->html($gabarit, $donnees + ['ecran' => 'test']);
    }

    /** @return array{0:int, 1:string} */
    private function get(string $chemin): array
    {
        $reponse = $this->reponse($chemin);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    private function reponse(string $chemin): \Psr\Http\Message\ResponseInterface
    {
        $app = Kernel::creer(dirname(__DIR__, 3));

        return $app->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));
    }

    private function balise(string $html, string $testid): string
    {
        $motif = '/<[a-z][^>]*data-testid="' . preg_quote($testid, '/') . '"[^>]*>/i';
        if (preg_match($motif, $html, $trouve) !== 1) {
            self::fail("aucun élément data-testid=\"$testid\" dans le rendu");
        }

        return $trouve[0];
    }

    // ------------------------------------------------------------------ 1. Dépôt sans fichier

    public function testUnDepotSansFichierNommeLaCauseSansCodeTechnique(): void
    {
        self::assertSame('Aucun fichier choisi', Depot::messageTransfert(UPLOAD_ERR_NO_FILE),
            'le code PHP brut (4) ne doit jamais atteindre l’écran');

        $html = $this->html('ecrans/deposer.twig', [
            'csrf' => 'jeton', 'recus' => 0, 'erreur' => '',
        ]);

        self::assertStringContainsString('disabled', $this->balise($html, 'action-envoyer'),
            'En envoyer reste désactivé tant qu’aucun fichier n’est choisi');
        self::assertStringContainsString('data-testid="depot-envoyer-explication"', $html);
    }

    // ------------------------------------------------------------------ 2. À traiter, file vide

    /** @return array<string, mixed> */
    private function donneesFileVide(): array
    {
        return [
            'bilan' => ['auto' => 0, 'a_controler' => 0, 'en_cours' => 0, 'seuil' => 80, 'lots' => 0],
            'file' => [],
            'courant' => [
                'id' => 0, 'titre' => '', 'emetteur' => '', 'type' => '', 'source' => '', 'source_cle' => '',
                'confiance' => null, 'raison' => 'aucun document à contrôler', 'preuve' => '', 'date' => '',
                'montant' => null, 'etiquettes' => [], 'pages' => 0, 'texte' => [], 'rendu' => null, 'lot' => 0,
            ],
            'types' => ['Facture', 'Contrat'],
            'csrf' => 'jeton',
            'fusion' => [],
            'lotValide' => 0,
            'lotRefus' => [],
        ];
    }

    public function testUneFileVideNeMontreNiDocumentFantomeNiValidationActive(): void
    {
        $html = $this->html('ecrans/a-traiter.twig', $this->donneesFileVide());

        self::assertStringContainsString('disabled', $this->balise($html, 'action-valider'),
            'Valider une file vide ne fait rien : le bouton doit être désactivé');
        self::assertStringContainsString('data-testid="action-valider-explication"', $html);
        self::assertStringContainsString('data-testid="apercu-vide"', $html,
            'la visionneuse affiche un état vide explicite, pas une page fantôme');
        self::assertStringContainsString('data-testid="proposition-vide"', $html);
        self::assertStringNotContainsString('0 page', $html);
        self::assertStringNotContainsString('data-testid="file-a-traiter"', $html);
    }

    // ------------------------------------------------------------------ 3. Vocabulaire et sondage

    public function testATraiterParleDeFichiersDeposesEtNonDeLotsScannes(): void
    {
        $donnees = $this->donneesFileVide();
        $donnees['bilan']['en_cours'] = 2;
        $donnees['bilan']['lots'] = 2;
        $html = $this->html('ecrans/a-traiter.twig', $donnees);

        self::assertStringContainsString('fichiers déposés en cours de lecture', $html);
        self::assertStringNotContainsString('scanné', $html);
        self::assertStringNotContainsString('lot de scan', $html);
    }

    public function testLeBilanNeNommePasLesLotsCommeDesFichiers(): void
    {
        $donnees = $this->donneesFileVide();
        $donnees['bilan']['en_cours'] = 5;
        $donnees['bilan']['lots'] = 2;
        $texte = $this->texteVisible($this->html('ecrans/a-traiter.twig', $donnees));

        self::assertStringContainsString('fichiers déposés en cours de lecture', $texte);
        self::assertStringNotContainsString('2 fichier', $texte,
            'le nombre de lots ne doit pas être présenté comme un nombre de fichiers');
    }

    public function testATraiterExposeUnSondageLegerSansRechargerLaPage(): void
    {
        $reponse = $this->reponse('/a-traiter?etat=1');
        $corps = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode(), $corps);
        self::assertStringContainsString('application/json', $reponse->getHeaderLine('Content-Type'));
        $etat = json_decode($corps, true);
        self::assertIsArray($etat, 'le sondage rend un état JSON, pas la page entière');
        foreach (['a_controler', 'auto', 'en_cours', 'lots', 'fichiers'] as $cle) {
            self::assertArrayHasKey($cle, $etat);
        }

        $js = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/js/ged.js');
        self::assertStringContainsString('/a-traiter?etat=1', $js);
        self::assertStringContainsString('15000', $js);
        self::assertStringContainsString('atraiter-afficher', $js,
            'le lien « Afficher » du bandeau de sondage porte son data-testid');
    }

    // ------------------------------------------------------------------ 4. Avis « écran ordinateur »

    public function testLAvisEcranOrdinateurNEstVisibleQueSousLeSeuilMobile(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/ged.css');

        self::assertMatchesRegularExpression('/\.avis-ordinateur\s*\{[^}]*display:\s*none/s', $css,
            'sur ordinateur (1500 px), le bandeau ne doit pas s’afficher');
        $mobile = strpos($css, '@media (max-width: 768px)');
        self::assertNotFalse($mobile, 'le point de rupture mobile existe');
        self::assertMatchesRegularExpression('/\.avis-ordinateur\s*\{[^}]*display:\s*flex/s', substr($css, $mobile),
            'le bandeau revient sur téléphone');
    }

    // ------------------------------------------------------------------ 5. Libellés français

    /** @return array<string, mixed> */
    private function donneesWorkflows(): array
    {
        return [
            'installe' => true,
            'gabarits' => [],
            'circuits' => [[
                'id' => 1, 'nom' => 'Factures', 'gabarit' => null, 'actif' => true,
                'etats' => [['nom' => 'recu', 'libelle' => 'Reçu', 'initial' => true], ['nom' => 'a_valider', 'libelle' => 'À valider', 'initial' => false]],
                'transitions' => [['de' => 'recu', 'vers' => 'a_valider', 'libelle' => 'Soumettre', 'permission' => 'workflow.transition.soumettre']],
                'regles' => [['nom' => 'direction'], ['nom' => 'Facture courante']],
                // Fourni par Workflows\Ecran depuis les transitions réelles (lot recette métier).
                'diagramme' => [['de' => 'recu', 'vers' => 'a_valider', 'de_libelle' => 'Reçu', 'vers_libelle' => 'À valider',
                    'libelle' => 'Soumettre', 'permission' => 'workflow.transition.soumettre']],
            ]],
            'regles' => [[
                'id' => 1, 'nom' => 'Facture à seuil', 'declencheur' => 'document_depose', 'actif' => true, 'gabarit' => null,
                'conditions' => [['champ' => 'type', 'operateur' => 'egal', 'valeur' => 'Facture'], ['champ' => 'montant', 'operateur' => 'superieur_ou_egal', 'valeur' => '1000']],
                'actions' => [['type' => 'demander_validation']],
            ]],
            'journal' => [],
            'declencheurs' => ['document_depose' => 'Document déposé'],
            'csrf' => 'jeton',
        ];
    }

    /** Texte réellement visible : les attributs (value, data-testid) restent des contrats de formulaire. */
    private function texteVisible(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function testLesClesTechniquesDesReglagesEtDesWorkflowsSontTraduites(): void
    {
        [$code, $reglages] = $this->get('/reglages/reglages-generaux');
        self::assertSame(200, $code);
        $texteReglages = $this->texteVisible($reglages);
        foreach (['small_cards', 'large_cards', 'storage_path', 'correspondent', 'title_custom'] as $cle) {
            self::assertStringNotContainsString($cle, $texteReglages, "la clé interne « $cle » ne doit pas être visible");
        }
        self::assertStringContainsString('Petites cartes', $texteReglages);
        self::assertStringContainsString('Dossier de stockage', $texteReglages);
        self::assertStringContainsString('Titre personnalisé', $texteReglages);

        // Les règles ont quitté l'écran utilisateur (verdict v5) : leurs libellés se vérifient dans
        // l'administration, la transition reste lisible dans le volet du circuit sélectionné.
        $donnees = $this->donneesWorkflows();
        $donnees['onglet'] = 'circuits';
        $donnees['circuit_selectionne'] = $donnees['circuits'][0];
        $utilisateur = $this->html('ecrans/workflows.twig', $donnees);
        $texteUtilisateur = $this->texteVisible($utilisateur);
        self::assertStringContainsString('Soumettre', $texteUtilisateur);

        $admin = $this->html('ecrans/workflows-admin.twig', $donnees + [
            'workflows' => [], 'actions' => [], 'filtres' => [], 'champs' => [],
        ]);
        $texteWorkflows = $this->texteVisible($admin);
        foreach (['superieur_ou_egal', 'demander_validation', 'workflow.transition.soumettre'] as $cle) {
            self::assertStringNotContainsString($cle, $texteWorkflows, "la clé interne « $cle » ne doit pas être visible");
        }
        self::assertStringNotContainsString('>egal<', $admin);
        self::assertStringContainsString('est supérieur ou égal à', $texteWorkflows);
        self::assertStringContainsString('Demander une validation', $texteWorkflows);

        [$codeAsn, $asn] = $this->get('/asn');
        self::assertSame(200, $codeAsn);
        self::assertStringNotContainsString('(F12)', $asn, 'aucune référence de lot à l’écran');
    }

    public function testLEcranDesVuesTraduitLesClesDesReglages(): void
    {
        [$code, $html] = $this->get('/vues');
        self::assertSame(200, $code);
        $texte = $this->texteVisible($html);

        foreach (['small_cards', 'large_cards', 'storage_path', 'correspondent', 'title_custom',
            'document_type', 'page_count', 'custom_fields'] as $cle) {
            self::assertStringNotContainsString($cle, $texte, "la clé interne « $cle » ne doit pas être visible");
        }
        self::assertStringContainsString('Petites cartes', $texte);
        self::assertStringContainsString('Dossier de stockage', $texte);
        self::assertStringContainsString('Titre personnalisé', $texte);
    }

    public function testLeGabaritDUnCircuitEstNommeEnFrancais(): void
    {
        $donnees = $this->donneesWorkflows();
        $donnees['circuits'][0]['gabarit'] = 'facture_a_seuil';
        $donnees['circuits'][0]['regles'] = [['nom' => 'Facture élevée', 'gabarit' => 'facture_a_seuil']];
        $donnees['regles'][0]['gabarit'] = 'facture_a_seuil';
        $donnees['regles'][0]['actions'][0]['circuit'] = 'facture_a_seuil';

        // Le nom du gabarit est rendu dans l'administration (les règles y vivent depuis le verdict v5).
        $texte = $this->texteVisible($this->html('ecrans/workflows-admin.twig', $donnees + [
            'workflows' => [], 'actions' => [], 'filtres' => [], 'champs' => [],
        ]));

        self::assertStringNotContainsString('facture_a_seuil', $texte, 'le gabarit est nommé, pas sa clé interne');
        self::assertStringContainsString('Facture à seuil', $texte);
    }

    public function testLAdministrationDesWorkflowsNommeSesTypes(): void
    {
        $html = $this->html('ecrans/workflows-admin.twig', [
            'installe' => true,
            'workflows' => [[
                'id' => 1, 'nom' => 'Contrôle', 'ordre' => 1, 'actif' => true,
                'declencheurs' => ['document_ajoute — Filtre : *facture*'],
                'actions' => ['affectation'],
                'derniere_execution' => null,
            ]],
            'declencheurs' => [0 => 'consommation', 1 => 'document_ajoute', 2 => 'document_mis_a_jour', 3 => 'planifie'],
            'actions' => [0 => 'affectation', 1 => 'retrait', 2 => 'courriel', 3 => 'webhook', 4 => 'suppression'],
            'filtres' => ['aucun' => 'Aucun filtre'],
            'champs' => ['titre' => 'Titre'],
            'csrf' => 'jeton',
        ]);
        $texte = $this->texteVisible($html);
        foreach (['consommation', 'document_ajoute', 'document_mis_a_jour', 'planifie',
            'affectation', 'retrait', 'courriel', 'webhook', 'suppression'] as $cle) {
            self::assertStringNotContainsString($cle, $texte, "la clé interne « $cle » ne doit pas être visible");
        }
        self::assertStringContainsString('Document ajouté', $texte);
        self::assertStringContainsString('Affectation', $texte);
        self::assertStringContainsString('Document ajouté — Filtre : *facture*', $texte);

        $edition = $this->html('ecrans/workflows-admin-edition.twig', [
            'workflow' => ['id' => 1, 'nom' => 'Contrôle', 'ordre' => 1, 'actif' => true],
            'resume' => [
                'declencheurs' => ['document_ajoute — Filtre : *facture*'],
                'actions' => ['affectation'],
            ],
            'executions' => [[
                'id' => 1, 'run_at' => '2026-12-02T10:00:00+01:00', 'type' => 1,
                'document_id' => 7, 'auteur' => 'admin',
            ]],
            'declencheurs' => [0 => 'consommation', 1 => 'document_ajoute'],
            'csrf' => 'jeton',
        ]);
        $texteEdition = $this->texteVisible($edition);
        self::assertStringNotContainsString('document_ajoute', $texteEdition);
        self::assertStringNotContainsString('affectation', $texteEdition);
        self::assertStringContainsString('Document ajouté — Filtre : *facture*', $texteEdition);
        self::assertStringContainsString('Affectation', $texteEdition);
        self::assertStringNotContainsString('type 1', $texteEdition, 'le type d’exécution est nommé, pas son code');
        self::assertStringContainsString('type Document ajouté', $texteEdition);
    }

    public function testLEcranDesJournauxNommeSesActionsEtSonContexte(): void
    {
        $html = $this->html('ecrans/journaux.twig', [
            'total_journal' => 1,
            'sources' => [['nom' => 'audit', 'existe' => true]],
            'erreur' => null,
            'lignes' => 100,
            'action' => '',
            'actions' => ['changement_role'],
            'entrees' => [[
                'horodatage' => '2026-12-02T10:00:00+01:00',
                'action' => 'changement_role',
                'utilisateur' => 'admin',
                'contexte' => ['document' => 7, 'action' => 'etiquettes_ajouter'],
                'source' => 'audit',
            ]],
            'csrf' => 'jeton',
        ]);
        $texte = $this->texteVisible($html);

        self::assertStringNotContainsString('changement_role', $texte);
        self::assertStringContainsString('Changement de rôle', $texte);
        // Lot v5-admin : le contexte vit dans le volet de détails (data-detail), un champ par ligne,
        // plus jamais « Document=7 » dans le texte visible.
        self::assertStringNotContainsString('document=7', $texte);
        self::assertStringContainsString('data-volet-champs', $html);
        self::assertMatchesRegularExpression('/data-detail="[^"]*Document/', $html);
        self::assertStringContainsString('etiquettes_ajouter', $html);
    }

    // ------------------------------------------------------------------ 6. Corbeille

    public function testLaCorbeilleNommeLeProduitJamaisGEDv2(): void
    {
        [$code, $html] = $this->get('/corbeille');
        self::assertSame(200, $code);
        $texte = $this->texteVisible($html);
        self::assertStringNotContainsString('GEDv2', $texte, 'le nom du produit vient de produit.json');
        self::assertStringContainsString('K-GED', $texte);
    }

    // ------------------------------------------------------------------ 7. Libellés, chemins, accords

    private function elementTexte(string $html, string $testid): string
    {
        $motif = '/<[a-z][^>]*data-testid="' . preg_quote($testid, '/') . '"[^>]*>(.*?)<\/[a-z]+>/is';
        if (preg_match($motif, $html, $trouve) !== 1) {
            self::fail("aucun contenu data-testid=\"$testid\" dans le rendu");
        }

        return trim($this->texteVisible($trouve[1]));
    }

    public function testLesLibellesLesCheminsEtLesAccordsDeLaRecetteSontExacts(): void
    {
        $donnees = $this->donneesFileVide();
        $courant = $donnees['courant'];
        $courant['id'] = 7;
        $courant['titre'] = 'Pièce sans émetteur';
        $courant['date'] = '2026-03-04';
        $courant['type'] = '';
        $courant['emetteur'] = '';
        // Le rangement est désormais calculé par la SOURCE UNIQUE serveur (PropositionDocument) : le
        // gabarit affiche `dossier` tel quel. Le comportement vérifié reste « aucun segment vide, pas
        // de barre double ».
        $courant['dossier'] = '2026/À_classer';
        $donnees['file'] = [$courant];
        $donnees['courant'] = $courant;

        $rangement = $this->elementTexte($this->html('ecrans/a-traiter.twig', $donnees), 'chemin-rangement');
        self::assertStringNotContainsString('//', $rangement, 'aucune barre double dans le rangement : ' . $rangement);
        self::assertSame('2026/À_classer/', $rangement);

        $donneesWorkflows = $this->donneesWorkflows();
        $donneesWorkflows['onglet'] = 'circuits';
        $donneesWorkflows['circuit_selectionne'] = $donneesWorkflows['circuits'][0];
        $workflows = $this->html('ecrans/workflows.twig', $donneesWorkflows);
        $texte = $this->texteVisible($workflows);
        self::assertStringNotContainsString('directionFacture courante', $texte,
            'les règles rattachées ne sont jamais collées l’une à l’autre');
        self::assertStringContainsString('Reçu', $texte, 'l’état « recu » s’écrit avec sa cédille');
        self::assertSame(0, preg_match('/\brecu\b/u', $texte), 'la clé brute recu ne doit pas rester');

        // Le journal a quitté l'écran utilisateur : son état vide se vérifie dans l'administration.
        $admin = $this->html('ecrans/workflows-admin.twig', $donneesWorkflows + [
            'workflows' => [], 'actions' => [], 'filtres' => [], 'champs' => [],
        ]);
        $texteAdmin = $this->texteVisible($admin);
        self::assertStringNotContainsString('0 dernières entrées', $texteAdmin, 'zéro entrée se dit, ne s’accorde pas');
        self::assertStringContainsString('aucune entrée', mb_strtolower($texteAdmin));

        // Fonds isolé : l'écran initialise désormais le manifeste au premier affichage (rc2), il ne
        // doit pas écrire `.depot-fileserver` dans le corpus partagé des tests.
        $storageAvant = getenv('STORAGE_ROOT');
        $fondsIsole = sys_get_temp_dir() . '/gedv2-rc1-depot-' . bin2hex(random_bytes(4));
        mkdir($fondsIsole, 0775, true);
        putenv('STORAGE_ROOT=' . $fondsIsole);
        try {
            [$code, $depot] = $this->get('/depot-fileserver');
        } finally {
            $storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $storageAvant);
            @unlink($fondsIsole . '/.depot-fileserver/empreintes.json');
            @rmdir($fondsIsole . '/.depot-fileserver');
            @rmdir($fondsIsole);
        }
        self::assertSame(200, $code);
        $garantie = $this->elementTexte($depot, 'depot-fileserver-garantie');
        self::assertStringNotContainsString('\\', $garantie, 'le chemin Windows est normalisé : ' . $garantie);
        self::assertStringNotContainsString('//', $garantie, 'aucune barre double dans le chemin : ' . $garantie);
    }

    // ------------------------------------------------------------------ 8. Titres d'onglet

    public function testChaqueEcranDAdministrationDefinitSonTitreDOnglet(): void
    {
        $ecrans = [
            '/administration/comptes' => 'Personnes',
            '/administration/groupes' => 'Groupes',
            '/administration/roles' => 'Rôles',
            '/permissions' => 'Permissions',
        ];
        foreach ($ecrans as $chemin => $titre) {
            [$code, $html] = $this->get($chemin);
            self::assertSame(200, $code, $chemin);
            self::assertStringContainsString('<title>' . $titre . ' · K-GED</title>', $html,
                "l’écran $chemin porte son propre titre d’onglet");
        }
    }

    // ------------------------------------------------------------------ 9. Recherche sans requête

    public function testUneRechercheSansRequeteAfficheUneAidePasUnEchec(): void
    {
        [$code, $html] = $this->get('/recherche');
        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="recherche-aide"', $html);
        self::assertStringContainsString('facture', mb_strtolower($this->texteVisible($html)));
        self::assertStringNotContainsString('data-testid="recherche-vide"', $html);
        self::assertStringNotContainsString('Aucun document ne correspond', $html);

        [, $vide] = $this->get('/recherche?q=zzzz-introuvable-rc1');
        self::assertStringContainsString('data-testid="recherche-vide"', $vide);
        self::assertStringNotContainsString('data-testid="recherche-aide"', $vide);
    }

    // ------------------------------------------------------------------ 10. Adresse inconnue

    public function testUneAdresseInconnueRendUnePage404SansEcrireDansLeJournal(): void
    {
        $dossier = 'var/securite-rc1-' . bin2hex(random_bytes(4));
        $ancien = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $dossier);
        $audit = dirname(__DIR__, 3) . '/' . $dossier . '/audit.ndjson';
        try {
            // `X-GED-Teste-Garde: 1` force la garde réelle (comme le SAPI HTTP des parcours navigateur).
            $app = Kernel::creer(dirname(__DIR__, 3));
            $requete = (new ServerRequestFactory())->createServerRequest('GET', '/nulle-part-rc1')
                ->withHeader('X-GED-Teste-Garde', '1');
            $reponse = $app->handle($requete);
            $html = (string) $reponse->getBody();

            self::assertSame(404, $reponse->getStatusCode(), 'une adresse inconnue est introuvable, pas interdite');
            self::assertStringContainsString('data-testid="erreur"', $html);
            self::assertStringContainsString('data-testid="erreur-retour"', $html,
                'le retour à l’accueil est un geste : il porte son data-testid');
            self::assertStringContainsString('Page introuvable', $html);
            self::assertStringNotContainsString('route sans permission déclarée', $html);
            self::assertFalse(is_file($audit) && str_contains((string) file_get_contents($audit), '/nulle-part-rc1'),
                'un 404 n’est pas un refus : il ne va pas au journal d’audit');
        } finally {
            if (is_file($audit)) {
                @unlink($audit);
            }
            @rmdir(dirname($audit));
            putenv($ancien === false ? 'SECURITE_DOSSIER' : 'SECURITE_DOSSIER=' . $ancien);
        }
    }

    // ------------------------------------------------------------------ 11. Barre d'actions groupées

    public function testLaBibliothequeRedirigeVersDocumentsLaSeuleBibliotheque(): void
    {
        // Lot « une seule bibliothèque » : l'écran séparé n'existe plus. L'ancienne adresse répond
        // 302 vers Documents en conservant ses paramètres utiles — le comportement vérifié est la
        // redirection, pas le balisage d'un écran retiré.
        $reponse = $this->reponse('/bibliotheque?vue=3&type=Contrat');
        self::assertSame(302, $reponse->getStatusCode());
        self::assertSame('/documents?vue=3&type=Contrat', $reponse->getHeaderLine('Location'));
    }

    // ------------------------------------------------------------------ 12. Icônes distinctes

    private function iconeSvg(string $html, string $testid): string
    {
        $motif = '/<a[^>]*data-testid="' . preg_quote($testid, '/') . '"[^>]*>(.*?)<\/a>/is';
        if (preg_match($motif, $html, $lien) !== 1) {
            self::fail("aucun lien data-testid=\"$testid\" dans le rendu");
        }
        if (preg_match('/<svg\b.*?<\/svg>/is', $lien[1], $svg) !== 1) {
            self::fail("le lien data-testid=\"$testid\" n’a pas d’icône");
        }

        return (string) preg_replace('/\s+/', ' ', $svg[0]);
    }

    public function testChaqueEntreeDeMenuPorteUneIconeDistincte(): void
    {
        $vue = new Vue(dirname(__DIR__, 3) . '/templates');
        $vue->definirContexteRail(null, false, ['*']);
        $html = $vue->html('securite/roles.twig', ['ecran' => 'roles', 'csrf' => '', 'roles' => []]);

        // Depuis le lot v5-admin, le rail commun porte « Personnes et groupes » (comptes) et non plus
        // des entrées séparées Rôles / Permissions : ce sont les entrées RÉELLES du rail qui sont ici
        // vérifiées, chacune avec une icône distincte.
        $ids = ['menu-archives', 'menu-depot-fileserver', 'menu-journaux', 'menu-instantanes', 'menu-comptes', 'menu-application'];
        $icones = [];
        foreach ($ids as $id) {
            $icones[$id] = $this->iconeSvg($html, $id);
        }
        self::assertCount(count($ids), array_unique($icones),
            'Archives, Dépôt fichier, Journaux, Rôles, Permissions et Application ont chacun leur icône');
    }

    /** Garde de la consigne transverse : aucun titre d'onglet ne code le nom du produit en dur. */
    public function testAucunTitreDOngletNeCodeLeNomDuProduitEnDur(): void
    {
        foreach (['/corbeille', '/nulle-part-rc1'] as $chemin) {
            [, $html] = $this->get($chemin);
            self::assertStringContainsString('· K-GED</title>', $html, $chemin);
            self::assertStringNotContainsString('· GED</title>', $html, $chemin);
        }
    }
}
