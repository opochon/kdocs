<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Securite\JournalAudit;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Widgets;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot v4-coherence (écran /tableau-de-bord) : une miniature n'est annoncée que si la route
 * `/documents/{id}/miniature` peut réellement la servir.
 *
 * Défaut mesuré : une ligne d'index dont le FICHIER n'est pas sous la racine courante (pièce d'un autre
 * fonds, ou fichier retiré hors application) gardait une vignette fabriquée dans `.apercu/`. Le widget
 * émettait alors une URL de miniature que la route refusait en 404 : la console du navigateur se
 * remplissait d'erreurs et l'aperçu de la pièce courante était cassé.
 */
final class WidgetsMiniatureTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        \Ged\Socle\Schema::installer($this->pdo);
        \Ged\Recherche\Schema::installer($this->pdo);
        \Ged\Classement\Schema::installer($this->pdo);
        \Ged\Ui\Schema::installer($this->pdo);

        $this->depot = new DepotFichiers($this->config, new JournalAudit($this->racine . '/audit.ndjson'));
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    /** @param array<string, mixed> $meta */
    private function deposer(array $meta): array
    {
        $source = $this->racine . '/depots/piece-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($source, "%PDF-1.4\n% pièce synthétique de test — aucune donnée réelle\n%%EOF\n");
        $id = $this->depot->deposer($source, $meta);
        $fiche = $this->depot->fiche($id);
        self::assertNotNull($fiche);

        return ['id' => $id, 'chemin_relatif' => str_replace('\\', '/', (string) $fiche['chemin_relatif'])];
    }

    private function widget(int $id): array
    {
        return (new Widgets($this->config, $this->pdo, 'testeur', null, true))
            ->contenu('tableau-de-bord', 'a-classer', ['doc' => $id])['courant'] ?? [];
    }

    public function testUneMiniatureNEstAnnonceeQueSiLeFichierExisteSousLaRacineCourante(): void
    {
        $piece = $this->deposer([
            'titre' => 'Pièce avec aperçu réel',
            'type' => 'Facture',
            'emetteur' => 'Fournisseur Fictif SA',
            'date' => '2026-10-01',
            'statut' => 'a_controler',
            'raison' => 'proposition de test',
        ]);

        // La vignette est fabriquée hors requête, comme le fait `php tools/miniatures.php`.
        $vignette = $this->racine . '/fonds/.apercu/' . $piece['id'] . '.vignette.png';
        self::assertTrue(mkdir(dirname($vignette), 0775, true) || is_dir(dirname($vignette)));
        file_put_contents($vignette, "PNG synthétique de test");

        $courant = $this->widget($piece['id']);
        self::assertSame('/documents/' . $piece['id'] . '/miniature', $courant['miniature'] ?? null,
            'une pièce servable annonce sa miniature');
        self::assertSame('Facture', $courant['type'] ?? null);

        // Le fichier disparaît du fonds (pièce d'un autre fonds, ou retirée hors application), la ligne
        // d'index et la vignette restent : la route répondrait 404, le widget ne doit rien annoncer.
        unlink($this->racine . '/fonds/' . $piece['chemin_relatif']);
        unlink($this->racine . '/fonds/' . $piece['chemin_relatif'] . '.meta.json');

        $apres = $this->widget($piece['id']);
        self::assertSame('', $apres['miniature'] ?? null,
            'aucune miniature annoncée quand la route répondrait 404');
    }
}
