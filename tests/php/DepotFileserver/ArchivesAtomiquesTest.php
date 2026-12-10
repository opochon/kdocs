<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\Versions;
use Ged\Socle\Fichiers;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE du lot securite-fonds — ARCHIVES DE VERSIONS SANS PERTE POSSIBLE.
 *
 * Avant : `Versions::archiver()` et `Fichiers::archiver()` copiaient directement sous le nom final
 * `vNNN_<hash8>.<ext>`, et `contient()`/`cheminVersion()` ne lisaient que ce nom : une coupure
 * laissait une archive tronquée tenue pour valide. `restaurer()` copiait en place, donc une coupure
 * laissait un document vivant tronqué.
 *
 * Désormais : copie sous `.part`, empreinte sha256 recalculée et comparée à celle attendue, puis
 * `rename` ; la recherche d'une version relit le contenu ; la restauration passe par un temporaire
 * vérifié et un `rename` atomique.
 */
final class ArchivesAtomiquesTest extends TestCase
{
    private string $fonds;

    protected function setUp(): void
    {
        $this->fonds = SupportDepot::dossier('archives-atomiques');
    }

    protected function tearDown(): void
    {
        SupportDepot::supprimer($this->fonds);
    }

    /** Copie interrompue simulée : le contenu copié ne porte pas l'empreinte attendue. */
    public function testUneCopieQuiNePortePasLEmpreinteNEstJamaisPubliee(): void
    {
        $fichier = $this->fonds . '/2026/contrat.txt';
        SupportDepot::ecrire($fichier, 'v1');
        $versions = new Versions();

        try {
            $versions->archiver($fichier, 1, str_repeat('0', 64));
            self::fail('une copie dont l’empreinte ne correspond pas doit être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('incomplète', $e->getMessage());
        }

        self::assertSame([], $versions->lister($fichier), 'aucune vNNN_* n’est publiée');
        self::assertSame([], glob($this->fonds . '/2026/.contrat.txt/*') ?: [], 'aucun .part ne traîne');
        self::assertFalse($versions->contient($fichier, (string) hash('sha256', 'v1')));
    }

    /** Archive tronquée déposée à la main : le NOM ne fait pas foi, le contenu est relu. */
    public function testUneArchiveTronqueePoseeALaMainEstRefuseePuisReparee(): void
    {
        $fichier = $this->fonds . '/2026/facture.txt';
        SupportDepot::ecrire($fichier, 'v1');
        $empreinte = (string) hash('sha256', 'v1');
        $archive = $this->fonds . '/2026/.facture.txt/v001_' . substr($empreinte, 0, 8) . '.txt';
        SupportDepot::ecrire($archive, 'v');   // copie coupée : le nom annonce v1, le contenu non

        $versions = new Versions();
        self::assertFalse($versions->contient($fichier, $empreinte), 'une archive tronquée n’est pas une version');
        self::assertNull($versions->cheminVersion($fichier, substr($empreinte, 0, 8)));

        $rendue = $versions->archiver($fichier, 1, $empreinte);

        self::assertSame($archive, $rendue);
        self::assertSame('v1', (string) file_get_contents($rendue), 'la copie juste remplace l’archive tronquée');
        self::assertTrue($versions->contient($fichier, $empreinte));
    }

    /** Même garantie pour le dépôt applicatif (`Socle\Fichiers::archiver`). */
    public function testFichiersArchiverVerifieLEmpreinteAvantDePublier(): void
    {
        $fichier = $this->fonds . '/2026/piece.txt';
        SupportDepot::ecrire($fichier, 'contenu synthétique');
        $dossier = Fichiers::dossierVersions($fichier);

        try {
            Fichiers::archiver($fichier, 1, str_repeat('a', 64));
            self::fail('une copie dont l’empreinte ne correspond pas doit être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('incomplète', $e->getMessage());
        }
        self::assertSame([], glob($dossier . '/*') ?: [], 'aucun fichier publié, aucun .part');
        self::assertSame([], glob($dossier . '/*.part') ?: []);

        $empreinte = Fichiers::empreinte($fichier);
        $archive = Fichiers::archiver($fichier, 1, $empreinte);
        self::assertSame('contenu synthétique', (string) file_get_contents($archive));
        self::assertSame($archive, Fichiers::archiver($fichier, 1, $empreinte), 'le même contenu ne double pas');
    }

    public function testLaRestaurationEcritParUnTemporaireEtRendLeShaDeLaVersion(): void
    {
        $fichier = $this->fonds . '/2026/contrat.txt';
        SupportDepot::ecrire($fichier, 'v1');
        $versions = new Versions();
        $v1 = (string) hash('sha256', 'v1');
        $versions->archiver($fichier, 1, $v1);
        SupportDepot::ecrire($fichier, 'v2');

        $rendu = $versions->restaurer($fichier, substr($v1, 0, 8));

        self::assertSame($v1, $rendu);
        self::assertSame($v1, hash_file('sha256', $fichier), 'le document vivant porte exactement la version choisie');
        self::assertSame([], glob($this->fonds . '/2026/contrat.txt.*.tmp') ?: [], 'aucun temporaire ne reste');
        self::assertTrue($versions->contient($fichier, (string) hash('sha256', 'v2')),
            'le contenu vivant d’avant restauration a été archivé');
    }

    /** Échec du rename : le document vivant n'est ni tronqué ni remplacé. */
    public function testSiLaPublicationEchoueLeDocumentVivantResteIntact(): void
    {
        $fichier = $this->fonds . '/2026/contrat.txt';
        SupportDepot::ecrire($fichier, 'v1');
        $versions = new Versions();
        $v1 = (string) hash('sha256', 'v1');
        $versions->archiver($fichier, 1, $v1);

        // Le chemin du document vivant est occupé par un DOSSIER : la publication ne peut pas aboutir.
        unlink($fichier);
        mkdir($fichier, 0775, true);
        SupportDepot::ecrire($fichier . '/sentinelle.txt', 'intact');

        try {
            $versions->restaurer($fichier, substr($v1, 0, 8));
            self::fail('une publication impossible doit être nommée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('document vivant est intact', $e->getMessage());
        }

        self::assertSame('intact', (string) file_get_contents($fichier . '/sentinelle.txt'),
            'le contenu vivant n’a pas été touché');
        self::assertSame([], glob($this->fonds . '/2026/contrat.txt.*.tmp') ?: [], 'aucun temporaire ne reste');
    }
}
