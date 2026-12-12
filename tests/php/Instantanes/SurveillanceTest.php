<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\AuditQui;
use Ged\Instantanes\Resultat;
use Ged\Instantanes\Surveillance;
use PHPUnit\Framework\TestCase;

/** Surveillance continue par relevés courts : ajout, modification, renommage, suppression, auteur. */
final class SurveillanceTest extends TestCase
{
    use SupportInstantanes;

    protected function setUp(): void
    {
        $this->setUpInstantanes();
    }

    protected function tearDown(): void
    {
        $this->tearDownInstantanes();
    }

    public function testPremierReleveInitialiseLaBaseSansInventerDEvenements(): void
    {
        $this->ecrire('2026/a.txt', 'a');
        $surveillance = new Surveillance($this->config(), new ExecuteurFactice('Linux'), new HorlogeFigee());

        $bilan = $surveillance->relever();

        self::assertTrue($bilan['initialise']);
        self::assertSame([], $bilan['evenements']);
        self::assertFileExists($this->depotRoot() . '/etat-courant.json');
    }

    public function testDetecteAjoutModificationRenommageEtSuppression(): void
    {
        $this->ecrire('2026/a.txt', 'version un');
        $this->ecrire('2026/b.txt', 'b unique');
        $this->ecrire('2026/c.txt', 'c unique');
        $horloge = new HorlogeFigee(1_765_000_000);
        $surveillance = new Surveillance($this->config(), new ExecuteurFactice('Linux'), $horloge);
        $surveillance->relever();

        $horloge->avancer(60);
        $this->ecrire('2026/a.txt', 'version deux');
        rename($this->racine() . '/2026/b.txt', $this->racine() . '/2026/b-renomme.txt');
        unlink($this->racine() . '/2026/c.txt');
        $this->ecrire('2026/nouveau.txt', 'nouveau unique');

        $evenements = $surveillance->relever()['evenements'];
        $parAction = [];
        foreach ($evenements as $e) {
            $parAction[$e['action']][] = $e['chemin'];
        }
        self::assertContains('2026/a.txt', $parAction['Modifié'] ?? []);
        self::assertContains('2026/b-renomme.txt', $parAction['Renommé'] ?? []);
        self::assertContains('2026/c.txt', $parAction['Supprimé'] ?? []);
        self::assertContains('2026/nouveau.txt', $parAction['Ajouté'] ?? []);
        self::assertSame(AuditQui::AUDIT_INACTIF, $evenements[0]['qui'],
            'un audit non armé est nommé, jamais remplacé par « compte inconnu »');
        self::assertStringContainsString('suppression de', (string) $evenements[0]['phrase']);
        self::assertStringContainsString('disque', $evenements[0]['par']);

        // Un second relevé sans changement n'ajoute rien.
        self::assertSame([], $surveillance->relever()['evenements']);
    }

    public function testLAuteurVientDeLAuditSystemeQuandIlEstActif(): void
    {
        $this->ecrire('2026/a.txt', 'a');
        $audit = new AuditQui($this->config(), $this->executeurAudit());
        $surveillance = new Surveillance($this->config(), new ExecuteurFactice('Linux'), new HorlogeFigee(), $audit);
        $surveillance->relever();

        $this->ecrire('2026/a.txt', 'a modifié');
        $evenements = $surveillance->relever()['evenements'];

        self::assertCount(1, $evenements);
        self::assertSame('luc.r', $evenements[0]['qui']);
        self::assertSame('luc.r', $evenements[0]['qui_complet']);
        self::assertMatchesRegularExpression('/^luc\.r a modifié a\.txt à \d{2}:\d{2}$/', (string) $evenements[0]['phrase']);
    }

    private function executeurAudit(): ExecuteurFactice
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('auditctl -s', new Resultat(0, "enabled 1\n"))
            ->repondreMotif('auditctl -l', new Resultat(0, '-w ' . $this->racine() . ' -p wa -k kged' . "\n"))
            ->repondreMotif('ausearch -k kged', new Resultat(0, implode("\n", [
                'type=SYSCALL msg=audit(1765000060.000:42): arch=c000003e syscall=257 success=yes auid=1000 uid=1000 gid=1000 euid=1000 acct="luc.r" exe="/usr/bin/touch" key="kged"',
                'type=PATH msg=audit(1765000060.000:42): item=1 name="' . $this->racine() . '/2026/a.txt" inode=42 nametype=CREATE',
            ]) . "\n"));

        return $executeur;
    }
}
