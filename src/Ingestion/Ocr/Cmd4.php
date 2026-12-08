<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

use Ged\Config;
use Ged\Ingestion\ProcessusBorne;

/**
 * Greffon CMD v4 (facultatif) : utilisé seulement si `CMD4_RACINE` est configuré et si le module
 * Python répond. Absent, il ne casse rien — les autres moteurs continuent.
 */
final class Cmd4 implements MoteurOcr
{
    public function __construct(private readonly Config $config)
    {
    }

    public function nom(): string
    {
        return 'CMD v4';
    }

    public function configure(): bool
    {
        return $this->racine() !== '';
    }

    public function disponible(): bool
    {
        if (!$this->configure()) {
            return false;
        }

        return Disponibilite::verifier($this->cleDisponibilite(), function (): bool {
            $r = ProcessusBorne::executer([$this->python(), '-c', 'import cmd4_ingest'], 20, $this->racine());

            return $r['code'] === 0 && !$r['interrompu'];
        });
    }

    /** Clé de cache partagée avec l’écran d’état : un GET ne lance aucune sonde. */
    public function cleDisponibilite(): string
    {
        return 'cmd4:' . $this->racine() . ':' . $this->python();
    }

    public function lireFichier(string $fichier): ?array
    {
        if (!$this->disponible() || !is_file($fichier)) {
            return null;
        }
        $sortie = sys_get_temp_dir() . '/gedv2-cmd4-' . bin2hex(random_bytes(4));
        @mkdir($sortie, 0775, true);
        $r = ProcessusBorne::executer([$this->python(), '-X', 'utf8', '-m', 'cmd4_ingest',
            '--out-dir', $sortie, 'ingest', $fichier], max(10, (int) $this->config->get('CMD4_DELAI_S', '900')),
            $this->racine());
        $textes = self::textes($r['sortie']);
        array_map(static fn (string $f): bool => @unlink($f), glob($sortie . '/*') ?: []);
        @rmdir($sortie);

        return $textes === [] ? null : $textes;
    }

    public function lirePage(string $fichier, int $page): ?string
    {
        $textes = $this->lireFichier($fichier);

        return $textes === null ? null : ($textes[max(0, $page - 1)] ?? null);
    }

    public function pages(string $fichier): ?int
    {
        return RenduPage::pages($fichier);
    }

    /** @return list<string> */
    private static function textes(string $sortie): array
    {
        $direct = json_decode($sortie, true);
        if (!is_array($direct) || !is_array($direct['documents'] ?? null)) {
            return [];
        }
        $textes = [];
        foreach ($direct['documents'] as $document) {
            if (is_array($document) && is_string($document['text'] ?? null)) {
                $textes[] = (string) $document['text'];
            }
        }

        return $textes;
    }

    private function racine(): string
    {
        $racine = trim($this->config->get('CMD4_RACINE'));
        if ($racine === '') {
            $racine = trim($this->config->get('CMD4_PRODUIT'));
        }

        return $racine !== '' && is_dir($racine) ? $racine : '';
    }

    private function python(): string
    {
        $python = trim($this->config->get('CMD4_PYTHON'));

        return $python !== '' ? $python : (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
    }
}
