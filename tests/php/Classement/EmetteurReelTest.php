<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Regles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Oracles de l'ÉMETTEUR sur des mises en page réalistes mais entièrement fictives.
 *
 * Chaque cas reproduit une cause constatée sur de vrais courriers : phrase de pied de page,
 * destinataire avant l'émetteur, propriétaire du fonds confondu avec l'expéditeur, courriel
 * transféré, banque sans forme juridique, logo muet, juridiction ou étude, bruit OCR sur un nom
 * déjà validé. Aucune donnée réelle, aucun nom de client.
 */
final class EmetteurReelTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function phrasesDePiedDePage(): array
    {
        return [
            'equipe qui remercie' => ['Votre equipe Modele Fictif SA vous remercie'],
            'merci avec equipe' => ['Merci de votre confiance dit votre equipe Modele Fictif SA'],
            'partenaire de confiance' => ['Modele Fictif SA votre partenaire de confiance'],
            'service a votre ecoute' => ['Modele Fictif SA, votre service clientele a votre ecoute'],
            'phrase longue' => ['Assurances du Rivage SA vous informe de la mise a jour de votre contrat'],
        ];
    }

    #[DataProvider('phrasesDePiedDePage')]
    public function testUnePhraseDePiedDePageNEstJamaisUnEmetteur(string $phrase): void
    {
        $texte = "FACTURE\nDate : 12.02.2026\nTotal CHF 100.00\n\n" . $phrase . "\n";

        self::assertNull(Regles::lireEmetteur($texte));
    }

    public function testUnBlocDestinataireAvecCiviliteNeMasquePasLEmetteur(): void
    {
        $texte = "Monsieur Olivier Modele\nRue de l Exemple 14\n21270 Villemodele\n"
            . "ASSURANCES DU RIVAGE SA\nAvenue du Lac 3\n1200 Modeleville\n\n"
            . "Objet : votre police\nDate : 20.11.2026\n";

        self::assertSame('ASSURANCES DU RIVAGE SA', Regles::lireEmetteur($texte));
    }

    public function testUnDestinataireColleAvantLEmetteurNeLeRemplacePas(): void
    {
        $texte = "Atelier du Foyer Synthetique SA\nASSURANCES DU RIVAGE AG\nCOMMUNICATION\n"
            . "Objet : information annuelle\nDate : 12.09.2026\n";

        self::assertSame('ASSURANCES DU RIVAGE AG', Regles::lireEmetteur($texte));
    }

    public function testLeProprietaireListeNEstJamaisLanceCommeEmetteur(): void
    {
        $proprietaire = 'Olivier Modele ; Proprietaire Fictif SA';
        $texte = "Proprietaire Fictif SA\nRue du Foyer 1\n1200 Modeleville\n\n"
            . "ASSURANCES DU RIVAGE SA\nAvenue du Lac 3\n1200 Modeleville\n\n"
            . "Objet : votre police\nDate : 20.11.2026\n";

        self::assertSame('ASSURANCES DU RIVAGE SA', Regles::lireEmetteur($texte, $proprietaire));
    }

    public function testUnCourrielTransfereDonneLExpediteurDOrigine(): void
    {
        $texte = "Fwd: votre facture\nDe : Facturation <facturation@alpina-energie.invalid>\n"
            . "Envoye : lundi 2 fevrier 2026 10:12\nA : Olivier\nObjet : Facture\n\n"
            . "Bonjour,\nVeuillez trouver votre facture en piece jointe.\n";

        $lu = Regles::lireEmetteur($texte);

        self::assertNotNull($lu);
        self::assertStringContainsString('alpina energie', Regles::normaliser($lu));
    }

    public function testUneBanqueSansFormeJuridiqueEstLue(): void
    {
        self::assertSame('RAIFFEISEN', Regles::lireEmetteur("RAIFFEISEN\nRELEVE DE COMPTES\nDate : 31.01.2026\n"));
        self::assertSame('BCV', Regles::lireEmetteur("BCV\nRELEVE DE COMPTES\nDate : 31.01.2026\n"));
    }

    public function testUnLogoMuetNeDonnePasDEmetteur(): void
    {
        $texte = "<!-- image de logo sans texte -->\n\nFACTURE\nDate : 12.02.2026\nTotal CHF 42.00\n";

        self::assertNull(Regles::lireEmetteur($texte));
    }

    public function testUneJuridictionEtUneEtudeSontLuesSansFormeJuridique(): void
    {
        self::assertSame(
            'TRIBUNAL CIVIL DE MODELEVILLE',
            Regles::lireEmetteur("TRIBUNAL CIVIL DE MODELEVILLE\nRue de la Justice 2\n1200 Modeleville\nJUGEMENT\nDate : 12.02.2026\n"),
        );
        self::assertSame(
            'ETUDE DU RIVAGE',
            Regles::lireEmetteur("ETUDE DU RIVAGE\nRue du Palais 1\n1200 Modeleville\nObjet : votre dossier\nDate : 12.02.2026\n"),
        );
    }

    public function testUnEmetteurConnuEstReconnuMalgeUnBruitOcr(): void
    {
        $texte = "ALPINA ENERG1E AG\nFACTURE\nDate : 12.02.2026\n";

        self::assertSame('Alpina Energie SA', Regles::lireEmetteur($texte, '', [], ['Alpina Energie SA']));
    }

    /**
     * Régression RC locale : deux raisons sociales partageant « FIDUCIAIRE DU » ne sont pas la
     * même. L'annuaire ne doit pas renommer « FIDUCIAIRE DU PERSONNEL MODELE SA » en
     * « FIDUCIAIRE DU COTEAU FICTIF SA » sous prétexte d'un préfixe commun.
     */
    public function testUnPrefixeCommunNeRenommePasUneAutreRaisonSociale(): void
    {
        $texte = "FIDUCIAIRE DU PERSONNEL MODELE SA\nRue du Personnel 4\n1200 Modeleville\n\n"
            . "ATTESTATION DE TRAVAIL\nDate : 20.06.2026\n";

        self::assertSame(
            'FIDUCIAIRE DU PERSONNEL MODELE SA',
            Regles::lireEmetteur($texte, '', [], ['FIDUCIAIRE DU COTEAU FICTIF SA']),
            'un préfixe commun de deux mots ne doit pas absorber une autre raison sociale',
        );
        self::assertSame(
            'FIDUCIAIRE DU PERSONNEL MODELE SA',
            Regles::lireEmetteur($texte, '', [], ['FIDUCIAIRE DU COTEAU FICTIF SA', 'FIDUCIAIRE DU PERSONNEL MODELE SA']),
        );
    }

    public function testLeNomDuProprietaireDansLeBlocDestinataireEstExclu(): void
    {
        $texte = "ASSURANCES DU RIVAGE SA\nAvenue du Lac 3\n1200 Modeleville\n\n"
            . "Monsieur Olivier Modele\nRue de l Exemple 14\n21270 Villemodele\n\n"
            . "Objet : votre police\nDate : 20.11.2026\n";
        $destinataires = Regles::lireDestinataires($texte, 'Olivier Modele');

        self::assertContains('Olivier Modele', $destinataires);
        self::assertSame('ASSURANCES DU RIVAGE SA', Regles::lireEmetteur($texte, 'Olivier Modele'));
    }

    public function testUnMotDuNomEnCapitalesNEstPasCoupeCommeUneLocalite(): void
    {
        $texte = "ATELIER DU PARC FICTIF GmbH\nRue de l Atelier 7\n8000 Modeleville\n\n"
            . "FACTURE N° AP-401\nDate : 01.04.2026\n";

        self::assertSame('ATELIER DU PARC FICTIF GmbH', Regles::lireEmetteur($texte));
    }
}
