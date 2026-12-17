<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\Signature;
use PHPUnit\Framework\TestCase;

final class SignatureTest extends TestCase
{
    private string $bac;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-maj-signature-' . bin2hex(random_bytes(5));
        mkdir($this->bac, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->bac . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->bac);
    }

    public function testSigneEtVerifieLaVersionEtLEmpreinte(): void
    {
        [$privee, $publique] = $this->clefs();
        $empreinte = str_repeat('a1', 32);
        $signature = Signature::signer('0.7.0-rc3', $empreinte, $privee);
        $verificateur = Signature::depuisFichier($publique);

        self::assertTrue($verificateur->verifier('0.7.0-rc3', $empreinte, $signature));
        self::assertFalse($verificateur->verifier('0.7.0-rc4', $empreinte, $signature));
        self::assertFalse($verificateur->verifier('0.7.0-rc3', str_repeat('b2', 32), $signature));
        self::assertFalse($verificateur->verifier('0.7.0-rc3', $empreinte, base64_encode(str_repeat("\0", 64))));
        self::assertFalse($verificateur->verifier('0.7.0-rc3', $empreinte, 'pas-du-base64'));
    }

    public function testLaChargeSigneeEstCanonique(): void
    {
        self::assertSame("kged-ed25519-v1\n0.7.0-rc3\n" . str_repeat('a', 64) . "\n",
            Signature::charge('0.7.0-rc3', str_repeat('A', 64)));
    }

    public function testRefuseUneClePriveeLisibleParDAutres(): void
    {
        [$privee] = $this->clefs();
        chmod($privee, 0644);
        try {
            Signature::lireClePrivee($privee);
            self::fail('une clé privée en 0644 doit être refusée');
        } catch (ErreurMiseAJour $e) {
            self::assertStringContainsString('droits 600', $e->getMessage());
            self::assertTrue($e->refus);
        }
    }

    public function testRefuseUneClePubliqueDeMauvaiseTaille(): void
    {
        $fichier = $this->bac . '/mauvaise.pub';
        file_put_contents($fichier, "kged-ed25519-v1\n" . base64_encode('trop-court') . "\n");
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('32 octets attendus');
        Signature::depuisFichier($fichier);
    }

    /** @return array{0:string,1:string} chemins clé privée 0600 et clé publique */
    private function clefs(): array
    {
        $kp = sodium_crypto_sign_keypair();
        $publique = sodium_crypto_sign_publickey($kp);
        $privee = sodium_crypto_sign_secretkey($kp);
        $fichierPrive = $this->bac . '/cle.sec';
        $fichierPublic = $this->bac . '/cle.pub';
        file_put_contents($fichierPrive, "kged-ed25519-v1\n" . base64_encode($privee) . "\n");
        chmod($fichierPrive, 0600);
        file_put_contents($fichierPublic, "kged-ed25519-v1\n" . base64_encode($publique) . "\n");

        return [$fichierPrive, $fichierPublic];
    }
}
