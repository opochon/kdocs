<?php
declare(strict_types=1);

namespace Ged\Tests\Ingestion\Courrier;

use Ged\Ingestion\Imap\{ImapBoite, ImapErreur};
use PHPUnit\Framework\TestCase;

final class ImapOAuthTest extends TestCase
{
    public function testDialogueXoauthEtLectureSansMutation(): void
    {
        $this->dialogue(false);
    }

    public function testChallengeErreurTermineSansFuiteDeJeton(): void
    {
        $this->dialogue(true);
    }

    private function dialogue(bool $refus): void
    {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/serveur-xoauth.php', $refus ? 'refus' : 'ok'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        try {
            $adresse = trim((string) fgets($pipes[1]));
            $port = (int) substr($adresse, (int) strrpos($adresse, ':') + 1);
            try {
                $boite = new ImapBoite('127.0.0.1', $port, 'depot@example.test', 'acces-fictif', 'tcp', 'INBOX', 2, true);
                self::assertFalse($refus, 'un refus OAuth doit lever une erreur');
                self::assertSame([], $boite->rechercher());
                $boite->fermer();
            } catch (ImapErreur $e) {
                self::assertTrue($refus, $e->getMessage());
                self::assertStringNotContainsString('acces-fictif', $e->getMessage());
                self::assertStringNotContainsString(base64_encode('acces-fictif'), $e->getMessage());
            }
            $sortie = stream_get_contents($pipes[1]);
            self::assertStringContainsString('XOAUTH2 valide', $sortie);
            self::assertStringNotContainsString('COMMANDE INATTENDUE', $sortie);
            if ($refus) {
                self::assertStringContainsString('challenge termine', $sortie);
            }
        } finally {
            foreach ($pipes as $pipe) { fclose($pipe); }
            proc_terminate($proc);
            proc_close($proc);
        }
    }
}
