<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Apprentissage;
use Ged\Classement\ClientIaNul;
use Ged\Classement\ClasseurGed;
use Ged\Classement\Habitudes;
use Ged\Classement\Identifiants;
use PHPUnit\Framework\TestCase;

/**
 * Oracles de la signature par identifiant (IBAN, CHE/IDE, TVA) : l'association identifiant -> émetteur
 * n'est JAMAIS codée en dur, elle vient des pièces validées ; un identifiant n'est retenu que s'il est
 * imprimé dans le même bloc que le nom validé, et une ambiguïté ne tranche pas.
 */
final class IdentifiantsV5Test extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testLesIdentifiantsStablesSontExtraitsEtNormalises(): void
    {
        $texte = "Bricolux Modele SA\nCHE-100.000.002 TVA\nIBAN CH93 0076 2011 6238 5295 7\nTVA : FR 00 000000000\n";

        $ids = Identifiants::extraire($texte);

        self::assertContains('che:100000002', $ids);
        self::assertContains('iban:CH9300762011623852957', $ids);
        self::assertContains('tva:FR00000000000', $ids);
    }

    public function testUnIdentifiantApprisPresDuNomIdentifieLEmetteurSansEnTeteLisible(): void
    {
        $this->ecrirePiece("Bricolux Modele SA\nCHE-100.000.002 TVA\nIBAN CH93 0076 2011 6238 5295 7\nFacture n° 12\n", [
            'type' => 'Facture', 'emetteur' => 'Bricolux Modele SA',
        ]);
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $apprentissage->reconstruire();

        $trouve = $apprentissage->emetteurParIdentifiant(
            "Piece sans raison sociale lisible\nIBAN CH93 0076 2011 6238 5295 7\nTotal TTC CHF 120.00\n",
        );

        self::assertNotNull($trouve, 'un IBAN déjà validé près du nom doit rappeler cet émetteur');
        self::assertSame('Bricolux Modele SA', $trouve['valeur']);
        self::assertStringContainsString('iban:', (string) $trouve['identifiant']);
    }

    public function testUnIdentifiantLoinDuNomValideNEstPasAppris(): void
    {
        $this->ecrirePiece(
            "Bricolux Modele SA\nFacture n° 12\n\n\n\n\nGarage Fictif SA\nIBAN CH93 0076 2011 6238 5295 7\n",
            ['type' => 'Facture', 'emetteur' => 'Bricolux Modele SA'],
        );
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $apprentissage->reconstruire();

        self::assertNull($apprentissage->emetteurParIdentifiant(
            "Piece sans raison sociale lisible\nIBAN CH93 0076 2011 6238 5295 7\n",
        ), 'un identifiant du corps, loin du nom validé, ne devient pas une signature');
    }

    public function testLEnregistrementIncrementalApprendLaSignature(): void
    {
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $apprentissage->enregistrerIdentifiants(
            "Bricolux Modele SA\nCHE-100.000.002 TVA\nFacture\n", 'Bricolux Modele SA',
        );

        $trouve = $apprentissage->emetteurParIdentifiant("CHE-100.000.002 TVA\nTotal TTC CHF 90.00\n");

        self::assertNotNull($trouve);
        self::assertSame('Bricolux Modele SA', $trouve['valeur']);
    }

    public function testUnIdentifiantPartageParDeuxEmetteursNeTranchePas(): void
    {
        $this->ecrirePiece("Bricolux Modele SA\nIBAN CH93 0076 2011 6238 5295 7\nFacture\n", [
            'type' => 'Facture', 'emetteur' => 'Bricolux Modele SA',
        ], 'a');
        $this->ecrirePiece("Garage Fictif SA\nIBAN CH93 0076 2011 6238 5295 7\nFacture\n", [
            'type' => 'Facture', 'emetteur' => 'Garage Fictif SA',
        ], 'b');
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $apprentissage->reconstruire();

        self::assertNull($apprentissage->emetteurParIdentifiant(
            "Piece sans raison sociale lisible\nIBAN CH93 0076 2011 6238 5295 7\n",
        ), 'deux émetteurs à égalité : aucune attribution automatique');
    }

    public function testLeClasseurUtiliseLaSignatureIdentifiantQuandLEmetteurNEstPasLisible(): void
    {
        $this->ecrirePiece("Bricolux Modele SA\nCHE-100.000.002 TVA\nFacture n° 12 du 12.03.2026\n", [
            'type' => 'Facture', 'emetteur' => 'Bricolux Modele SA',
        ]);
        $apprentissage = new Apprentissage($this->config, $this->pdo);
        $apprentissage->reconstruire();
        $classeur = new ClasseurGed($this->config, $this->pdo, new ClientIaNul(), new Habitudes($this->pdo), $apprentissage);

        $r = $classeur->proposer(
            "CHE-100.000.002 TVA\nFacture n° 77 du 04.05.2026\nTotal TTC CHF 240.00\n",
            [],
            'piece.pdf',
        );

        self::assertSame('Bricolux Modele SA', $r['emetteur'],
            'le CHE/TVA appris près du nom doit remplacer un en-tête illisible');
    }

    /** @param array<string, mixed> $champs */
    private function ecrirePiece(string $texte, array $champs, string $suffixe = ''): void
    {
        $dossier = $this->storageTest . '/2026/Facture';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        file_put_contents($dossier . '/piece' . $suffixe . '.pdf.meta.json', (string) json_encode($champs + [
            'titre' => 'Pièce', 'statut' => 'valide', 'texte' => $texte,
        ], JSON_UNESCAPED_UNICODE));
    }
}
