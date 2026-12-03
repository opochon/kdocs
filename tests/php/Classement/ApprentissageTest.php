<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Apprentissage;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Habitudes;
use PHPUnit\Framework\TestCase;

/**
 * Point 5 : chaque validation humaine nourrit l'apprentissage. Trois validations concordantes pour un
 * émetteur classent la quatrième sans IA ; une correction contraire casse la confiance. Le classifieur
 * de texte se réentraîne depuis les `.meta.json` du fonds.
 */
final class ApprentissageTest extends TestCase
{
    use SupportClassement;

    private const EMETTEUR = 'Atelier des Sapins Fictif SA';

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testTroisValidationsDuMemeEmetteurClassentLaQuatriemeSansIa(): void
    {
        $h = new Habitudes($this->pdo);
        foreach (['doc-1', 'doc-2', 'doc-3'] as $ref) {
            $h->retenirChoix(self::EMETTEUR, Habitudes::CHAMP_TYPE, 'Facture', $ref);
        }

        $texte = self::EMETTEUR . "\nRue du Marche 12\n2300 La Chaux-de-Fonds\nDate : 05.01.2026\n"
            . "Objet : votre livraison de décembre\nTotal 120.00\n";
        $r = $this->classeur(new ClientIaNul())->proposer($texte, [], 'piece-4.pdf');

        self::assertSame('Facture', $r['type']);
        self::assertSame('habitude', $r['source']);
        self::assertTrue($r['valide'], 'la quatrième pièce suit seule, sans aucun appel IA');
        self::assertStringContainsString('appris de 3 validations', (string) $r['preuve']);
    }

    public function testUneCorrectionContraireFaitBaisserLaConfiance(): void
    {
        $h = new Habitudes($this->pdo);
        foreach (['doc-1', 'doc-2', 'doc-3'] as $ref) {
            $h->retenirChoix(self::EMETTEUR, Habitudes::CHAMP_TYPE, 'Facture', $ref);
        }
        self::assertNotNull($h->habitude(self::EMETTEUR));

        $h->retenirChoix(self::EMETTEUR, Habitudes::CHAMP_TYPE, 'Contrat', 'doc-4');

        self::assertNull($h->habitude(self::EMETTEUR), 'le choix contraire le plus récent casse la série');
        $r = $this->classeur(new ClientIaNul())->proposer(
            self::EMETTEUR . "\nDate : 05.01.2026\nObjet : prestation annuelle\n", [], 'piece-5.pdf');
        self::assertNotSame('habitude', $r['source']);
    }

    public function testLeClassifieurDeTexteClasseAvantLIa(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        foreach ([
            'Facture electricite atelier sapins consommation annuelle montant total',
            'Facture electricite atelier sapins acompte consommation montant',
            'Facture electricite atelier sapins decompte annuel consommation',
        ] as $i => $texte) {
            $apprentissage->enregistrer($texte, 'Facture');
        }
        foreach ([
            'Contrat prestation atelier sapins clause horaire convention signature',
            'Contrat prestation atelier sapins avenant clause convention',
            'Contrat prestation atelier sapins renouvellement convention signature',
        ] as $texte) {
            $apprentissage->enregistrer($texte, 'Contrat');
        }

        $classeur = $this->classeur(new ClientIaNul(), $apprentissage);
        $r = $classeur->proposer(self::EMETTEUR . "\nDate : 05.01.2026\n"
            . "Facture electricite atelier sapins consommation annuelle montant total\n", [], 'facture-4.pdf');

        self::assertSame('Facture', $r['type']);
        self::assertSame('apprentissage', $r['source'], 'le texte appris passe avant une IA absente');
        self::assertStringContainsString('appris de', (string) $r['preuve']);
    }

    public function testLeModeleSeReconstruitDepuisLesMetaJsonDuFonds(): void
    {
        $racine = (string) getenv('STORAGE_ROOT');
        foreach ([
            ['Facture', 'Facture electricite atelier sapins consommation annuelle montant total'],
            ['Facture', 'Facture electricite atelier sapins acompte consommation montant'],
            ['Contrat', 'Contrat prestation atelier sapins clause horaire convention signature'],
        ] as $i => [$type, $texte]) {
            $dossier = $racine . '/2026/' . $type;
            if (!is_dir($dossier)) {
                mkdir($dossier, 0775, true);
            }
            file_put_contents($dossier . '/piece-' . $i . '.pdf.meta.json', (string) json_encode([
                'titre' => 'Pièce ' . $i, 'type' => $type, 'statut' => 'valide', 'texte' => $texte,
            ], JSON_UNESCAPED_UNICODE));
        }

        $bilan = (new Apprentissage($this->config, $this->pdo))->reconstruire();

        self::assertSame(3, $bilan['documents']);
        self::assertSame(2, $bilan['types']);
        $modele = (new Apprentissage($this->config, $this->pdo))->modele();
        self::assertSame(2, $modele['types']['Facture']['documents']);
    }

    /**
     * Oracle d'isolation (échec du 03.12, éclat 7) : une classe qui a entraîné le modèle ou posé des
     * habitudes ne doit rien laisser dans la base partagée. Sinon `ClasseurGedContratTest`, qui lit le
     * même `classement_modele`, hérite d'un score appris (0,81) et refuse une validation que son IA
     * corrobore : le résultat dépend alors de l'ordre des fichiers, pas du contrat.
     */
    public function testLaBasePartageeNeGardePasLApprentissageApresLaClasse(): void
    {
        (new Apprentissage($this->config, $this->pdo))
            ->enregistrer('Facture electricite atelier sapins consommation annuelle montant total', 'Facture');
        (new Habitudes($this->pdo))
            ->retenirChoix('Atelier Exemple SA', Habitudes::CHAMP_TYPE, 'Facture', 'doc-1');

        $this->tearDownClassement();

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM classement_modele')->fetchColumn(),
            'aucun modèle bayésien ne survit à la classe d’apprentissage');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM classement_choix')->fetchColumn(),
            'aucune habitude ne survit à la classe d’apprentissage');
    }

    private function classeur(ClientIaNul $ia, ?Apprentissage $apprentissage = null): \Ged\Classement\ClasseurGed
    {
        return new \Ged\Classement\ClasseurGed($this->config, $this->pdo, $ia, new Habitudes($this->pdo), $apprentissage);
    }
}
