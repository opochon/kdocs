<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\DepotSepare;
use Ged\DepotFileserver\EtatVeille;
use Ged\DepotFileserver\HorlogeFigee;
use Ged\DepotFileserver\Veille;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE des GARDE-FOUS du lot securite-fonds :
 *
 *  - refus NOMMÉ quand le dépôt séparé (la garantie) est sur le même volume que le fonds : deux
 *    chemins, deux verdicts (même volume refusé, volumes différents acceptés) ;
 *  - état « veille en retard » quand la dernière passe date de plus de deux intervalles, visible par
 *    la même vérité que `veille --etat` (`EtatVeille::resume`).
 */
final class GardesFousVeilleTest extends TestCase
{
    private string $fonds;
    private string $garantie;

    protected function setUp(): void
    {
        $this->fonds = SupportDepot::dossier('garde-fou-fonds');
        $this->garantie = SupportDepot::dossier('garde-fou-garantie');
    }

    protected function tearDown(): void
    {
        SupportDepot::supprimer($this->fonds);
        SupportDepot::supprimer($this->garantie);
    }

    public function testLeDepotSepareSurLeMemeVolumeEstRefuseEnNommantLaCause(): void
    {
        $veille = new Veille(
            $this->fonds,
            new DepotSepare($this->garantie),
            new HorlogeFigee('2026-12-10T10:00:00+01:00'),
            true,
        );

        self::assertTrue(Veille::memeVolume($this->fonds, $this->garantie),
            'les deux dossiers de test sont bien sur le même volume');
        self::assertNotNull($veille->volumePartage());
        self::assertStringContainsString('même volume', (string) $veille->volumePartage());
        self::assertNotNull($veille->gardeFouVolume());

        try {
            $veille->passer();
            self::fail('la veille doit refuser de tourner quand la garantie est sur le volume du fonds');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('veille refusée', $e->getMessage());
            self::assertStringContainsString('même volume', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->fonds . '/.depot-fileserver/empreintes.json',
            'un refus n’écrit rien, il ne prétend rien avoir relevé');
    }

    public function testDeuxVolumesDifferentsOntDeuxVerdicts(): void
    {
        // Le verdict est calculé sur la RACINE DE VOLUME (lettre de lecteur, périphérique `stat`).
        self::assertTrue(Veille::memesVolumes('c:', 'C:'));
        self::assertFalse(Veille::memesVolumes('C:', 'E:'), 'deux lettres de lecteur = deux volumes');
        self::assertFalse(Veille::memesVolumes('/dev/sda1', '/dev/sdb1'), 'deux périphériques = deux volumes');
        self::assertSame(Veille::volume($this->fonds), Veille::volume($this->garantie),
            'deux dossiers frères partagent le volume de la machine de test');
    }

    public function testLEtatDistingueUnePasseRecenteDUneVeilleEnRetard(): void
    {
        $veille = new Veille(
            $this->fonds,
            new DepotSepare($this->garantie),
            new HorlogeFigee('2026-12-10T10:00:00+01:00'),
            true,
        );
        $planification = new \Ged\DepotFileserver\Planification(
            $this->fonds,
            'GED-veille-test',
            'gedv2_test',
            '(php) (tools/tache.php) veille --base=gedv2_test',
            new OrdonnanceurEspion(),
            'Linux',
        );
        $planification->poser();
        $etat = new EtatVeille($veille, $planification);
        $maintenant = new \DateTimeImmutable('2026-12-10T10:00:00+01:00');

        // Dernière passe il y a 30 minutes : au-delà de deux intervalles de 5 minutes → en retard.
        $this->ecrireDernierReleve('2026-12-10T09:30:00+01:00');
        $resume = $etat->resume($maintenant);
        self::assertTrue($resume['veille_en_retard']);
        self::assertTrue($resume['retard']['en_retard']);
        self::assertSame(30, $resume['retard']['minutes']);
        self::assertSame(10, $resume['retard']['seuil_minutes']);
        self::assertStringContainsString('seuil', (string) $resume['retard']['cause']);
        self::assertNotNull($resume['garde_fous']['volume_partage'], 'le volume partagé est toujours dit');
        self::assertNotNull($resume['garde_fous']['refus'], 'et le refus armé est dit aussi');

        // Deux minutes après une passe : rien à signaler.
        $this->ecrireDernierReleve('2026-12-10T09:58:00+01:00');
        $resume = $etat->resume($maintenant);
        self::assertFalse($resume['veille_en_retard']);
        self::assertFalse($resume['retard']['en_retard']);
        self::assertSame(2, $resume['retard']['minutes']);
        self::assertNull($resume['retard']['cause']);

        // Aucune passe du tout : en retard, avec sa cause.
        unlink($this->fonds . '/.depot-fileserver/dernier-releve.json');
        $resume = $etat->resume($maintenant);
        self::assertTrue($resume['veille_en_retard']);
        self::assertStringContainsString('jamais tourné', (string) $resume['retard']['cause']);
    }

    private function ecrireDernierReleve(string $instant): void
    {
        \Ged\DepotFileserver\Arborescence::assurerDossier($this->fonds . '/.depot-fileserver');
        file_put_contents($this->fonds . '/.depot-fileserver/dernier-releve.json', json_encode([
            'instant' => $instant, 'duree_ms' => 12, 'fichiers' => 0, 'evenements' => 0, 'erreurs' => [],
        ], JSON_UNESCAPED_SLASHES));
    }
}
