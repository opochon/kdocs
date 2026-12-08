<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientIaNul;
use Ged\Classement\EnteteDocument;
use Ged\Classement\Regles;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de la lecture structurée extraite de `Regles` (gelé) : type de titre, émetteur
 * d'organisation ou de courriel, date qualifiée, et preuve qui autorise — seulement si
 * l'installation l'active — un rangement seul hors IA.
 *
 * Les textes sont synthétiques : aucune donnée réelle, aucun nom de client.
 */
final class EnteteDocumentTest extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
        putenv('CLASSEMENT_PREUVE_STRUCTUREE');
    }

    protected function tearDown(): void
    {
        putenv('CLASSEMENT_PREUVE_STRUCTUREE');
        $this->tearDownClassement();
    }

    public function testLeTypeVientDuTitreEtJamaisDUnePhraseDuCorps(): void
    {
        $entete = new EnteteDocument();

        self::assertSame('Contrat', $entete->lire("CONDITIONS GÉNÉRALES DE VENTE\nDroit de rétractation\n")['type']);
        self::assertSame('Attestation', $entete->lire("ATTESTATION DE TRAVAIL\nDate : 06.07.2025\n")['type']);
        self::assertSame('Relevé', $entete->lire("BANQUE FICTIVE SA\nRELEVÉ DE COMPTE\nDate d'arrêté : 31.01.2026\n")['type']);
        self::assertSame('Police d’assurance', $entete->lire("ASSURANCES DU RIVAGE SA\nPOLICE D'ASSURANCE AUTOMOBILE\nDate : 04.02.2026\n")['type']);

        // Une phrase du corps ne nomme pas le document : la pièce reste sans type fort, même si elle
        // parle d'une attestation ou d'un contrat de maintenance.
        self::assertNull($entete->lire("FONDATION HORIZON\nDEMANDE DE DOCUMENTS\nVeuillez joindre votre attestation annuelle.\n")['type']);
        self::assertNull($entete->lire("ATELIER TECHNIQUE SA\nNOTICE TECHNIQUE\nConcernant le contrat de maintenance\n")['type']);
    }

    public function testLeTypeRepliParNomDeFichierResteUneSuggestion(): void
    {
        $entete = new EnteteDocument();

        $decision = $entete->type("Extrait sans en-tête du jugement.", 'Décision_MPUC_extrait.pdf');
        self::assertSame('Décision', $decision['type']);
        self::assertLessThan(0.9, $decision['confiance'], 'un nom de fichier seul ne vaut pas une preuve');
    }

    public function testLEmetteurVientDUneLigneDOrganisationOuDUneEnteteDeCourriel(): void
    {
        $entete = new EnteteDocument();

        self::assertSame('Banque Fictive SA', $entete->lire("BANQUE FICTIVE SA\nRELEVÉ DE COMPTE\n")['emetteur']);
        self::assertSame('Assurances du Rivage SA', $entete->lire("ASSURANCES DU RIVAGE SA\nPOLICE D'ASSURANCE\n")['emetteur']);
        self::assertSame('Atelier Fictif', $entete->lire("**Courriel** — De : noreply@atelier-fictif.ch — À : test@exemple.test\nObjet : confirmation\n")['emetteur']);
    }

    public function testLEmetteurNePrendJamaisUneFormuleDePolitesseUnFragmentOcrOuUnDestinataire(): void
    {
        $entete = new EnteteDocument();

        self::assertNull($entete->lire("Bien cordialement,\nLe service\n")['emetteur']);
        self::assertNull($entete->lire("re al ces papers SA\nCOMMUNICATION\n")['emetteur']);
        self::assertNull($entete->lire("Imm. N° 18\nMadame et Monsieur\nCOMMUNE DE MODELEVILLE\nObjet : information\n")['emetteur']);
        self::assertSame('Atelier Fictif SA', $entete->lire("Entre Karbonic Fictif Sàrl et Atelier Fictif SA\n", '', 'Karbonic Fictif Sàrl')['emetteur']);
    }

    public function testLaDateVientDUneQualificationEtJamaisDUneDateDeNaissance(): void
    {
        $entete = new EnteteDocument();

        self::assertSame('2026-01-31', $entete->lire("RELEVÉ DE COMPTE\nDate d'arrêté : 31 janvier 2026\n")['date']);
        self::assertSame('2025-01-17', $entete->lire("RELEVÉ DE COMPTE\n(Date comptable du 01.01.2022 au 17.01.2025)\n")['date']);
        self::assertSame('2026-09-18', $entete->lire("**Courriel** — De : x@exemple.test Date : 2026-09-18T14:11:48Z\n")['date']);
        self::assertSame('2025-03-07', $entete->lire("FACTURE\nDate facture :\n07.03.2025\n")['date']);
        self::assertSame('2025-07-31', $entete->lire("RELEVÉ DE COMPTE\n31 juillet 2025\n")['date']);
        self::assertNull($entete->lire("CONTRAT\nDate de naissance : 05.10.1976\n")['date']);
    }

    public function testLaPreuveExigeTypeEmetteurDateEtUnMarqueurStructurel(): void
    {
        $entete = new EnteteDocument();
        $releve = "BANQUE FICTIVE SA\nRELEVÉ DE COMPTES\nDate d'arrêté : 31 janvier 2026\nIBAN CH00 0000 0000 0000 0000 0\n";
        $lecture = $entete->lire($releve, 'releve.pdf');
        self::assertTrue($entete->preuve($lecture, $releve));

        $sansDate = "BANQUE FICTIVE SA\nRELEVÉ DE COMPTES\nIBAN CH00 0000 0000 0000 0000 0\n";
        self::assertFalse($entete->preuve($entete->lire($sansDate, 'releve.pdf'), $sansDate));

        $sansStructure = "BANQUE FICTIVE SA\nLETTRE\nDate : 31.01.2026\n";
        self::assertFalse($entete->preuve($entete->lire($sansStructure, 'lettre.pdf'), $sansStructure));
    }

    public function testLaPreuveStructureeNestActiveQueSurDemande(): void
    {
        $texte = "BANQUE FICTIVE SA\nRELEVÉ DE COMPTES\nDate d'arrêté : 31 janvier 2026\n"
            . "IBAN CH00 0000 0000 0000 0000 0\nSolde au 31.01.2026 : CHF 1'000.00\n";

        $sansActivation = $this->classeur(new ClientIaNul())->proposer($texte, [], 'releve.pdf');
        self::assertFalse($sansActivation['valide'], 'sans activation, le comportement V2-03 ne change pas');

        putenv('CLASSEMENT_PREUVE_STRUCTUREE=1');
        $avecActivation = $this->classeur(new ClientIaNul())->proposer($texte, [], 'releve.pdf');
        self::assertTrue($avecActivation['valide'], 'la preuve structurée autorise le rangement seul');
        self::assertSame('preuve', $avecActivation['source']);
        self::assertSame('Relevé', $avecActivation['type']);
        self::assertSame('2026-01-31', $avecActivation['date']);
        self::assertNotNull($avecActivation['emetteur']);
        self::assertTrue(Regles::memeType($avecActivation['type'], 'Relevé'));
    }
}
