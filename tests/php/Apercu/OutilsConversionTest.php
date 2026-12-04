<?php

declare(strict_types=1);

namespace Ged\Tests\Apercu;

use Ged\Apercu\Outils;
use Ged\Tests\Ingestion\OfficeFictif;
use PHPUnit\Framework\TestCase;

/**
 * Conversion bureautique → PDF sans interface (lot v5-texte-office).
 *
 * Aucun LibreOffice n'est exigé sur le poste de test : un faux exécutable `soffice` est posé en tête du
 * PATH. Il reçoit la ligne de commande réelle de `Outils::versPdf()` (donc `--headless`, `--convert-to
 * pdf`, `--outdir`), écrit le PDF attendu dans le dossier de sortie et laisse une trace des options
 * reçues. Les oracles couvrent trois comportements : la commande sans interface, la publication atomique
 * quand deux conversions du même document se croisent, et la trace d'un échec de conversion.
 */
final class OutilsConversionTest extends TestCase
{
    private string $dossier;
    private string $bin;
    private string|false $pathAvant;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-outils-' . bin2hex(random_bytes(4));
        $this->bin = $this->dossier . '/bin';
        mkdir($this->bin, 0777, true);
        $this->pathAvant = getenv('PATH');
        putenv('PATH=' . $this->bin . PATH_SEPARATOR . (string) $this->pathAvant);
        self::oublierOutils();
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . ($this->pathAvant === false ? '' : $this->pathAvant));
        self::oublierOutils();
        $this->supprimer($this->dossier);
    }

    public function testLaConversionInvoqueLibreOfficeSansInterfaceEtPublieUnPdfComplet(): void
    {
        $this->fauxSoffice(false);
        $source = $this->source();
        $pdf = $this->dossier . '/.apercu/77.apercu.pdf';
        mkdir(dirname($pdf), 0777, true);

        $raison = Outils::versPdf($source, $pdf);

        self::assertNull($raison);
        self::assertFileExists($pdf);
        $contenu = (string) file_get_contents($pdf);
        self::assertStringContainsString('HEADLESS=1', $contenu, 'LibreOffice est lancé sans interface');
        self::assertStringContainsString('CONVERT=pdf', $contenu, 'la conversion demandée est bien le PDF');
        self::assertSame([], glob(dirname($pdf) . '/*.tmp') ?: [], 'aucun temporaire ne reste après publication');
    }

    /**
     * Deux processus peuvent convertir le même document en même temps (ingestion et `tache.php apercus`,
     * ou deux requêtes d'aperçu). Le premier PDF publié fait foi : une conversion plus lente ne doit
     * jamais écraser le cache ni publier un fichier à moitié copié.
     */
    public function testDeuxConversionsSimultaneesNeSecrasentPasDansLeCache(): void
    {
        $this->fauxSoffice(false);
        $source = $this->source();
        $pdf = $this->dossier . '/.apercu/77.apercu.pdf';
        mkdir(dirname($pdf), 0777, true);
        file_put_contents($pdf, 'PREMIER-PUBLIE');

        $raison = Outils::versPdf($source, $pdf);

        self::assertNull($raison);
        self::assertSame('PREMIER-PUBLIE', (string) file_get_contents($pdf), 'le cache déjà publié fait foi');
        self::assertSame([], glob(dirname($pdf) . '/*.tmp') ?: [], 'aucun temporaire ne reste après la course');
    }

    public function testUnEchecDeConversionLaisseUneTraceAvecLaSortieDeLOutil(): void
    {
        $this->fauxSoffice(true);
        $source = $this->source();
        $pdf = $this->dossier . '/.apercu/77.apercu.pdf';
        mkdir(dirname($pdf), 0777, true);
        $journal = $this->dossier . '/error.log';
        $journalAvant = ini_get('error_log');
        ini_set('error_log', $journal);
        try {
            $raison = Outils::versPdf($source, $pdf);
        } finally {
            ini_set('error_log', $journalAvant === false ? '' : $journalAvant);
        }

        self::assertSame(Outils::MSG_CONVERSION, $raison);
        self::assertFileDoesNotExist($pdf, 'aucun cache ne doit être publié');
        $trace = is_file($journal) ? (string) file_get_contents($journal) : '';
        self::assertStringContainsString('ECHEC-SIMULE', $trace, 'la sortie de l’outil est tracée');
        self::assertStringContainsString('note.docx', $trace, 'la pièce concernée est nommée dans la trace');
    }

    private function source(): string
    {
        $source = $this->dossier . '/entree/note.docx';
        if (!is_dir(dirname($source))) {
            mkdir(dirname($source), 0777, true);
        }
        OfficeFictif::docx($source, '<w:p><w:r><w:t>Note fictive</w:t></w:r></w:p>');

        return $source;
    }

    /**
     * Faux LibreOffice : reçoit les mêmes arguments que le vrai, écrit un PDF contenant les options
     * reçues (`HEADLESS=1 CONVERT=pdf`), ou seulement un diagnostic quand `$echec` est vrai.
     */
    private function fauxSoffice(bool $echec): void
    {
        $script = PHP_OS_FAMILY === 'Windows'
            ? $this->scriptWindows($echec)
            : $this->scriptUnix($echec);
        if (PHP_OS_FAMILY === 'Windows') {
            file_put_contents($this->bin . '/soffice.bat', str_replace("\n", "\r\n", $script));
        } else {
            file_put_contents($this->bin . '/soffice', $script);
            chmod($this->bin . '/soffice', 0755);
        }
    }

    private function scriptWindows(bool $echec): string
    {
        if ($echec) {
            return "@echo off\necho ECHEC-SIMULE\nexit /b 0\n";
        }

        return <<<'BAT'
@echo off
setlocal
set "OUT="
set "SRC="
set "HEADLESS=0"
set "CONVERT="
:boucle
if "%~1"=="" goto fin
if "%~1"=="--outdir" (
  set "OUT=%~2"
  shift
  shift
  goto boucle
)
if "%~1"=="--headless" set "HEADLESS=1"
if "%~1"=="--convert-to" set "CONVERT=%~2"
set "SRC=%~1"
shift
goto boucle
:fin
for %%F in ("%SRC%") do set "NOM=%%~nF"
> "%OUT%\%NOM%.pdf" echo %%PDF-1.4
>> "%OUT%\%NOM%.pdf" echo HEADLESS=%HEADLESS% CONVERT=%CONVERT%
>> "%OUT%\%NOM%.pdf" echo %%%%EOF
BAT;
    }

    private function scriptUnix(bool $echec): string
    {
        if ($echec) {
            return "#!/bin/sh\necho ECHEC-SIMULE\nexit 0\n";
        }

        return <<<'SH'
#!/bin/sh
out=""
src=""
headless=0
convert=""
while [ $# -gt 0 ]; do
  case "$1" in
    --outdir) out="$2"; shift 2 ;;
    --headless) headless=1; shift ;;
    --convert-to) convert="$2"; shift 2 ;;
    *) src="$1"; shift ;;
  esac
done
nom=$(basename "$src")
nom=${nom%.*}
{
  echo '%PDF-1.4'
  echo "HEADLESS=$headless CONVERT=$convert"
  echo '%%EOF'
} > "$out/$nom.pdf"
SH;
    }

    /** Le cache statique d'`Outils` garde le premier binaire trouvé : on l'oublie entre deux oracles. */
    private static function oublierOutils(): void
    {
        $cache = new \ReflectionProperty(Outils::class, 'cache');
        $cache->setAccessible(true);
        $cache->setValue(null, []);
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($chemin);
    }
}
