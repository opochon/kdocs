<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Ocr;

require_once __DIR__ . '/SupportOcr.php';

use Ged\Config;
use Ged\Ingestion\Ocr\Chaine;
use Ged\Ingestion\Ocr\Disponibilite;
use Ged\Ingestion\Ocr\MoteurOcr;
use Ged\Ingestion\Ocr\QualiteTexte;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;
use PHPUnit\Framework\TestCase;

/**
 * Cascade F8 : texte natif → Tesseract → contrôle mesurable de qualité → LightOnOCR-2 seulement
 * pour les pages insuffisantes. Aucun réseau réel : transports et moteurs sont injectés.
 */
final class CascadeOcrTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/gedv2-cascade-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0775, true);
    }

    public function testCritereDeQualiteSignaleLongueurMotsEtLignesRepetees(): void
    {
        $qualite = new QualiteTexte();

        self::assertFalse($qualite->evaluer('')['suffisante']);
        $court = $qualite->evaluer("Total 10\n");
        self::assertFalse($court['suffisante']);
        self::assertStringContainsString('trop court', (string) $court['raison']);

        $bruit = $qualite->evaluer("### @@ !!! %%% ??? &&& xxx\n### @@ !!! %%% ??? &&& xxx\n");
        self::assertFalse($bruit['suffisante']);

        $repete = str_repeat("Article 1 : le client s engage a fournir les pieces necessaires.\n", 8);
        $lignes = $qualite->evaluer($repete);
        self::assertFalse($lignes['suffisante']);
        self::assertLessThan(QualiteTexte::RATIO_LIGNES_UNIQUES_DEFAUT, $lignes['ratio_lignes_uniques']);
        self::assertStringContainsString('lignes répétées', (string) $lignes['raison']);

        $sain = $qualite->evaluer("FOURNISSEUR FICTIF SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\nTotal TTC CHF 120.00\n");
        self::assertTrue($sain['suffisante']);
        self::assertNull($sain['raison']);
    }

    public function testLeTexteNatifSuffisantNExigeNiTesseractNiVision(): void
    {
        $pdf = $this->pdfUnePage();
        $natif = new MoteurCascade('texte du PDF',
            ["FOURNISSEUR FICTIF SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\nTotal TTC CHF 120.00"]);
        $tesseract = new MoteurCascade('Tesseract', ['bruit']);
        $transport = new TransportVariable(['vision inutile']);
        $chaine = $this->chaine($natif, $tesseract, $transport);

        $lecture = $chaine->lire($pdf);

        self::assertSame('texte du PDF', $lecture['moteur']);
        self::assertStringContainsString('Total TTC CHF 120.00', $lecture['texte']);
        self::assertSame(0, $tesseract->appels, 'Tesseract ne sert pas quand le texte natif est suffisant');
        self::assertSame(0, $lecture['pages_vision']);
        self::assertSame(0, $transport->posts);
        self::assertSame([], $lecture['pages_insuffisantes']);
    }

    public function testTesseractSuffisantNEnvoieAucunePageALaLightOn(): void
    {
        $pdf = $this->pdfUnePage();
        $chaine = $this->chaine(
            new MoteurCascade('texte du PDF', ['']),
            new MoteurCascade('Tesseract',
                ["FOURNISSEUR FICTIF SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\nTotal TTC CHF 120.00"]),
            new TransportVariable(['vision inutile']),
        );

        $lecture = $chaine->lire($pdf);

        self::assertSame('Tesseract', $lecture['moteur']);
        self::assertSame(0, $lecture['pages_vision'], 'une page Tesseract suffisante ne part pas en vision');
        self::assertSame([], $lecture['pages_insuffisantes']);
        self::assertSame(1, $lecture['etages']['Tesseract']['pages_utilisees']);
        self::assertArrayHasKey('duree_moyenne_page_s', $lecture['etages']['Tesseract']);
    }

    public function testTesseractInsuffisantEnvoieLaPageALaLightOn(): void
    {
        $pdf = $this->pdfUnePage();
        $repete = str_repeat("Article 1 : le client s engage a fournir les pieces necessaires.\n", 8);
        $transport = new TransportVariable(["FOURNISSEUR FICTIF SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\nTotal TTC CHF 120.00"]);
        $chaine = $this->chaine(
            new MoteurCascade('texte du PDF', ['']),
            new MoteurCascade('Tesseract', [$repete]),
            $transport,
        );

        $lecture = $chaine->lire($pdf);

        self::assertSame('moteur local', $lecture['moteur']);
        self::assertStringContainsString('Total TTC CHF 120.00', $lecture['texte']);
        self::assertSame(1, $lecture['pages_vision']);
        self::assertSame(1, $transport->posts);
        self::assertSame([], $lecture['pages_insuffisantes'], 'LightOnOCR-2 a répondu : rien à remettre en file');
        self::assertSame(1, $lecture['etages']['moteur local']['pages_utilisees']);
    }

    public function testSeuleLaPageInsuffisantePartEnVisionSurDeuxPages(): void
    {
        $pdf = $this->pdfDeuxPages();
        $repete = str_repeat("Article 1 : le client s engage a fournir les pieces necessaires.\n", 8);
        $transport = new TransportVariable(["DEUXIEME PAGE LUE PAR LIGHTON\nTotal TTC CHF 99.00"]);
        $chaine = $this->chaine(
            new MoteurCascade('texte du PDF', ['', '']),
            new MoteurCascade('Tesseract',
                ["FOURNISSEUR FICTIF SA\nFACTURE N° F-2026-01\nDate : 05.01.2026\nTotal TTC CHF 120.00", $repete]),
            $transport,
        );

        $lecture = $chaine->lire($pdf);

        self::assertSame(1, $lecture['pages_vision'], 'seule la page dégradée passe par LightOnOCR-2');
        self::assertSame(1, $transport->posts);
        self::assertStringContainsString('FACTURE N° F-2026-01', $lecture['texte']);
        self::assertStringContainsString('DEUXIEME PAGE LUE PAR LIGHTON', $lecture['texte']);
        self::assertSame([], $lecture['pages_insuffisantes']);
    }

    public function testVisionSansReponseConserveLeTexteTesseractSansLePerdre(): void
    {
        $pdf = $this->pdfUnePage();
        $repete = str_repeat("Article 1 : le client s engage a fournir les pieces necessaires.\n", 8);
        $transport = new TransportVariable(['jamais']);
        $transport->panne = true;
        $chaine = $this->chaine(
            new MoteurCascade('texte du PDF', ['']),
            new MoteurCascade('Tesseract', [$repete]),
            $transport,
        );

        $lecture = $chaine->lire($pdf);

        self::assertSame('Tesseract', $lecture['moteur']);
        self::assertStringContainsString('Article 1', $lecture['texte'], 'le texte local n’est jamais jeté');
        self::assertSame(1, $lecture['pages_vision']);
        self::assertSame([1], $lecture['pages_insuffisantes']);
    }

    private function chaine(MoteurCascade $natif, MoteurCascade $tesseract, TransportVariable $transport): Chaine
    {
        $url = 'http://127.0.0.1:9' . random_int(1000, 9999) . '/v1';
        putenv('OCR_VISION_URL=' . $url);
        putenv('OCR_VISION_MODELE=modele-vision-test');
        putenv('OCR_VISION_RAISONNEMENT=off');
        Disponibilite::oublier('vision:' . $url);
        $config = new Config(dirname(__DIR__, 4));

        return new Chaine(
            $natif,
            $tesseract,
            null,
            new VisionCompatibleOpenAi($config, $transport),
            new QualiteTexte(),
        );
    }

    private function pdfUnePage(): string
    {
        $source = dirname(__DIR__, 3) . '/corpus/classement-eval/pdf/003.pdf';
        $cible = $this->tmp . '/une-page.pdf';
        copy($source, $cible);

        return $cible;
    }

    private function pdfDeuxPages(): string
    {
        $source = dirname(__DIR__, 3) . '/corpus/classement-eval/pdf/eval-cgv-longue-01.pdf';
        $cible = $this->tmp . '/deux-pages.pdf';
        copy($source, $cible);

        return $cible;
    }

    protected function tearDown(): void
    {
        putenv('OCR_VISION_URL');
        putenv('OCR_VISION_MODELE');
        putenv('OCR_VISION_RAISONNEMENT');
    }
}

/** Moteur OCR qui compte ses lectures page par page (aucun binaire réel). */
final class MoteurCascade implements MoteurOcr
{
    public int $appels = 0;

    /** @param list<string> $pages */
    public function __construct(
        private readonly string $nomMoteur,
        private readonly array $pages,
    ) {
    }

    public function nom(): string
    {
        return $this->nomMoteur;
    }

    public function disponible(): bool
    {
        return true;
    }

    public function lireFichier(string $fichier): ?array
    {
        $this->appels++;

        return $this->pages;
    }

    public function lirePage(string $fichier, int $page): ?string
    {
        $this->appels++;

        return $this->pages[$page - 1] ?? null;
    }

    public function pages(string $fichier): ?int
    {
        return count($this->pages);
    }
}
