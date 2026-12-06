<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Reclassement;
use Ged\Classement\Regles;
use PHPUnit\Framework\TestCase;

final class MesureExtractionTest extends TestCase
{
    public function testLaDateDuJugementMarkdownPrimeSurLesReferencesDuDossier(): void
    {
        $texte = "# TRIBUNAL REGIONAL FICTIF\nRéf. MAT.2022.40\n"
            . "## **DÉCISION DE MESURES PROTECTRICES**\n**du 16 février 2025**\n"
            . "Vu la requête du 6 avril 2022 et l'audience du 8 juin 2023.";
        self::assertSame('2025-02-16', Regles::dateDocument($texte, 'Décision'));
        self::assertStringStartsWith('2025/', Reclassement::cheminPrevu([
            'type' => 'Décision', 'emetteur' => 'Tribunal régional fictif',
            'date' => Regles::dateDocument($texte, 'Décision'),
        ], 'MAT-2022.pdf'));
    }

    public function testUneReferenceQuiRessembleAUneDateNEstPasUneDateDocumentaire(): void
    {
        self::assertNull(Regles::dateDocument("Atelier Fictif SA\nRéférence dossier : MAT-01.02.2022\n"
            . "FACTURE N° F-42\nTotal CHF 42.00", 'Facture'));
    }

    public function testLeRelevePrendLaFinDeSaPeriodeEtSonEmetteurEnTete(): void
    {
        $texte = "# **Banque des Collines Fictives**\nContrat: 1234 Compte privé\n"
            . "**Relevé de compte** (Date comptable du 01.01.2022 au 17.01.2025)\n"
            . "|Date|Texte|Montant|\n|31.12.2024|Bouclement|12.00|";
        self::assertSame('Relevé', Regles::typeEtPreuve($texte)['type']);
        self::assertSame('Banque des Collines Fictives', Regles::lireEmetteur($texte));
        self::assertSame('2025-01-17', Regles::dateDocument($texte, 'Relevé'));
    }

    public function testLePiedDePageNeDevientNiEmetteurNiDateDeCommande(): void
    {
        $texte = "Boutique Fictive SA\nCONFIRMATION DE COMMANDE\nDate : 18.09.2026\n"
            . "Contactez notre service client via le formulaire disponible sur cette page.\n"
            . "Conformément au Règlement (UE) du 27 avril 2016 relatif à la protection des données.";
        self::assertFalse(Regles::emetteurCredible('Contactez notre service client via le formulaire disponible sur cette page.'));
        self::assertSame('Boutique Fictive SA', Regles::lireEmetteur($texte));
        self::assertSame('Confirmation de commande', Regles::typeEtPreuve($texte)['type']);
        self::assertSame('2026-09-18', Regles::dateDocument($texte, 'Confirmation de commande'));
    }

    public function testLaDateDeFactureEnColonnePeutPrecederSonLibelle(): void
    {
        $texte = "FV251234\nRéférence commande\nFACTURE N°\nS.A.S au capital de 30000 EUR\n"
            . "28/02/25\nDate\nN° SIRET\nATELIER FICTIF\nTotal TTC 23,24 EUR";
        self::assertSame('2025-02-28', Regles::dateDocument($texte, 'Facture'));
    }
}
