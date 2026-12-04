<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Regles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Oracles de lecture sur des mises en page RÉELLES mais fictives : en-têtes de banque en majuscules,
 * marque suivie de son adresse, factures en colonnes (markdown), courriels dont l'expéditeur ne figure
 * que dans l'adresse, lignes de type longues et mots coupés en fin de ligne. Aucune donnée réelle.
 */
final class ReglesReelTest extends TestCase
{
    public function testUneRaisonSocialeEnMajusculesSansFormeJuridiqueEstLue(): void
    {
        $texte = "RELEVE DE COMPTES EN EUROS N° 001 Date d'arrêté : 31 Janvier 2026\n"
            . "CREDIT REGIONAL FICTIF\n"
            . "Votre agence Modeleville 1 Rue de l'Exemple 1200 Modeleville\n"
            . "Internet: www.exemple-fictif.fr\n";

        self::assertSame('CREDIT REGIONAL FICTIF', Regles::lireEmetteur($texte));
    }

    public function testUneMarqueSuivieDeSonAdresseEstLue(): void
    {
        $texte = "Megamart\nRue de l'Exemple 34\nCH-8305 Modeleville\nTelephone: 0848 242 224\n"
            . "E-mail: contact@megamart.invalid\nInternet: www.megamart.invalid\n";

        self::assertSame('Megamart', Regles::lireEmetteur($texte));
    }

    public function testUneFactureEnColonnesDonneSaMarqueEtSonType(): void
    {
        $texte = "|Papeterie du Lac SA ZI Les Marinières|**Facture**|**Adresse de facturation**|\n"
            . "| | | |\n"
            . "| 25220 Villemodele France|**N° 7516998335** **Date : 22.08.2025**|Client Fictif|\n"
            . "|TVA : FR00000000000|**Adresse de livraison**||\n";

        self::assertSame('Papeterie du Lac SA', Regles::lireEmetteur($texte));
        self::assertSame('Facture', Regles::typeEtPreuve($texte)['type'] ?? null);
    }

    public function testUneLigneDeTypeLongueEstLue(): void
    {
        $texte = "WAELTI FICTIVE SA\n"
            . "Rue de la Gare 12, 2400 Modeleville\n"
            . "FACTURE No 2026-118 Date : 15.11.2026 Client : Bricolux Modele SA, Modeleville\n"
            . "Location mini-pelle 3 jours CHF 1 150.00 TVA 8.1 % TOTAL TTC CHF 1 243.15\n";

        self::assertSame('Facture', Regles::typeEtPreuve($texte)['type'] ?? null);
    }

    public function testUnMotCoupeEnFinDeLigneEstRecolle(): void
    {
        $texte = "BANQUE DU LAC FICTIF SA\nRue de la Banque 1\n1200 Modeleville\n\nRELE-\nVÉ DE COMPTES\n"
            . "Période du 01.04.2026 au 30.04.2026\nIBAN CH00 0000 0000 0000 0000 0\n";

        self::assertSame('Relevé', Regles::typeEtPreuve($texte)['type'] ?? null);
    }

    public function testUnCourrielDonneLaMarqueDeSonExpediteur(): void
    {
        $texte = "**Courriel** — De : noreply@mailing.modele-merlin.fr — À : boite@exemple.net Date : 2026-09-11T13:28:44Z — Objet : Confirmation\n"
            . "<!-- Start of picture text -->\n"
            . "MODELE MERLIN Confirmation de commande Commande du 11/09/2026 <!-- End of picture text -->\n"
            . "Merci pour votre commande.\n";

        self::assertSame('MODELE MERLIN', Regles::lireEmetteur($texte));
    }

    /** « Assurance habitation » est un produit, pas une organisation : pas de dossier à son nom. */
    public function testUnLibelleDeProduitNEstPasUnEmetteur(): void
    {
        self::assertNull(Regles::lireEmetteur("Assurance habitation\nPrime annuelle 2026\nMontant CHF 38.50\n"));
        self::assertNull(Regles::lireEmetteur("Prime assurance emprunteur\nMontant EUR 60.74\n"));
    }

    public function testUneAdresseSeuleNeCreePasDEmetteur(): void
    {
        $texte = "Monsieur Olivier Modele\n14 rue de l'Exemple\n21270 Villemodele\nFrance\n"
            . "Modeleville, le 20 novembre 2026\n";

        self::assertNull(Regles::lireEmetteur($texte));
    }

    /** @return array<string, array{string, bool}> */
    public static function titresExistants(): array
    {
        return [
            'titre de contenu' => ['Confirmation de commande et CGV Modeleville', false],
            'générique type + date' => ['Contrat 2016-04-27', true],
            'générique autre + date' => ['Autre 2022-03-04', true],
            'date réelle dans un titre' => ['Récapitulatif prestations 2022-2024', false],
        ];
    }

    #[DataProvider('titresExistants')]
    public function testTitreGenerique(string $titre, bool $attendu): void
    {
        self::assertSame($attendu, Regles::titreGenerique($titre));
    }
}
