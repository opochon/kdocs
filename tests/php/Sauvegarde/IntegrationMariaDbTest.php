<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use Ged\Base;
use Ged\Sauvegarde\Binaires;
use Ged\Sauvegarde\DumperMariaDb;
use Ged\Sauvegarde\Manifeste;
use Ged\Sauvegarde\RestaurateurMariaDb;
use Ged\Sauvegarde\Sauvegarde;
use PHPUnit\Framework\TestCase;

/**
 * Oracle d'intégration F12 : les binaires officiels `mariadb-dump` (--single-transaction) et le client
 * MariaDB rejouent un aller-retour RÉEL sur la base de test. Preuve par une table sonde : elle
 * disparaît puis revient identique après le rejeu du dump. Aucune table produit n'est modifiée.
 */
final class IntegrationMariaDbTest extends TestCase
{
    use SupportSauvegarde;

    protected function setUp(): void
    {
        $this->setUpSauvegarde();
    }

    protected function tearDown(): void
    {
        try {
            Base::pdo($this->config())->exec('DROP TABLE IF EXISTS sauvegarde_sonde');
        } catch (\Throwable) {
            // nettoyage best-effort : la base de test reste utilisable même si le cas a échoué avant.
        }
        $this->tearDownSauvegarde();
    }

    public function testDumpEtRejeuReelsSurLaBaseDeTest(): void
    {
        $binaires = new Binaires($this->config());
        $dump = $binaires->mariadbDump();
        $client = $binaires->client();
        if ($dump === null || $client === null) {
            self::markTestSkipped('mariadb-dump / client MariaDB absents de ce poste');
        }
        $pdo = Base::pdo($this->config());
        $pdo->exec('DROP TABLE IF EXISTS sauvegarde_sonde');
        $pdo->exec('CREATE TABLE sauvegarde_sonde (id INT PRIMARY KEY, libelle VARCHAR(64)) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO sauvegarde_sonde VALUES (1, 'présent avant le dump')");

        $fichier = $this->bac() . '/dump-reel.sql';
        (new DumperMariaDb($this->config()))->produire($this->config(), $fichier);
        self::assertFileExists($fichier);
        self::assertStringContainsString('sauvegarde_sonde', (string) file_get_contents($fichier));

        $pdo->exec('DROP TABLE IF EXISTS sauvegarde_sonde');
        (new RestaurateurMariaDb($this->config()))->rejouer($fichier, $this->config());
        $valeur = $pdo->query('SELECT libelle FROM sauvegarde_sonde WHERE id = 1')->fetchColumn();
        self::assertSame('présent avant le dump', $valeur, 'le rejeu du dump restaure la table sonde');
    }

    public function testUneSauvegardeReelleContientLeDumpEtPasseLeManifeste(): void
    {
        $binaires = new Binaires($this->config());
        if ($binaires->mariadbDump() === null) {
            self::markTestSkipped('mariadb-dump absent de ce poste');
        }
        $this->documentFactice('2026/Facture/Exemple.pdf', 'pièce réelle du test');
        $entree = (new Sauvegarde($this->config()))->lancer('testeur@gedv2.test');
        self::assertSame('reussie', $entree['etat'], (string) ($entree['message'] ?? ''));
        $archive = $this->destination() . '/' . $entree['fichier'];
        $extrait = $this->bac() . '/extrait-reel';
        $this->extraire($archive, $extrait);
        self::assertGreaterThan(1000, (int) filesize($extrait . '/base.sql'));
        self::assertStringContainsString('CREATE TABLE', (string) file_get_contents($extrait . '/base.sql'));
        $verification = Manifeste::verifier($extrait);
        self::assertTrue($verification['ok'], implode('; ', $verification['ecarts']));
    }
}
