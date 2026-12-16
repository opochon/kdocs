<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use Ged\Config;
use Ged\Sauvegarde\Destination;
use Ged\Sauvegarde\ErreurSauvegarde;
use Ged\Sauvegarde\Reglages;
use PHPUnit\Framework\TestCase;

/**
 * Destination de sauvegarde : dossier local et SFTP par clé. Le client `sftp` est remplacé par un
 * faux exécutable local qui applique réellement les commandes batch sur une racine temporaire :
 * on prouve ainsi le test de connexion, l'envoi atomique, la relecture depuis le SFTP et le
 * rangement en rétention sans réseau ni secret réel.
 */
final class DestinationSftpTest extends TestCase
{
    private string $bac;
    private string $fauxSftp;
    private string $distant;
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-destination-' . bin2hex(random_bytes(5));
        $this->distant = $this->bac . '/serveur-sftp';
        mkdir($this->distant, 0775, true);
        mkdir($this->bac . '/destination', 0775, true);
        $this->fauxSftp = $this->bac . '/faux-sftp';
        file_put_contents($this->fauxSftp, <<<'SH'
#!/bin/bash
set -e
batch=""
while [ $# -gt 0 ]; do
    case "$1" in
        -b) batch="$2"; shift 2 ;;
        -i|-P|-o) shift 2 ;;
        *) shift ;;
    esac
done
root="${FAKE_SFTP_ROOT:?}"
cur="$root"
while IFS= read -r line; do
    case "$line" in
        '-mkdir '*)
            p="${line#-mkdir }"; p="${p%\"}"; p="${p#\"}"; p="${p#/}"
            mkdir -p "$root/$p" 2>/dev/null || true
            ;;
        'cd '*)
            p="${line#cd }"; p="${p%\"}"; p="${p#\"}"
            if [ "$p" = "/" ]; then cur="$root"; else p="${p#/}"; cur="$root/$p"; fi
            ;;
        'pwd')
            printf '/%s\n' "$(basename "$cur")"
            ;;
        'put '*)
            rest="${line#put }"
            localf="${rest%%\" *}"; localf="${localf#\"}"
            remf="${rest#*\" }"; remf="${remf%\"}"; remf="${remf#\"}"
            cp "$localf" "$cur/$remf"
            ;;
        'rename '*)
            rest="${line#rename }"
            a="${rest%%\" *}"; a="${a#\"}"
            b="${rest#*\" }"; b="${b%\"}"; b="${b#\"}"
            mv -f "$cur/$a" "$cur/$b"
            ;;
        'ls '*)
            f="${line#ls }"; f="${f%\"}"; f="${f#\"}"
            if [ -f "$cur/$f" ]; then ls -l "$cur/$f"; else echo "No such file: $f" >&2; exit 1; fi
            ;;
        'get '*)
            rest="${line#get }"
            a="${rest%%\" *}"; a="${a#\"}"
            b="${rest#*\" }"; b="${b%\"}"; b="${b#\"}"
            mkdir -p "$(dirname "$b")"
            cp "$cur/$a" "$b"
            ;;
    esac
done < "$batch"
SH
        );
        chmod($this->fauxSftp, 0755);
        file_put_contents($this->bac . '/cle-sftp', "cle privee de test\n");
        chmod($this->bac . '/cle-sftp', 0600);

        foreach ([
            'FAKE_SFTP_ROOT' => $this->distant,
            'SAUVEGARDE_SFTP_BINAIRE' => $this->fauxSftp,
            'SAUVEGARDE_REGLAGES' => $this->bac . '/sauvegarde.json',
            'SAUVEGARDE_SPOOL' => $this->bac . '/transit',
            'SAUVEGARDE_DESTINATION' => $this->bac . '/destination',
            'SAUVEGARDE_TYPE' => '',
            'SAUVEGARDE_SFTP_HOTE' => '',
            'SAUVEGARDE_SFTP_PORT' => '',
            'SAUVEGARDE_SFTP_UTILISATEUR' => '',
            'SAUVEGARDE_SFTP_CHEMIN' => '',
            'SAUVEGARDE_SFTP_CLE' => '',
        ] as $cle => $valeur) {
            $this->envAvant[$cle] = getenv($cle);
            putenv($cle . '=' . $valeur);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envAvant as $cle => $avant) {
            $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
        }
        self::supprimer($this->bac);
    }

    public function testDossierLocalTesteLaConnexionEtRefuseUnNomHorsDestination(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $destination = new Destination($config);
        $resultat = $destination->tester();
        self::assertTrue($resultat['ok'], $resultat['message']);
        self::assertFileExists($this->bac . '/destination/.kged-connexion.json');
        self::assertSame($this->bac . '/destination', $destination->racineLocale());

        $this->expectException(ErreurSauvegarde::class);
        Destination::resoudreArchive($config, '../evasion.tar.gz');
    }

    public function testSftpParCleEnvoiePuisRelitEtRangeSansSupprimer(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        $reglages = new Reglages($config);
        $reglages->enregistrer([
            'type' => 'sftp',
            'destination' => $this->bac . '/destination',
            'sftp_hote' => 'sauvegarde.exemple.invalid',
            'sftp_port' => 2222,
            'sftp_utilisateur' => 'svc-ged',
            'sftp_chemin' => '/sauvegardes',
            'sftp_cle' => $this->bac . '/cle-sftp',
        ]);
        $destination = new Destination($config);
        self::assertSame('sftp', $destination->type());
        self::assertStringContainsString('sftp://svc-ged@sauvegarde.exemple.invalid:2222/sauvegardes', $destination->libelle());

        $test = $destination->tester();
        self::assertTrue($test['ok'], $test['message']);

        $archive = $this->bac . '/archive-source.tar.gz';
        file_put_contents($archive, 'archive de test SFTP');
        $nom = 'kged-20261216-100000.tar.gz';
        $destination->publier($archive, $nom);
        self::assertFileExists($this->distant . '/sauvegardes/' . $nom);
        self::assertTrue($destination->existe($nom));

        $relue = Destination::resoudreArchive($config, $nom);
        self::assertNotSame($archive, $relue, 'la restauration relit réellement depuis le SFTP');
        self::assertSame(hash_file('sha256', $archive), hash_file('sha256', $relue));

        self::assertTrue($destination->rangerAncienne($nom, $archive));
        self::assertFileExists($this->distant . '/sauvegardes/.anciennes/' . $nom);
        self::assertFileExists($destination->racineLocale() . '/.anciennes/' . $nom);
        self::assertFalse($destination->existe($nom));
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }
}
