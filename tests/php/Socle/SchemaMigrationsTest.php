<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Base;
use Ged\Config;
use Ged\Migrations\MigrationGed;
use Ged\Socle\ApplicateurMigrations;
use Ged\Socle\BaseYii;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * ORACLE du lot socle-Yii3-schema (point 1 et oracle a) : le schéma d'une base neuve est posé par les
 * migrations yiisoft/db-migration et reproduit EXACTEMENT celui de l'ancien installateur.
 *
 * La fixture `tests/oracles/migrations/schema-initial-2026-12-03.json` a été prise AVANT la bascule, avec
 * l'ancien installateur d'`origin/v2` (25 tables, dont l'index FULLTEXT `(titre, emetteur, contenu)` de la
 * recette rc2). Six tables s'ajoutent : `securite_totp` (point 4), puis les trois files du moteur à
 * niveaux (`ingestion_ocr_amelioration`, `classement_expertise`, `classement_modele`), puis `ui_dispositions`
 * (lot v3-accueil : disposition des widgets par utilisateur) et `ingestion_imports` (lot v5-traiter-import :
 * bilan d'import persistant, `M261205000100IngestionImports`), enfin les six tables des sources distantes
 * (lot v5-sources-distantes : `M261205000100SourcesDistantes`), puis les deux tables des recherches
 * personnelles (`M261215000100RecherchesUtilisateur`).
 */
#[Group('lent')]
final class SchemaMigrationsTest extends TestCase
{
    private Config $config;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'base de test uniquement');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        BaseYii::oublier();
        $this->viderBase();
    }

    protected function tearDown(): void
    {
        // État final laissé à la suite : une base neuve posée par les migrations.
        $this->viderBase();
        BaseYii::oublier();
        ApplicateurMigrations::mettreAJour(BaseYii::connexion($this->config));
        BaseYii::oublier();
    }

    public function testUnSchemaNeufReproduitExactementLeSchemaDeLAncienInstallateur(): void
    {
        $compteurs = ApplicateurMigrations::mettreAJour(BaseYii::connexion($this->config));

        self::assertSame(20, $compteurs['appliquees'], 'deux migrations rbac officielles + dix-huit migrations du dépôt appliquées');
        // Les quatre migrations dont la structure naît déjà dans l'état initial (devise, annuaire AD,
        // repli hors ligne, reprise des déclenchements sans donnée à reprendre) sont ADOPTÉES sur une
        // base neuve : leur DDL est donc déjà en vigueur. Sur une base existante, ce sont elles qui l'ajoutent.
        self::assertSame(4, $compteurs['adoptees']);

        $this->verifierSchemaNeuf();
    }

    /**
     * Oracle (a) tel que le juge le rejoue : la commande RÉELLE `tools/installer.php` pose le schéma d'une
     * base neuve par les migrations, et ce schéma est comparé table par table à la fixture d'avant bascule.
     */
    public function testLInstallateurPoseLeMemeSchemaQueLesMigrations(): void
    {
        $commande = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/tools/installer.php')
            . ' gedv2_test --admin=admin@gedv2.test 2>&1';
        exec($commande, $sorties, $code);

        self::assertSame(0, $code, implode("\n", $sorties));
        $this->verifierSchemaNeuf();
    }

    public function testUneBaseDejaAuSchemaEstAdopteeSansRejouerUnDdl(): void
    {
        $db = BaseYii::connexion($this->config);
        ApplicateurMigrations::mettreAJour($db);
        $this->pdo->exec("INSERT INTO installation (cle, valeur) VALUES ('essai_adoption', 'intacte')");
        // Base existante sans historique propre : les tables sont là, les migrations du dépôt sont à adopter.
        $this->pdo->prepare('DELETE FROM migration WHERE name NOT IN (?, ?)')
            ->execute(array_keys(ApplicateurMigrations::RBAC));

        $avant = $this->compteursDdl($db);
        $compteurs = ApplicateurMigrations::mettreAJour($db);
        $apres = $this->compteursDdl($db);

        self::assertSame(0, $compteurs['appliquees'], 'aucune migration rejouée');
        self::assertSame(22, $compteurs['adoptees'], 'les vingt-deux migrations du dépôt sont adoptées');
        self::assertSame(2, $compteurs['deja'], 'les deux migrations rbac restaient dans l’historique');
        self::assertSame($avant, $apres, 'l’adoption n’exécute aucun CREATE, ALTER ni DROP');
        self::assertSame('intacte', $this->pdo->query("SELECT valeur FROM installation WHERE cle = 'essai_adoption'")->fetchColumn());
        self::assertCount(41, $this->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN));

        $encore = ApplicateurMigrations::mettreAJour($db);
        self::assertSame(0, $encore['appliquees'] + $encore['adoptees'], 'second passage : rien à faire');
        self::assertSame(24, $encore['deja']);
    }

    public function testChaqueFichierDeMigrationEstUneClasseNommeeEtUnique(): void
    {
        $classes = [];
        foreach (ApplicateurMigrations::fichiers() as $fichier) {
            $classe = ApplicateurMigrations::classeDuFichier($fichier);
            self::assertTrue(class_exists($classe), "classe attendue pour $fichier : $classe");
            self::assertTrue(is_subclass_of($classe, MigrationGed::class), "$classe étend MigrationGed");
            self::assertArrayNotHasKey($classe, $classes, "migration en double : $classe");
            $migration = new $classe();
            self::assertNotSame([], $migration->tables(), "$classe déclare au moins une table adoptable");
            $classes[$classe] = true;
        }

        self::assertCount(22, $classes);
        self::assertSame(array_merge(array_keys(ApplicateurMigrations::RBAC), array_keys($classes)), ApplicateurMigrations::classes());
    }

    /** Compare le schéma courant à la fixture prise avant la bascule, plus les tables et colonnes ajoutées. */
    private function verifierSchemaNeuf(): void
    {
        $obtenu = InstantaneSchema::lire($this->pdo, 'gedv2_test');
        /** @var array<string, mixed> $fixture */
        $fixture = json_decode((string) file_get_contents(
            dirname(__DIR__, 3) . '/tests/oracles/migrations/schema-initial-2026-12-03.json'
        ), true, 512, JSON_THROW_ON_ERROR);

        $tablesAjoutees = [
            'classement_expertise', 'classement_modele', 'depot_evenements', 'ingestion_imports',
            'ingestion_ocr_amelioration', 'recherches_enregistrees', 'recherches_recentes', 'securite_totp',
            'sources_cache', 'sources_distantes', 'sources_dossiers', 'sources_elements', 'sources_journal',
            'sources_taches', 'sources_textes', 'ui_dispositions',
        ];
        self::assertSame(array_keys($fixture), array_values(array_diff(array_keys($obtenu), $tablesAjoutees)),
            'les 25 tables de l’ancien schéma sont là, au même nombre');
        self::assertSame($tablesAjoutees, array_values(array_diff(array_keys($obtenu), array_keys($fixture))),
            'tables ajoutées : TOTP, les trois files du moteur à niveaux, le bilan d’import, les six tables de sources distantes, les deux recherches personnelles, ui_dispositions, dossiers sources et le journal persistant des évènements hors GED');

        // Colonnes ajoutées aux tables historiques par les migrations postérieures à la fixture :
        // définitions ET positions exactes, pour ne rien laisser passer.
        $ajouts = [
            'comptes' => [
                'source' => ['nom' => 'source', 'type' => 'varchar(16)', 'nul' => 'NO', 'defaut' => "'local'", 'extra' => '', 'jeu' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'commentaire' => 'local | annuaire'],
                'annuaire_dn' => ['nom' => 'annuaire_dn', 'type' => 'varchar(512)', 'nul' => 'YES', 'defaut' => 'NULL', 'extra' => '', 'jeu' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'commentaire' => ''],
                'repli_empreinte' => ['nom' => 'repli_empreinte', 'type' => 'varchar(255)', 'nul' => 'YES', 'defaut' => 'NULL', 'extra' => '', 'jeu' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'commentaire' => 'argon2id du vérificateur de secours hors ligne'],
                'repli_maj_le' => ['nom' => 'repli_maj_le', 'type' => 'bigint(20)', 'nul' => 'YES', 'defaut' => 'NULL', 'extra' => '', 'jeu' => null, 'collation' => null, 'commentaire' => 'epoch de la dernière connexion AD réussie'],
                'repli_groupes' => ['nom' => 'repli_groupes', 'type' => 'text', 'nul' => 'YES', 'defaut' => 'NULL', 'extra' => '', 'jeu' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'commentaire' => 'derniers groupes AD connus (JSON)'],
            ],
            'documents' => [
                'chemin_corbeille' => ['nom' => 'chemin_corbeille', 'type' => 'varchar(1024)', 'nul' => 'YES', 'defaut' => 'NULL', 'extra' => '', 'jeu' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'commentaire' => ''],
                'hors_corbeille' => ['nom' => 'hors_corbeille', 'type' => 'tinyint(4)', 'nul' => 'YES', 'defaut' => 'NULL', 'extra' => 'VIRTUAL GENERATED', 'jeu' => null, 'collation' => null, 'commentaire' => ''],
            ],
            'securite_groupes_comptes' => [
                'source' => ['nom' => 'source', 'type' => 'varchar(16)', 'nul' => 'NO', 'defaut' => "'local'", 'extra' => '', 'jeu' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'commentaire' => 'local | annuaire'],
                'actif' => ['nom' => 'actif', 'type' => 'tinyint(1)', 'nul' => 'NO', 'defaut' => '1', 'extra' => '', 'jeu' => null, 'collation' => null, 'commentaire' => 'révocation par marqueur, zéro suppression'],
            ],
        ];
        foreach ($ajouts as $table => $colonnes) {
            $nomsFixture = array_column($fixture[$table]['colonnes'], 'nom');
            $attendus = match ($table) {
                'comptes' => ['id', 'identifiant', 'empreinte', 'role', 'source', 'annuaire_dn', 'repli_empreinte', 'repli_maj_le', 'repli_groupes', 'actif', 'cree_le'],
                'securite_groupes_comptes' => ['groupe_id', 'compte_id', 'source', 'actif', 'cree_le'],
                'documents' => ['id', 'source_id', ...array_slice($nomsFixture, 1), 'chemin_corbeille', 'hors_corbeille'],
            };
            self::assertSame($attendus, array_column($obtenu[$table]['colonnes'], 'nom'), "ordre exact des colonnes de $table");
            foreach ($colonnes as $nom => $definition) {
                $trouve = array_values(array_filter($obtenu[$table]['colonnes'],
                    static fn (array $c): bool => $c['nom'] === $nom));
                self::assertSame([$definition], $trouve, "définition exacte de $table.$nom");
            }
        }
        self::assertContains('source_id', array_column($obtenu['documents']['colonnes'], 'nom'),
            'documents porte la source documentaire');
        self::assertSame([
            ['unique' => true, 'seq' => 1, 'colonne' => 'source_id', 'prefixe' => null, 'type' => 'BTREE'],
            ['unique' => true, 'seq' => 2, 'colonne' => 'chemin_relatif', 'prefixe' => 700, 'type' => 'BTREE'],
            ['unique' => true, 'seq' => 3, 'colonne' => 'hors_corbeille', 'prefixe' => null, 'type' => 'BTREE'],
        ], $obtenu['documents']['index']['uq_source_chemin'], 'uq_source_chemin inclut source_id et hors_corbeille');
        self::assertArrayHasKey('sources_dossiers', $obtenu, 'la table des dossiers sources existe');

        foreach ($fixture as $table => $attendu) {
            // Les migrations additives (annuaire, corbeille, devise, sources) ajoutent colonnes et
            // index : chaque colonne et chaque index HISTORIQUES reste strictement identique.
            $nomsAttendus = array_column($attendu['colonnes'], 'nom');
            $colonnesObtenues = array_values(array_filter(
                $obtenu[$table]['colonnes'],
                static fn (array $colonne): bool => in_array($colonne['nom'], $nomsAttendus, true),
            ));
            self::assertSame($attendu['colonnes'], $colonnesObtenues,
                "colonnes historiques identiques pour la table $table");
            $indexAttendus = $attendu['index'];
            if ($table === 'documents') {
                unset($indexAttendus['uq_chemin']);   // remplacé par uq_source_chemin
            }
            foreach ($indexAttendus as $nomIndex => $definition) {
                self::assertSame($definition, $obtenu[$table]['index'][$nomIndex] ?? null,
                    "index historique $nomIndex identique pour la table $table");
            }
            self::assertSame($attendu['engine'], $obtenu[$table]['engine'], "moteur identique pour $table");
            self::assertSame($attendu['collation'], $obtenu[$table]['collation'], "collation identique pour $table");
            self::assertSame($attendu['references'], $obtenu[$table]['references'], "références identiques pour $table");
        }
        self::assertSame(
            [['compte_id', 'int(10) unsigned'], ['secret', 'varchar(64)'], ['codes_secours', 'text'],
                ['actif', 'tinyint(1)'], ['cree_le', 'datetime'], ['active_le', 'datetime']],
            array_map(static fn (array $c): array => [$c['nom'], $c['type']], $obtenu['securite_totp']['colonnes']),
        );

        $historique = $this->pdo->query('SELECT name FROM migration ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        foreach (ApplicateurMigrations::classes() as $classe) {
            self::assertContains($classe, $historique, 'toute migration est inscrite dans l’historique officiel');
        }
    }

    /** @return array<string, int> */
    private function compteursDdl(ConnectionInterface $db): array
    {
        $lignes = $db->createCommand("SHOW SESSION STATUS WHERE Variable_name IN ('Com_create_table', 'Com_alter_table', 'Com_drop_table')")
            ->queryAll();
        $compteurs = [];
        foreach ($lignes as $ligne) {
            $compteurs[(string) $ligne['Variable_name']] = (int) $ligne['Value'];
        }
        ksort($compteurs);

        return $compteurs;
    }

    private function viderBase(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($this->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
                $this->pdo->exec("DROP TABLE `$table`");
            }
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
