<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\FileApercus;
use Ged\Apercu\Miniature;
use Ged\Apercu\Outils;
use Ged\Apercu\Piece;
use Ged\Apercu\RattrapageApercus;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Ingestion\OfficeFictif;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;

/**
 * Cache d'aperçu PAR EMPREINTE et file de conversion (lot v5-apercu-office).
 *
 * Le défaut visé : un cache nommé par le seul identifiant restait servi après une NOUVELLE version du
 * document, donc la visionneuse montrait le contenu précédent. Ici le cache porte l'empreinte du fichier ;
 * une nouvelle version crée une nouvelle clé, l'ancienne n'est jamais écrasée, et le rattrapage traite la
 * file. LibreOffice n'est pas requis : un faux `soffice` en tête de PATH écrit un PDF reconnaissable.
 */
final class CacheEmpreinteTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;
    private string $bin;
    private string|false $pathAvant;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->depot = new DepotFichiers($this->config);
        $this->bin = $this->racine . '/bin';
        mkdir($this->bin, 0777, true);
        $this->pathAvant = getenv('PATH');
        putenv('PATH=' . $this->bin . PATH_SEPARATOR . (string) $this->pathAvant);
        Outils::reinitialiser();
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . ($this->pathAvant === false ? '' : $this->pathAvant));
        Outils::reinitialiser();
        $this->tearDownCorpus();
    }

    public function testLeCheminDeCachePorteLEmpreinteDuContenu(): void
    {
        $id = $this->deposer('note.docx', 'Version une');
        $fiche = $this->depot->fiche($id);
        $this->sofficeFactice();
        $piece = $this->piece($fiche);

        $chemin = Miniature::cheminApercuPdf($piece, $this->cache());

        self::assertMatchesRegularExpression('/\/' . $id . '-[a-f0-9]{12}\.apercu\.pdf$/', $chemin);
        self::assertNotSame(
            $chemin,
            Miniature::cheminApercuPdf(new Piece($id, $piece->chemin, 'Note', 'bureautique', 'docx', 1, str_repeat('0', 64)), $this->cache()),
            'deux contenus différents ne partagent jamais la même clé de cache'
        );
    }

    public function testUneNouvelleVersionEstMiseEnFileEtNeReutilisePasLEmpreintePrecedente(): void
    {
        $id = $this->deposer('note.docx', 'Version une');
        $fiche = $this->depot->fiche($id);
        $ancien = Miniature::cheminApercuPdf($this->piece($fiche), $this->cache());
        if (!is_dir(dirname($ancien))) {
            mkdir(dirname($ancien), 0777, true);
        }
        file_put_contents($ancien, 'ANCIEN-PDF');

        $v2 = $this->pieceADeposer('note-v2.docx', '');
        OfficeFictif::docx($v2, '<w:p><w:r><w:t>Version deux</w:t></w:r></w:p>');
        $this->depot->remplacerContenu($id, $v2, 'test');

        self::assertContains($id, FileApercus::enAttente($this->config), 'la nouvelle version entre dans la file de conversion');
        $fiche2 = $this->depot->fiche($id);
        self::assertNotSame($fiche['empreinte'], $fiche2['empreinte'], 'le contenu a réellement changé');
        $nouveau = Miniature::cheminApercuPdf($this->piece($fiche2), $this->cache());
        self::assertNotSame($ancien, $nouveau, 'la nouvelle empreinte a une nouvelle clé');
        self::assertFileDoesNotExist($nouveau);
        self::assertSame('ANCIEN-PDF', (string) file_get_contents($ancien), 'le cache de l’ancienne version est conservé');
    }

    public function testLeRattrapageConvertitLaNouvelleVersionEtVideLaFile(): void
    {
        $this->sofficeFactice();
        $id = $this->deposer('note.docx', 'Version une');
        $v2 = $this->pieceADeposer('note-v2.docx', '');
        OfficeFictif::docx($v2, '<w:p><w:r><w:t>Version deux</w:t></w:r></w:p>');
        $this->depot->remplacerContenu($id, $v2, 'test');

        $service = new RattrapageApercus($this->config);
        $etat = $service->lancer('test');
        self::assertSame('en_cours', $etat['etat']);
        self::assertSame(1, $etat['total']);

        $etat = $service->avancer((int) $etat['id'], 10);

        self::assertSame('termine', $etat['etat']);
        self::assertSame(1, $etat['generes']);
        self::assertSame(0, $etat['erreurs']);
        $fiche = $this->depot->fiche($id);
        $cache = Miniature::cheminApercuPdf($this->piece($fiche), $this->cache());
        self::assertFileExists($cache);
        self::assertStringStartsWith('%PDF-', (string) file_get_contents($cache));
        self::assertSame([], FileApercus::enAttente($this->config), 'la file est vidée une fois la conversion faite');
        self::assertSame('termine', $service->etat()['etat'] ?? '');
    }

    public function testSansLibreOfficeLAbsenceEstNommeeSansErreurNiCache(): void
    {
        $id = $this->deposer('note.docx', 'Version une');
        $fiche = $this->depot->fiche($id);
        $piece = $this->piece($fiche);
        $cache = Miniature::cheminApercuPdf($piece, $this->cache());
        $absent = $this->racine . '/absent/soffice';
        $avant = getenv('LIBREOFFICE_CHEMIN');
        putenv('LIBREOFFICE_CHEMIN=' . $absent);
        Outils::configurer($absent);
        try {
            $raison = (new Miniature())->genererApercuPdf($piece, $cache);

            self::assertSame(Outils::MSG_LIBREOFFICE, $raison);
            self::assertFileDoesNotExist($cache, 'aucun cache vide n’est publié');

            $bilan = (new RattrapageApercus($this->config))->executer(10);
            self::assertSame(1, $bilan['sans_outil'], 'le rattrapage distingue l’absence d’outil d’une erreur');
            self::assertSame(0, $bilan['erreurs']);
        } finally {
            $avant === false ? putenv('LIBREOFFICE_CHEMIN') : putenv('LIBREOFFICE_CHEMIN=' . $avant);
            Outils::reinitialiser();
        }
    }

    public function testUneSeuleConversionALaFois(): void
    {
        $this->sofficeLent();
        $id = $this->deposer('note.docx', 'Version une');
        $piece = $this->piece($this->depot->fiche($id));
        $cache = Miniature::cheminApercuPdf($piece, $this->cache());
        if (!is_dir(dirname($cache))) {
            mkdir(dirname($cache), 0777, true);
        }
        $verrou = fopen(dirname($cache) . '/.conversion.lock', 'c');
        self::assertIsResource($verrou);
        self::assertTrue(flock($verrou, LOCK_EX | LOCK_NB), 'le verrou de conversion est posé pour l’oracle');

        try {
            $raison = Outils::versPdf($piece->chemin, $cache);
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }

        self::assertSame(Outils::MSG_CONVERSION_EN_COURS, $raison, 'une conversion déjà en cours est dite, pas tentée en parallèle');
        self::assertFileDoesNotExist($cache);
    }

    private function deposer(string $nom, string $texte): int
    {
        $source = $this->pieceADeposer($nom, '');
        OfficeFictif::docx($source, '<w:p><w:r><w:t>' . $texte . '</w:t></w:r></w:p>');

        return $this->depot->deposer($source, [
            'titre' => 'Note fictive', 'type' => 'Autre', 'statut' => 'a_controler', 'source' => 'test',
        ]);
    }

    /** @param array<string, mixed> $fiche */
    private function piece(array $fiche): Piece
    {
        $chemin = (string) $fiche['chemin_relatif'];
        $extension = strtolower(pathinfo($chemin, PATHINFO_EXTENSION));

        return new Piece((int) $fiche['id'], $this->depot->cheminAbsolu($chemin),
            (string) ($fiche['titre'] ?? ''), 'bureautique', $extension, 1, (string) ($fiche['empreinte'] ?? ''));
    }

    private function cache(): string
    {
        return Miniature::dossierDepuisRacine($this->config->chemin('STORAGE_ROOT', 'storage/documents'));
    }

    /** Faux LibreOffice : écrit le PDF attendu, immédiatement. */
    private function sofficeFactice(): void
    {
        $this->ecrireSoffice(false);
    }

    /** Faux LibreOffice : attend un peu, pour prouver le verrou « une conversion à la fois ». */
    private function sofficeLent(): void
    {
        $this->ecrireSoffice(true);
    }

    private function ecrireSoffice(bool $lent): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $script = $lent
                ? "@echo off\r\nping -n 3 127.0.0.1 >NUL\r\n" . $this->corpsWindows()
                : $this->corpsWindows();
            file_put_contents($this->bin . '/soffice.bat', $script);
        } else {
            $script = $lent
                ? "#!/bin/sh\nsleep 2\n" . $this->corpsUnix()
                : "#!/bin/sh\n" . $this->corpsUnix();
            file_put_contents($this->bin . '/soffice', $script);
            chmod($this->bin . '/soffice', 0755);
        }
        Outils::reinitialiser();
    }

    private function corpsWindows(): string
    {
        return <<<'BAT'
@echo off
setlocal
set "OUT="
set "SRC="
:boucle
if "%~1"=="" goto fin
if "%~1"=="--outdir" (
  set "OUT=%~2"
  shift
  shift
  goto boucle
)
set "SRC=%~1"
shift
goto boucle
:fin
for %%F in ("%SRC%") do set "NOM=%%~nF"
> "%OUT%\%NOM%.pdf" echo %%PDF-1.4
>> "%OUT%\%NOM%.pdf" echo %%EOF
BAT;
    }

    private function corpsUnix(): string
    {
        return <<<'SH'
out=""
src=""
while [ $# -gt 0 ]; do
  case "$1" in
    --outdir) out="$2"; shift 2 ;;
    *) src="$1"; shift ;;
  esac
done
nom=$(basename "$src")
nom=${nom%.*}
{
  echo '%PDF-1.4'
  echo '%%EOF'
} > "$out/$nom.pdf"
SH;
    }
}
