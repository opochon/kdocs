<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use Ged\Sauvegarde\Archive;
use Ged\Sauvegarde\ErreurSauvegarde;
use Ged\Sauvegarde\Manifeste;
use Ged\Sauvegarde\Reglages;
use Ged\Sauvegarde\Retention;
use Ged\Sauvegarde\Sauvegarde;
use PHPUnit\Framework\TestCase;

/**
 * Oracle F12 (sauvegarde) : une archive datée contient la base, le fonds documentaire (fichiers,
 * .meta.json, .ged/), la configuration sans secret en clair et le journal d'audit ; un manifeste
 * porte les empreintes SHA-256, la version/build et le nombre de documents ; le garde-fou disque et
 * la rétention refusent ou rangent en le NOMMANT.
 */
final class SauvegardeTest extends TestCase
{
    use SupportSauvegarde;

    protected function setUp(): void
    {
        $this->setUpSauvegarde();
    }

    protected function tearDown(): void
    {
        $this->tearDownSauvegarde();
    }

    public function testCreeUneArchiveCompleteAvecManifesteVerifiable(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf', 'facture exemple');
        $this->documentFactice('2026/Contrat/Contrat.pdf', 'contrat exemple');
        $this->ecrireFonds('.ged/nomenclature.json', '{"types":["Facture","Contrat"]}');
        $this->ecrireFonds('.ged/regles.json', '{"regles":[]}');
        file_put_contents($this->bac() . '/securite/audit.ndjson', "{\"action\":\"test\"}\n");
        putenv('SECURITE_DOSSIER=' . $this->bac() . '/securite');
        file_put_contents($this->bac() . '/.env', "DB_NAME=gedv2_test\nDB_PASS=SecretDeTest!\nAPP_ENV=test\n");

        $dumper = new DumperFactice();
        $entree = (new Sauvegarde($this->config(), $dumper))->lancer('testeur@gedv2.test');

        self::assertSame('reussie', $entree['etat']);
        $archive = $this->destination() . '/' . $entree['fichier'];
        self::assertFileExists($archive);
        self::assertGreaterThan(0, (int) $entree['taille']);
        self::assertSame(2, (int) $entree['documents']);

        $extrait = $this->bac() . '/extrait';
        $this->extraire($archive, $extrait);
        self::assertFileExists($extrait . '/base.sql');
        self::assertFileExists($extrait . '/documents/2026/Facture/Exemple.pdf');
        self::assertFileExists($extrait . '/documents/2026/Facture/Exemple.pdf.meta.json');
        self::assertFileExists($extrait . '/documents/.ged/nomenclature.json');
        self::assertFileExists($extrait . '/configuration/.env');
        self::assertFileExists($extrait . '/journal/audit.ndjson');

        $manifeste = Manifeste::lire($extrait);
        self::assertSame(2, (int) $manifeste['documents']);
        self::assertNotSame('', (string) $manifeste['version']);
        self::assertNotSame('', (string) $manifeste['build']);
        self::assertSame('gedv2_test', $manifeste['base']);
        $parChemin = [];
        foreach ($manifeste['fichiers'] as $f) {
            $parChemin[$f['chemin']] = $f['sha256'];
        }
        self::assertSame(hash_file('sha256', $extrait . '/base.sql'), $parChemin['base.sql']);
        self::assertSame(hash_file('sha256', $extrait . '/documents/2026/Facture/Exemple.pdf'),
            $parChemin['documents/2026/Facture/Exemple.pdf']);

        $verification = Manifeste::verifier($extrait);
        self::assertTrue($verification['ok'], implode('; ', $verification['ecarts']));
        self::assertSame([], $verification['ecarts']);
        self::assertCount(1, $dumper->appels);
    }

    public function testLesSecretsNeSontJamaisEnClairDansLArchive(): void
    {
        putenv('SAUVEGARDE_CLE');
        file_put_contents($this->bac() . '/.env', "DB_NAME=gedv2_test\n"
            . "DB_PASS=MotDePasseTresSecret\n"
            . "INFOMANIAK_AI_API_KEY=cle-api-secrete\n"
            . "INGESTION_IMAP_MOT_DE_PASSE=imap-secret\n"
            . "GED_ORGANISATION=Organisation Fictive\n");

        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $extrait = $this->bac() . '/extrait-secret';
        $this->extraire($this->destination() . '/' . $entree['fichier'], $extrait);
        $env = (string) file_get_contents($extrait . '/configuration/.env');

        self::assertStringNotContainsString('MotDePasseTresSecret', $env);
        self::assertStringNotContainsString('cle-api-secrete', $env);
        self::assertStringNotContainsString('imap-secret', $env);
        self::assertStringContainsString('GED_ORGANISATION=Organisation Fictive', $env, 'le non-secret reste lisible');
        self::assertStringContainsString('non sauvegardé', $env, 'sans clé, le secret est remplacé et le dit');
        self::assertSame('remplaces', $entree['secrets']);
    }

    public function testLesSecretsSontChiffresQuandUneCleEstConfiguree(): void
    {
        putenv('SAUVEGARDE_CLE=cle-de-test-uniquement');
        file_put_contents($this->bac() . '/.env', "DB_PASS=MotDePasseTresSecret\n");

        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $extrait = $this->bac() . '/extrait-chiffre';
        $this->extraire($this->destination() . '/' . $entree['fichier'], $extrait);
        $env = (string) file_get_contents($extrait . '/configuration/.env');

        self::assertStringNotContainsString('MotDePasseTresSecret', $env);
        self::assertStringContainsString('enc:v1:', $env);
        self::assertSame('chiffres', $entree['secrets']);
    }

    public function testLeGardeFouDisqueRefuseEtNommeLaCause(): void
    {
        putenv('SAUVEGARDE_DISQUE_MIN_POURCENT=100');
        $this->documentFactice('2026/Facture/Exemple.pdf');

        try {
            (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
            self::fail('une sauvegarde sous le seuil disque doit être refusée');
        } catch (ErreurSauvegarde $e) {
            self::assertStringContainsString('garde-fou disque', $e->getMessage());
            self::assertStringContainsString('%', $e->getMessage());
        }
        self::assertSame([], glob($this->destination() . '/*.tar.gz') ?: [], 'aucune archive partielle');
        $registre = (new Sauvegarde($this->config(), new DumperFactice()))->registre();
        self::assertSame('echec', $registre['archives'][0]['etat'] ?? '');
        self::assertStringContainsString('garde-fou disque', (string) ($registre['dernier_echec']['message'] ?? ''));
    }

    public function testUnEchecDeDumpEstJournaliseEtNomme(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf');

        try {
            (new Sauvegarde($this->config(), new DumperFactice('mariadb-dump introuvable')))->lancer();
            self::fail('un dump en échec ne peut pas produire une archive valide');
        } catch (ErreurSauvegarde $e) {
            self::assertStringContainsString('mariadb-dump introuvable', $e->getMessage());
        }
        self::assertSame([], glob($this->destination() . '/*.tar.gz') ?: []);
        $registre = (new Sauvegarde($this->config(), new DumperFactice()))->registre();
        self::assertSame('echec', $registre['archives'][0]['etat'] ?? '');
        self::assertStringContainsString('mariadb-dump introuvable', (string) ($registre['dernier_echec']['message'] ?? ''));
    }

    public function testLaRetentionGardeSeptQuotidiennesQuatreHebdomadairesEtDouzeMensuelles(): void
    {
        $retention = new Retention(7, 4, 12);
        $archives = [];
        // 400 jours d'archives : une par jour, la plus récente en tête.
        $jour = new \DateTimeImmutable('2026-12-06 02:00:00', new \DateTimeZone('Europe/Zurich'));
        for ($i = 0; $i < 400; $i++) {
            $date = $jour->modify('-' . $i . ' days');
            $archives[] = ['fichier' => 'kged-gedv2-' . $date->format('Ymd-His') . '.tar.gz', 'date' => $date->format('c')];
        }
        $gardees = $retention->aConserver($archives);
        self::assertContains($archives[0]['fichier'], $gardees);
        // 7 jours distincts au moins (quotidiennes), plus les semaines/mois antérieurs.
        $quotidiennes = array_values(array_filter($archives, static fn (array $a, int $i): bool => $i < 7, ARRAY_FILTER_USE_BOTH));
        foreach ($quotidiennes as $archive) {
            self::assertContains($archive['fichier'], $gardees, 'les sept dernières quotidiennes restent');
        }
        self::assertLessThan(count($archives), count($gardees), 'la rétention range les archives trop anciennes');
        self::assertGreaterThanOrEqual(12, count($gardees), 'au moins les mensuelles restent');
    }

    public function testUneArchiveAltereeNePassePasLaVerificationDuManifeste(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf', 'contenu intact');
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        $archive = $this->destination() . '/' . $entree['fichier'];
        $extrait = $this->bac() . '/extrait-altere';
        $this->extraire($archive, $extrait);
        file_put_contents($extrait . '/documents/2026/Facture/Exemple.pdf', 'contenu modifié');

        $verification = Manifeste::verifier($extrait);
        self::assertFalse($verification['ok']);
        self::assertNotEmpty($verification['ecarts']);
        self::assertStringContainsString('documents/2026/Facture/Exemple.pdf', implode(' ', $verification['ecarts']));
    }

    public function testLaDestinationAccepteUnPartageUncEtUnDossierLocal(): void
    {
        $b = chr(92);
        $unc = $b . $b . 'serveur' . $b . 'partages' . $b . 'kged';
        self::assertSame($unc, Reglages::resoudre($unc, 'C:/racine'), 'un partage UNC reste absolu');
        self::assertSame('D:/sauvegardes', Reglages::resoudre('D:/sauvegardes', 'C:/racine'));
        self::assertSame('C:/racine/var/sauvegardes', Reglages::resoudre('var/sauvegardes', 'C:/racine'));
    }

    public function testArchiveUtiliseLeFormatTarGzEtUnNomDate(): void
    {
        $entree = (new Sauvegarde($this->config(), new DumperFactice()))->lancer();
        self::assertMatchesRegularExpression('/^kged-gedv2_test-\d{8}-\d{6}\.tar\.gz$/', (string) $entree['fichier']);
        self::assertFileExists($this->destination() . '/' . $entree['fichier']);
        self::assertStringEndsWith('.tar.gz', $entree['fichier']);
        self::assertTrue(Archive::lisible($this->destination() . '/' . $entree['fichier']));
    }
}
