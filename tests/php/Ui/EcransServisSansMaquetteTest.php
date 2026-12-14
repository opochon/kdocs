<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Kernel;
use Ged\Tests\Archivage\SupportArchivage;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle R4 (vague 2, point 7) : aucun écran SERVI ne contient un texte de développeur
 * ni une donnée de maquette. Les écrans lisent les vraies données ou affichent un état
 * vide propre.
 *
 * Le test parcourt les routes d'écran (rendues par le noyau, base de test, fonds
 * éphémère) et cherche dans le TEXTE AFFICHÉ les marqueurs interdits : liens de
 * maquette (`dc.html`), textes de chantier (`TODO`, `maquette`, `prochain lot`),
 * noms et pièces fictifs des gabarits, compteurs figés des onglets, codes de statut
 * techniques. Les scripts et les attributs ne sont pas du texte affiché.
 */
final class EcransServisSansMaquetteTest extends TestCase
{
    use SupportArchivage;

    /** Routes d'écran sans paramètre, servies à un administrateur connecté. */
    private const ROUTES = [
        '/a-traiter', '/documents', '/recherche', '/partages-avec-moi', '/corbeille',
        '/journaux', '/metadonnees', '/administration/comptes', '/administration/groupes',
        '/administration/roles', '/administration/matrice', '/depot-fileserver',
        '/workflows', '/workflows/admin', '/imports', '/archives', '/instantanes',
        '/application', '/reglages', '/reglages/appareils', '/courrier', '/coffre',
        '/tableau-de-bord', '/taches', '/vues', '/profil', '/favoris',
    ];

    /** Textes de développeur ou de maquette interdits dans le texte affiché. */
    private const MARQUEURS = [
        // Liens et traces de la maquette générée.
        'dc.html',
        'prochain lot',
        'TODO',
        'FIXME',
        'lorem ipsum',
        'placeholder de démonstration',
        // Noms et pièces fictifs des gabarits.
        'Sophie M.',
        'Luc R.',
        'Marie B.',
        'marie.b@exemple.ch',
        'Bonjour Olivier',
        'Vendredi 4 décembre',
        'Facture n° 3001',
        'Facture n° 3920',
        'Exemple Sàrl',
        'Contrat de maintenance informatique 2027',
        'Contrat_maintenance_2027.docx',
        'ARC-2026-00412',
        'CM-2027-04',
        'Prestation principale',
        '4 800.00',
        "4'800.00", // même donnée de maquette au format suisse (avis du 14.12)
        'Windows Server 2022',
        "Extrait par vous jusqu'à 17:00",
        'dernier passage il y a 40 s',
        // Compteurs figés des onglets de la maquette.
        'Avec moi (6)', 'Par moi (4)', 'Liens publics (2)',
        'Mes tâches (3)', 'Suivis par moi (5)', 'Circuits (4)',
        'Documents archivés (1 204)', 'Échéances de conservation (9)', 'Paquets exportés (3)',
        'Instantanés (168)', 'Listes de valeurs (6)', 'Étiquettes (24)',
        'Types de document (12)',
        // Textes de chantier visibles.
        'donnée de maquette', 'donnees de maquette', 'écran maquette', 'maquette',
    ];

    private int $document;

    protected function setUp(): void
    {
        $this->setUpArchivage();
        $pdo = Base::pdo($this->configArchivage());
        foreach ([
            'Securite', 'Socle', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows',
            'Archivage', 'Ui', 'Instantanes', 'SourcesDistantes', 'DepotFileserver', 'Coffre',
            'Edition', 'Permissions', 'Sauvegarde',
        ] as $secteur) {
            $classe = 'Ged\\' . $secteur . '\\Schema';
            if (class_exists($classe)) {
                $classe::installer($pdo);
            }
        }
        $this->document = $this->deposer('piece-ecrans-servis.pdf', [
            'titre' => 'Pièce synthétique des écrans servis',
            'type' => 'Contrat',
            'dossier' => '2026/Contrat',
            'statut' => 'valide',
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testAucunEcranServiNeMontreUnTexteDeDeveloppeurOuDeMaquette(): void
    {
        foreach (self::ROUTES as $route) {
            $reponse = $this->get($route);
            self::assertSame(200, $reponse->getStatusCode(), $route . ' : écran servi');
            $texte = $this->texteAffiche((string) $reponse->getBody());
            foreach (self::MARQUEURS as $marqueur) {
                self::assertStringNotContainsString(
                    $marqueur,
                    $texte,
                    sprintf('%s : texte de développeur ou donnée de maquette affiché : « %s »', $route, $marqueur),
                );
            }
            // Aucun code de statut technique ne s'affiche comme un libellé.
            foreach (\Ged\Ui\Libelles::STATUTS as $code) {
                if (str_contains($code, '_')) {
                    self::assertStringNotContainsString($code, $texte, $route . ' : code de statut brut « ' . $code . ' »');
                }
            }
        }
    }

    public function testLesEcransDUnePieceReelleNeMontrentPasLesValeursDesGabarits(): void
    {
        foreach (['/documents/' . $this->document, '/documents/' . $this->document . '/conflit'] as $route) {
            $reponse = $this->get($route);
            // Sans conflit ouvert, la route renvoie vers la fiche (303) : ce n'est pas un écran rendu.
            if ($reponse->getStatusCode() === 303) {
                self::assertStringContainsString('/documents/', (string) $reponse->getHeaderLine('Location'));
                continue;
            }
            self::assertSame(200, $reponse->getStatusCode(), $route . ' : écran servi');
            $texte = $this->texteAffiche((string) $reponse->getBody());
            foreach (self::MARQUEURS as $marqueur) {
                self::assertStringNotContainsString($marqueur, $texte, $route . ' : « ' . $marqueur . ' »');
            }
            self::assertStringContainsString('Pièce synthétique des écrans servis', $texte,
                $route . ' : la donnée réelle du document est affichée');
        }
    }

    private function get(string $chemin): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }

    /**
     * Texte réellement affiché : nœuds texte, valeurs de champs et textes d'invite (placeholder
     * visible dans un champ vide), hors scripts et styles.
     * Les noms d'attributs et les identifiants de test ne sont pas des données affichées.
     */
    private function texteAffiche(string $html): string
    {
        // Un <template> n'est pas rendu ; les champs cachés ne s'affichent pas non plus.
        $sansGabarits = (string) preg_replace('/<template\b[^>]*>.*?<\/template>/is', ' ', $html);
        $sansScripts = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $sansGabarits);
        $sansBalises = (string) preg_replace('/<[^>]+>/u', ' ', $sansScripts);
        // Valeur et invite d'un champ VISIBLE seulement : un `<input type="hidden">` porte des
        // jetons techniques, jamais un texte lu par l'utilisateur.
        preg_match_all('/<input\b(?![^>]*type="hidden")[^>]*\bvalue="([^"]*)"/iu', $sansGabarits, $valeurs);
        preg_match_all('/<input\b(?![^>]*type="hidden")[^>]*\bplaceholder="([^"]*)"/iu', $sansGabarits, $invites);
        $texte = $sansBalises . ' ' . implode(' ', $valeurs[1] ?? []) . ' ' . implode(' ', $invites[1] ?? []);

        return (string) preg_replace('/\s+/u', ' ', html_entity_decode($texte, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
