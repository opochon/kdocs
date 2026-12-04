<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Instantanes\AuditQui;
use Ged\Instantanes\Resultat;
use PHPUnit\Framework\TestCase;

/** Audit « qui » : état Linux/Windows, lecture des événements, configuration proposée et refus nommés. */
final class AuditQuiTest extends TestCase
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

    public function testEtatLinuxActifQuandAuditctlEstArmeEtReglePresente(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('auditctl -s', new Resultat(0, "enabled 1\n"))
            ->repondreMotif('auditctl -l', new Resultat(0, '-w ' . $this->racine() . ' -p wa -k kged' . "\n"));

        $etat = (new AuditQui($this->config(), $executeur))->etat();

        self::assertTrue($etat['actif']);
        self::assertSame('auditd', $etat['mecanisme']);
        self::assertFalse($etat['configurable']);
        self::assertStringContainsString('auditd', $etat['libelle']);
    }

    public function testEvenementsLinuxAusearchNommentLAuteurEtLEmplacement(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('ausearch -k kged', new Resultat(0, implode("\n", [
            'type=SYSCALL msg=audit(1765000060.000:42): arch=c000003e syscall=257 success=yes auid=1000 uid=1000 acct="marie.b" exe="/usr/bin/rm" key="kged"',
            'type=PATH msg=audit(1765000060.000:42): item=1 name="' . $this->racine() . '/2026/offre.pdf" inode=42 nametype=DELETE',
        ]) . "\n"));

        $evenements = (new AuditQui($this->config(), $executeur))->evenements(1_765_000_000);

        self::assertCount(1, $evenements);
        self::assertSame('marie.b', $evenements[0]['auteur']);
        self::assertSame('Supprimé', $evenements[0]['action']);
        self::assertSame('2026/offre.pdf', $evenements[0]['chemin']);
    }

    public function testEvenementsSansAuteurAffichentCompteInconnu(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('ausearch -k kged', new Resultat(0, implode("\n", [
            'type=SYSCALL msg=audit(1765000060.000:42): arch=c000003e syscall=257 success=yes auid=4294967295 uid=0 acct="(unknown)" key="kged"',
            'type=PATH msg=audit(1765000060.000:42): item=1 name="' . $this->racine() . '/2026/x.pdf" inode=42 nametype=CREATE',
        ]) . "\n"));

        $evenements = (new AuditQui($this->config(), $executeur))->evenements(1_765_000_000);

        self::assertSame('compte inconnu', $evenements[0]['auteur']);
    }

    public function testEvenementsWindows4663SontLusDansLeJournalSecurite(): void
    {
        $executeur = new ExecuteurFactice('Windows');
        $executeur->repondreMotif('Get-WinEvent', new Resultat(0, (string) json_encode([[
            'Horodatage' => '2026-12-05T09:14:07Z',
            'Evenement' => 4663,
            'Utilisateur' => 'KARBONIC\\luc.r',
            'Objet' => 'C:\\GED\\Atelier\\Plans\\rez.pdf',
            'Acces' => 'DELETE',
        ]])));
        $executeur->repondreMotif('auditpol /get', new Resultat(0, "Succès et échec\n"));

        $audit = new AuditQui($this->config(), $executeur);
        $etat = $audit->etat();
        $evenements = $audit->evenements(1_765_000_000);

        self::assertTrue($etat['actif']);
        self::assertSame('audit-objet', $etat['mecanisme']);
        self::assertCount(1, $evenements);
        self::assertSame('luc.r', $evenements[0]['auteur']);
        self::assertSame('luc.r (KARBONIC)', $evenements[0]['qui_complet']);
        self::assertSame('Supprimé', $evenements[0]['action']);
    }

    public function testConfigurationAutomatiqueNommeLeRefusDeDroit(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('auditctl -w', new Resultat(1, '', 'Operation not permitted'));

        $resultat = (new AuditQui($this->config(), $executeur))->configurer();

        self::assertFalse($resultat['ok']);
        self::assertStringContainsString('root', $resultat['message']);
        self::assertStringContainsString('auditctl -w', implode(' ', $resultat['commandes'][0]));
    }

    public function testConfigurationAutomatiqueReussieSurLinux(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('auditctl -w', new Resultat(0, ''));

        $resultat = (new AuditQui($this->config(), $executeur))->configurer();

        self::assertTrue($resultat['ok']);
        self::assertStringContainsString('Règle auditd', $resultat['message']);
    }
}
