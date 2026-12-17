<?php

declare(strict_types=1);

namespace Ged\Tests\MiseAJour;

use Ged\MiseAJour\Archive;
use Ged\MiseAJour\Catalogue;
use Ged\MiseAJour\ErreurMiseAJour;
use Ged\MiseAJour\Publication;
use Ged\MiseAJour\Signature;
use PHPUnit\Framework\TestCase;

final class PublicationTest extends TestCase
{
    private string $bac;
    private string $source;
    private string $sortie;
    private string $privee;
    private string $publique;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-maj-publication-' . bin2hex(random_bytes(5));
        $this->source = $this->bac . '/source';
        $this->sortie = $this->bac . '/diffusion';
        mkdir($this->source . '/public', 0755, true);
        mkdir($this->source . '/src', 0755, true);
        mkdir($this->source . '/migrations', 0755, true);
        mkdir($this->source . '/distribution/karbonic', 0755, true);
        mkdir($this->source . '/tests', 0755, true);
        mkdir($this->source . '/.git', 0755, true);
        file_put_contents($this->source . '/produit.json', "{\"nom\":\"K-GED\",\"version\":\"0.7.0-rc3\",\"release\":\"2026-12-16\"}\n");
        file_put_contents($this->source . '/composer.json', "{}\n");
        file_put_contents($this->source . '/composer.lock', "{}\n");
        file_put_contents($this->source . '/public/index.php', "<?php echo 'ok';\n");
        file_put_contents($this->source . '/src/Exemple.php', "<?php\n");
        file_put_contents($this->source . '/migrations/M20261216000000Fictive.php', "<?php\n");
        file_put_contents($this->source . '/tests/SecretTest.php', "<?php\n");
        file_put_contents($this->source . '/.git/config', "[core]\n");
        file_put_contents($this->source . '/.env', "DB_PASS=secret\n");
        file_put_contents($this->source . '/distribution/karbonic/config.php', "<?php return ['secret'];\n");

        $kp = sodium_crypto_sign_keypair();
        $this->publique = $this->bac . '/cle.pub';
        file_put_contents($this->publique, "kged-ed25519-v1\n" . base64_encode(sodium_crypto_sign_publickey($kp)) . "\n");
        $this->privee = $this->bac . '/cle.sec';
        file_put_contents($this->privee, "kged-ed25519-v1\n" . base64_encode(sodium_crypto_sign_secretkey($kp)) . "\n");
        chmod($this->privee, 0600);
    }

    protected function tearDown(): void
    {
        self::supprimer($this->bac);
    }

    public function testPublieUneArchiveReproductibleSigneeEtLEntreeDuCatalogue(): void
    {
        $publication = new Publication($this->fauxComposer());
        $resultat = $publication->publier(
            $this->source,
            $this->sortie,
            '0.7.0-rc3',
            'Migration factice inoffensive',
            null,
            $this->privee,
            '2026-12-16T20:00:00Z',
            $this->publique,
        );

        self::assertFileExists($resultat['archive']);
        self::assertSame(hash_file('sha256', $resultat['archive']), $resultat['empreinte']);
        self::assertSame('0.0.0', $resultat['version_minimale']);
        self::assertSame(['M20261216000000Fictive.php'], $resultat['migrations']);
        $verificateur = Signature::depuisFichier($this->publique);
        self::assertTrue($verificateur->verifier('0.7.0-rc3', $resultat['empreinte'], $resultat['signature']));

        $catalogue = Catalogue::depuisJson((string) file_get_contents($this->sortie . '/versions.json'));
        $entree = $catalogue->version('0.7.0-rc3');
        self::assertNotNull($entree);
        self::assertSame('Migration factice inoffensive', $entree['notes']);
        self::assertSame('archives/kged-0.7.0-rc3.tar.gz', $entree['archive']);

        // Contenu : code + vendor de production, jamais .git, tests, .env ni config locale.
        $extrait = $this->bac . '/extrait';
        Archive::extraire($resultat['archive'], $extrait);
        self::assertFileExists($extrait . '/vendor/autoload.php');
        self::assertFileExists($extrait . '/public/index.php');
        self::assertFileExists($extrait . '/migrations/M20261216000000Fictive.php');
        self::assertFileDoesNotExist($extrait . '/.git/config');
        self::assertFileDoesNotExist($extrait . '/tests/SecretTest.php');
        self::assertFileDoesNotExist($extrait . '/.env');
        self::assertFileDoesNotExist($extrait . '/distribution/karbonic/config.php');

        // Rejouer la même publication : mêmes octets, même signature, catalogue inchangé.
        $encore = $publication->publier($this->source, $this->sortie, '0.7.0-rc3', '', null, $this->privee, '2026-12-16T20:00:00Z', $this->publique);
        self::assertTrue($encore['deja_publiee']);
        self::assertSame($resultat['empreinte'], $encore['empreinte']);
        self::assertSame($resultat['signature'], $encore['signature']);
    }

    public function testLaDeuxiemeVersionExigeParDefautLaPrecedente(): void
    {
        $publication = new Publication($this->fauxComposer());
        $publication->publier($this->source, $this->sortie, '0.7.0-rc3', '', null, $this->privee, '2026-12-16T20:00:00Z', $this->publique);
        file_put_contents($this->source . '/produit.json', "{\"nom\":\"K-GED\",\"version\":\"0.7.0-rc4\"}\n");
        $resultat = $publication->publier($this->source, $this->sortie, '0.7.0-rc4', 'Suite', null, $this->privee, '2026-12-16T21:00:00Z', $this->publique);
        self::assertSame('0.7.0-rc3', $resultat['version_minimale']);
        $catalogue = Catalogue::depuisJson((string) file_get_contents($this->sortie . '/versions.json'));
        self::assertCount(2, $catalogue->versions());
    }

    public function testRefuseUneClePriveeSitueeDansLeDepot(): void
    {
        $dansDepot = $this->source . '/cle.sec';
        copy($this->privee, $dansDepot);
        chmod($dansDepot, 0600);
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('ne doit JAMAIS être dans le dépôt');
        (new Publication($this->fauxComposer()))->publier(
            $this->source,
            $this->sortie,
            '0.7.0-rc3',
            '',
            null,
            $dansDepot,
            '2026-12-16T20:00:00Z',
            $this->publique,
        );
    }

    public function testRefuseDEmbarquerLeVendorDeDeveloppement(): void
    {
        $publication = new Publication(static function (string $travail): void {
            mkdir($travail . '/vendor/phpunit', 0755, true);
            file_put_contents($travail . '/vendor/autoload.php', "<?php\n");
        });
        $this->expectException(ErreurMiseAJour::class);
        $this->expectExceptionMessage('dépendance de développement');
        $publication->publier($this->source, $this->sortie, '0.7.0-rc3', '', null, $this->privee, '2026-12-16T20:00:00Z', $this->publique);
    }

    private function fauxComposer(): \Closure
    {
        return static function (string $travail): void {
            mkdir($travail . '/vendor/composer', 0755, true);
            file_put_contents($travail . '/vendor/autoload.php', "<?php return [];\n");
            file_put_contents($travail . '/vendor/composer/installed.php', "<?php return [];\n");
        };
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        foreach (scandir($dossier) ?: [] as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $element;
            is_dir($chemin) && !is_link($chemin) ? self::supprimer($chemin) : @unlink($chemin);
        }
        @rmdir($dossier);
    }
}
