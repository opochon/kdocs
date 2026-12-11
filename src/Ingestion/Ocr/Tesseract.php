<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

use Ged\Config;
use Ged\Ingestion\ProcessusBorne;
use Ged\Ingestion\TexteOcr;

/**
 * Tesseract local (niveau 0 si installé). Le binaire est lancé sous `ProcessusBorne` : délai borné,
 * arrêt de l'arbre de processus, jamais un tuyau qui bloque. Une page PDF est d'abord rendue en PNG.
 */
final class Tesseract implements MoteurOcr
{
    public function __construct(
        private readonly Config $config,
        private readonly ?string $binaire = null,
    ) {
    }

    public function nom(): string
    {
        return 'Tesseract';
    }

    public function disponible(): bool
    {
        $binaire = $this->binaireEffectif();

        return Disponibilite::verifier('tesseract:' . $binaire, static function () use ($binaire): bool {
            if ($binaire === '') {
                return false;
            }
            $r = ProcessusBorne::executer([$binaire, '--version'], 10);

            return str_contains(mb_strtolower($r['sortie']), 'tesseract');
        });
    }

    public function lireFichier(string $fichier): ?array
    {
        if (!$this->disponible()) {
            return null;
        }
        $pages = $this->pages($fichier);
        if ($pages === null) {
            return null;
        }
        $textes = [];
        for ($page = 1; $page <= $pages; $page++) {
            $texte = $this->lirePage($fichier, $page);
            if ($texte === null) {
                return null;
            }
            $textes[] = $texte;
        }

        return $textes;
    }

    public function lirePage(string $fichier, int $page): ?string
    {
        if (!$this->disponible()) {
            return null;
        }
        $dossier = sys_get_temp_dir() . '/gedv2-ocr-' . bin2hex(random_bytes(4));
        $image = RenduPage::png($fichier, $page, $dossier);
        if ($image === null) {
            return null;
        }
        $r = ProcessusBorne::executer([
            $this->binaireEffectif(), $image, 'stdout',
            '-l', $this->config->get('TESSERACT_LANGUES', 'fra+deu+ita+eng'),
        ], max(5, (int) $this->config->get('TESSERACT_DELAI_S', '120')));
        // Une IMAGE (photo de téléphone, JPEG scanné) est rendue par `RenduPage::png` en rendant le
        // fichier LUI-MÊME : l'ancien `unlink` supprimait donc la pièce après lecture. Le lot était
        // découpé, mais le rangement ne trouvait plus `pieces/<id>/piece-1.jpg` (photo perdue, constat 9).
        if ($image !== $fichier) {
            @unlink($image);
        }
        @rmdir($dossier);
        if ($r['interrompu'] || $r['code'] !== 0) {
            return null;
        }

        return TexteOcr::postTraiter($r['sortie']) ?? '';
    }

    public function pages(string $fichier): ?int
    {
        return RenduPage::pages($fichier);
    }

    private function binaireEffectif(): string
    {
        return trim($this->binaire ?? $this->config->get('TESSERACT_BINAIRE', 'tesseract'));
    }
}
