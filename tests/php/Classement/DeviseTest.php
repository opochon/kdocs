<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Regles;
use PHPUnit\Framework\TestCase;

/**
 * La devise d'un montant se LIT dans la pièce, elle ne se suppose pas. Les relevés en EUR étaient
 * affichés « Montant CHF » : l'écran ne doit plus jamais écrire une devise que la pièce ne dit pas.
 * Aucune donnée réelle : les textes sont fictifs.
 */
final class DeviseTest extends TestCase
{
    public function testUnCodeIsoSurLaLigneDuMontantDonneLaDevise(): void
    {
        self::assertSame(
            'CHF',
            Regles::deviseDuTexte("Bricolux Modèle Sàrl\nFACTURE\nTotal TTC 1 254.00 CHF\n", 1254.0),
        );
    }

    public function testUnReleveEnEurosDonneEur(): void
    {
        self::assertSame(
            'EUR',
            Regles::deviseDuTexte("RELEVE DE COMPTES EN EUROS\nTotal 1 234,56\n", 1234.56),
        );
    }

    public function testLeSymboleDEuroSuffit(): void
    {
        self::assertSame('EUR', Regles::deviseDuTexte("Montant dû : 89,00 €\n", 89.0));
    }

    public function testLeSymboleFrancDonneChf(): void
    {
        self::assertSame('CHF', Regles::deviseDuTexte("Total 1'254.00 Fr.\n", 1254.0));
    }

    /**
     * Une pièce peut citer une devise en en-tête (« relevé en euros ») et une autre sur le total :
     * c'est la ligne du montant retenu qui tranche.
     */
    public function testLaLigneDuMontantPrimeSurUneMentionEnEntete(): void
    {
        self::assertSame(
            'CHF',
            Regles::deviseDuTexte("RELEVE EN EUROS\nTotal 1 254.00 CHF\n", 1254.0),
        );
    }

    public function testAucuneDeviseNeDonneRienPlutotQuUneInvention(): void
    {
        self::assertNull(Regles::deviseDuTexte("Facture 123\nTotal 84.20\n", 84.2));
    }
}
