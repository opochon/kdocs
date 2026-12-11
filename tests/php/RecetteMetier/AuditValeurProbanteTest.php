<?php

declare(strict_types=1);

namespace Ged\Tests\RecetteMetier;

use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\GardeCentrale;
use Ged\Securite\JournalAudit;
use Ged\Securite\RegistreSessions;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Horodatage;
use Ged\Ui\Journaux;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Oracle 1 de la recette 0.7.0-rc1 : le journal d'audit a une valeur probante.
 *
 * - le dépôt, le rangement/classement et la création d'une version y figurent (qui, quoi, quand, objet) ;
 * - un refus porte un auteur : le compte connu, ou « anonyme » + adresse IP, jamais « ? » ;
 * - l'horodatage est stocké en UTC et affiché en heure locale Europe/Zurich (jj.mm.aaaa hh:mm:ss).
 */
final class AuditValeurProbanteTest extends TestCase
{
    use SupportCorpus;

    private string $auditFichier;
    private string|false $securiteDossierAvant;
    private string|false $rangementAvant;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        // Le classement de mise à jour (deux chemins distincts) n'existe qu'en mode gabarit.
        $this->rangementAvant = getenv('RANGEMENT');
        putenv('RANGEMENT=gabarit');
        $this->securiteDossierAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->racine . '/securite');
        $this->auditFichier = $this->racine . '/securite/audit.ndjson';
    }

    protected function tearDown(): void
    {
        $this->securiteDossierAvant === false
            ? putenv('SECURITE_DOSSIER')
            : putenv('SECURITE_DOSSIER=' . $this->securiteDossierAvant);
        $this->rangementAvant === false ? putenv('RANGEMENT') : putenv('RANGEMENT=' . $this->rangementAvant);
        $this->tearDownCorpus();
    }

    public function testLeDepotLeClassementEtLaVersionSontAudites(): void
    {
        $journal = new JournalAudit($this->auditFichier);
        $depot = new DepotFichiers($this->config, $journal);

        $id = $depot->deposer($this->pieceADeposer('facture-audit.pdf', 'contenu synthétique'), [
            'titre' => 'Facture audit', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif Audit',
            'date' => '2026-12-02', 'auteur' => 'alice',
        ]);
        $depot->mettreAJour($id, ['type' => 'Contrat'], 'bob');

        $entrees = $this->entrees();
        $depot = $this->premiere($entrees, 'depot_document');
        $classement = $this->derniere($entrees, 'classement_document');
        $version = $this->premiere($entrees, 'version_creee');

        self::assertSame('alice', $depot['utilisateur'], 'le dépôt nomme qui l’a fait');
        self::assertSame('document:' . $id, $depot['contexte']['objet'] ?? null, 'le dépôt nomme l’objet');
        self::assertSame('alice', $version['utilisateur'], 'la version 1 nomme son auteur');
        self::assertSame(1, $version['contexte']['numero'] ?? null, 'la version créée porte son numéro');
        self::assertSame('bob', $classement['utilisateur'], 'le rangement nomme qui l’a demandé');
        self::assertNotSame(
            $classement['contexte']['ancien_chemin'] ?? null,
            $classement['contexte']['nouveau_chemin'] ?? null,
            'le rangement trace l’ancien et le nouveau chemin',
        );
        self::assertSame('document:' . $id, $classement['contexte']['objet'] ?? null);
    }

    /** Le dépôt range immédiatement la pièce : ce classement initial doit être audité, pas seulement les mises à jour. */
    public function testLeDepotInitialTraceSonPropreClassement(): void
    {
        $journal = new JournalAudit($this->auditFichier);
        $depot = new DepotFichiers($this->config, $journal);

        $id = $depot->deposer($this->pieceADeposer('contrat-audit.pdf', 'contenu synthétique'), [
            'titre' => 'Contrat audit', 'type' => 'Contrat', 'emetteur' => 'Atelier Fictif Audit',
            'date' => '2026-12-02', 'auteur' => 'alice',
        ]);

        $classement = $this->premiere($this->entrees(), 'classement_document');
        self::assertSame('alice', $classement['utilisateur'], 'le classement initial nomme l’auteur du dépôt');
        self::assertSame('document:' . $id, $classement['contexte']['objet'] ?? null);
        self::assertArrayHasKey('ancien_chemin', $classement['contexte'], 'le classement initial dit d’où il part');
        self::assertNull($classement['contexte']['ancien_chemin'], 'aucun chemin antérieur au dépôt');
        self::assertNotSame('', (string) ($classement['contexte']['nouveau_chemin'] ?? ''));
        self::assertTrue($classement['contexte']['initial'] ?? false, 'l’entrée se déclare initiale');
    }

    public function testUnRefusAnonymeNommeSonAuteurEtSonAdresseIp(): void
    {
        $journal = new JournalAudit($this->auditFichier);
        \Ged\Securite\Schema::installer($this->pdo, $journal);

        $garde = new GardeCentrale(
            new RegistreSessions($this->racine . '/sessions'),
            $journal,
            new Vue(dirname(__DIR__, 3) . '/templates'),
            new DroitsDossiers($this->pdo),
        );
        $requete = (new ServerRequestFactory())
            ->createServerRequest('GET', '/a-traiter', ['REMOTE_ADDR' => '192.0.2.44'])
            ->withHeader('X-GED-Teste-Garde', '1');

        $reponse = $garde->process($requete, new GestionnaireTemoin());

        // Point 13 : une PAGE anonyme est redirigée vers la connexion, sans jamais rendre son contenu.
        self::assertSame(303, $reponse->getStatusCode(), 'une page anonyme redirige vers la connexion');
        self::assertSame('/connexion?next=%2Fa-traiter', $reponse->getHeaderLine('Location'),
            'la redirection nomme la page demandée pour y revenir après connexion');
        self::assertSame('', trim((string) $reponse->getBody()),
            'aucun contenu protégé n’est rendu avant l’authentification');

        // La redirection reste un refus d'accès : le journal garde auteur, IP et objet.
        $refus = $this->premiere($this->entrees(), 'refus');
        self::assertSame('anonyme', $refus['utilisateur'], 'jamais « ? » pour un refus non connecté');
        self::assertSame('192.0.2.44', $refus['contexte']['ip'] ?? null, 'l’adresse IP accompagne l’anonyme');
        self::assertSame('route:/a-traiter', $refus['contexte']['objet'] ?? null, 'le refus nomme son objet');

        // Les API ne reçoivent jamais la page de connexion : elles gardent le refus machine, journalisé.
        $api = $garde->process(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/api/v1/workflows/structure', ['REMOTE_ADDR' => '192.0.2.44'])
                ->withHeader('X-GED-Teste-Garde', '1'),
            new GestionnaireTemoin(),
        );
        self::assertSame(403, $api->getStatusCode(), 'une API anonyme reste un refus machine');
        $refusApi = $this->derniere($this->entrees(), 'refus');
        self::assertSame('anonyme', $refusApi['utilisateur'], 'le refus API nomme aussi son auteur');
        self::assertSame('192.0.2.44', $refusApi['contexte']['ip'] ?? null, 'le refus API porte son IP');
        self::assertSame('route:/api/v1/workflows/structure', $refusApi['contexte']['objet'] ?? null,
            'le refus API nomme son objet');
    }

    public function testUnAuteurNulNeLaisseJamaisUnPointDInterrogation(): void
    {
        $journal = new JournalAudit($this->auditFichier);

        $journal->ajouter('refus', '?', ['objet' => 'route:/inconnue'], 1_800_000_000);

        $refus = $this->premiere($this->entrees(), 'refus');
        self::assertSame('anonyme', $refus['utilisateur']);
        self::assertArrayHasKey('ip', $refus['contexte'], 'même une entrée écrite hors requête porte une IP explicite');
    }

    public function testHorodatageStockeEnUtcEtAfficheEnHeureDeZurich(): void
    {
        $journal = new JournalAudit($this->auditFichier);
        $journal->ajouter('connexion', 'alice', ['objet' => 'compte:alice'], 1_800_000_000);

        $entree = $this->premiere($this->entrees(), 'connexion');
        self::assertStringEndsWith('+00:00', $entree['horodatage'], 'le stockage est en UTC');

        $dossier = dirname($this->auditFichier);
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        file_put_contents($this->auditFichier, json_encode([
            'horodatage' => '2026-12-02T10:00:00+00:00', 'action' => 'refus',
            'utilisateur' => 'anonyme', 'contexte' => ['ip' => '192.0.2.44', 'objet' => 'route:/a-traiter'],
        ], JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND);

        $donnees = (new Journaux(new Config(dirname(__DIR__, 3))))->donnees(['action' => 'refus']);
        $ligne = $donnees['entrees'][0];

        self::assertSame('02.12.2026 11:00:00', $ligne['horodatage'],
            'l’affichage passe en Europe/Zurich (UTC+1 en décembre), au format jj.mm.aaaa hh:mm:ss');
        self::assertSame('anonyme', $ligne['utilisateur']);
    }

    public function testLeFormateurDHeureDeZurichGereEteEtHiver(): void
    {
        self::assertSame('02.12.2026 11:00:00', Horodatage::afficher('2026-12-02T10:00:00+00:00'));
        self::assertSame('01.07.2026 12:00:00', Horodatage::afficher('2026-07-01T10:00:00+00:00'));
        self::assertSame('02.12.2026 11:00:00', Horodatage::afficher('2026-12-02 10:00:00'),
            'un horodatage sans fuseau (journal workflow) est lu comme UTC');
    }

    /**
     * @return list<array{horodatage:string, action:string, utilisateur:string, contexte:array<string,mixed>}>
     */
    private function entrees(): array
    {
        $lignes = file($this->auditFichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return array_values(array_map(
            static fn (string $ligne): array => json_decode($ligne, true, 512, JSON_THROW_ON_ERROR),
            $lignes,
        ));
    }

    /**
     * @param list<array<string, mixed>> $entrees
     * @return array<string, mixed>
     */
    private function premiere(array $entrees, string $action): array
    {
        foreach ($entrees as $entree) {
            if (($entree['action'] ?? null) === $action) {
                return $entree;
            }
        }

        self::fail("aucune entrée d’audit « $action » : " . json_encode($entrees, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param list<array<string, mixed>> $entrees
     * @return array<string, mixed>
     */
    private function derniere(array $entrees, string $action): array
    {
        $retenue = null;
        foreach ($entrees as $entree) {
            if (($entree['action'] ?? null) === $action) {
                $retenue = $entree;
            }
        }
        if ($retenue === null) {
            self::fail("aucune entrée d’audit « $action » : " . json_encode($entrees, JSON_UNESCAPED_UNICODE));
        }

        return $retenue;
    }
}

/** Gestionnaire PSR-15 de test : la garde refuse avant de l'atteindre. */
final class GestionnaireTemoin implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response();
    }
}
