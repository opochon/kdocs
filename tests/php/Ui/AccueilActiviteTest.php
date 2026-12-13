<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Maquette\FournisseurAccueil;
use PHPUnit\Framework\TestCase;

/** Bloc Activité de l'accueil : pas de mur de connexions identiques, pas son propre compte répété. */
final class AccueilActiviteTest extends TestCase
{
    public function testConnexionsSuccessivesRegroupeesSurLaPlusRecente(): void
    {
        $lignes = FournisseurAccueil::activite([
            ['action' => 'connexion', 'objet' => 'compte:admin@k-ged.local', 'quand' => '13.12.2026 17:43'],
            ['action' => 'connexion', 'objet' => 'compte:admin@k-ged.local', 'quand' => '13.12.2026 17:28'],
            ['action' => 'connexion', 'objet' => 'compte:admin@k-ged.local', 'quand' => '13.12.2026 17:13'],
            ['action' => 'depot_document', 'objet' => 'document:42', 'quand' => '13.12.2026 16:00'],
            ['action' => 'connexion', 'objet' => 'compte:admin@k-ged.local', 'quand' => '13.12.2026 15:00'],
        ], 'admin@k-ged.local');

        self::assertSame(['connexion (3 fois)', 'depot_document · document:42', 'connexion'],
            array_column($lignes, 'quoi'));
        self::assertSame('13.12.2026 17:43', $lignes[0]['quand'], 'la ligne regroupée porte la date la plus récente');
    }

    public function testCompteDUnAutreUtilisateurResteAffiche(): void
    {
        $lignes = FournisseurAccueil::activite([
            ['action' => 'modification_droits', 'objet' => 'compte:marie@exemple.ch', 'quand' => 'x'],
        ], 'admin@k-ged.local');

        self::assertSame('modification_droits · compte:marie@exemple.ch', $lignes[0]['quoi']);
    }

    public function testAucuneEntreeAucuneLigne(): void
    {
        self::assertSame([], FournisseurAccueil::activite([], 'admin@k-ged.local'));
    }
}
