<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\MesureCopie;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MesureCopieTest extends TestCase
{
    /** @return array<string, mixed> */
    private function proposition(bool $valide = true): array
    {
        return ['type' => 'Facture', 'emetteur' => 'Atelier Fictif SA', 'date' => '2025-02-16',
            'valide' => $valide, 'confiance' => 0.96, 'dossier' => null];
    }

    /** @return array<string, string> */
    private function reference(): array
    {
        return ['type' => 'Facture', 'emetteur' => 'Atelier Fictif SA', 'date' => '2025-02-16',
            'source' => 'titre, raison sociale et Date facture imprimés sur la pièce fictive'];
    }

    public function testLeSeuilExactEtLeDenominateurComplet(): void
    {
        $m = MesureCopie::comparer([
            ['id' => 'A', 'proposition' => $this->proposition()],
            ['id' => 'B', 'proposition' => $this->proposition(false)],
        ], ['A' => $this->reference()]);
        self::assertTrue($m['porte']);
        self::assertSame(2, $m['documents']);
        self::assertSame(1, $m['classes_seuls_justes']);
        self::assertSame(0.5, $m['taux']);
        $m = MesureCopie::comparer([
            ['id' => 'A', 'proposition' => $this->proposition()],
            ['id' => 'B', 'proposition' => $this->proposition(false)],
            ['id' => 'C', 'proposition' => $this->proposition(false)],
        ], ['A' => $this->reference()]);
        self::assertFalse($m['porte'], 'les inconnus ne réduisent pas le dénominateur');
        self::assertSame(1 / 3, $m['taux']);
    }

    public function testChaqueErreurGrossiereRefuseLaPorte(): void
    {
        foreach (['type' => 'Contrat', 'emetteur' => 'Autre Atelier SA', 'date' => '2022-02-16'] as $champ => $faux) {
            $p = $this->proposition();
            $p[$champ] = $faux;
            $m = MesureCopie::comparer([['id' => 'A', 'proposition' => $p]], ['A' => $this->reference()]);
            self::assertFalse($m['porte'], $champ);
            self::assertSame(1, $m['erreurs_grossieres'], $champ);
            self::assertSame(0, $m['classes_seuls_justes']);
        }
    }

    public function testUneVeriteAbsentePartielleOuSansSourceNeValideRien(): void
    {
        foreach ([[], ['type' => 'Facture', 'source' => 'titre lu'],
            array_diff_key($this->reference(), ['source' => true])] as $reference) {
            $m = MesureCopie::comparer([['id' => 'A', 'proposition' => $this->proposition()]], ['A' => $reference]);
            self::assertFalse($m['porte']);
            self::assertSame(1, $m['inconnus_valides']);
            self::assertSame(0, $m['classes_seuls_justes']);
            self::assertNotEmpty($m['detail'][0]['inconnus']);
        }
    }

    public function testUneValidationSansDateOuEmetteurEstInterdite(): void
    {
        foreach (['date', 'emetteur'] as $champ) {
            $p = $this->proposition();
            $p[$champ] = null;
            $m = MesureCopie::comparer([['id' => 'A', 'proposition' => $p]], ['A' => $this->reference()]);
            self::assertFalse($m['porte']);
            self::assertSame(1, $m['valides_incomplets']);
        }
    }

    public function testLaDateExacteResteVisibleMemeQuandLAnneeEstJuste(): void
    {
        $p = $this->proposition();
        $p['date'] = '2025-02-17';
        $m = MesureCopie::comparer([['id' => 'A', 'proposition' => $p]], ['A' => $this->reference()]);
        self::assertTrue($m['porte'], 'le seuil demandé porte sur l’année');
        self::assertSame(['date'], $m['detail'][0]['ecarts']);
        self::assertSame(0, $m['erreurs_grossieres']);
    }

    public function testUnNomQuiContientLeBonNomNeSuffitPas(): void
    {
        $p = $this->proposition();
        $p['emetteur'] = 'Atelier Fictif Filiale SA';
        $m = MesureCopie::comparer([['id' => 'A', 'proposition' => $p]], ['A' => $this->reference()]);
        self::assertFalse($m['porte']);
        self::assertSame(1, $m['erreurs_grossieres']);
    }

    public function testUnIdentifiantDupliqueEstUneErreurDeMesure(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MesureCopie::comparer([
            ['id' => 'A', 'proposition' => $this->proposition()],
            ['id' => 'A', 'proposition' => $this->proposition()],
        ], ['A' => $this->reference()]);
    }

    public function testUneDateInvalideDansLaBonneAnneeNeFranchitPasLaPorte(): void
    {
        $p = $this->proposition();
        $p['date'] = '2025-99-99';
        $m = MesureCopie::comparer([['id' => 'A', 'proposition' => $p]], ['A' => $this->reference()]);
        self::assertFalse($m['porte']);
        self::assertSame(1, $m['valides_incomplets']);
    }
}
