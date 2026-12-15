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

        self::assertSame('root', $evenements[0]['auteur'], 'root est un compte réel, jamais un vide');
    }

    public function testEvenementsWindows4663Et4660XmlReelSontRapprochesParHandleId(): void
    {
        $executeur = new ExecuteurFactice('Windows');
        $fixture = (string) file_get_contents(__DIR__ . '/fixtures/evenements-4663-4660.xml');
        $executeur->repondreMotif('Get-WinEvent', new Resultat(0, $fixture));
        $executeur->repondreMotif('auditpol /get', new Resultat(0, "Succès et échec\n"));
        // Même racine que les objets de la fixture, comme sur le poste Windows réel.
        putenv('STORAGE_ROOT=C:\\GED');

        $audit = new AuditQui($this->config(), $executeur);
        $etat = $audit->etat();
        $evenements = $audit->evenements(1_765_000_000);

        self::assertTrue($etat['actif']);
        self::assertSame('audit-objet', $etat['mecanisme']);
        self::assertCount(2, $evenements, 'la lecture (masque 0x1) ne produit aucune ligne');
        $parAction = [];
        foreach ($evenements as $evenement) {
            $parAction[$evenement['action']] = $evenement;
        }
        self::assertSame('Atelier/Plans/rez.pdf', $parAction['Modifié']['chemin']);
        self::assertSame('Atelier/Plans/ancien.pdf', $parAction['Supprimé']['chemin'],
            'le 4660, qui ne porte pas ObjectName, est rapproché du 4663 par ProcessId + HandleId');
        self::assertSame('luc.r', $parAction['Supprimé']['auteur']);
        self::assertSame('luc.r (KARBONIC)', $parAction['Supprimé']['qui_complet']);
    }

    public function testEvenementsLinuxInterpretesNommentLeCompteQuiAGi(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('ausearch -k ged', new Resultat(0, implode("\n", [
            'type=SYSCALL msg=audit(12. 12. 26 21:25:14.495:497913): arch=x86_64 syscall=unlinkat success=yes exit=0 auid=root uid=ged-essai gid=ged-essai euid=ged-essai key=ged',
            'type=PATH msg=audit(12. 12. 26 21:25:14.495:497913): item=1 name=' . $this->racine() . '/essai.txt inode=42 nametype=DELETE',
        ]) . "\n"));

        $evenements = (new AuditQui($this->config(), $executeur))->evenements(1_765_000_000);

        self::assertCount(1, $evenements);
        self::assertSame('ged-essai', $evenements[0]['auteur'], 'uid=ged-essai prime sur auid=root');
        self::assertSame('Supprimé', $evenements[0]['action']);
        self::assertSame('essai.txt', $evenements[0]['chemin']);
        self::assertMatchesRegularExpression('/^2026-12-12T/', $evenements[0]['horodatage']);
        $commandesAusearch = array_values(array_filter(
            $executeur->commandes(),
            static fn (array $commande): bool => ($commande[0] ?? '') === 'ausearch',
        ));
        self::assertNotSame([], $commandesAusearch);
        self::assertContains('--input-logs', $commandesAusearch[0],
            'sans --input-logs, ausearch ne lit rien quand son entrée standard est un tube');
    }

    public function testEtatLinuxNommeLaRegleQuiSupprimeLAudit(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('auditctl -s', new Resultat(0, "enabled 1\n"))
            ->repondreMotif('auditctl -l', new Resultat(0, "-a task,never\n-w " . $this->racine() . " -p wa -k ged\n"));

        $etat = (new AuditQui($this->config(), $executeur))->etat();

        self::assertFalse($etat['actif'], 'enabled 1 ne suffit pas si task,never supprime les appels système');
        self::assertStringContainsString('task,never', (string) $etat['libelle']);
        self::assertStringContainsString(AuditQui::AUDIT_INACTIF, (string) $etat['detail']);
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
        $executeur->repondreMotif('auditctl -w', new Resultat(0, ''))
            ->repondreMotif('auditctl -l', new Resultat(0, '-w ' . $this->racine() . ' -p wa -k ged' . "\n"));

        $resultat = (new AuditQui($this->config(), $executeur))->configurer();

        self::assertTrue($resultat['ok']);
        self::assertStringContainsString('Règle auditd', $resultat['message']);
        self::assertStringContainsString('-k ged', $resultat['message']);
    }

    public function testConfigurationAutomatiqueRefuseQuandTaskNeverSupprimeLAudit(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('auditctl -l', new Resultat(0, "-a task,never\n"));

        $resultat = (new AuditQui($this->config(), $executeur))->configurer();

        self::assertFalse($resultat['ok']);
        self::assertStringContainsString('task,never', $resultat['message']);
        self::assertStringContainsString('auditctl -d', implode(' ', $resultat['commandes'][0]));
    }

    /** La règle réelle de certains hôtes s'écrit `-a never,task` : la commande de retrait doit être exacte. */
    public function testLEtatNommeEtDonneLaCommandeExactePourNeverTask(): void
    {
        $executeur = new ExecuteurFactice('Linux');
        $executeur->repondreMotif('auditctl -s', new Resultat(0, "enabled 1\n"))
            ->repondreMotif('auditctl -l', new Resultat(0, "-a never,task\n"));
        $audit = new AuditQui($this->config(), $executeur);

        $etat = $audit->etat();
        $resultat = $audit->configurer();

        self::assertFalse($etat['actif']);
        self::assertStringContainsString('never,task', (string) $etat['libelle']);
        self::assertContains('sudo auditctl -d never,task', $etat['commandes']);
        self::assertStringContainsString('sudo auditctl -d never,task', $resultat['message']);
        self::assertSame(['auditctl', '-d', 'never,task'], $resultat['commandes'][0]);
    }
}
