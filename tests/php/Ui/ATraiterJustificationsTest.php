<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Classement\Correspondances;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\ATraiter;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du volet « Pourquoi ? » et du seuil d'Olivier : chaque champ proposé porte son passage et sa
 * zone de lecture ; un clic peut donc amener l'aperçu sur la pièce. Aucune pièce n'est validable sans
 * date NI sans émetteur. La portée « ce document et les prochains de <émetteur> » crée une règle
 * modifiable dans Métadonnées.
 */
final class ATraiterJustificationsTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        // L'écran valide et le journal des choix humains vit dans le schéma Classement : une base
        // neuve ne le porte pas. L'installer ici rend l'oracle indépendant de l'ordre de la suite
        // (constaté sur base neuve : la table manquait quand aucun test Classement n'avait tourné).
        \Ged\Classement\Schema::installer($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testLeVoletPourquoiRelieChaqueChampAuPassageEtALaZone(): void
    {
        $id = $this->deposerPiece([
            'titre' => 'Facture justifiée',
            'type' => 'Facture',
            'emetteur' => 'Fournisseur Fictif SA',
            'date' => '2026-04-27',
            'montant' => 1254.0,
            'statut' => 'a_controler',
            'classement' => [
                'source' => 'regle',
                'confiance' => 0.72,
                'preuve' => 'mot « facture » dans le texte',
                'justifications' => [
                    'montant' => ['source' => 'regle', 'passage' => 'Total CHF 1 254.00', 'zone' => [
                        'page' => 1, 'x' => 0.067, 'y' => 0.157, 'largeur' => 0.205, 'hauteur' => 0.015,
                    ]],
                    'date' => ['source' => 'regle', 'passage' => 'Date : 27.04.2026'],
                ],
            ],
        ]);

        $donnees = (new ATraiter($this->config, $this->pdo))->donnees(['doc' => $id], 'jeton');
        $justifications = $donnees['courant']['justifications'];

        self::assertArrayHasKey('montant', $justifications);
        self::assertSame('Total CHF 1 254.00', $justifications['montant']['passage']);
        self::assertSame(1, $justifications['montant']['zone']['page']);
        self::assertArrayHasKey('date', $justifications);
        self::assertArrayNotHasKey('zone', $justifications['date'], 'la date n’a pas été localisée : aucune zone inventée');
    }

    public function testValiderRefuseUnePieceSansEmetteurOuSansDate(): void
    {
        $sansEmetteur = $this->deposerPiece([
            'titre' => 'Sans émetteur', 'type' => 'Facture', 'date' => '2026-04-27', 'statut' => 'a_controler',
        ]);
        $sansDate = $this->deposerPiece([
            'titre' => 'Sans date', 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA', 'statut' => 'a_controler',
        ]);
        $ecran = new ATraiter($this->config, $this->pdo);

        try {
            $ecran->valider($sansEmetteur, ['type' => 'Facture', 'date' => '2026-04-27'], 'test');
            self::fail('une pièce sans émetteur ne doit jamais être validée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('émetteur requis', $e->getMessage());
        }

        try {
            $ecran->valider($sansDate, ['type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA'], 'test');
            self::fail('une pièce sans date ne doit jamais être validée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('date requise', $e->getMessage());
        }
    }

    public function testLaPorteeEmetteurCreeUneRegleReutilisable(): void
    {
        $id = $this->deposerPiece([
            'titre' => 'Facture à corriger', 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
            'date' => '2026-04-27', 'statut' => 'a_controler',
        ]);

        (new ATraiter($this->config, $this->pdo))->valider($id, [
            'type' => 'Relevé', 'emetteur' => 'Fournisseur Fictif SA', 'date' => '2026-04-27',
            'portee' => 'emetteur',
        ], 'test');

        $regles = (new Correspondances($this->config))->regles();
        $type = null;
        foreach ($regles as $regle) {
            if ($regle['champ'] === 'type' && $regle['valeur'] === 'Relevé') {
                $type = $regle;
            }
        }
        self::assertIsArray($type, 'la portée émetteur doit créer une correspondance de type');
        self::assertSame('Fournisseur Fictif SA', $type['motif'], 'la règle vise l’émetteur corrigé');
        self::assertContains($type['algorithme'], \Ged\Classement\Correspondance::ALGORITHMES_TEXTUELS);
    }

    /** @param array<string, mixed> $meta */
    private function deposerPiece(array $meta): int
    {
        $source = $this->pieceADeposer('piece-' . bin2hex(random_bytes(3)) . '.pdf', "%PDF-1.4\n% pièce synthétique\n%%EOF\n");

        return (new DepotFichiers($this->config))->deposer($source, $meta);
    }
}
