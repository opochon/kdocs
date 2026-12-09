<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurFiche;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du BADGE D'EXTRACTION de la fiche (défaut HE-060 relevé le 09.12).
 *
 * La fiche du cadre affichait « Extraction non configurée » sur TOUT document, y compris quand
 * aucune extraction n'était simplement en cours : un avertissement faux, permanent, qui ne dit
 * rien à l'utilisateur. Règle : le badge ne paraît que si une extraction vit réellement sur la
 * pièce, et il nomme alors son auteur et son échéance réelles.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class FicheExtractionBadgeTest extends TestCase
{
    use SupportArchivage;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testSansExtractionLaFicheNAPasDeBadgeEtNeDitPasNonConfiguree(): void
    {
        $id = $this->deposer('sans-extraction.pdf', [
            'titre' => 'Document sans extraction',
            'type' => 'Courrier',
            'dossier' => '2026/Courrier',
        ]);

        $html = $this->fiche($id);

        self::assertStringNotContainsString('Extraction non configurée', $html,
            'la fiche ne prétend plus que l\'extraction n\'est pas configurée');
        self::assertStringNotContainsString('Extrait par vous', $html,
            'le texte de maquette ne fuit plus');
        self::assertStringNotContainsString('data-testid="fiche-extraction"', $html,
            'aucun badge sans extraction réelle');
    }

    public function testUneExtractionReelleNommeSonAuteurEtSonEcheance(): void
    {
        $id = $this->deposer('avec-extraction.pdf', [
            'titre' => 'Document extrait',
            'type' => 'Contrat',
            'dossier' => '2026/Contrat',
        ]);

        $requete = $this->requete($id);
        $fournisseur = new FournisseurFiche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($requete);
        // État réel d'une extraction : on l'injecte tel que le fournisseur le rendrait.
        $fournisseur->meta['extraction'] = [
            'active' => true,
            'par' => 'testeur',
            'jusqu_a' => '2026-12-09 17:00:00',
        ];
        $valeurs['_meta'] = $fournisseur->meta;

        $html = Ecran::depuisRacine(dirname(__DIR__, 3))->html('Fiche', $valeurs, $requete);

        self::assertStringContainsString('data-testid="fiche-extraction"', $html);
        self::assertStringContainsString('Extrait par testeur', $html);
        self::assertStringContainsString('jusqu’à 17:00', $html);
        self::assertStringNotContainsString('Extraction non configurée', $html);
    }

    /** @return string HTML de la fiche rendue pour ce document. */
    private function fiche(int $id): string
    {
        $requete = $this->requete($id);
        $fournisseur = new FournisseurFiche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($requete);
        $valeurs['_meta'] = $fournisseur->meta;

        return Ecran::depuisRacine(dirname(__DIR__, 3))->html('Fiche', $valeurs, $requete);
    }

    private function requete(int $id): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/documents/' . $id)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur',
                'compte' => 1,
                'administrateur' => true,
                'csrf' => 'jeton',
            ]);
    }
}
