<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\Arbre;
use Ged\Explorateur\Dossiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du balayage disque de l'explorateur (`Dossiers::dossiersDisque`) : c'est lui qui fait
 * apparaître les dossiers VIDES dans l'arbre, donc il voit exactement les répertoires visibles du
 * fonds, jamais un fichier ni un dossier caché technique (.versions, .corbeille, .cache).
 *
 * Le lot v5-documents-arbre a remplacé le `scandir` + `is_dir` par entrée par une seule énumération
 * par dossier : ces oracles figent le CONTRAT du balayage (mêmes noms, y compris un nom qui contient
 * un métacaractère de glob) pour que l'optimisation ne change jamais ce que voit l'écran.
 */
final class DossiersDisqueTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
    }

    protected function tearDown(): void
    {
        Arbre::viderCache($this->config());
        $this->tearDownExplorateur();
    }

    public function testLeBalayageRendLesDossiersVisiblesYComprisVidesEtRienDAutre(): void
    {
        $p = $this->prefixe();
        $racine = $this->fonds();
        foreach ([$p . '/2026/Facture', $p . '/Vide', $p . '/.cache', $p . '/Dossier [1]/Enfant'] as $dossier) {
            self::assertTrue(mkdir($racine . '/' . $dossier, 0775, true) || is_dir($racine . '/' . $dossier), $dossier);
        }
        file_put_contents($racine . '/' . $p . '/piece.txt', "pièce synthétique\n");

        $liste = (new Dossiers($this->config(), null, true))->dossiersDisque('');

        self::assertSame([
            $p,
            $p . '/2026',
            $p . '/2026/Facture',
            $p . '/Dossier [1]',
            $p . '/Dossier [1]/Enfant',
            $p . '/Vide',
        ], $liste, 'dossiers visibles seulement, vides compris, nom à métacaractère intact');
    }

    public function testLeBalayageDUneSousArborescenceRendDesCheminsRelatifsAuFonds(): void
    {
        $p = $this->prefixe();
        $racine = $this->fonds();
        foreach ([$p . '/2026/Facture/Atelier A', $p . '/2025'] as $dossier) {
            self::assertTrue(mkdir($racine . '/' . $dossier, 0775, true) || is_dir($racine . '/' . $dossier), $dossier);
        }

        $liste = (new Dossiers($this->config(), null, true))->dossiersDisque($p . '/2026');

        self::assertSame([$p . '/2026/Facture', $p . '/2026/Facture/Atelier A'], $liste);
    }

    public function testUnDossierDuFondsAbsentNeRendAucunDossier(): void
    {
        self::assertSame([], (new Dossiers($this->config(), null, true))->dossiersDisque('Inexistant-' . $this->prefixe()));
    }
}
