<?php

declare(strict_types=1);

namespace Ged\Tests\Casse;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Atelier de casse, cas 1 et 9 : redépôt d'un fichier de même nom, disque plein pendant une nouvelle version.
 * L'original reste intact et restaurable, par le contenu (sha256) et non par la seule présence du fichier.
 */
#[Group('casse')]
final class VersionsCasseTest extends TestCase
{
    use SupportCasse;

    protected function setUp(): void
    {
        $this->setUpCasse();
    }

    protected function tearDown(): void
    {
        $this->tearDownCasse();
    }

    /** Cas 1a : le même nom redéposé dans le même dossier n'écrase jamais le premier fichier. */
    public function testRedeposerLeMemeNomNEcraseJamaisLOriginal(): void
    {
        $meta = ['titre' => 'Contrat cadre', 'type' => 'contrat', 'date' => '2026-03-01', 'emetteur' => 'Atelier X'];
        $premier = $this->depot->deposer($this->pieceADeposer('contrat.pdf', 'ORIGINAL contrat'), $meta);
        $relPremier = $this->ligne($premier)['chemin_relatif'];
        $shaPremier = hash('sha256', 'ORIGINAL contrat');

        $second = $this->depot->deposer($this->pieceADeposer('contrat-bis.pdf', 'AUTRE contenu, même nom de classement'), $meta);

        self::assertNotSame($premier, $second, 'deux documents, pas un écrasement');
        $relSecond = $this->ligne($second)['chemin_relatif'];
        self::assertNotSame($relPremier, $relSecond);
        self::assertSame($shaPremier, hash_file('sha256', $this->absolu($relPremier)), 'le premier fichier est octet pour octet intact');
        self::assertSame('AUTRE contenu, même nom de classement', file_get_contents($this->absolu($relSecond)));
        self::assertSame($shaPremier, $this->ligne($premier)['empreinte'], 'l\'index du premier n\'a pas bougé');
        self::assertCount(1, $this->versions($relPremier), 'sa version 1 est posée');
    }

    /** Cas 1b : une nouvelle version sur le même document garde l'ancienne, restaurable octet pour octet. */
    public function testUneNouvelleVersionGardeLAncienneRestaurable(): void
    {
        $id = $this->depot->deposer($this->pieceADeposer('devis.pdf', 'VERSION UN'), ['titre' => 'Devis', 'type' => 'devis', 'date' => '2026-02-02']);
        $rel = $this->ligne($id)['chemin_relatif'];

        $n2 = $this->depot->remplacerContenu($id, $this->pieceADeposer('devis2.pdf', 'VERSION DEUX'), 'olivia');
        $n3 = $this->depot->remplacerContenu($id, $this->pieceADeposer('devis3.pdf', 'VERSION TROIS'), 'olivia');

        self::assertSame([2, 3], [$n2, $n3]);
        self::assertSame('VERSION TROIS', file_get_contents($this->absolu($rel)));
        $archives = $this->versions($rel);
        self::assertCount(3, $archives, 'trois versions archivées, aucune perdue');
        $contenus = array_map(fn (string $a): string => (string) file_get_contents(dirname($this->absolu($rel)) . '/.versions/' . basename($rel) . '/' . $a), $archives);
        self::assertSame(['VERSION UN', 'VERSION DEUX', 'VERSION TROIS'], $contenus);

        // Restaurer la v1 : elle redevient le contenu courant, et le contenu sortant (v3) reste archivé.
        $n4 = $this->depot->restaurerVersion($id, 1, 'olivia');
        self::assertSame(4, $n4);
        self::assertSame('VERSION UN', file_get_contents($this->absolu($rel)));
        $tous = array_map(fn (string $a): string => (string) file_get_contents(dirname($this->absolu($rel)) . '/.versions/' . basename($rel) . '/' . $a), $this->versions($rel));
        self::assertContains('VERSION TROIS', $tous, 'la restauration n\'efface pas la version qu\'elle remplace');
        self::assertContains('VERSION DEUX', $tous);
        self::assertSame(hash('sha256', 'VERSION UN'), $this->ligne($id)['empreinte']);
    }

    /**
     * Cas 9 : disque plein pendant l'écriture d'une nouvelle version. Simulé par une limite de taille de fichier
     * du système (ulimit -f), qui fait échouer toute écriture au-delà de 8 Ko exactement comme un disque saturé :
     * la copie du nouveau contenu échoue au milieu. L'original doit rester intact, l'échec doit être nommé.
     */
    public function testDisquePleinPendantUneNouvelleVersionLaisseLOriginalIntact(): void
    {
        $original = str_repeat('O', 2048);
        $id = $this->depot->deposer($this->pieceADeposer('rapport.pdf', $original), ['titre' => 'Rapport', 'type' => 'rapport', 'date' => '2026-04-04']);
        $rel = $this->ligne($id)['chemin_relatif'];
        $gros = $this->pieceADeposer('rapport-gros.pdf', str_repeat('N', 64 * 1024));
        $avant = $this->empreintes($this->racine . '/fonds');

        $script = $this->racine . '/plein.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . '$d = new \Ged\Socle\DepotFichiers(new \Ged\Config(' . var_export(dirname(__DIR__, 3), true) . '));'
            . 'try { $d->remplacerContenu(' . $id . ', ' . var_export($gros, true) . ', "olivia"); echo "AUCUNE ERREUR"; }'
            . 'catch (\Throwable $e) { echo "ERREUR: " . $e->getMessage(); }');
        // 16 blocs de 512 o = 8 Ko ; SIGXFSZ ignoré pour obtenir l'erreur d'écriture (EFBIG) et non la mort du processus.
        $sortie = (string) shell_exec('trap "" XFSZ; ulimit -f 16; ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');

        self::assertStringContainsString('ERREUR', $sortie, 'l\'échec est nommé : ' . $sortie);
        self::assertStringNotContainsString('AUCUNE ERREUR', $sortie);
        self::assertStringContainsString('copie temporaire impossible', $sortie, 'l\'échec dit quelle étape a manqué d\'espace');
        self::assertSame($original, file_get_contents($this->absolu($rel)), 'l\'original est octet pour octet intact');
        self::assertSame(hash('sha256', $original), $this->ligne($id)['empreinte'], 'l\'index dit toujours l\'original');
        $apres = $this->empreintes($this->racine . '/fonds');
        foreach ($avant as $chemin => $sha) {
            self::assertSame($sha, $apres[$chemin] ?? null, "fichier perdu ou altéré : $chemin");
        }
        $residus = array_filter(array_keys($apres), static fn (string $c): bool => str_ends_with($c, '.tmp') || str_ends_with($c, '.part'));
        self::assertSame([], array_values($residus), 'aucun fichier temporaire tronqué ne reste dans le fonds');

        // Le geste est rejouable une fois l'espace revenu.
        self::assertSame(2, $this->depot->remplacerContenu($id, $gros, 'olivia'));
        self::assertSame(hash('sha256', $original), hash_file('sha256', dirname($this->absolu($rel)) . '/.versions/' . basename($rel) . '/' . $this->versions($rel)[0]));
    }
}
