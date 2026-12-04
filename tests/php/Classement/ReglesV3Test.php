<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientIa;
use Ged\Classement\ReponseIa;
use Ged\Classement\Regles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Oracles v3 : la qualité du classement se mesure sur des pièces synthétiques qui reproduisent les
 * défauts constatés sur une instance réelle (confirmation de commande en Décision, relevés bancaires
 * en Courrier, objet possessif typé, émetteur pris dans un pied de page, dates françaises non lues,
 * titres numériques). Aucune donnée réelle.
 */
final class ReglesV3Test extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function typesV3(): array
    {
        return [
            'confirmation de commande avec mention de décision' => [
                "BRICOLUX MODELE SA\nRue des Artisans 12\n1200 Villemodele\n\nCONFIRMATION DE COMMANDE N° 2026-4471\nDate : 12.02.2026\nToute décision de retour doit être signalée.\n",
                'Courrier',
            ],
            'relevé bancaire sans le mot relevé' => [
                "BANQUE DU LAC FICTIF SA\nRue de la Banque 1\n1200 Modeleville\n\nVOTRE COMPTE EN UN COUP D'OEIL\nPériode du 01.04.2026 au 30.04.2026\nIBAN CH00 0000 0000 0000 0000 0\nSolde au 30.04.2026 : CHF 4'120.55\n",
                'Relevé',
            ],
            'décompte des opérations bancaires' => [
                "BANQUE DU LAC FICTIF SA\nRue de la Banque 1\n1200 Modeleville\n\nDECOMPTE DES OPERATIONS\nPériode du 01.07.2026 au 31.07.2026\nIBAN CH00 0000 0000 0000 0000 0\nSolde au 31.07.2026 : CHF 2'000.00\n",
                'Relevé',
            ],
            'objet avec possessif' => [
                "ASSURANCES DU RIVAGE FICTIF SA\nQuai du Rivage 4\n1200 Modeleville\n\nLETTRE D'INFORMATION\nModeleville, le 15 mars 2026\nObjet : votre contrat habitation\n",
                'Courrier',
            ],
            'décision administrative avec contexte juridique' => [
                "TRIBUNAL DU CANTON MODELE\nPalais de Justice 1\n1200 Modeleville\n\nDECISION ADMINISTRATIVE\nModeleville, le 12 mars 2026\nRecours n° 2026-12\nLe tribunal statue sur le recours.\n",
                'Décision',
            ],
            'jugement' => [
                "COUR DE JUSTICE MODELE\nPalais de Justice 2\n1200 Modeleville\n\nJUGEMENT\nModeleville, le 8 avril 2026\nLe juge ordonne la production des pièces.\n",
                'Décision',
            ],
            'ordonnance pénale' => [
                "TRIBUNAL DE POLICE MODELE\nPalais de Justice 3\n1200 Modeleville\n\nORDONNANCE PENALE\nModeleville, le 19 mai 2026\nLe tribunal ordonne le paiement d'une amende.\n",
                'Décision',
            ],
        ];
    }

    #[DataProvider('typesV3')]
    public function testTypesV3(string $texte, string $attendu): void
    {
        self::assertSame($attendu, Regles::typeEtPreuve($texte)['type'] ?? null);
    }

    public function testUneMentionCommercialeDeDecisionNeSuffitPas(): void
    {
        $texte = "NETPRO FICTIF SARL\nAvenue du Reseau 8\n1000 Modeleville\n\nCONFIRMATION DE COMMANDE N° 1\nToute décision de retour doit être signalée.\n";

        self::assertNotSame('Décision', Regles::typeEtPreuve($texte)['type'] ?? null);
    }

    public function testUnTicketDeCaisseNEstPasUnEmetteur(): void
    {
        $texte = "PAPETERIE DES SAPINS FICTIVE SA\nRoute des Sapins 4\n2300 La Chaux-de-Fonds Modele\n\nTICKET DE CAISSE\nModeleville, le 12 mars 2026\nTotal CHF 18.40\n";

        self::assertSame('PAPETERIE DES SAPINS FICTIVE SA', Regles::lireEmetteur($texte));
    }

    public function testUnePhraseDePiedDePageNEstPasUnEmetteur(): void
    {
        $texte = "INFORMATION\nModeleville, le 4 juillet 2026\nContactez notre service client via le formulaire en ligne.\nMentions légales : service relation client, case postale.\n";

        self::assertNull(Regles::lireEmetteur($texte));
    }

    public function testUneRaisonSocialeDansUneMentionLegaleResteLisible(): void
    {
        $texte = "CONFIRMATION DE COMMANDE N° 2026-4471\nDate : 12.02.2026\nContactez notre service client BRICOLUX MODELE SA via le formulaire.\n";

        self::assertSame('BRICOLUX MODELE SA', Regles::lireEmetteur($texte));
    }

    /** @return array<string, array{string, string}> */
    public static function datesV3(): array
    {
        return [
            'premier jour' => ["Modeleville, le 1er mars 2026\n", '2026-03-01'],
            'mois abrégé avec point' => ["Modeleville, le 2 sept. 2026\n", '2026-09-02'],
            'barres obliques' => ["Modeleville, le 03/04/2026\n", '2026-04-03'],
            'tirets' => ["Modeleville, le 03-05-2026\n", '2026-05-03'],
            'fait à' => ["Fait à Modeleville, le 4 juin 2026\n", '2026-06-04'],
        ];
    }

    #[DataProvider('datesV3')]
    public function testDatesFrancaisesV3(string $texte, string $attendu): void
    {
        self::assertSame($attendu, Regles::dateEnTete($texte));
    }

    public function testUnTitrePurementNumeriqueNEstPasUtilisable(): void
    {
        self::assertFalse(Regles::titreUtilisable('005'));
        self::assertFalse(Regles::titreUtilisable('2026-222'));
        self::assertFalse(Regles::titreUtilisable('003', '003.pdf'));
    }

    public function testLeTitreVientDuContenuQuandLeNumeroEstPurementNumerique(): void
    {
        $titre = Regles::titrePiece("FACTURE N° 2026-222\nModeleville, le 3 mars 2026\nLoyer mars 2026\n", 'Facture', 'REGIE IMMOBILIERE DU PARC FICTIF SARL', '2026-03-03');

        self::assertNotNull($titre);
        self::assertNotSame('2026-222', $titre);
        self::assertNotSame('', trim($titre));
    }

    /**
     * Constat 5 du lot : le titre doit être tiré du contenu. Quand la pièce porte une ligne de titre
     * (« DECISION ADMINISTRATIVE », « CONTRAT DE BAIL A LOYER »), elle vaut mieux que le repli
     * type + émetteur + date ou qu'un fragment d'objet.
     */
    public function testLeTitreVientDeLaLigneDeTitreDeLaPieceAvantLeRepli(): void
    {
        $decision = "TRIBUNAL DU CANTON MODELE\nPalais de Justice 1\n1200 Modeleville\n\nDECISION ADMINISTRATIVE\n"
            . "Modeleville, le 12 mars 2026\nRecours n° 2026-12\nLe tribunal statue sur le recours.\n";
        self::assertSame('DECISION ADMINISTRATIVE', Regles::titrePiece($decision, 'Décision', 'TRIBUNAL DU CANTON MODELE', '2026-03-12'));

        $contrat = "REGIE IMMOBILIERE DU PARC FICTIF SARL\nRue du Parc 6\n1200 Modeleville\n\nCONTRAT DE BAIL A LOYER\n"
            . "Modeleville, le 1er juin 2026\nEntre les parties soussignées.\nObjet : logement 4 pièces.\n";
        self::assertSame('CONTRAT DE BAIL A LOYER', Regles::titrePiece($contrat, 'Contrat', 'REGIE IMMOBILIERE DU PARC FICTIF SARL', '2026-06-01'));
    }

    /** Un en-tête d'organisation qui cite un mot de type n'est pas le titre de la pièce. */
    public function testUnEnTeteDOrganisationNEstPasUnTitre(): void
    {
        $texte = "TRIBUNAL DE POLICE MODELE\nPalais de Justice 3\n1200 Modeleville\n\nORDONNANCE PENALE\n"
            . "Modeleville, le 19 mai 2026\nLe tribunal ordonne le paiement d'une amende.\n";

        self::assertSame('ORDONNANCE PENALE', Regles::titrePiece($texte, 'Décision', 'TRIBUNAL DE POLICE MODELE', '2026-05-19'));
    }

    /** Les pièces françaises écrivent souvent « n° » en minuscule : le numéro doit être lu. */
    public function testUnNumeroEnMinusculeEstLu(): void
    {
        self::assertSame(
            'PS-2026-101',
            Regles::titrePiece("FACTURE n° PS-2026-101\nTotal TTC CHF 700.38\n", 'Facture', 'Papeterie des Sapins Fictive SA', null),
        );
    }

    /** « Notre service… » ne contient pas un numéro « No » : le libellé exige le degré ou le point. */
    public function testUnMotCommencantParNoNEstPasUnNumero(): void
    {
        self::assertSame(
            'Courrier FONDATION HORIZON MODELE 2026-02-25',
            Regles::titrePiece("FONDATION HORIZON MODELE\nNotre service vous informe du renouvellement.\n", 'Courrier', 'FONDATION HORIZON MODELE', '2026-02-25'),
        );
    }

    /** Un en-tête générique (« COMMUNICATION ») ne prend pas le pas sur l'objet de la lettre. */
    public function testUnEnTeteGeneriqueLaisseLObjectDeLaLettre(): void
    {
        $texte = "ASSURANCES DU RIVAGE FICTIF SA\nQuai du Rivage 4\n1200 Modeleville\n\nCOMMUNICATION\n"
            . "Modeleville, le 10 mars 2026\nObjet : votre contrat habitation\nMadame, Monsieur,\n";

        self::assertSame('votre contrat habitation', Regles::titrePiece($texte, 'Courrier', 'ASSURANCES DU RIVAGE FICTIF SA', '2026-03-10'));
    }
}
