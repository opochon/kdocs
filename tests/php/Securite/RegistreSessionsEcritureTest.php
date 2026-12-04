<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Securite\RegistreSessions;
use PHPUnit\Framework\TestCase;

/**
 * Oracle v3-perf du verrou de session : une lecture de session ne doit PAS réécrire le fichier à chaque
 * requête. Le registre prolonge l'échéance, mais une écriture n'est utile que lorsque la prolongation
 * change vraiment l'échéance (>= 60 s) ; sans cela, chaque GET prenait le verrou d'écriture et les
 * requêtes parallèles du même compte faisaient la queue derrière un aller-retour disque.
 */
final class RegistreSessionsEcritureTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-sessions-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
    }

    public function testUneSecondeLectureRapprocheeNeReecritPasLeFichier(): void
    {
        $registre = new RegistreSessions($this->dossier);
        $maintenant = time();
        // Session ouverte il y a deux minutes : la première lecture la prolonge réellement.
        $session = $registre->ouvrir('testeur@gedv2.test', ['documents:lire'], $maintenant - 120);
        $fichier = $this->dossier . '/' . hash('sha256', $session['id']) . '.json';

        $registre->lire($session['id'], $maintenant);
        self::assertFileExists($fichier);

        // On recule la date du fichier : si `lire()` réécrit, elle repassera à maintenant.
        touch($fichier, $maintenant - 300);
        clearstatcache(true, $fichier);
        $avant = (int) filemtime($fichier);

        $lu = $registre->lire($session['id'], $maintenant);
        clearstatcache(true, $fichier);

        self::assertSame('testeur@gedv2.test', $lu['utilisateur'] ?? null);
        self::assertSame($avant, (int) filemtime($fichier),
            'une lecture rapprochée ne réécrit pas le fichier de session (aucun verrou d’écriture pris)');
    }
}
