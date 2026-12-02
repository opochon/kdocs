<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Oracle V2-13x : une requête HTTP n'installe ni ne migre jamais le schéma. */
final class DdlHorsHttpTest extends TestCase
{
    public function testLeModuleSocleNePosePasLeSchemaAuDemarrage(): void
    {
        $module = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Socle/Module.php');

        self::assertDoesNotMatchRegularExpression('/(?:Base::assurerBase|Schema::installer)\\s*\\(/', $module);
    }

    public function testLaCollaborationNeMigrePasLorsDeChaqueFiche(): void
    {
        $collaboration = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Socle/Collaboration.php');

        self::assertDoesNotMatchRegularExpression('/Schema::installer\\s*\\(/', $collaboration);
    }

    public function testLaRechercheNeMigrePasDepuisUnEcran(): void
    {
        $service = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Recherche/Service.php');
        $ecran = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Recherche/Ecran.php');

        self::assertDoesNotMatchRegularExpression('/Schema::installer\\s*\\(/', $service . $ecran);
    }

    public function testLesReconstructeursHttpSupposentLeSchemaInstalle(): void
    {
        $racine = dirname(__DIR__, 3) . '/src/Socle/';
        $sources = (string) file_get_contents($racine . 'ReconstructionIndex.php')
            . (string) file_get_contents($racine . 'Reconstructeur.php');

        self::assertDoesNotMatchRegularExpression('/Schema(?:Recherche)?::installer\\s*\\(/', $sources);
    }

    public function testLesEcransNommentLeSchemaAbsentSansLeCreer(): void
    {
        $racine = dirname(__DIR__, 3) . '/src/';
        $bibliotheque = (string) file_get_contents($racine . 'Ui/Ecrans.php');
        $recherche = (string) file_get_contents($racine . 'Recherche/ErreurSql.php');

        self::assertStringContainsString('Schéma documentaire absent ou indisponible', $bibliotheque);
        self::assertStringContainsString('Schéma de recherche absent ou indisponible', $recherche);
        self::assertStringContainsString('tools/installer.php', $bibliotheque . $recherche);
    }

    public function testAucunModuleOuServiceHttpNAppelleUnInstallateurDeSchema(): void
    {
        $racine = dirname(__DIR__, 3) . '/src';
        $infractions = [];
        $iterateur = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine));
        foreach ($iterateur as $fichier) {
            if (!$fichier instanceof \SplFileInfo || !$fichier->isFile() || $fichier->getExtension() !== 'php') {
                continue;
            }
            if ($fichier->getFilename() === 'Schema.php') {
                continue;
            }
            $contenu = (string) file_get_contents($fichier->getPathname());
            if (preg_match('/(?:\\\\[A-Za-z_][A-Za-z0-9_\\\\]*)*Schema::installer\s*\(/', $contenu) === 1) {
                $infractions[] = str_replace('\\', '/', substr($fichier->getPathname(), strlen(dirname(__DIR__, 3)) + 1));
            }
        }

        self::assertSame([], $infractions, 'seuls les outils CLI et les amorces de test installent le schéma');
    }

    public function testLesEcransPrincipauxNExecutentAucunDdlSurSchemaInstalle(): void
    {
        $racine = dirname(__DIR__, 3);
        $config = new Config($racine);
        Base::assurerBase($config);
        $pdo = Base::pdo($config);
        foreach (['Socle', 'Securite', 'Ingestion', 'Classement', 'Apercu', 'Recherche', 'Workflows', 'Jonctions', 'Archivage'] as $secteur) {
            $schema = 'Ged\\' . $secteur . '\\Schema';
            if (class_exists($schema)) {
                $schema::installer($pdo);
            }
        }

        $avant = $this->compteursDdl($pdo);
        $factory = new ServerRequestFactory();
        foreach (['/', '/a-traiter', '/bibliotheque', '/recherche', '/documents/1', '/workflows', '/application'] as $chemin) {
            $reponse = Kernel::creer($racine)->handle($factory->createServerRequest('GET', $chemin));
            self::assertLessThan(500, $reponse->getStatusCode(), $chemin . ' doit répondre sans erreur serveur');
        }

        self::assertSame($avant, $this->compteursDdl($pdo), 'aucun écran ne doit exécuter CREATE, ALTER ou DROP');
    }

    /**
     * Point 4 du lot socle-Yii3-schema : tout le DDL vit dans `migrations/`, plus une seule exception
     * motivée — `Base::assurerBase()` crée la BASE (pas une table) et n'est appelée que par les outils
     * en ligne de commande et les tests, jamais par un écran. Un service HTTP ne peut donc plus poser
     * de table (l'ancienne création à la demande de `securite_totp` a été supprimée).
     */
    public function testAucunDdlDansLeCodeApplicatif(): void
    {
        $racine = dirname(__DIR__, 3) . '/src';
        $infractions = [];
        $iterateur = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine));
        foreach ($iterateur as $fichier) {
            if (!$fichier instanceof \SplFileInfo || !$fichier->isFile() || $fichier->getExtension() !== 'php') {
                continue;
            }
            if ($fichier->getFilename() === 'Base.php') {
                continue;   // CREATE DATABASE de l'installateur et des tests, jamais une table
            }
            $contenu = (string) file_get_contents($fichier->getPathname());
            if (self::ddlDans($contenu)) {
                $infractions[] = str_replace('\\', '/', substr($fichier->getPathname(), strlen(dirname(__DIR__, 3)) + 1));
            }
        }

        self::assertSame([], $infractions, 'le DDL vit dans migrations/, jamais dans le code applicatif');
    }

    /**
     * Le détecteur du test statique est lui-même vérifié : un littéral SQL (majuscules, minuscules,
     * retour à la ligne) ET une méthode de construction de schéma (Yii `createTable`, `dropColumn`, …)
     * sont vus ; une lecture, une insertion et une remise à zéro d'index ne le sont pas.
     */
    public function testLeDetecteurDeDdlReconnaitToutesLesFormes(): void
    {
        foreach ([
            '$pdo->exec("CREATE TABLE t (id INT)");',
            "\$pdo->exec(\"create\n  table t (id INT)\");",
            '$pdo->exec("ALTER TABLE t ADD COLUMN c INT");',
            '$pdo->exec("DROP TABLE t");',
            '$db->createCommand()->createTable("t", ["id" => "int"]);',
            '$schema->dropColumn("t", "c");',
        ] as $forme) {
            self::assertTrue(self::ddlDans($forme), "DDL non détecté : $forme");
        }
        foreach ([
            '$pdo->query("SELECT * FROM t");',
            '$pdo->exec("TRUNCATE TABLE index_derive");',   // remise à zéro d'un index dérivé, pas un schéma
            '$db->createCommand()->insert("t", ["a" => 1])->execute();',
        ] as $forme) {
            self::assertFalse(self::ddlDans($forme), "faux positif : $forme");
        }
    }

    /** Littéral SQL de schéma ou appel d'une méthode de construction de schéma (Yii/PDO). */
    private static function ddlDans(string $contenu): bool
    {
        if (preg_match('/\b(CREATE|ALTER|DROP)\s+(TABLE|DATABASE|INDEX|VIEW)\b/i', $contenu) === 1) {
            return true;
        }

        return preg_match('/->\s*(?:createTable|dropTable|addColumn|dropColumn|renameColumn|createIndex|dropIndex)\s*\(/i',
            $contenu) === 1;
    }

    /**
     * L'activation TOTP créait sa table pendant la requête HTTP (`Totp::assurer`). Elle vient désormais
     * de la migration M261203000250SecuriteTotp : le chemin HTTP n'exécute plus aucun DDL.
     */
    public function testLActivationTotpNExecutePlusDeDdl(): void
    {
        $racine = dirname(__DIR__, 3);
        $config = new Config($racine);
        Base::assurerBase($config);
        \Ged\Socle\ApplicateurMigrations::mettreAJour(\Ged\Socle\BaseYii::connexion($config));
        $pdo = Base::pdo($config);

        $avant = $this->compteursDdl($pdo);
        $totp = new \Ged\Securite\Totp($pdo);
        $codes = $totp->activer(999999, $totp->genererSecret());
        $apres = $this->compteursDdl($pdo);

        self::assertNotSame([], $codes, 'les codes de secours sont rendus une fois');
        self::assertSame($avant, $apres, 'la table TOTP vient de la migration, plus du chemin HTTP');
        $pdo->exec('DELETE FROM securite_totp WHERE compte_id = 999999');   // ligne synthétique du test
    }

    /** @return array<string, int> */
    private function compteursDdl(\PDO $pdo): array
    {
        // SESSION et non GLOBAL : les écrans passent par la même connexion (Base::pdo la met en cache), et le
        // serveur MariaDB est partagé (ingestion planifiée, autres produits) — un compteur global mesurait
        // le DDL des voisins, pas celui des écrans (faux rouge constaté le 02.12 à l'intégration rc2).
        $releve = $pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_create_table', 'Com_alter_table', 'Com_drop_table')")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map('intval', $releve);
    }
}
