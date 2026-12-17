<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Apprentissage;
use Ged\Classement\ClientIa;
use Ged\Classement\ClientIaNul;
use Ged\Classement\ClasseurGed;
use Ged\Classement\EnteteDocument;
use Ged\Classement\Habitudes;
use Ged\Classement\Regles;
use Ged\Classement\ReponseIa;
use PHPUnit\Framework\TestCase;

/**
 * Correctif du classement réel : émetteur (jamais pays, ville, libellé, générique, propriétaire ;
 * raison sociale complète), total à payer prioritaire, date du document FR/DE/EN et formats
 * américains sans échéance, et apprentissage qui ne valide jamais seul émetteur/date/montant.
 *
 * Toutes les pièces sont synthétiques : noms, adresses et montants sont inventés.
 */
final class ClassementReelfixTest extends TestCase
{
    use SupportClassement;

    private const EMETTEUR_APPRIS = 'Comptoir Boréal Fictif SA';

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testEmetteurJamaisPaysVilleLibelleFormulaireNiMotGenerique(): void
    {
        self::assertFalse(Regles::emetteurCredible('Switzerland'));
        self::assertFalse(Regles::emetteurCredible('Schweiz AG'));
        self::assertFalse(Regles::emetteurCredible('Genève'));
        self::assertFalse(Regles::emetteurCredible('Invoice'));
        self::assertFalse(Regles::emetteurCredible('Payable par'));
        self::assertFalse(Regles::emetteurCredible('Total'));
        self::assertNull(Regles::lireEmetteur("Switzerland\nInvoice\nDate : 01.10.2026\nTotal 10.00\n"));

        $entete = new EnteteDocument();
        self::assertNull($entete->emetteur("Switzerland\nInvoice\nPayable par\nDate : 01.10.2026\n")['emetteur']);
        self::assertNull(Regles::emetteurIaCredible("Switzerland\nInvoice\n", 'Switzerland'));
    }

    public function testEmetteurJamaisLeProprietaireNiSesAdressesConfigurees(): void
    {
        $avantOrganisation = getenv('GED_ORGANISATION');
        $avantAdresse = getenv('GED_ORGANISATION_ADRESSE');
        $avantNom = getenv('GED_NOM');
        putenv('GED_ORGANISATION=Bureau Imaginaire Fictif Sàrl');
        putenv('GED_ORGANISATION_ADRESSE=Rue du Test 12');
        putenv('GED_NOM=Bureau Imaginaire Fictif');
        try {
            $texte = "Bureau Imaginaire Fictif Sàrl\nRue du Test 12\n2400 Villefictive\n"
                . "FACTURE\nDate : 05.01.2026\nTotal 50.00\n";
            $ia = new ClientIaReelfix(new ReponseIa('Facture', 'Bureau Imaginaire Fictif Sàrl', null,
                '2026-01-05', 50.0, [], 0.95, 'simule'));
            $r = $this->classeur($ia)->proposer($texte, [], 'facture-proprietaire.pdf');

            self::assertNull($r['emetteur'], 'le propriétaire et son adresse ne sont jamais un émetteur');
            self::assertFalse($r['valide']);

            $identites = 'Bureau Imaginaire Fictif Sàrl; Rue du Test 12';
            self::assertFalse(Regles::emetteurCredible('Bureau Imaginaire Fictif Sàrl', $identites));
            self::assertFalse(Regles::emetteurCredible('Rue du Test 12', $identites));

            // Le domaine du propriétaire dans une ligne de contact ne transforme pas cette ligne
            // en bloc destinataire : l'émetteur voisin (« Fournisseur Imaginaire SA ») reste lu.
            $texteContact = "Fournisseur Imaginaire SA\n12 Rue du Test\nFACTURE\nDate : 05.01.2026\n"
                . "Total 50.00\nN° TVA : CHE-000.000.001\n"
                . "support@fournisseur-imaginaire.example   comptabilite@bureau-imaginaire-fictif.example\n";
            self::assertSame('Fournisseur Imaginaire SA',
                Regles::lireEmetteur($texteContact, 'Bureau Imaginaire Fictif Sàrl;Bureau Imaginaire Fictif'));
            self::assertSame('Fournisseur Imaginaire SA',
                Regles::lireEmetteur($texteContact, 'Bureau Imaginaire Fictif'));
        } finally {
            $avantOrganisation === false ? putenv('GED_ORGANISATION') : putenv('GED_ORGANISATION=' . $avantOrganisation);
            $avantAdresse === false
                ? putenv('GED_ORGANISATION_ADRESSE')
                : putenv('GED_ORGANISATION_ADRESSE=' . $avantAdresse);
            $avantNom === false ? putenv('GED_NOM') : putenv('GED_NOM=' . $avantNom);
        }
    }

    public function testEmetteurPorteLaRaisonSocialeComplete(): void
    {
        $entete = new EnteteDocument();
        $texte = "Fonderie Boréale Fictive LLC\n12 Industrial Way\nINVOICE\n"
            . "Invoice date: November 9, 2026\nAmount due CHF 17.00\n";
        self::assertSame('Fonderie Boréale Fictive LLC', $entete->emetteur($texte)['emetteur']);
        self::assertSame('Fonderie Boréale Fictive LLC', Regles::lireEmetteur($texte));

        $texteLimited = "Atelier Boréal Fictif, Limited Bill to\nClient Fictif SA\n"
            . "Invoice date: 09.11.2026\nTotal CHF 17.00\n";
        // La virgule fait partie de la raison sociale lue (« Nom, Limited »), même quand la ligne
        // se poursuit par « Bill to » : elle ne doit pas être perdue au classement.
        self::assertSame('Atelier Boréal Fictif, Limited', Regles::lireEmetteur($texteLimited));

        $texteMinuscule = "zenith Vivace Fictif AG\nFACTURE\nDate : 31.10.2026\nTotal 368.90\n";
        self::assertSame('zenith Vivace Fictif AG', Regles::lireEmetteur($texteMinuscule));

        $textePli = "c/o Comptoir Alpin Fictif Sàrl Case postale: 2400 Villefictive\n"
            . "Date de la facture : 16.11.2026\nTotal 745.89\n";
        self::assertSame('Comptoir Alpin Fictif Sàrl', Regles::lireEmetteur($textePli));
    }

    public function testUnLibellePayableParDesignationLeDestinataireEtNonLEmetteur(): void
    {
        $texte = "Fournisseur Fictif SA\n12 Rue du Test\nFACTURE\nDate : 01.12.2026\n"
            . "Total 90.80\nPayable par\nBureau Client Fictif Sàrl\n";
        self::assertSame('Fournisseur Fictif SA', Regles::lireEmetteur($texte));

        $destinataires = Regles::lireDestinataires($texte);
        self::assertContains('Bureau Client Fictif Sàrl', $destinataires);
        self::assertNull(Regles::lireEmetteur("Payable par\nBureau Client Fictif Sàrl\n"));
    }

    public function testMontantTotalAPayerPrimeSurSousTotalTvaQuantiteEtPrixUnitaire(): void
    {
        self::assertSame(17.0, Regles::montantTotalTtc(
            "Subtotal CHF 15.73\nTotal excluding tax CHF 15.73\nTotal CHF 17.00\nAmount due CHF 17.00\n",
        ));
        self::assertSame(50.0, Regles::montantTotalTtc(
            "Taxe Total (8.1%) 3.75\nSous-total 46.25\nTVA 8.1% 3.75\nTotal à payer 50.00\n",
        ));
        self::assertSame(108.10, Regles::montantTotalTtc(
            "Zwischensumme CHF 100.00\nMwSt 8.1% CHF 8.10\nRechnungsbetrag CHF 108.10\n",
        ));
        self::assertSame(1234.56, Regles::montantTotalTtc("Gesamtbetrag EUR 1'234.56\n"));
        self::assertSame(172.80, Regles::montantTotalTtc(
            "Subtotal $100.00\nVAT Number: Total $172.80\nRemaining Balance: $172.80\n",
        ));
        self::assertSame(368.90, Regles::montantTotalTtc("368.90\nTotal CHF inkl. MwSt.\n"));
        self::assertSame(37.50, Regles::montantTotalTtc(
            "3 x 12.50 = 37.50\nQuantité 3\nPrix unitaire 12.50\nTotal 37.50\n",
        ));
        self::assertSame(-42.10, Regles::montantTotalTtc(
            "NOTE DE CREDIT N° NC-2026-01\nTotal TTC CHF -42.10\n",
        ));
    }

    public function testDateDuDocumentLibellesFrDeEnFormatsAmericainsSansEcheance(): void
    {
        self::assertSame('2026-11-16', Regles::dateDocument(
            "FACTURE\nDate de la facture : 16/11/2026\nÉchéance : 16/12/2026\n", 'Facture',
        ));
        self::assertSame('2026-10-31', Regles::dateDocument(
            "RECHNUNG\nRechnungsdatum: 31.10.2026\nZahlbar bis: 30.11.2026\n", 'Facture',
        ));
        self::assertSame('2026-10-31', Regles::dateDocument(
            "INVOICE\nInvoice date: 10/31/2026\nDue date: 11/30/2026\n", 'Facture',
        ));
        self::assertSame('2026-11-09', Regles::dateDocument(
            "INVOICE\nDate of issue: November 9, 2026\nPayment due: December 9, 2026\n", 'Facture',
        ));
        self::assertSame('2026-01-05', Regles::dateDocument(
            "FACTURE N° PF-2026-101\nDate : 05.01.2026 Échéance : 30 jours\n", 'Facture',
        ));
        self::assertNull(Regles::dateDocument(
            "FACTURE\nDate d'échéance : 31.12.2026\n", 'Facture',
        ));

        $entete = new EnteteDocument();
        self::assertSame('2026-10-31', $entete->lire(
            "FACTURE\nDate de la facture : 31.10.2026\nÉchéance : 30.11.2026\n",
        )['date']);
        self::assertSame('2026-11-09', $entete->lire(
            "INVOICE\nDate of issue: November 9, 2026\nPayment due: December 9, 2026\n",
        )['date']);
        self::assertNull($entete->lire("FACTURE\nDate due: 11/30/2026\n")['date']);
    }

    public function testLApprentissageNeValideJamaisSeulEmetteurDateEtMontant(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        foreach (['janvier', 'fevrier', 'mars'] as $mois) {
            $apprentissage->enregistrer(
                'Facture fournitures bureau papier classement ' . $mois,
                'Facture',
            );
            $apprentissage->enregistrer(
                'Contrat maintenance vehicule flotte ' . $mois,
                'Contrat',
            );
        }
        $texte = self::EMETTEUR_APPRIS . "\n12 Rue du Test\n2400 Villefictive\n"
            . "Facture fournitures bureau papier classement avril\n"
            . "Date de la facture : 18.09.2026\nTotal TTC CHF 120.00\n";

        // 1. Sans IA : le type appris est proposé, mais rien ne se valide seul.
        $sansIa = $this->classeur(new ClientIaNul(), $apprentissage)->proposer($texte, [], 'piece-4.pdf');
        self::assertSame('Facture', $sansIa['type']);
        self::assertSame('apprentissage', $sansIa['source']);
        self::assertFalse($sansIa['valide']);
        self::assertNotNull($sansIa['raison']);

        // 2. IA disponible mais émetteur divergent : pas de validation.
        $iaDivergente = new ClientIaReelfix(new ReponseIa('Facture', 'Autre Société Fictive SA', null,
            '2026-09-18', 120.0, [], 0.95, 'simule'));
        $divergente = $this->classeur($iaDivergente, $apprentissage)->proposer($texte, [], 'piece-4.pdf');
        self::assertSame(1, $iaDivergente->appels, 'une IA disponible est toujours consultée');
        self::assertFalse($divergente['valide']);

        // 3. IA d'accord sur émetteur et date mais montant divergent : pas de validation.
        $iaMauvaisMontant = new ClientIaReelfix(new ReponseIa('Facture', self::EMETTEUR_APPRIS, null,
            '2026-09-18', 100.0, [], 0.95, 'simule'));
        $mauvaisMontant = $this->classeur($iaMauvaisMontant, $apprentissage)->proposer($texte, [], 'piece-4.pdf');
        self::assertFalse($mauvaisMontant['valide']);
        self::assertStringContainsString('montant', (string) $mauvaisMontant['raison']);

        // 4. IA d'accord sur émetteur et montant mais date divergente : pas de validation.
        $iaMauvaiseDate = new ClientIaReelfix(new ReponseIa('Facture', self::EMETTEUR_APPRIS, null,
            '2026-09-19', 120.0, [], 0.95, 'simule'));
        $mauvaiseDate = $this->classeur($iaMauvaiseDate, $apprentissage)->proposer($texte, [], 'piece-4.pdf');
        self::assertFalse($mauvaiseDate['valide']);
        self::assertStringContainsString('date', (string) $mauvaiseDate['raison']);

        // 5. IA et lecture indépendante concordent : la pièce se valide seule.
        $iaConcordante = new ClientIaReelfix(new ReponseIa('Facture', self::EMETTEUR_APPRIS, null,
            '2026-09-18', 120.0, [], 0.95, 'simule'));
        $concordante = $this->classeur($iaConcordante, $apprentissage)->proposer($texte, [], 'piece-4.pdf');
        self::assertSame(1, $iaConcordante->appels);
        self::assertTrue($concordante['valide']);
        self::assertSame(self::EMETTEUR_APPRIS, $concordante['emetteur']);
        self::assertSame('2026-09-18', $concordante['date']);
        self::assertSame(120.0, $concordante['montant']);
    }

    public function testUneIaDisponibleEstConsulteeMemeLorsquUneHabitudeExiste(): void
    {
        $habitudes = new Habitudes($this->pdo);
        foreach (['doc-1', 'doc-2', 'doc-3'] as $ref) {
            $habitudes->retenirChoix(self::EMETTEUR_APPRIS, Habitudes::CHAMP_TYPE, 'Facture', $ref);
        }
        $texte = self::EMETTEUR_APPRIS . "\nDate de la facture : 05.01.2026\nTotal TTC CHF 120.00\n";
        $ia = new ClientIaReelfix(new ReponseIa('Facture', self::EMETTEUR_APPRIS, null,
            '2026-01-05', 120.0, [], 0.95, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'piece-4.pdf');

        self::assertSame(1, $ia->appels, 'l’IA est consultée même quand l’habitude connaît le type');
        self::assertSame('habitude', $r['source']);
        self::assertTrue($r['valide']);
    }

    private function classeur(ClientIa $ia, ?Apprentissage $apprentissage = null): ClasseurGed
    {
        return new ClasseurGed($this->config, $this->pdo, $ia, new Habitudes($this->pdo), $apprentissage);
    }
}

/** Client IA déterministe qui compte ses appels. */
final class ClientIaReelfix implements ClientIa
{
    public int $appels = 0;

    public function __construct(private readonly ReponseIa $reponse)
    {
    }

    public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
    {
        $this->appels++;

        return $this->reponse;
    }

    public function aExpire(): bool
    {
        return false;
    }

    public function disponible(): bool
    {
        return true;
    }

    public function modele(): string
    {
        return 'simule-reelfix';
    }
}
