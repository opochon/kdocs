<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\OrdonnanceurNeutre;
use Ged\Installation\Pose;
use Ged\Instantanes\DepotInstantanes;
use Ged\Instantanes\InstantaneApplicatif;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Sources\Indexation;
use Ged\Sources\Montages;
use Ged\Sources\Sante;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use Ged\Tests\DepotFileserver\OrdonnanceurEspion;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Pose d'installation neuve : sans geste manuel, la source montée est indexée sur place (sans y
 * écrire), le premier instantané est pris, les planifications sont demandées, et l'écran de santé
 * par source relit ces faits (indexée, instantané, destination, prochaine exécution, alerte).
 */
final class PoseTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $bac;
    private string $source;
    private string $prefixe;
    /** @var list<int> */
    private array $sourcesCreees = [];
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-pose-' . bin2hex(random_bytes(5));
        $this->source = $this->bac . '/source';
        mkdir($this->source, 0775, true);
        mkdir($this->bac . '/fonds', 0775, true);
        mkdir($this->bac . '/instantanes', 0775, true);
        mkdir($this->bac . '/sauvegardes', 0775, true);
        $this->prefixe = 'PoseTest-' . bin2hex(random_bytes(5));
        foreach ([
            'STORAGE_ROOT' => $this->bac . '/fonds',
            'INSTANTANES_ROOT' => $this->bac . '/instantanes',
            'INDEX_SOURCES_ROOT' => $this->bac . '/index-sources',
            'DEPOT_SEPARE' => $this->bac . '/depot-separe',
            'SECURITE_DOSSIER' => $this->bac . '/securite',
            'SAUVEGARDE_DESTINATION' => $this->bac . '/sauvegardes',
            'SAUVEGARDE_REGLAGES' => $this->bac . '/sauvegarde.json',
            'SAUVEGARDE_TYPE' => 'dossier',
            'EXIGER_VOLUME_SEPARE' => '0',
        ] as $cle => $valeur) {
            $this->envAvant[$cle] = getenv($cle);
            putenv($cle . '=' . $valeur);
        }
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSources::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        SchemaRecherche::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        (new Sources($this->config, $this->pdo))->assurerDefaut();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->sourcesCreees !== []) {
                $marques = implode(', ', array_fill(0, count($this->sourcesCreees), '?'));
                $this->pdo->prepare('DELETE FROM recherche_textes WHERE document_id IN (SELECT id FROM documents WHERE source_id IN (' . $marques . '))')
                    ->execute($this->sourcesCreees);
                $this->pdo->prepare('DELETE FROM documents WHERE source_id IN (' . $marques . ')')
                    ->execute($this->sourcesCreees);
                $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id IN (' . $marques . ')')
                    ->execute($this->sourcesCreees);
            }
        } catch (\Throwable) {
            // Nettoyage best-effort.
        }
        foreach ($this->envAvant as $cle => $avant) {
            $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
        }
        self::supprimer($this->bac);
    }

    public function testLaPoseIndexeLaSourcePrendLePremierInstantaneEtAlimenteLaSante(): void
    {
        file_put_contents($this->source . '/preuve.txt', 'contenu de la pose');
        $sourceId = (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => $this->prefixe . ' Source posée',
            'chemin' => $this->source,
            'lecture_seule' => false,
            'ordre' => 100,
        ]);
        $this->sourcesCreees[] = $sourceId;
        $progression = [];
        $bilan = Pose::depuisConfig($this->config, $this->pdo, new OrdonnanceurNeutre())
            ->poser(30, 5, static function (string $message) use (&$progression): void {
                $progression[] = $message;
            }, false, [$sourceId]);

        self::assertTrue($bilan['ok'], implode(' ; ', $bilan['erreurs']));
        self::assertCount(1, $bilan['sources'], 'la pose restreinte ne touche que la source demandée');
        self::assertTrue($bilan['instantane']['ok'], (string) ($bilan['instantane']['message'] ?? ''));
        $sourcePosee = null;
        foreach ($bilan['sources'] as $source) {
            if ((int) $source['id'] === $sourceId) {
                $sourcePosee = $source;
            }
        }
        self::assertIsArray($sourcePosee);
        self::assertNull($sourcePosee['erreur']);
        self::assertTrue($sourcePosee['indexation']['complet']);
        self::assertSame(1, $sourcePosee['indexation']['documents']);
        self::assertSame(1, $sourcePosee['indexation']['avec_texte']);
        self::assertFileExists($this->bac . '/index-sources/source-' . $sourceId . '/indexation.json');
        self::assertSame(['preuve.txt'], array_values(array_filter(scandir($this->source) ?: [], static fn (string $n): bool => $n !== '.' && $n !== '..')));
        self::assertNotEmpty($progression);

        $sante = Sante::depuisConfig($this->config, $this->pdo)->donnees();
        $ligne = null;
        foreach ($sante['sources'] as $candidat) {
            if ((int) $candidat['id'] === $sourceId) {
                $ligne = $candidat;
            }
        }
        self::assertIsArray($ligne);
        self::assertTrue($ligne['indexee']);
        self::assertSame('termine', $ligne['etat_indexation']);
        self::assertSame(1, $ligne['documents']);
        self::assertSame(1, $ligne['avec_texte']);
        self::assertNotSame('—', $ligne['dernier_instantane_affichage']);
        self::assertNotSame('', $ligne['destination']);
        self::assertNotSame('—', $ligne['prochaine_execution_affichage']);
        self::assertArrayHasKey('alerte', $ligne);
        self::assertTrue($ligne['instantane_couvert'], 'le premier instantané couvre 100 % de la source montée');
        self::assertSame(1, $ligne['instantane_fichiers']);
        self::assertTrue($ligne['instantane_copie_complete']);
        self::assertStringContainsString('copie complète', $ligne['instantane_couverture_affichage']);
        self::assertSame(1, (new Indexation($this->config, $this->pdo))->etat($sourceId)['documents']);

        $entree = (new DepotInstantanes($this->config))->registre()[0] ?? null;
        self::assertIsArray($entree);
        $resume = self::resumeSource($entree, $sourceId);
        self::assertSame(1, $resume['fichiers']);
        self::assertSame(strlen('contenu de la pose'), $resume['octets']);
        self::assertTrue($resume['copie_complete']);
        self::assertFalse($resume['registre_seul']);
        self::assertSame('', $resume['limite']);
        $fichierRegistre = $this->bac . '/instantanes/' . (string) ($entree['dossier'] ?? $entree['id']) . '/' . $resume['registre'];
        self::assertFileExists($fichierRegistre);
        $registre = json_decode((string) file_get_contents($fichierRegistre), true);
        self::assertIsArray($registre);
        $fichiers = $registre['fichiers'] ?? [];
        self::assertIsArray($fichiers);
        self::assertCount(1, $fichiers);
        $premier = $fichiers[0];
        self::assertSame('preuve.txt', $premier['chemin']);
        self::assertSame(strlen('contenu de la pose'), $premier['taille']);
        self::assertSame(hash('sha256', 'contenu de la pose'), $premier['empreinte']);
        foreach (['mtime', 'ctime', 'atime', 'date_modification', 'date_changement', 'date_acces'] as $champ) {
            self::assertArrayHasKey($champ, $premier);
        }
        self::assertNotSame('', (string) ($premier['proprietaire'] ?? ''));
        self::assertSame('contenu de la pose', file_get_contents($this->source . '/preuve.txt'),
            'la source n’est jamais modifiée par l’instantané');
        self::assertSame(['preuve.txt'], array_values(array_filter(scandir($this->source) ?: [],
            static fn (string $n): bool => $n !== '.' && $n !== '..')), 'aucun fichier écrit dans la source');
    }

    public function testSansEspaceLePremierInstantaneGardeLeRegistreSeulEtLaSanteDitLaLimite(): void
    {
        $contenu = str_repeat('A', 4096);
        file_put_contents($this->source . '/volumineux.txt', $contenu);
        $sourceId = (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => $this->prefixe . ' Source volumineuse',
            'chemin' => $this->source,
            'lecture_seule' => true,
            'ordre' => 100,
        ]);
        $this->sourcesCreees[] = $sourceId;
        $montages = new Montages($this->montageSourceRo());
        (new Indexation($this->config, $this->pdo, $montages))->passer($sourceId);

        $depot = new DepotInstantanes($this->config, null, null, null, static fn (string $dossier): int => 1);
        $entree = $depot->creer('test-fallback', 'applicatif');
        $resume = self::resumeSource($entree, $sourceId);
        self::assertFalse($resume['copie_complete']);
        self::assertTrue($resume['registre_seul']);
        self::assertSame(1, $resume['espace_disponible']);
        self::assertSame(strlen($contenu), $resume['espace_requis']);
        self::assertStringContainsString('copie complète impossible', $resume['limite']);
        self::assertStringContainsString('registre seul', $resume['limite']);

        $fichierRegistre = $this->bac . '/instantanes/' . (string) ($entree['dossier'] ?? $entree['id']) . '/' . $resume['registre'];
        self::assertFileExists($fichierRegistre, 'le registre des fichiers est conservé même sans copie');
        $registre = json_decode((string) file_get_contents($fichierRegistre), true);
        self::assertIsArray($registre);
        self::assertTrue($registre['registre_seul']);
        self::assertSame('volumineux.txt', $registre['fichiers'][0]['chemin']);
        self::assertSame(hash('sha256', $contenu), $registre['fichiers'][0]['empreinte']);
        self::assertFileDoesNotExist(InstantaneApplicatif::blob($this->bac . '/instantanes', hash('sha256', $contenu)),
            'aucun contenu n’est copié quand la destination ne suffit pas');

        $sante = Sante::depuisConfig($this->config, $this->pdo, $montages)->donnees();
        $ligne = null;
        foreach ($sante['sources'] as $candidat) {
            if ((int) $candidat['id'] === $sourceId) {
                $ligne = $candidat;
            }
        }
        self::assertIsArray($ligne);
        self::assertTrue($ligne['instantane_couvert']);
        self::assertFalse($ligne['instantane_copie_complete']);
        self::assertStringContainsString('registre seul', $ligne['instantane_couverture_affichage']);
        self::assertStringContainsString('copie complète impossible', $ligne['instantane_limite']);
        $alertes = array_values(array_filter((array) $ligne['alertes'],
            static fn (mixed $alerte): bool => is_string($alerte) && str_contains($alerte, 'registre seul')));
        self::assertNotEmpty($alertes, 'la limite est nommée sur l’écran de santé');
        self::assertStringContainsString('copie complète impossible', $alertes[0]);
    }

    /** Table de montages synthétique : la source du test est un partage CIFS monté ro. */
    private function montageSourceRo(): string
    {
        $fichier = $this->bac . '/mounts-ro';
        file_put_contents($fichier, implode("\n", [
            '/dev/sda2 / ext4 rw,relatime 0 0',
            '//samba/partage ' . $this->source . ' cifs ro,relatime,vers=3.0 0 0',
            '',
        ]));

        return $fichier;
    }

    /**
     * @param array<string, mixed> $entree
     * @return array<string, mixed>
     */
    private static function resumeSource(array $entree, int $sourceId): array
    {
        foreach ((array) ($entree['sources'] ?? []) as $resume) {
            if (is_array($resume) && (int) ($resume['source_id'] ?? 0) === $sourceId) {
                return $resume;
            }
        }
        self::fail('aucun résumé d’instantané pour la source ' . $sourceId);
    }

    public function testLaPosePlanifieLaVeilleLesInstantanesEtLaSauvegarde(): void
    {
        file_put_contents($this->source . '/planifie.txt', 'contenu planifié');
        $sourceId = (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => $this->prefixe . ' Source planifiée',
            'chemin' => $this->source,
            'lecture_seule' => false,
            'ordre' => 100,
        ]);
        $this->sourcesCreees[] = $sourceId;
        $espion = new OrdonnanceurEspion();
        $bilan = Pose::depuisConfig($this->config, $this->pdo, $espion)->poser(30, 5, null, false, [$sourceId]);
        self::assertTrue($bilan['ok'], implode(' ; ', $bilan['erreurs']));
        self::assertCount(1, $bilan['sources'], 'la pose restreinte ignore les sources résiduelles');
        self::assertSame(3, $espion->nombre(), 'veille, instantané et sauvegarde sont posés sans geste manuel');
        $taches = [];
        foreach ($espion->appels as $appel) {
            if (str_starts_with($appel, 'poser ')) {
                $nom = substr($appel, 6);
                $taches[] = ['nom' => $nom, 'tache' => $espion->tache($nom)];
            }
        }
        self::assertStringContainsString('veille', strtolower($taches[0]['nom']));
        self::assertStringContainsString('tache.php', (string) ($taches[0]['tache']['commande'] ?? ''));
        self::assertStringContainsString('instantanes/prendre.php', (string) ($taches[1]['tache']['commande'] ?? ''));
        self::assertStringContainsString('sauvegarde', strtolower($taches[2]['nom']));
        self::assertStringContainsString('sauvegarde.php', (string) ($taches[2]['tache']['commande'] ?? ''));
        self::assertStringContainsString('--auto', (string) ($taches[2]['tache']['commande'] ?? ''));
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }
}
