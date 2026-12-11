<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Regles;
use PHPUnit\Framework\TestCase;

/**
 * HE-053 — la date d'ÉMISSION, jamais le début de la période couverte ni un événement du corps.
 * Trois pièges réels : un relevé qui couvre 2022-2025, un arrêt daté dans son en-tête, un contrat
 * qui cite la décision d'une autre procédure. Aucune donnée réelle : les textes sont fictifs.
 */
final class DatesEmissionTest extends TestCase
{
    public function testUnRelevePrendSaDateDArreteEtPasLeDebutDeLaPeriode(): void
    {
        $texte = "RELEVE DE COMPTES\nPeriode du 01.01.2022 au 17.01.2025\n"
            . "Date d'arrete : 31 Mars 2025\n";

        self::assertSame('2025-03-31', Regles::dateDocument($texte, 'Relevé'));
    }

    public function testUneDecisionPrendLaDateDeSonEnTetePasCelleDesFaits(): void
    {
        $texte = "COUR D'APPEL\nArret du 16 fevrier 2024\n\n"
            . "5. Le requerant a depose des observations le 8 juin 2023.\n"
            . "6. Lors de l'audience du 8 juin 2023, les parties ont conclu.\n";

        self::assertSame('2024-02-16', Regles::dateDocument($texte, 'Décision'));
    }

    public function testUnContratSignePrendLaDateDeSignature(): void
    {
        $texte = "CONVENTION\n\nArticle 2\nMme X s'engage a ne pas deposer un recours a l'encontre de la "
            . "decision du 16 octobre 2024.\n\nFait a Neuchatel, le 24.10.2024\n";

        self::assertSame('2024-10-24', Regles::dateDocument($texte, 'Contrat'));
    }

    /** La date d'arrêté passe avant la fin de période, même quand les deux sont présentes. */
    public function testLaDateDArretePrimeSurLaFinDePeriode(): void
    {
        self::assertSame('2025-03-31', Regles::dateArrete("Date d'arrêté : 31.03.2025\n"));
        self::assertNull(Regles::dateArrete("Periode du 01.01.2022 au 17.01.2025\n"));
    }

    /** HE-061 : les décisions MPUC portent « Arrêté le » / « Notifié le » plutôt qu'une date d'en-tête. */
    public function testUneDecisionPrendSaDateDArreteOuDeNotification(): void
    {
        self::assertSame('2025-03-03', Regles::dateDocument("DECISION\nArrêté le 3 mars 2025\n", 'Décision'));
        self::assertSame('2025-03-04', Regles::dateDocument("DECISION\nNotifié le 4 mars 2025\n", 'Décision'));
    }

    /** HE-061 : sans date en tête, le pied « Jugement du … » fait foi. */
    public function testUneDecisionSansDateDEnTetePrendLaDateDuPied(): void
    {
        $texte = "JUGEMENT\n\nLe tribunal a examiné la requête.\n"
            . "Les parties ont conclu lors de l'audience du 8 juin 2023.\n\n"
            . "Jugement du 12 septembre 2024\n";

        self::assertSame('2024-09-12', Regles::dateDocument($texte, 'Décision'));
    }

    /** Une citation d'audience seule ne devient jamais la date d'une décision. */
    public function testUneAudienceCiteeNeDonnePasDeDate(): void
    {
        self::assertNull(Regles::dateDocument("Le tribunal a entendu les parties lors de l'audience du 8 juin 2023.\n", 'Décision'));
    }
}
