<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientIa;
use Ged\Classement\ReponseIa;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Emetteurs;
use Ged\Socle\Registre;
use Ged\Ui\ATraiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Porte « classement fiable » de la recette 0.7.0-rc2 : l'émetteur vient d'un en-tête, jamais d'une
 * phrase du corps ; une règle ne dépasse jamais l'IA quand elles divergent ; la date d'un relevé est la
 * fin de période ; le montant d'une facture est le total TTC ; un type hors nomenclature n'est pas
 * inventé. Corpus synthétique uniquement.
 */
final class ClassementFiableTest extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    /** @return array<string, array{string}> */
    public static function phrasesSansRaisonSociale(): array
    {
        return [
            'phrase de service client' => ["Bonjour,\nContactez notre service client via le formulaire de contact.\nCordialement,\n"],
            'fragment du corps avec SA' => ["Madame, Monsieur,\nSuite à la consultation de SA, nous vous informons de notre décision.\n"],
            'phrase de corps après un faux en-tête' => [
                "FACTURE N° 12\nDate : 05.01.2026\nContactez notre service client via le formulaire de contact.\n",
            ],
            'phrase de corps loin sous l’en-tête' => [
                implode("\n", array_fill(0, 24, 'Ligne de corps sans raison sociale.'))
                . "\nNous vous prions de bien vouloir prendre connaissance de la décision rendue par SA.\n",
            ],
        ];
    }

    #[DataProvider('phrasesSansRaisonSociale')]
    public function testUnePhraseDuCorpsNEstJamaisUnEmetteur(string $texte): void
    {
        self::assertNull(Regles::lireEmetteur($texte), 'un émetteur vide vaut mieux qu’un émetteur faux');
    }

    public function testLaRaisonSocialeSeLitDansLaZoneHaute(): void
    {
        $texte = "PAPETERIE FICTIVE SA\nRue du Marché 12\n2300 La Chaux-de-Fonds\nFACTURE N° F-1\n"
            . "Contactez notre service client via le formulaire de contact.\n";

        self::assertSame('PAPETERIE FICTIVE SA', Regles::lireEmetteur($texte));
    }

    public function testUnReleveBancaireNEstJamaisUnDecompte(): void
    {
        $texte = "BANQUE FICTIVE DU LAC SA\nRELEVÉ DE COMPTE\nPériode du 01.01.2022 au 17.01.2025\n"
            . "Décompte des frais : CHF 12.00\nDate d'émission : 17.01.2025\n";
        $ia = new IaFiableFigee(new ReponseIa('Relevé', 'Banque Fictive du Lac SA', null, '2025-01-17', null, [], 0.95, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'releve.pdf');

        self::assertSame('Relevé', $r['type'], 'le titre de la pièce prime sur un mot du corps');
        self::assertSame('2025-01-17', $r['date'], 'la date d’un relevé est la fin de période');
    }

    public function testLesConditionsGeneralesNeSontPasUneDecision(): void
    {
        $texte = "PAPETERIE FICTIVE SA\nCONDITIONS GÉNÉRALES DE VENTE\nDate : 05.01.2026\n"
            . "Toute décision relative à un litige appartient au tribunal du siège.\n";
        $ia = new IaFiableFigee(new ReponseIa('Contrat', 'Papeterie Fictive SA', null, '2026-01-05', null, [], 0.95, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'cgv.pdf');

        self::assertSame('Contrat', $r['type']);
        self::assertNotSame('Décision', $r['type']);
    }

    public function testUnCourrierDAvocatNEstPasUnContrat(): void
    {
        $texte = "ÉTUDE D'AVOCATS MODELE\nMe Camille Fictive\nLausanne, le 01.02.2026\n"
            . "Concerne : demande de renseignements\nNous revenons vers vous au sujet de votre contrat "
            . "et de la décision rendue.\n";
        $ia = new IaFiableFigee(new ReponseIa('Courrier', null, null, '2026-02-01', null, [], 0.95, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'avocat.pdf');

        self::assertSame('Courrier', $r['type']);
    }

    public function testUneFactureDeMagasinResteUneFactureMalgreUnRecuCiteDansLeCorps(): void
    {
        $texte = "BRICOLAGE MODERNE SA\nFACTURE N° B-2026-77\nDate : 07.03.2026\n"
            . "Total TTC CHF 249.90\nReçu de paiement : carte\nDécompte de la remise fidélité : CHF 10.00\n";
        $ia = new IaFiableFigee(new ReponseIa('Facture', 'Bricolage Moderne SA', null, '2026-03-07', null, [], 0.97, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'bricolage.pdf');

        self::assertSame('Facture', $r['type']);
        self::assertSame(249.9, $r['montant']);
    }

    public function testUnJugementResteUneDecision(): void
    {
        $texte = "TRIBUNAL FICTIF DE MODELEVILLE\nJUGEMENT DU 01.02.2026\n"
            . "Les parties ont présenté leurs conclusions. Le contrat invoqué est versé au dossier.\n";
        $ia = new IaFiableFigee(new ReponseIa('Décision', null, null, '2026-02-01', null, [], 0.97, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'jugement.pdf');

        self::assertSame('Décision', $r['type']);
    }

    public function testUneRegleDivergenteNAJamaisUnScoreSuperieurALIa(): void
    {
        $texte = "PAPETERIE FICTIVE SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\nTotal TTC CHF 108.10\n";
        $ia = new IaFiableFigee(new ReponseIa('Contrat', 'Papeterie Fictive SA', null, '2026-01-05', null, [], 0.88, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'facture.pdf');

        self::assertFalse($r['valide']);
        self::assertSame('Facture', $r['type'], 'la règle reste visible pour le contrôleur');
        self::assertLessThanOrEqual(0.88, (float) $r['confiance'], 'une règle divergente ne note pas au-dessus de l’IA');
        self::assertStringContainsString('divergent', (string) $r['raison']);
    }

    public function testLaDateDUnReleveEstLaFinDePeriode(): void
    {
        $texte = "RELEVÉ DE COMPTE\nPériode du 01.01.2022 au 17.01.2025\nDate d'émission : 18.01.2025\n";

        self::assertSame('2025-01-17', Regles::dateDocument($texte, 'Relevé'));
        self::assertSame('2025-01-17', Regles::dateDocument("RELEVÉ DE COMPTE\nPériode : 01.01.2022 - 17.01.2025\n", 'Relevé'));
    }

    public function testLaDateDUneFactureEstLaDateDEmissionPasLaPremiereDateDuTexte(): void
    {
        $texte = "Date de naissance : 14.09.1976\nPériode de prestation : 01.01.2024 au 31.12.2024\n"
            . "FACTURE N° F-2026-0914\nDate d'émission : 14.09.2026\n";

        self::assertSame('2026-09-14', Regles::dateDocument($texte, 'Facture'));
    }

    public function testLeMontantDUneFactureEstLeTotalTtc(): void
    {
        $texte = "Sous-total CHF 100.00\nTVA 8.1% CHF 8.10\nTotal TTC CHF 108.10\n";

        self::assertSame(108.1, Regles::montantTotalTtc($texte));
    }

    public function testLeClasseurRendLeTotalTtcQuandLeMoteurNAPasDeMontant(): void
    {
        $texte = "PAPETERIE FICTIVE SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\n"
            . "Sous-total CHF 100.00\nTotal TTC CHF 108.10\n";
        $ia = new IaFiableFigee(new ReponseIa('Facture', 'Papeterie Fictive SA', null, '2026-01-05', null, [], 0.95, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'facture.pdf');

        self::assertSame(108.1, $r['montant']);
    }

    public function testUnTypeAbsentDeLaNomenclatureNEstPasInvente(): void
    {
        $dossier = sys_get_temp_dir() . '/gedv2-nom-' . bin2hex(random_bytes(4));
        mkdir($dossier . '/.ged', 0775, true);
        file_put_contents($dossier . '/.ged/nomenclature.json', json_encode(['types' => [
            ['id' => 1, 'nom' => 'Facture', 'actif' => true],
            ['id' => 2, 'nom' => 'Correspondance', 'actif' => true],
        ], 'champs' => []], JSON_THROW_ON_ERROR));
        $avant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $dossier);
        Registre::oublier();
        try {
            $config = new Config(dirname(__DIR__, 3));
            $ia = new IaFiableFigee(new ReponseIa('Relevé', 'Banque Fictive du Lac SA', null, '2025-01-17', null, [], 0.95, 'simule'));
            $r = (new \Ged\Classement\ClasseurGed($config, $this->pdo, $ia))->proposer(
                "BANQUE FICTIVE DU LAC SA\nRELEVÉ DE COMPTE\nDate : 17.01.2025\n", [], 'releve.pdf',
            );

            self::assertSame('Relevé', $r['type'], 'un type absent est CONSERVÉ, jamais rabattu vers « Autre » ou « Correspondance »');
            self::assertFalse($r['valide'], 'un type absent n’est pas validé seul tant qu’il n’est pas posé');
            self::assertStringContainsString('nomenclature', (string) $r['raison']);
            self::assertStringContainsString('à ajouter', (string) $r['raison'], 'le rapport peut proposer le type manquant');
            self::assertStringContainsString('Relevé', (string) $r['raison'], 'le type manquant est nommé pour le rapport');
        } finally {
            $avant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $avant);
            Registre::oublier();
        }
    }

    public function testLaValidationHumaineAlimenteLeReferentielEmetteurs(): void
    {
        \Ged\Socle\Schema::installer($this->pdo);
        $suffixe = bin2hex(random_bytes(4));
        $source = sys_get_temp_dir() . '/gedv2-emetteur-' . $suffixe . '.pdf';
        file_put_contents($source, '%PDF-1.4 facture synthétique');
        $depot = new DepotFichiers($this->config);
        $id = $depot->deposer($source, [
            'titre' => 'Facture PS-' . $suffixe, 'type' => 'Facture', 'emetteur' => 'Papeterie Fictive SA',
            'date' => '2026-01-05', 'statut' => 'a_controler',
        ]);

        // Le geste humain corrige la forme juridique : le référentiel apprend le nom canonique + variante.
        (new ATraiter($this->config, $this->pdo, $depot))->valider($id, [
            'titre' => 'Facture PS-' . $suffixe, 'type' => 'Facture', 'emetteur' => 'PAPETERIE FICTIVE AG',
            'date' => '2026-01-05', 'montant' => 12.5, 'etiquettes' => [],
        ], 'test');

        $entrees = (new Emetteurs($this->config))->lister(false);
        self::assertCount(1, $entrees, 'AG et SA ne créent pas deux émetteurs');
        self::assertSame('PAPETERIE FICTIVE SA', $entrees[0]['nom'], 'le nom est normalisé');
        self::assertContains('PAPETERIE FICTIVE AG', $entrees[0]['variantes'], 'la variante lue est conservée');
    }
}

/** Client IA figé : aucune requête réseau. */
final class IaFiableFigee implements ClientIa
{
    public function __construct(private readonly ReponseIa $reponse)
    {
    }

    public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
    {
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
        return 'simule-fiable';
    }
}
