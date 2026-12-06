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

    public function testUneMarqueLueIndependammentCorroboreLaMemePropositionIa(): void
    {
        $texte = "CASA FICTIVE\nhttps://www.casa-fictive.invalid/contact\n"
            . "FACTURE N° 42\nDate : 18.09.2026\nTotal TTC 42,00 EUR";
        self::assertSame('CASA FICTIVE', Regles::lireEmetteur($texte));
        self::assertSame('Casa Fictive', Regles::emetteurIaCredible($texte, 'Casa Fictive'));
        self::assertNull(Regles::emetteurIaCredible($texte, 'Contactez notre service client'));
        self::assertNull(Regles::emetteurIaCredible($texte, 'Marque inventée'));
        self::assertSame('Casa Fictive', Regles::emetteurIaCredible(
            "CASA FICTIVE SA\nFACTURE 42\nDate : 18.09.2026", 'Casa Fictive'));
    }

    public function testLaDateDeFactureEnColonnePrimeSurLaDateDeCommande(): void
    {
        $texte = "Boutique Fictive SA\nN° facture :\nDate facture :\nN° client :\n"
            . "2083175364\n21/09/2024\n1504227382\nN° commande :\n1603200731\n"
            . "Date commande :\n20/09/2024\nFACTURE\nTotal TTC 42 EUR";
        self::assertSame('2024-09-21', Regles::dateDocument($texte, 'Facture'));
    }

    public function testLaReferenceDeContratSurUneFactureNeChangePasSaNature(): void
    {
        $texte = "Boutique Fictive SA\nDate du contrat:\n15.01.2026\n"
            . "Date d'expédition\net de facture:\n16.01.2026\nN° de facture:\n123456\n"
            . "Facture\nContrat N°: 12345\nTotal TTC CHF 42.00";
        self::assertSame('Facture', Regles::typeEtPreuve($texte)['type']);
        self::assertSame('2026-01-16', Regles::dateDocument($texte, 'Facture'));
    }

    public function testUnLienVersLesConditionsDeVenteNeMasquePasLeTitreFacture(): void
    {
        $texte = "www.boutique-fictive.invalid\nNos Conditions Generales de ventes sont disponibles sur notre site.\n"
            . "Conformément à l'article 27 de la loi, vous disposez d'un droit d'accès.\n"
            . "BOUTIQUE FICTIVE SA\nFACTURE N° 42\nDate d'émission : 29/03/2024\n";
        self::assertSame('Facture', Regles::typeEtPreuve($texte)['type']);
    }

    public function testLaConfirmationDeReceptionDeCommandeEstUneConfirmation(): void
    {
        $texte = "Courriel — De : info@boutique-fictive.invalid — Objet : Confirmation de réception de votre commande\n"
            . "Bonjour, merci pour votre commande !\nDate : 01.02.2026\nBOUTIQUE FICTIVE SA";
        self::assertSame('Confirmation de commande', Regles::typeEtPreuve($texte)['type']);
    }
}
