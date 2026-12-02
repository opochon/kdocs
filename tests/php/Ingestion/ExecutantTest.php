<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Ingestion\Executant;
use PHPUnit\Framework\TestCase;

/**
 * Recette rc1 du 02-12 : trois PDF déposés sont restés « en attente » sans que rien ne le signale, faute
 * d'exécutant (aucune tâche planifiée). L'exécutant de l'ingestion laisse une trace à chaque passage ;
 * le produit alerte quand des documents attendent et que personne n'est passé depuis le seuil.
 */
final class ExecutantTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/ged-executant-' . bin2hex(random_bytes(4));
        mkdir($this->dossier);
    }

    protected function tearDown(): void
    {
        @unlink($this->dossier . '/executant.json');
        @rmdir($this->dossier);
    }

    private function a(string $quand): \DateTimeImmutable
    {
        return new \DateTimeImmutable($quand, new \DateTimeZone('UTC'));
    }

    public function testJamaisPasseAvecDesDocumentsEnAttenteEstUneAlerte(): void
    {
        $etat = (new Executant($this->dossier, 10))->etat(3, $this->a('2026-12-02 10:00'));
        self::assertSame('alerte', $etat['niveau']);
        self::assertNull($etat['depuis_minutes']);
        self::assertStringContainsString('jamais passée', $etat['message']);
        self::assertStringContainsString('3 documents attendent', $etat['message']);
        self::assertStringNotContainsString('tools/', $etat['message'], 'aucune commande technique à l’écran');
        self::assertStringNotContainsString('php ', $etat['message'], 'aucune commande technique à l’écran');
        self::assertStringContainsString('Suivi des traitements', $etat['message'], 'le message nomme le geste');
    }

    public function testRienEnAttenteNestPasUneAlerte(): void
    {
        $etat = (new Executant($this->dossier, 10))->etat(0, $this->a('2026-12-02 10:00'));
        self::assertSame('ok', $etat['niveau']);
    }

    public function testUnPassageRecentEstOk(): void
    {
        $ex = new Executant($this->dossier, 10);
        $ex->noter('planificateur', ['ranges' => 1], $this->a('2026-12-02 10:00'));
        $etat = $ex->etat(2, $this->a('2026-12-02 10:04'));
        self::assertSame('ok', $etat['niveau']);
        self::assertSame(4, $etat['depuis_minutes']);
        self::assertSame('planificateur', $etat['source']);
    }

    public function testAucunPassageDepuisLeSeuilAvecDesDocumentsEnAttenteEstUneAlerteChiffree(): void
    {
        $ex = new Executant($this->dossier, 10);
        $ex->noter('planificateur', [], $this->a('2026-12-02 10:00'));
        $etat = $ex->etat(3, $this->a('2026-12-02 10:25'));
        self::assertSame('alerte', $etat['niveau']);
        self::assertSame(25, $etat['depuis_minutes']);
        self::assertStringContainsString('Aucun passage de l’ingestion depuis 25 min', $etat['message']);
    }

    public function testLeRelaisWebNePasseQueSiLeDernierPassageEstAncien(): void
    {
        $ex = new Executant($this->dossier, 10);
        self::assertTrue($ex->doitRelayer(3, $this->a('2026-12-02 10:00')), 'jamais passé : relayer');
        $ex->noter('planificateur', [], $this->a('2026-12-02 10:00'));
        self::assertFalse($ex->doitRelayer(3, $this->a('2026-12-02 10:02')));
        self::assertTrue($ex->doitRelayer(3, $this->a('2026-12-02 10:04')));
    }

    public function testUneTraceIllisibleVautJamaisPasseSansPlanter(): void
    {
        file_put_contents($this->dossier . '/executant.json', '{abime');
        $ex = new Executant($this->dossier, 10);
        self::assertNull($ex->dernierPassage());
        self::assertSame('alerte', $ex->etat(1, $this->a('2026-12-02 10:00'))['niveau']);
    }
}
