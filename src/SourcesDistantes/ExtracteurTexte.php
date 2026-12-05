<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use RuntimeException;

/**
 * Extraction du texte d'un flux distant. Le contenu est copié dans un fichier temporaire borné
 * (jamais dans une chaîne PHP), l'empreinte SHA-256 est calculée pendant la copie, le texte est
 * extrait (texte brut, HTML, PDF via `pdftotext` ou repli), puis le fichier temporaire est TOUJOURS
 * supprimé. Le fichier entier n'est jamais conservé sur disque.
 */
final class ExtracteurTexte
{
    private readonly int $maxOctets;
    private readonly int $maxTexteOctets;

    public function __construct(private readonly Config $config)
    {
        $this->maxOctets = max(1, (int) $config->get('SOURCES_CONTENU_MAX_MO', '100')) * 1024 * 1024;
        $this->maxTexteOctets = max(1, (int) $config->get('SOURCES_TEXTE_MAX_KO', '2048')) * 1024;
    }

    /**
     * @return array{texte:string, empreinte:string, octets:int, tronque:bool}
     */
    public function extraire(FluxContenu $flux, string $mime): array
    {
        $temporaire = tempnam(sys_get_temp_dir(), 'gedv2-source-extraction-');
        if ($temporaire === false) {
            throw new RuntimeException('extraction : fichier temporaire indisponible');
        }
        $sortie = fopen($temporaire, 'wb');
        if ($sortie === false) {
            @unlink($temporaire);
            throw new RuntimeException('extraction : fichier temporaire illisible');
        }
        $hash = hash_init('sha256');
        $octets = 0;
        $tronque = false;
        try {
            $entree = $flux->ressource();
            while (!feof($entree)) {
                $bloc = fread($entree, 65536);
                if ($bloc === false || $bloc === '') {
                    break;
                }
                if ($octets + strlen($bloc) > $this->maxOctets) {
                    $bloc = substr($bloc, 0, max(0, $this->maxOctets - $octets));
                    $tronque = true;
                }
                if ($bloc === '') {
                    break;
                }
                fwrite($sortie, $bloc);
                hash_update($hash, $bloc);
                $octets += strlen($bloc);
                if ($tronque) {
                    break;
                }
            }
            fclose($sortie);
            $sortie = null;
            $texte = $this->lireTexte($temporaire, $mime);

            return [
                'texte' => mb_substr($texte, 0, $this->maxTexteOctets),
                'empreinte' => hash_final($hash),
                'octets' => $octets,
                'tronque' => $tronque || mb_strlen($texte) > $this->maxTexteOctets,
            ];
        } finally {
            if (is_resource($sortie)) {
                fclose($sortie);
            }
            if (is_file($temporaire)) {
                @unlink($temporaire);
            }
            $flux->fermer();
        }
    }

    private function lireTexte(string $fichier, string $mime): string
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        if (in_array($mime, ['text/html', 'application/xhtml+xml'], true)) {
            return $this->nettoyer(strip_tags((string) @file_get_contents($fichier)));
        }
        if ($this->estTexte($mime)) {
            return $this->nettoyer((string) @file_get_contents($fichier));
        }
        if ($mime === 'application/pdf') {
            return $this->depuisPdf($fichier);
        }
        if (str_contains($mime, 'wordprocessingml') || str_contains($mime, 'spreadsheetml')
            || str_contains($mime, 'presentationml') || $mime === 'application/zip') {
            return $this->depuisOffice($fichier);
        }

        // Type inconnu : on ne prétend pas avoir lu un texte. L'élément reste cherchable par son nom.
        return '';
    }

    private function estTexte(string $mime): bool
    {
        return str_starts_with($mime, 'text/') || in_array($mime, [
            'application/json', 'application/xml', 'application/csv', 'application/x-ndjson',
            'application/x-yaml', 'application/javascript',
        ], true);
    }

    private function depuisPdf(string $fichier): string
    {
        $binaire = trim((string) $this->config->get('PDFTOTEXT_BINAIRE', 'pdftotext'));
        if ($binaire !== '' && $this->binaireDisponible($binaire)) {
            $commande = escapeshellarg($binaire) . ' -layout -enc UTF-8 ' . escapeshellarg($fichier) . ' - 2>/dev/null';
            $sortie = @shell_exec($commande);
            if (is_string($sortie) && trim($sortie) !== '') {
                return $this->nettoyer($sortie);
            }
        }

        // Repli sans moteur : les chaînes de texte d'un PDF non compressé. Un PDF scanné n'a pas de
        // texte : l'OCR appartient à l'ingestion, jamais à une lecture de flux distante.
        $brut = (string) @file_get_contents($fichier);
        $morceaux = [];
        if (preg_match_all('/\((?:\\\\.|[^\\\\)]){3,}\)\s*Tj/s', $brut, $trouves) > 0) {
            foreach ($trouves[0] as $trouve) {
                $morceaux[] = substr($trouve, 1, -3);
            }
        }

        return $this->nettoyer(implode(' ', $morceaux));
    }

    private function depuisOffice(string $fichier): string
    {
        if (!class_exists('ZipArchive')) {
            return '';
        }
        $zip = new \ZipArchive();
        if ($zip->open($fichier) !== true) {
            return '';
        }
        $morceaux = [];
        try {
            foreach (['word/document.xml', 'xl/sharedStrings.xml', 'ppt/slides/slide1.xml'] as $nom) {
                $contenu = $zip->getFromName($nom);
                if (is_string($contenu) && $contenu !== '') {
                    $morceaux[] = strip_tags(str_replace(['<w:p', '</w:p>', '<a:p', '</a:p>'], ["\n<w:p", "</w:p>\n", "\n<a:p", "</a:p>\n"], $contenu));
                }
            }
        } finally {
            $zip->close();
        }

        return $this->nettoyer(implode("\n", $morceaux));
    }

    private function binaireDisponible(string $binaire): bool
    {
        if (str_contains($binaire, '/') || str_contains($binaire, '\\')) {
            return is_file($binaire) && is_executable($binaire);
        }
        $commande = DIRECTORY_SEPARATOR === '\\' ? 'where ' : 'command -v ';
        $sortie = @shell_exec($commande . escapeshellarg($binaire) . ' 2>/dev/null');

        return is_string($sortie) && trim($sortie) !== '';
    }

    private function nettoyer(string $texte): string
    {
        $texte = str_replace("\0", '', $texte);
        $texte = preg_replace('/[ \t]+/u', ' ', $texte) ?? $texte;
        $texte = preg_replace("/\n{3,}/", "\n\n", $texte) ?? $texte;

        return trim($texte);
    }
}
