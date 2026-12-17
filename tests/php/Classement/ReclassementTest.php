<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Reclassement;
use Ged\Socle\Fichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracles du reclassement d'une instance réelle : on ne remplace un titre lisible par rien, on
 * n'efface jamais un émetteur crédible, un type absent de la nomenclature est PROPOSÉ (jamais rabattu
 * vers « Autre »), et un émetteur lu dans une autre pièce du même fichier source peut servir au lot.
 *
 * Aucune donnée réelle : les noms sont fictifs.
 */
final class ReclassementTest extends TestCase
{
    public function testUnTitreLisibleNEstJamaisRemplaceParUnGenerique(): void
    {
        self::assertSame(
            'Confirmation de commande et CGV Modeleville',
            Reclassement::titreRetenu('Confirmation de commande et CGV Modeleville', 'Contrat 2016-04-27', '117.pdf'),
        );
    }

    public function testUneLigneDeConditionsDePaiementNEstPasUnTitreLisible(): void
    {
        foreach (['Payable à 30 jours. IBAN CH00…', 'Payable à 30 jours', 'Paiement sous 10 jours, IBAN CH93 0076 2011 6238 5295 7'] as $titre) {
            self::assertFalse(\Ged\Classement\Regles::titreExistantUtilisable($titre, 'facture.pdf'), $titre);
            self::assertSame('Facture 2026-118', Reclassement::titreRetenu($titre, 'Facture 2026-118', 'facture.pdf'), $titre);
        }
        // Un vrai titre de facture reste protégé.
        self::assertSame('Facture Waelti mars', Reclassement::titreRetenu('Facture Waelti mars', 'Facture 2026-118', 'facture.pdf'));
    }

    public function testUnTitreNumeriqueEstRemplaceParLeTitreLu(): void
    {
        self::assertSame('Contrat de bail Modeleville', Reclassement::titreRetenu('005', 'Contrat de bail Modeleville', '005.pdf'));
    }

    public function testUneReferenceSeuleEstRemplaceeParLeTitreLu(): void
    {
        self::assertSame('Facture F-2026-87', Reclassement::titreRetenu('NET-2026-0087', 'Facture F-2026-87', 'a.pdf'));
    }

    public function testUnNomDeFichierBrutEstRemplaceParLeTitreLu(): void
    {
        self::assertSame('Relevé de compte 2026', Reclassement::titreRetenu('003', 'Relevé de compte 2026', '003.pdf'));
    }

    public function testUnTitreReduitAuTypeEstRemplaceParLeTitreLu(): void
    {
        self::assertSame(
            'Confirmation de commande Bricodépôt 2026-09-18',
            Reclassement::titreRetenu('Courrier', 'Confirmation de commande Bricodépôt 2026-09-18', 'Courrier.pdf'),
        );
    }

    public function testUnTitreGeneriqueExistantPeutEtreAmeliore(): void
    {
        self::assertSame('Relevé de compte 2026', Reclassement::titreRetenu('Autre 2022-03-04', 'Relevé de compte 2026', 'a.pdf'));
    }

    public function testUnTitreGeneriqueNEstPasRemplaceParUnAutreGenerique(): void
    {
        self::assertSame('Autre 2022-03-04', Reclassement::titreRetenu('Autre 2022-03-04', 'Courrier 2022-03-04', 'a.pdf'));
    }

    /** Un nom de fichier LISIBLE est un vrai titre : le remplacer par un repli générique le dégrade. */
    public function testUnNomDeFichierLisibleEstUnVraiTitre(): void
    {
        self::assertSame(
            'Confirmation de commande et CGV Modeleville',
            Reclassement::titreRetenu(
                'Confirmation de commande et CGV Modeleville',
                'Contrat 2016-04-27',
                'Confirmation de commande et CGV Modeleville.pdf',
            ),
        );
    }

    public function testUnEmetteurCredibleNEstJamaisEfface(): void
    {
        self::assertSame('Bricolux Modèle Sàrl', Reclassement::emetteurRetenu('Bricolux Modèle Sàrl', null));
    }

    public function testUnePhraseExistantePeutEtreEffacee(): void
    {
        self::assertNull(Reclassement::emetteurRetenu('Contactez notre service client via le formulaire', null));
    }

    public function testUnEmetteurProposeRemplitUnChampVide(): void
    {
        self::assertSame('Banque du Lac Fictif SA', Reclassement::emetteurRetenu(null, 'Banque du Lac Fictif SA'));
    }

    public function testEmetteurDeLotChoisitLePlusFrequent(): void
    {
        self::assertSame('Banque du Lac Fictif SA', Reclassement::emetteurDeLot([
            'Tribunal Fictif de Modeleville',
            'Banque du Lac Fictif SA',
            'Banque du Lac Fictif SA',
        ]));
    }

    public function testUnTypeAbsentEstProposeEtNEstPasRabattu(): void
    {
        self::assertSame(
            ['Relevé', 'Décompte', 'Courrier'],
            Reclassement::typesAAjouter(['Facture', 'Relevé', 'Décompte', 'Courrier', 'Autre'], ['Facture', 'Note de crédit', 'Autre']),
        );
    }

    public function testUnTypePresentSousUneAutreCasseNEstPasPropose(): void
    {
        self::assertSame([], Reclassement::typesAAjouter(['relevé'], ['Relevé', 'Facture']));
    }

    /**
     * La mesure « Emetteur_a_identifier » porte sur TOUTES les pièces, y compris celles dont les
     * métadonnées ne changent pas : un document sans émetteur reste rangé sous le dossier neutre même
     * si son titre, son type et sa date sont déjà bons. La passe précédente ne comptait que les pièces
     * modifiées et sous-estimait donc le taux.
     */
    public function testUnDocumentSansEmetteurResteSousEmetteurAIdentifier(): void
    {
        $meta = ['titre' => 'Facture F-1', 'type' => 'Facture', 'emetteur' => null, 'date' => '2026-01-05'];

        self::assertSame(
            '2026/Facture/Emetteur_a_identifier/facture.pdf',
            Reclassement::cheminPrevu($meta, '2026/Facture/facture.pdf'),
        );
        self::assertTrue(Reclassement::sousEmetteurAIdentifier('2026/Facture/Emetteur_a_identifier/facture.pdf'));
        self::assertFalse(Reclassement::sousEmetteurAIdentifier('2026/Facture/Bricolux_Modele_SA/facture.pdf'));
    }

    public function testCheminPrevuGardeUnEmetteurCredible(): void
    {
        $chemin = Reclassement::cheminPrevu(
            ['titre' => 'Facture F-1', 'type' => 'Facture', 'emetteur' => 'Bricolux Modèle Sàrl', 'date' => '2026-01-05'],
            '2026/Facture/facture.pdf',
        );

        self::assertStringContainsString('/Bricolux', $chemin);
        self::assertStringNotContainsString('Emetteur_a_identifier', $chemin);
    }

    /**
     * Un émetteur crédible SANS forme juridique nomme son dossier, comme dans le dépôt : le dry-run
     * doit annoncer le même chemin que l'application (Banque Exemple, Bricolux, Mégamart).
     */
    public function testCheminPrevuSuitUnEmetteurCredibleSansFormeJuridique(): void
    {
        foreach (['BANQUE EXEMPLE', 'BRICOLUX', 'Mégamart'] as $emetteur) {
            $chemin = Reclassement::cheminPrevu(
                ['titre' => 'Pièce', 'type' => 'Facture', 'emetteur' => $emetteur, 'date' => '2026-01-05'],
                '2026/Facture/facture.pdf',
            );
            self::assertStringNotContainsString('Emetteur_a_identifier', $chemin, $emetteur);
            self::assertStringContainsString(Fichiers::assainirSegment($emetteur), $chemin, $emetteur);
        }
    }

    /**
     * Constat 14:20 : un .docx sans type était rangé sous « Courrier » et l'année 2022 était inventée.
     * Sans type, le chemin passe par « A classer » ; sans date lue, par « Sans_date ». Jamais un type
     * ou une année par défaut.
     */
    public function testUnDocumentSansTypeNiDateNePrendNiDossierDeTypeNiAnneeParDefaut(): void
    {
        self::assertSame(
            'Sans_date/A classer/Emetteur_a_identifier/acte.docx',
            Reclassement::cheminPrevu(
                ['titre' => 'Acte', 'type' => null, 'emetteur' => null, 'date' => null],
                '2022/Courrier/acte.docx',
            ),
        );
        self::assertSame(
            '2025/A classer/Emetteur_a_identifier/acte.docx',
            Reclassement::cheminPrevu(
                ['titre' => 'Acte', 'type' => null, 'emetteur' => null, 'date' => '2025-06-01'],
                '2022/Courrier/acte.docx',
            ),
            'l’année vient de la date lue, jamais d’un défaut',
        );
    }

    public function testCheminPrevuNEcritPasUnDossierDepuisUnePhrase(): void
    {
        self::assertSame(
            'Sans_date/Facture/Emetteur_a_identifier/facture.pdf',
            Reclassement::cheminPrevu(
                ['titre' => 'Facture F-1', 'type' => 'Facture', 'emetteur' => 'Contactez notre service client via le formulaire', 'date' => null],
                '2026/Facture/facture.pdf',
            ),
        );
    }

    /**
     * Une proposition qui est une phrase (pied de page, consigne, politesse) ne s'écrit jamais :
     * l'émetteur reste vide et la pièce attend sous `Emetteur_a_identifier`.
     */
    public function testUnePhraseNEstJamaisEcriteCommeEmetteur(): void
    {
        self::assertNull(Reclassement::emetteurRetenu('', 'Bien cordialement'));
        self::assertNull(Reclassement::emetteurRetenu(
            '',
            'Contactez notre service client via le formulaire disponible sur cette page.',
        ));
        // Une NATURE de pièce n'est pas un émetteur : « CONTRAT D'ASSURANCE » était posé comme
        // émetteur sur une notice (14 émetteurs inventés mesurés le 09.12).
        self::assertNull(Reclassement::emetteurRetenu('', "CONTRAT D'ASSURANCE"));
        self::assertNull(Reclassement::emetteurRetenu('', "NOTICE D'INFORMATION"));
        // Une vraie organisation garde sa place, forme juridique comprise.
        self::assertSame('Assurances du Rivage SA', Reclassement::emetteurRetenu('', 'Assurances du Rivage SA'));
    }

    public function testUnePhraseExistanteEstRemplaceeParUnEmetteurCredible(): void
    {
        self::assertSame(
            'Bricolux Modèle Sàrl',
            Reclassement::emetteurRetenu('Bien cordialement', 'Bricolux Modèle Sàrl'),
        );
    }

    /**
     * Un montant lu à l'ingestion ne disparaît pas parce qu'une passe de reclassement n'en a pas
     * retrouvé : la passe du 09.12 avait mis 74 montants à NULL avant cette garde.
     */
    public function testUnMontantExistantNEstJamaisEffaceParUnePropositionVide(): void
    {
        self::assertSame(372.0, Reclassement::montantRetenu(372.0, null));
        self::assertSame(372.0, Reclassement::montantRetenu(null, 372.0));
        self::assertSame(699.0, Reclassement::montantRetenu(372.0, 699.0), 'une proposition réelle remplace');
        self::assertNull(Reclassement::montantRetenu(null, null));
    }
}
