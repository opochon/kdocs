<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Config;
use Ged\Ingestion\DecoupeurInterne;
use Ged\Ingestion\Fabrique;
use Ged\Ingestion\Ocr\RenduPage;
use PHPUnit\Framework\TestCase;

/**
 * Point 7 : CMD v4 est un greffon facultatif. Sans lui, la découpe interne ne scinde que sur un
 * séparateur explicite ; un lot sans séparateur reste UN document, aucune page n'est perdue.
 */
final class DecoupeurInterneTest extends TestCase
{
    private Config $config;
    private string $tmp;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        $this->tmp = sys_get_temp_dir() . '/gedv2-dec-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0775, true);
        putenv('CMD4_RACINE=/chemin/inexistant');
        putenv('CMD4_PRODUIT=/chemin/inexistant');
        putenv('CMD4_PYTHON=python');
    }

    public function testSansCmd4LaFabriqueRendLaDecoupeInterne(): void
    {
        self::assertInstanceOf(DecoupeurInterne::class, Fabrique::decoupeur($this->config));
    }

    public function testUnLotSansSeparateurResteUnDocument(): void
    {
        $pdf = $this->pdf(['Premiere page facture', 'Deuxieme page suite']);
        $pieces = (new DecoupeurInterne())->decouper($pdf, $this->tmp . '/sortie');

        self::assertCount(1, $pieces);
        self::assertSame([1, 2], $pieces[0]['pages']);
        self::assertStringContainsString('Premiere page facture', $pieces[0]['texte']);
        self::assertStringContainsString('Deuxieme page suite', $pieces[0]['texte']);
        self::assertSame(2, RenduPage::pages($pieces[0]['fichier']), 'le document entier est conservé');
    }

    public function testUnSeparateurExpliciteCoupeLeLotSansPerdreDePage(): void
    {
        $pdf = $this->pdf(['Premiere facture', 'Separateur', 'Deuxieme facture']);
        $pieces = (new DecoupeurInterne())->decouper($pdf, $this->tmp . '/sortie');

        self::assertCount(2, $pieces);
        self::assertSame([1], $pieces[0]['pages']);
        self::assertSame([2, 3], $pieces[1]['pages']);
        self::assertStringContainsString('Premiere facture', $pieces[0]['texte']);
        self::assertStringContainsString('Deuxieme facture', $pieces[1]['texte']);
        self::assertSame(1, RenduPage::pages($pieces[0]['fichier']));
        self::assertSame(2, RenduPage::pages($pieces[1]['fichier']));
        self::assertSame('interne', $pieces[0]['analyse']['decoupe']);
    }

    public function testUnePageBlancheSepareLesPiecesSansEtreConservee(): void
    {
        $pdf = $this->pdf(['Facture ALPINA 1001', '', 'Facture BETA 2002']);
        $pieces = (new DecoupeurInterne())->decouper($pdf, $this->tmp . '/sortie-blanc');

        self::assertCount(2, $pieces, 'la page blanche sépare les deux factures');
        self::assertSame([1], $pieces[0]['pages']);
        self::assertSame([3], $pieces[1]['pages'], 'la page blanche n’appartient à aucune pièce');
        self::assertSame('page blanche', $pieces[1]['analyse']['separateur']);
    }

    public function testDeuxEnTetesDeFacturesDifferentesSontDeuxPieces(): void
    {
        $pdf = $this->pdf(['Facture n° F-2026-001 ALPINA', 'Facture n° F-2026-002 BETA']);
        $pieces = (new DecoupeurInterne())->decouper($pdf, $this->tmp . '/sortie-entete');

        self::assertCount(2, $pieces, 'un nouvel en-tête de facture ouvre une pièce');
        self::assertSame([1], $pieces[0]['pages']);
        self::assertSame([2], $pieces[1]['pages']);
        self::assertSame('entete', $pieces[1]['analyse']['separateur']);
    }

    public function testUneSuiteDeLaMemeFactureNEStPasCoupee(): void
    {
        $pdf = $this->pdf(['Facture n° F-2026-001 ALPINA', 'Facture n° F-2026-001 ALPINA — page 2']);
        $pieces = (new DecoupeurInterne())->decouper($pdf, $this->tmp . '/sortie-meme');

        self::assertCount(1, $pieces, 'une suite qui répète la même référence reste une seule pièce');
        self::assertSame([1, 2], $pieces[0]['pages']);
    }

    protected function tearDown(): void
    {
        foreach (['CMD4_RACINE', 'CMD4_PRODUIT', 'CMD4_PYTHON'] as $cle) {
            putenv($cle);
        }
    }

    /** @param list<string> $textes un texte par page */
    private function pdf(array $textes): string
    {
        $objets = [];
        $kids = [];
        $numero = 3;
        foreach ($textes as $i => $texte) {
            $page = $numero++;
            $contenu = $numero++;
            $kids[] = "$page 0 R";
            $flux = "BT /F1 14 Tf 40 700 Td (" . self::echapper($texte) . ") Tj ET\n";
            $objets[$contenu] = "<< /Length " . strlen($flux) . " >>\nstream\n$flux\nendstream";
            $objets[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] "
                . "/Resources << /Font << /F1 100 0 R >> >> /Contents $contenu 0 R >>";
        }
        $objets[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objets[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($textes) . ' >>';
        $objets[100] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        ksort($objets);
        $pdf = "%PDF-1.4\n";
        foreach ($objets as $numero => $objet) {
            $pdf .= "$numero 0 obj\n$objet\nendobj\n";
        }
        $pdf .= "trailer\n<< /Root 1 0 R >>\n%%EOF";
        $fichier = $this->tmp . '/lot-' . bin2hex(random_bytes(3)) . '.pdf';
        file_put_contents($fichier, $pdf);

        return $fichier;
    }

    private static function echapper(string $texte): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $texte);
    }
}
