<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\Arborescence;
use Ged\DepotFileserver\Manifeste;
use Ged\DepotFileserver\Reconciliation;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du PONT veille → index (constats 3, 4 et 5 de la recette du 11.12.2026) :
 *
 * - un fichier supprimé hors GED est DATÉ absent (`absent_depuis`), jamais supprimé de l'index ;
 * - un fichier réapparu est rétabli ;
 * - un contenu modifié hors GED aligne l'empreinte de l'index et rend la version d'avant visible
 *   dans `document_versions` (donc restaurable depuis la fiche).
 *
 * La veille elle-même n'est pas rejouée ici : le manifeste est posé tel qu'elle l'écrit, et le pont
 * est jugé sur la base `gedv2_test` avec un fonds jetable hors du dépôt.
 */
final class ReconciliationTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $bac;
    private string $fonds;
    private string $sel;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'le pont ne teste que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);

        $this->sel = bin2hex(random_bytes(5));
        $this->bac = sys_get_temp_dir() . '/gedv2-pont-' . $this->sel;
        $this->fonds = $this->bac . '/fonds';
        if (!mkdir($this->fonds, 0775, true) && !is_dir($this->fonds)) {
            self::fail('fonds de test : création impossible');
        }
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->fonds);
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM document_versions WHERE document_id IN (SELECT id FROM documents WHERE chemin_relatif LIKE ?)')
            ->execute(['pont-' . $this->sel . '%']);
        $this->pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute(['pont-' . $this->sel . '%']);
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->supprimer($this->bac);
    }

    public function testUnFichierSupprimeHorsGEDEstDateAbsentSansEtreSupprime(): void
    {
        $relatif = 'pont-' . $this->sel . '/2026/Facture/disparue.pdf';
        $id = $this->document($relatif, 'contenu vivant');
        unlink($this->fonds . '/' . $relatif);

        $this->manifeste([$relatif => $this->entree('absent', '', 0, '2026-12-11T10:21:08+00:00')]);

        $bilan = Reconciliation::depuisConfig($this->config)->appliquer();

        self::assertSame(1, $bilan['absents']);
        self::assertSame('2026-12-11 10:21:08', $this->colonne('absent_depuis', $id),
            'la date de la veille est reportée, jamais l’heure du passage');
        self::assertSame('valide', $this->colonne('statut', $id), 'le document n’est ni supprimé ni reclassé');
    }

    public function testUnFichierReapparuEstRetabli(): void
    {
        $relatif = 'pont-' . $this->sel . '/2026/Facture/revenue.pdf';
        $id = $this->document($relatif, 'revenu');
        $this->pdo->prepare('UPDATE documents SET absent_depuis = ? WHERE id = ?')->execute(['2026-12-10 09:00:00', $id]);

        $this->manifeste([$relatif => $this->entree('present', (string) hash_file('sha256', $this->fonds . '/' . $relatif), 6, null)]);

        $bilan = Reconciliation::depuisConfig($this->config)->appliquer();

        self::assertSame(1, $bilan['retablis']);
        self::assertNull($this->colonne('absent_depuis', $id), 'un fichier de retour n’est plus signalé absent');
    }

    public function testUneModificationHorsGEDRendLAncienneVersionVisibleEtRestaurable(): void
    {
        $relatif = 'pont-' . $this->sel . '/2026/Facture/modifiee.pdf';
        $ancien = 'contenu original';
        $id = $this->document($relatif, $ancien);

        // L'utilisateur modifie le fichier dans le dossier ; la veille a archivé l'ancien contenu.
        $nouveau = 'contenu modifié hors application';
        file_put_contents($this->fonds . '/' . $relatif, $nouveau);
        $archive = Arborescence::dossierVersions($this->fonds . '/' . $relatif);
        mkdir($archive, 0775, true);
        $nomArchive = 'v001_' . substr(hash('sha256', $ancien), 0, 8) . '.pdf';
        file_put_contents($archive . '/' . $nomArchive, $ancien);

        $this->manifeste([$relatif => $this->entree('present', (string) hash('sha256', $nouveau), strlen($nouveau), null)]);

        $bilan = Reconciliation::depuisConfig($this->config)->appliquer();

        self::assertSame(1, $bilan['modifies']);
        self::assertSame(hash('sha256', $nouveau), $this->colonne('empreinte', $id),
            'l’index suit le contenu réellement présent dans le dossier');
        $versions = $this->pdo->prepare('SELECT numero, nom_archive, empreinte FROM document_versions WHERE document_id = ?');
        $versions->execute([$id]);
        $lignes = $versions->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $lignes, 'la version d’avant la modification est listée');
        self::assertSame(1, (int) $lignes[0]['numero']);
        self::assertSame($nomArchive, (string) $lignes[0]['nom_archive']);
        self::assertSame(hash('sha256', $ancien), (string) $lignes[0]['empreinte'],
            'l’empreinte complète permet de télécharger la version depuis la fiche');
    }

    public function testUnSecondPassageSansChangementNEcritRien(): void
    {
        $relatif = 'pont-' . $this->sel . '/2026/Facture/stable.pdf';
        $id = $this->document($relatif, 'stable');
        $this->manifeste([$relatif => $this->entree('present', (string) hash_file('sha256', $this->fonds . '/' . $relatif), 6, null)]);

        $premier = Reconciliation::depuisConfig($this->config)->appliquer();
        $second = Reconciliation::depuisConfig($this->config)->appliquer();

        self::assertSame(0, $premier['modifies'], 'un index déjà aligné n’est pas réécrit');
        self::assertSame(['absents' => 0, 'retablis' => 0, 'modifies' => 0, 'versions' => 0, 'ignores' => 0], $second,
            'un second passage sans changement est idempotent');
        self::assertSame(hash_file('sha256', $this->fonds . '/' . $relatif), $this->colonne('empreinte', $id));
    }

    /** @return array<string, mixed> */
    private function entree(string $etat, string $empreinte, int $taille, ?string $absentDepuis): array
    {
        return ['empreinte' => $empreinte, 'taille' => $taille, 'mtime' => time(), 'vu_le' => date('c'),
            'etat' => $etat, 'absent_depuis' => $absentDepuis, 'versionnee' => true, 'garanti' => true];
    }

    /** @param array<string, array<string, mixed>> $fichiers */
    private function manifeste(array $fichiers): void
    {
        (new Manifeste($this->fonds))->ecrire($fichiers, date('c'));
    }

    private function document(string $relatif, string $contenu): int
    {
        $absolu = $this->fonds . '/' . $relatif;
        if (!is_dir(dirname($absolu)) && !mkdir(dirname($absolu), 0775, true) && !is_dir(dirname($absolu))) {
            self::fail('rangement de test impossible');
        }
        file_put_contents($absolu, $contenu);
        file_put_contents($absolu . '.meta.json', '{"titre":"Pièce du pont"}');

        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, empreinte, taille, mime, meta, statut)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$relatif, basename($relatif), 'Pièce du pont', 'Facture', hash('sha256', $contenu),
                strlen($contenu), 'application/pdf', '{"titre":"Pièce du pont"}', 'valide']);

        return (int) $this->pdo->lastInsertId();
    }

    private function colonne(string $colonne, int $id): ?string
    {
        $requete = $this->pdo->prepare('SELECT ' . $colonne . ' FROM documents WHERE id = ?');
        $requete->execute([$id]);
        $valeur = $requete->fetchColumn();

        return $valeur === false || $valeur === null ? null : (string) $valeur;
    }

    private function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterateur as $element) {
            /** @var \SplFileInfo $element */
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }
}
