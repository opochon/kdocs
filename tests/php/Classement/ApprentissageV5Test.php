<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Apprentissage;
use Ged\Classement\Habitudes;
use PHPUnit\Framework\TestCase;

/**
 * Oracles v5 de l'apprentissage : les types du modèle sont rapprochés de la nomenclature sans être
 * sensibles aux accents, et la confiance rendue croît avec le nombre de validations humaines.
 */
final class ApprentissageV5Test extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testUnTypeSansAccentDuModeleEstRapprocheDeLaNomenclature(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        foreach ([
            'releve de compte iban solde operations periode bancaire',
            'releve de compte iban solde operations bancaire',
        ] as $texte) {
            $apprentissage->enregistrer($texte, 'Releve');
        }
        $apprentissage->enregistrer('facture total tva montant echeance fournisseur', 'Facture');

        $r = $apprentissage->classer(
            'releve de compte iban solde operations periode',
            ['Relevé', 'Facture'],
        );

        self::assertNotNull($r);
        self::assertSame('Relevé', $r['type'], 'le modèle non accentué doit rendre le type de la nomenclature');
    }

    public function testLaConfianceCroissanceAvecLesValidations(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $apprentissage->enregistrer('releve de compte iban solde operations periode bancaire', 'Releve');
        $apprentissage->enregistrer('facture total tva montant echeance fournisseur', 'Facture');
        $avant = $apprentissage->classer('releve de compte iban solde operations', ['Relevé', 'Facture']);
        self::assertNotNull($avant);

        $apprentissage->enregistrer('releve de compte iban solde operations periode compte', 'Releve');
        $apprentissage->enregistrer('releve de compte iban solde operations bancaire compte', 'Releve');
        $apres = $apprentissage->classer('releve de compte iban solde operations', ['Relevé', 'Facture']);

        self::assertNotNull($apres);
        self::assertGreaterThan((int) $avant['documents'], (int) $apres['documents']);
        self::assertGreaterThanOrEqual((float) $avant['score'], (float) $apres['score'],
            'plus d’exemples ne doivent pas affaiblir la confiance du même type');
    }

    public function testLeClassifieurApprendAussiLEmetteur(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $apprentissage->enregistrerChamp(Apprentissage::CHAMP_EMETTEUR,
            'credit regional fictif releve de compte iban solde', 'Credit Regional Fictif');
        $apprentissage->enregistrerChamp(Apprentissage::CHAMP_EMETTEUR,
            'credit regional fictif attestation fiscale', 'Credit Regional Fictif');
        $apprentissage->enregistrerChamp(Apprentissage::CHAMP_EMETTEUR,
            'garage fictif facture entretien vehicule', 'Garage Fictif');

        $r = $apprentissage->classerChamp(Apprentissage::CHAMP_EMETTEUR,
            'credit regional fictif releve de compte iban', ['credit regional fictif', 'garage fictif']);

        self::assertNotNull($r);
        self::assertSame('Credit Regional Fictif', $r['valeur']);
    }

    public function testLeClassifieurApprendLeDossierEtLesEtiquettes(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        foreach (['dossier bancaire releve compte', 'dossier bancaire attestation compte'] as $texte) {
            $apprentissage->enregistrerChamp(Apprentissage::CHAMP_DOSSIER, $texte, '2026/Releve/Banque');
        }
        $apprentissage->enregistrerChamp(Apprentissage::CHAMP_DOSSIER, 'dossier fiscal avis impot', '2026/Impots');
        $dossier = $apprentissage->classerChamp(Apprentissage::CHAMP_DOSSIER, 'dossier bancaire releve compte');
        self::assertNotNull($dossier);
        self::assertSame('2026/Releve/Banque', $dossier['valeur']);

        $apprentissage->enregistrerChamp(Apprentissage::CHAMP_ETIQUETTES, 'facture energie electricite', 'energie');
        $apprentissage->enregistrerChamp(Apprentissage::CHAMP_ETIQUETTES, 'facture energie electricite', 'energie');
        $apprentissage->enregistrerChamp(Apprentissage::CHAMP_ETIQUETTES, 'facture garage vehicule', 'vehicule');
        $etiquette = $apprentissage->classerChamp(Apprentissage::CHAMP_ETIQUETTES, 'facture energie electricite');
        self::assertNotNull($etiquette);
        self::assertSame('energie', $etiquette['valeur']);
    }

    public function testLAnnuaireDesEmetteursVientDesValidationsHumaines(): void
    {
        $habitudes = new Habitudes($this->pdo);
        $habitudes->retenirChoix('Credit Regional Fictif Sàrl', Habitudes::CHAMP_TYPE, 'Relevé', 'piece-1');

        $connus = $habitudes->emetteursConnus();

        self::assertContains('credit regional fictif sarl', $connus);
    }
}
