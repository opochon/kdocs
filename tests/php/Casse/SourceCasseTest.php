<?php

declare(strict_types=1);

namespace Ged\Tests\Casse;

use Ged\Socle\DepotFichiers;
use Ged\Socle\Indexeur;
use Ged\Sources\ErreurSource;
use Ged\Sources\Sources;
use Ged\Sources\Schema as SchemaSources;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Atelier de casse, cas 7 : dossier source en lecture seule ou indisponible (montage perdu) → AUCUNE écriture
 * tentée (le disque est identique avant/après, jusqu'aux dossiers créés), message clair, rien de perdu dans l'index.
 */
#[Group('casse')]
final class SourceCasseTest extends TestCase
{
    use SupportCasse;

    protected function setUp(): void
    {
        $this->setUpCasse();
        SchemaSources::installer($this->pdo);
        (new Sources($this->config, $this->pdo))->assurerDefaut();
    }

    protected function tearDown(): void
    {
        $this->tearDownCasse();
    }

    /** Une source en lecture seule : tout geste d'écriture est refusé nommément, le disque ne bouge pas d'un octet. */
    public function testUneSourceEnLectureSeuleNeRecoitAucuneEcriture(): void
    {
        $dossier = $this->racine . '/lecture-seule';
        mkdir($dossier, 0775, true);
        $sources = new Sources($this->config, $this->pdo);
        $sourceId = $sources->enregistrer(['nom' => 'Casse RO ' . bin2hex(random_bytes(3)), 'chemin' => $dossier]);
        $depot = new DepotFichiers($this->config, null, $sourceId);
        $id = $depot->deposer($this->pieceADeposer('p.pdf', 'PIECE'), ['titre' => 'Pièce', 'dossier' => 'Dossier']);
        $sources->enregistrer(['nom' => 'Casse RO ' . bin2hex(random_bytes(3)), 'chemin' => $dossier, 'lecture_seule' => true], $sourceId);
        $avant = $this->empreintes($dossier);
        $dossiersAvant = $this->dossiers($dossier);
        $nouveau = $this->pieceADeposer('n.pdf', 'NOUVEAU');

        $gestes = [
            'dépôt' => fn () => $depot->deposer($nouveau, ['titre' => 'Autre']),
            'nouvelle version' => fn () => $depot->remplacerContenu($id, $nouveau, 'olivia'),
            'restauration de version' => fn () => $depot->restaurerVersion($id, 1, 'olivia'),
            'mise à jour' => fn () => $depot->mettreAJour($id, ['titre' => 'Autre titre', 'type' => 'facture'], 'olivia'),
            'corbeille' => fn () => $depot->miseALaCorbeille($id, 'olivia'),
        ];
        foreach ($gestes as $nom => $geste) {
            try {
                $geste();
                self::fail("$nom : une source en lecture seule a accepté une écriture");
            } catch (ErreurSource $e) {
                self::assertSame(403, $e->getCode(), "$nom : code 403");
                self::assertStringContainsString('lecture seule', $e->getMessage(), "$nom : le message dit pourquoi");
            }
        }

        try {
            $depot->purger($id, 'olivia');
            self::fail('la purge a été acceptée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('refusée', $e->getMessage(), 'la purge reste refusée et nommée');
        }

        self::assertSame($avant, $this->empreintes($dossier), 'aucun fichier créé, modifié ou retiré (versions, méta et temporaires compris)');
        self::assertSame($dossiersAvant, $this->dossiers($dossier), 'aucun dossier créé');
        self::assertSame(hash('sha256', 'PIECE'), $this->pdo->query("SELECT empreinte FROM documents WHERE id = $id")->fetchColumn());
        self::assertNull($this->pdo->query("SELECT supprime_le FROM documents WHERE id = $id")->fetchColumn(), 'pas à la corbeille');
    }

    /** Un montage explicite perdu : refus nommé (503), aucun dossier recréé sous le point de montage, index intact. */
    public function testUnMontageAbsentNeRecoitAucuneEcritureEtLIndexResteIntact(): void
    {
        $dossier = $this->racine . '/montage';
        mkdir($dossier, 0775, true);
        $sources = new Sources($this->config, $this->pdo);
        $sourceId = $sources->enregistrer(['nom' => 'Casse montage ' . bin2hex(random_bytes(3)), 'chemin' => $dossier]);
        $depot = new DepotFichiers($this->config, null, $sourceId);
        $id = $depot->deposer($this->pieceADeposer('p.pdf', 'PIECE'), ['titre' => 'Pièce', 'dossier' => 'Dossier']);
        rename($dossier, $this->racine . '/montage-parti');   // le partage n'est plus monté
        $nouveau = $this->pieceADeposer('n.pdf', 'NOUVEAU');

        foreach ([
            'dépôt' => fn () => $depot->deposer($nouveau, ['titre' => 'Autre']),
            'nouvelle version' => fn () => $depot->remplacerContenu($id, $nouveau, 'olivia'),
            'corbeille' => fn () => $depot->miseALaCorbeille($id, 'olivia'),
        ] as $nom => $geste) {
            try {
                $geste();
                self::fail("$nom : accepté alors que le montage est absent");
            } catch (ErreurSource $e) {
                self::assertSame(503, $e->getCode());
                self::assertStringContainsString('indisponible', $e->getMessage(), "$nom : message clair");
            }
        }
        self::assertDirectoryDoesNotExist($dossier, 'rien n\'a été recréé sous le point de montage');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM documents WHERE source_id = $sourceId")->fetchColumn(), 'index intact');
    }

    /**
     * Le fonds PAR DÉFAUT (STORAGE_ROOT, souvent un partage monté) disparaît alors que l'index connaît des documents :
     * ni dépôt, ni passage de l'indexeur ne doivent recréer le dossier (écriture sur le disque local sous le point
     * de montage), et l'indexeur ne doit pas dater « absent » tout le fonds sur la foi d'un montage perdu.
     */
    public function testLeFondsParDefautPerduNEstPasRecreeEtNEstPasDecreteVide(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('p.pdf', 'PIECE'), ['titre' => 'Pièce', 'type' => 'note', 'date' => '2026-09-09']);
        $fonds = $this->racine . '/fonds';
        rename($fonds, $this->racine . '/fonds-parti');
        $nouveau = $this->pieceADeposer('n.pdf', 'NOUVEAU');

        try {
            $this->depot->deposer($nouveau, ['titre' => 'Autre']);
            self::fail('un dépôt a été accepté alors que le fonds est introuvable');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('indisponible', $e->getMessage(), 'refus clair : ' . $e->getMessage());
        }
        try {
            (new Indexeur($this->config))->passer();
            self::fail('l\'indexeur a passé sur un fonds introuvable');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('indisponible', $e->getMessage(), 'refus clair : ' . $e->getMessage());
        }

        try {
            (new \Ged\Socle\Reconstructeur($this->config))->reconstruire(true);
            self::fail('la reconstruction a vidé l\'index sur un fonds introuvable');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('indisponible', $e->getMessage());
        }

        self::assertDirectoryDoesNotExist($fonds, 'le point de montage n\'a pas été recréé par une écriture');
        self::assertNull($this->pdo->query("SELECT absent_depuis FROM documents WHERE id = $id")->fetchColumn(),
            'un fonds introuvable n\'est pas un fonds vide : rien n\'est daté absent');

        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(), 'l\'index n\'a pas été vidé');

        // Le partage revient : tout est comme avant, sans intervention.
        rename($this->racine . '/fonds-parti', $fonds);
        self::assertSame(1, $this->depot->deposer($nouveau, ['titre' => 'Autre']) - $id);
    }

    /** @return list<string> */
    private function dossiers(string $racine): array
    {
        $liste = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            if ($f->isDir()) {
                $liste[] = substr($f->getPathname(), strlen($racine) + 1);
            }
        }
        sort($liste);

        return $liste;
    }
}
