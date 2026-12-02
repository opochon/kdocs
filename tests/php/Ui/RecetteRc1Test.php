<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Ui\Depot;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracles de la recette K-GED 0.7.0-rc1 (02-12-2026) : chaque défaut constaté à l'écran a son test,
 * écrit rouge avant le correctif. Les rendus passent par les vrais gabarits (`Vue`) ; les pages qui
 * portent une route passent par le vrai `Kernel` (SAPI cli, garde court-circuitée comme les autres
 * oracles unitaires).
 */
final class RecetteRc1Test extends TestCase
{
    private function html(string $gabarit, array $donnees): string
    {
        return (new Vue(dirname(__DIR__, 3) . '/templates'))->html($gabarit, $donnees + ['ecran' => 'test']);
    }

    /** @return array{0:int, 1:string} */
    private function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    private function balise(string $html, string $testid): string
    {
        $motif = '/<[a-z][^>]*data-testid="' . preg_quote($testid, '/') . '"[^>]*>/i';
        if (preg_match($motif, $html, $trouve) !== 1) {
            self::fail("aucun élément data-testid=\"$testid\" dans le rendu");
        }

        return $trouve[0];
    }

    // ------------------------------------------------------------------ 1. Dépôt sans fichier

    public function testUnDepotSansFichierNommeLaCauseSansCodeTechnique(): void
    {
        self::assertSame('Aucun fichier choisi', Depot::messageTransfert(UPLOAD_ERR_NO_FILE),
            'le code PHP brut (4) ne doit jamais atteindre l’écran');

        $html = $this->html('ecrans/deposer.twig', [
            'csrf' => 'jeton', 'recus' => 0, 'erreur' => '',
        ]);

        self::assertStringContainsString('disabled', $this->balise($html, 'action-envoyer'),
            'En envoyer reste désactivé tant qu’aucun fichier n’est choisi');
        self::assertStringContainsString('data-testid="depot-envoyer-explication"', $html);
    }

    // ------------------------------------------------------------------ 2. À traiter, file vide

    /** @return array<string, mixed> */
    private function donneesFileVide(): array
    {
        return [
            'bilan' => ['auto' => 0, 'a_controler' => 0, 'en_cours' => 0, 'seuil' => 80, 'lots' => 0],
            'file' => [],
            'courant' => [
                'id' => 0, 'titre' => '', 'emetteur' => '', 'type' => '', 'source' => '', 'source_cle' => '',
                'confiance' => null, 'raison' => 'aucun document à contrôler', 'preuve' => '', 'date' => '',
                'montant' => null, 'etiquettes' => [], 'pages' => 0, 'texte' => [], 'rendu' => null, 'lot' => 0,
            ],
            'types' => ['Facture', 'Contrat'],
            'csrf' => 'jeton',
            'fusion' => [],
            'lotValide' => 0,
            'lotRefus' => [],
        ];
    }

    public function testUneFileVideNeMontreNiDocumentFantomeNiValidationActive(): void
    {
        $html = $this->html('ecrans/a-traiter.twig', $this->donneesFileVide());

        self::assertStringContainsString('disabled', $this->balise($html, 'action-valider'),
            'Valider une file vide ne fait rien : le bouton doit être désactivé');
        self::assertStringContainsString('data-testid="action-valider-explication"', $html);
        self::assertStringContainsString('data-testid="apercu-vide"', $html,
            'la visionneuse affiche un état vide explicite, pas une page fantôme');
        self::assertStringContainsString('data-testid="proposition-vide"', $html);
        self::assertStringNotContainsString('0 page', $html);
        self::assertStringNotContainsString('data-testid="file-a-traiter"', $html);
    }
}
