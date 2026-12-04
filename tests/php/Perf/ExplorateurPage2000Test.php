<?php

declare(strict_types=1);

namespace Ged\Tests\Perf;

use Ged\Explorateur\Liste;
use Ged\Tests\Explorateur\SupportExplorateur;
use PHPUnit\Framework\TestCase;

/**
 * Oracle PERF de la bibliothèque Documents, au seuil du lot v2-documents : un dossier de 2 000 pièces
 * doit rendre UNE page de 100 en moins de 300 ms CÔTÉ SERVEUR (tri, total, facettes et périmètre de
 * droits compris). Le fonds n'est pas lu : seul l'index MariaDB répond, et `direct=1` ne rend que les
 * pièces posées DANS le dossier (pas la sous-arborescence).
 *
 * Données synthétiques uniquement, base gedv2_test, nettoyage par le préfixe du test.
 */
final class ExplorateurPage2000Test extends TestCase
{
    use SupportExplorateur;

    private const DOCUMENTS = 2_000;
    private const SEUIL_MS = 300.0;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
        $this->semerDeuxMillePieces();
    }

    protected function tearDown(): void
    {
        $this->tearDownExplorateur();
    }

    public function testUnePageDeCentTientSousTroisCentsMillisecondesSurDeuxMillePieces(): void
    {
        $dossier = $this->prefixe() . '/Volumineux';
        $liste = new Liste($this->config(), null, true);

        // Page 1 : c'est le chargement initial de l'écran.
        $debut = microtime(true);
        $page1 = $liste->donnees([
            'dossier' => $dossier, 'direct' => '1', 'limite' => '100', 'page' => '1', 'tri' => 'date_desc',
        ]);
        $duree = (microtime(true) - $debut) * 1000.0;

        self::assertSame(self::DOCUMENTS, $page1['total'], 'le total compte les 2 000 pièces du dossier');
        self::assertSame(20, $page1['pages'], '20 pages de 100');
        self::assertCount(100, $page1['documents'], 'une page porte au plus 100 pièces');
        self::assertLessThan(self::SEUIL_MS, $duree,
            sprintf('page 1 rendue en %.1f ms (seuil %.0f ms)', $duree, self::SEUIL_MS));

        // Page suivante (défilement) : même budget, offset 100.
        $debut = microtime(true);
        $page2 = $liste->donnees([
            'dossier' => $dossier, 'direct' => '1', 'limite' => '100', 'page' => '2', 'tri' => 'date_desc',
        ]);
        $dureeSuite = (microtime(true) - $debut) * 1000.0;

        self::assertCount(100, $page2['documents']);
        self::assertNotSame(
            array_column($page1['documents'], 'id'),
            array_column($page2['documents'], 'id'),
            'la page 2 ne rejoue pas la page 1',
        );
        self::assertLessThan(self::SEUIL_MS, $dureeSuite,
            sprintf('page 2 rendue en %.1f ms (seuil %.0f ms)', $dureeSuite, self::SEUIL_MS));
    }

    private function semerDeuxMillePieces(): void
    {
        $dossier = $this->prefixe() . '/Volumineux';
        $insertion = $this->pdo()->prepare('INSERT INTO documents'
            . ' (chemin_relatif, nom, titre, type, emetteur, date_document, statut, empreinte, taille, mime, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $this->pdo()->beginTransaction();
        for ($i = 1; $i <= self::DOCUMENTS; $i++) {
            $nom = sprintf('piece-%04d.pdf', $i);
            $insertion->execute([
                $dossier . '/' . $nom, $nom, sprintf('Pièce fictive %04d', $i), 'Facture',
                'Atelier fictif', sprintf('2026-%02d-%02d', (($i - 1) % 12) + 1, (($i - 1) % 28) + 1),
                'valide', hash('sha256', 'perf-page-' . $i), 1_000 + $i, 'application/pdf', '{}',
            ]);
        }
        $this->pdo()->commit();
    }
}
