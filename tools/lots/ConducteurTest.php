<?php

declare(strict_types=1);

namespace Ged\Tests\Gouvernance;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * LOT conducteur — les scripts qui jugent les lots à la place des agents.
 * Chaque test protège une règle de gouvernance : un lot ne passe pas en « accepté » par erreur,
 * la file respecte ses priorités, un lot qui casse la suite n'entre pas dans main.
 * Le banc complet (deux faux lots, train, garde, installateur) est le test « lent ».
 */
final class ConducteurTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/conducteur-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/etat', 0777, true);
        mkdir($this->tmp . '/file', 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && str_starts_with($this->tmp, sys_get_temp_dir() . '/conducteur-test-')) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }
    }

    private function outils(): string
    {
        return dirname(__DIR__, 2) . '/tools/lots';
    }

    /** @return array{0: int, 1: string} */
    private function lancer(string $commande): array
    {
        $env = 'KGED_LOTS=' . escapeshellarg($this->tmp) . ' KGED_ETAT=' . escapeshellarg($this->tmp . '/etat')
            . ' KGED_FILE=' . escapeshellarg($this->tmp . '/file') . ' KGED_OUTILS=' . escapeshellarg($this->outils());
        exec($env . ' ' . $commande . ' 2>&1', $sortie, $code);

        return [$code, implode("\n", $sortie)];
    }

    public function testLeFaitEstReconnuEnMilieuDeLigneMaisPasPourUnAutreLot(): void
    {
        $etat = $this->tmp . '/etat.md';
        $fait = escapeshellarg($this->outils() . '/fait.sh');
        file_put_contents($etat, "2026-12-17 14:02 étape 3 — FAIT cl-ui3 : fini\n");
        self::assertSame(0, $this->lancer("$fait cl-ui3 " . escapeshellarg($etat))[0]);
        self::assertSame(0, $this->lancer("$fait ui3 " . escapeshellarg($etat))[0], 'id court sans cl-');
        file_put_contents($etat, "FAIT cl-ui30 : autre lot\npas encore fait cl-ui3\n");
        self::assertNotSame(0, $this->lancer("$fait cl-ui3 " . escapeshellarg($etat))[0]);
    }

    public function testLEtatRefuseUneTransitionInterditeEtGardeUnFichierJsonValide(): void
    {
        $etat = escapeshellarg($this->outils() . '/etat.sh');
        self::assertSame(0, $this->lancer("$etat lot-a EN_COURS commit=aaa")[0]);
        [$code, $sortie] = $this->lancer("$etat lot-a FUSIONNE");
        self::assertNotSame(0, $code, 'EN_COURS ne peut pas passer directement à FUSIONNE');
        self::assertStringContainsString('interdite', $sortie);
        self::assertSame(0, $this->lancer("$etat lot-a PREUVE_ROUGE commit=aaa relances_commit=2 cause=revue")[0]);
        $json = json_decode((string) file_get_contents($this->tmp . '/etat/lot-a.json'), true);
        self::assertSame('PREUVE_ROUGE', $json['etat']);
        self::assertSame(2, $json['relances_commit']);
        // un nouveau commit remet le compteur de relances à zéro
        self::assertSame(0, $this->lancer("$etat lot-a EN_COURS commit=bbb")[0]);
        self::assertSame(0, json_decode((string) file_get_contents($this->tmp . '/etat/lot-a.json'), true)['relances_commit']);
        self::assertSame([], glob($this->tmp . '/etat/*.tmp.*'), 'aucun fichier temporaire ne traîne');
        self::assertNotSame(0, $this->lancer("$etat ../evasion EN_COURS")[0], 'nom de lot invalide refusé');
    }

    public function testLaFileServiraitLesPrioritairesPuisBloqueursPuisArrivee(): void
    {
        $pid = getmypid();
        $tickets = [
            ['lot' => 'ordinaire', 'prio' => 2, 'bloque' => 0, 'arrivee' => 1],
            ['lot' => 'bloque-un', 'prio' => 1, 'bloque' => 1, 'arrivee' => 2],
            ['lot' => 'bloque-trois', 'prio' => 1, 'bloque' => 3, 'arrivee' => 3],
            ['lot' => 'train', 'prio' => 0, 'bloque' => 0, 'arrivee' => 4],
        ];
        foreach ($tickets as $i => $t) {
            file_put_contents(
                sprintf('%s/file/%019d-%s-x-%d.ticket', $this->tmp, $t['arrivee'], $t['lot'], $i),
                json_encode($t + ['genre' => 'x', 'pid' => $pid])
            );
        }
        [$code, $sortie] = $this->lancer(escapeshellarg($this->outils() . '/porte.sh') . ' liste');
        self::assertSame(0, $code, $sortie);
        $ordre = array_map(static fn (string $l): string => explode("\t", $l)[5], explode("\n", trim($sortie)));
        self::assertSame(['train', 'bloque-trois', 'bloque-un', 'ordinaire'], $ordre);
    }

    public function testUnTicketDontLeProcessusEstMortEstEcarteSansEtreSupprime(): void
    {
        file_put_contents(
            $this->tmp . '/file/0000000000000000001-mort-x-1.ticket',
            json_encode(['lot' => 'mort', 'genre' => 'x', 'prio' => 0, 'bloque' => 0, 'arrivee' => 1, 'pid' => 999999999])
        );
        [, $sortie] = $this->lancer(escapeshellarg($this->outils() . '/porte.sh') . ' liste');
        self::assertSame('', trim($sortie));
        self::assertFileExists($this->tmp . '/file/0000000000000000001-mort-x-1.orphelin');
    }

    public function testLaComparaisonAuxEchecsConnusNeLaisseRienPasserDeNouveauNiDExpire(): void
    {
        $junit = $this->tmp . '/j.xml';
        file_put_contents($junit, '<testsuites><testsuite>'
            . '<testcase class="Ged\Tests\A" name="testConnu"><failure>x</failure></testcase>'
            . '<testcase class="Ged\Tests\A" name="testPerime with data set #1"><error>x</error></testcase>'
            . '<testcase class="Ged\Tests\B" name="testNouveau"><failure>x</failure></testcase>'
            . '<testcase class="Ged\Tests\B" name="testVert"/></testsuite></testsuites>');
        $connus = $this->tmp . '/connus.txt';
        file_put_contents($connus, "# q\nGed\\Tests\\A::testConnu | proprietaire=x | expire=2099-01-01 | raison=r\n"
            . "Ged\\Tests\\A::testPerime | proprietaire=x | expire=2020-01-01 | raison=r\n");
        [$code, $sortie] = $this->lancer('python3 ' . escapeshellarg($this->outils() . '/train-outils.py') . ' comparer '
            . escapeshellarg($junit) . ' ' . escapeshellarg($connus) . ' 2026-12-17');
        self::assertSame(1, $code);
        self::assertSame(['Ged\Tests\A::testPerime', 'Ged\Tests\B::testNouveau'], explode("\n", trim($sortie)));

        file_put_contents($junit, '<testsuites><testsuite/></testsuites>');
        self::assertSame(3, $this->lancer('python3 ' . escapeshellarg($this->outils() . '/train-outils.py') . ' comparer '
            . escapeshellarg($junit) . ' ' . escapeshellarg($connus))[0], 'une suite qui n\'a pas tourné n\'est pas verte');
    }

    public function testVendorEnLienSymboliqueEstRefuse(): void
    {
        mkdir($this->tmp . '/lot/reel/composer', 0777, true);
        symlink($this->tmp . '/lot/reel', $this->tmp . '/lot/vendor');
        $lib = escapeshellarg($this->outils() . '/conducteur-lib.sh');
        [$code, $sortie] = $this->lancer("bash -c 'source $lib; kg_vendor_refuser " . escapeshellarg($this->tmp . '/lot') . "'");
        self::assertSame(0, $code, 'code 0 = refus');
        self::assertStringContainsString('lien symbolique', $sortie);
        unlink($this->tmp . '/lot/vendor');
        mkdir($this->tmp . '/lot/vendor/composer', 0777, true);
        self::assertSame(1, $this->lancer("bash -c 'source $lib; kg_vendor_refuser " . escapeshellarg($this->tmp . '/lot') . "'")[0]);
    }

    public function testLesFichiersInstallesSurM4SontCeuxDuManifeste(): void
    {
        $racine = dirname(__DIR__, 2);
        [$code, $sortie] = $this->lancer('cd ' . escapeshellarg($racine) . ' && sha256sum -c --quiet tools/lots/m4/MANIFESTE.sha256');
        self::assertSame(0, $code, "Le dépôt s'écarte du manifeste (lancer tools/lots/m4/manifeste.sh) :\n" . $sortie);
    }

    #[Group('lent')]
    public function testLeBancDeuxFauxLotsPasseDeBoutEnBout(): void
    {
        [$code, $sortie] = $this->lancer(escapeshellarg($this->outils() . '/banc-conducteur.sh'));
        self::assertSame(0, $code, $sortie);
        self::assertStringContainsString('BANC VERT', $sortie);
    }
}
