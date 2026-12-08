<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Tests\Classement\Support\MesureEmetteur;
use PHPUnit\Framework\TestCase;

/** Mesure de l'émetteur seul : dénominateur des références, causes nommées, seuil et faux au seuil. */
final class MesureEmetteurTest extends TestCase
{
    /**
     * @param array<string, mixed> $proposition
     * @return array<string, mixed>
     */
    private static function mesure(string $id, array $proposition): array
    {
        return ['detail' => [['id' => $id, 'proposition' => $proposition]]];
    }

    public function testLeTauxPorteSurLesSeulesReferencesConnues(): void
    {
        $mesure = ['detail' => [
            ['id' => 'A', 'proposition' => ['emetteur' => 'Atelier Fictif SA', 'valide' => true, 'confiance' => 0.96]],
            ['id' => 'B', 'proposition' => ['emetteur' => null, 'valide' => false, 'confiance' => 0.0]],
        ]];
        $verite = ['A' => ['emetteur' => 'Atelier Fictif SA', 'source' => 'titre'],
            'B' => ['emetteur' => null, 'source' => 'aucune']];

        $m = MesureEmetteur::analyser($mesure, $verite);

        self::assertSame(1, $m['references']);
        self::assertSame(1, $m['justes']);
        self::assertSame(1.0, $m['taux']);
        self::assertTrue($m['porte']);
    }

    public function testUnePhraseDePiedDePageEstNommee(): void
    {
        $m = MesureEmetteur::analyser(
            self::mesure('A', ['emetteur' => 'Votre equipe Modele Fictif SA vous remercie', 'valide' => false, 'confiance' => 0.4]),
            ['A' => ['emetteur' => 'Atelier Fictif SA', 'source' => 'titre']],
            [],
            ['A' => "FACTURE\nDate : 12.02.2026\n\nVotre equipe Modele Fictif SA vous remercie\n"],
        );

        self::assertSame(['phrase_pied_de_page' => 1], $m['causes']);
    }

    public function testUnDestinataireConnuEstNomme(): void
    {
        $texte = "ASSURANCES DU RIVAGE SA\nAvenue du Lac 3\n1200 Modeleville\n\n"
            . "Monsieur Olivier Modele\nRue de l Exemple 14\n21270 Villemodele\n\n"
            . "Objet : votre police\nDate : 20.11.2026\n";
        $m = MesureEmetteur::analyser(
            self::mesure('A', ['emetteur' => 'Olivier Modele', 'valide' => false, 'confiance' => 0.5]),
            ['A' => ['emetteur' => 'ASSURANCES DU RIVAGE SA', 'source' => 'titre']],
            [],
            ['A' => $texte],
            'Olivier Modele',
        );

        self::assertSame(['destinataire_proprietaire' => 1], $m['causes']);
    }

    public function testUneBanqueAttendueEtVideEstNommee(): void
    {
        $m = MesureEmetteur::analyser(
            self::mesure('A', ['emetteur' => null, 'valide' => false, 'confiance' => 0.0]),
            ['A' => ['emetteur' => 'Banque Fictive du Lac SA', 'source' => 'titre']],
            [],
            ['A' => "RELEVE DE COMPTES\nDate : 31.01.2026\nIBAN CH00 0000 0000 0000 0000 0\n"],
        );

        self::assertSame(['banque_non_reconnue' => 1], $m['causes']);
    }

    public function testUnFauxEmetteurValideAuSeuilRefuseLaPorte(): void
    {
        $m = MesureEmetteur::analyser(
            self::mesure('A', ['emetteur' => 'Atelier Fictif Filiale SA', 'valide' => true, 'confiance' => 0.95]),
            ['A' => ['emetteur' => 'Atelier Fictif SA', 'source' => 'titre']],
            [],
            ['A' => "ATELIER FICTIF FILIALE SA\nFACTURE\nDate : 12.02.2026\n"],
            '',
            0.85,
        );

        self::assertSame(1, $m['faux_sur_valides']);
        self::assertFalse($m['porte']);
        self::assertSame('autre', array_key_first($m['causes']));
    }

    public function testLeSeuilExactDeQuatreVingtCinqPourCent(): void
    {
        $detail = [];
        $verite = [];
        for ($i = 1; $i <= 20; $i++) {
            $attendu = 'Atelier Fictif ' . $i . ' SA';
            $detail[] = ['id' => 'D' . $i, 'proposition' => ['emetteur' => $i <= 17 ? $attendu : 'Autre SA',
                'valide' => false, 'confiance' => 0.3]];
            $verite['D' . $i] = ['emetteur' => $attendu, 'source' => 'titre'];
        }

        $m = MesureEmetteur::analyser(['detail' => $detail], $verite, [], [], '', 0.85);

        self::assertSame(17 / 20, $m['taux']);
        self::assertTrue($m['porte'], '17 justes sur 20 = 85 %');
    }
}
