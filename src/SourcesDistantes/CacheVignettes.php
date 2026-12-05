<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Cache borné des vignettes. Le plafond global (`SOURCES_CACHE_GO`, 2 Go par défaut) est appliqué
 * par éviction LRU : la plus ancienne utilisation part la première. Une vignette est un artefact
 * reconstructible (SVG de type/nom tant que le serveur n'a pas de moteur d'image) : sa place est
 * suivie en base, son fichier vit sous `var/cache/sources-distantes/`, jamais dans le fonds.
 */
final class CacheVignettes
{
    private readonly string $dossier;
    private readonly int $quotaOctets;
    private readonly int $vignetteMaxOctets;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        ?string $dossier = null,
        ?int $quotaOctets = null,
    ) {
        $this->dossier = rtrim(str_replace('\\', '/', $dossier
            ?? $config->chemin('SOURCES_CACHE_DOSSIER', 'var/cache/sources-distantes')), '/');
        $this->quotaOctets = $quotaOctets ?? $this->quotaDepuisConfig();
        $this->vignetteMaxOctets = max(1, (int) $config->get('SOURCES_VIGNETTE_MAX_KO', '256')) * 1024;
    }

    public function dossier(): string
    {
        return $this->dossier;
    }

    public function quotaOctets(): int
    {
        return $this->quotaOctets;
    }

    /**
     * @return array{chemin:string, octets:int, evincees:int}
     */
    public function poser(int $sourceId, string $elementId, string $nom, string $mime, ?string $contenu = null): array
    {
        $contenu ??= $this->svg($nom, $mime);
        if (strlen($contenu) > $this->vignetteMaxOctets) {
            throw new RuntimeException(sprintf('vignette refusée : %d octets dépassent le plafond de %d octets',
                strlen($contenu), $this->vignetteMaxOctets));
        }
        if (!is_dir($this->dossier) && !@mkdir($this->dossier, 0775, true) && !is_dir($this->dossier)) {
            throw new RuntimeException('cache de vignettes : dossier impossible à créer');
        }
        $nomFichier = hash('sha256', $sourceId . '|' . $elementId) . '.svg';
        $absolu = $this->dossier . '/' . $nomFichier;
        if (@file_put_contents($absolu, $contenu, LOCK_EX) === false) {
            throw new RuntimeException('cache de vignettes : écriture impossible');
        }
        $octets = (int) filesize($absolu);
        $this->pdo->prepare('INSERT INTO sources_cache (source_id, element_id, chemin, octets, derniere_utilisation, evince_le)'
            . ' VALUES (?, ?, ?, ?, NOW(6), NULL) ON DUPLICATE KEY UPDATE octets = VALUES(octets),'
            . ' derniere_utilisation = NOW(6), evince_le = NULL')
            ->execute([$sourceId, mb_substr($elementId, 0, 255), $absolu, $octets]);
        $evincees = $this->evincer();
        $this->pdo->prepare('UPDATE sources_elements SET vignette_chemin = ?, vignette_octets = ?'
            . ' WHERE source_id = ? AND element_id = ?')->execute([$absolu, $octets, $sourceId, $elementId]);

        return ['chemin' => $absolu, 'octets' => $octets, 'evincees' => $evincees];
    }

    /** Lit une vignette et la marque comme récemment utilisée. */
    public function lire(string $chemin): ?string
    {
        $requete = $this->pdo->prepare('SELECT octets FROM sources_cache WHERE chemin = ? AND evince_le IS NULL');
        $requete->execute([$chemin]);
        if ($requete->fetchColumn() === false || !is_file($chemin)) {
            return null;
        }
        $this->pdo->prepare('UPDATE sources_cache SET derniere_utilisation = NOW(6) WHERE chemin = ?')->execute([$chemin]);
        $contenu = @file_get_contents($chemin);

        return is_string($contenu) ? $contenu : null;
    }

    public function occupation(): int
    {
        return (int) $this->pdo->query('SELECT COALESCE(SUM(octets), 0) FROM sources_cache WHERE evince_le IS NULL')
            ->fetchColumn();
    }

    /** Évince les plus anciennes jusqu'à repasser sous le plafond. Rend le nombre d'artefacts évincés. */
    public function evincer(?int $quota = null): int
    {
        $quota ??= $this->quotaOctets;
        $total = $this->occupation();
        if ($total <= $quota) {
            return 0;
        }
        $evincees = 0;
        $requete = $this->pdo->query('SELECT id, chemin, octets FROM sources_cache WHERE evince_le IS NULL'
            . ' ORDER BY derniere_utilisation ASC, id ASC');
        while ($ligne = $requete->fetch(PDO::FETCH_ASSOC)) {
            if ($total <= $quota) {
                break;
            }
            $chemin = (string) $ligne['chemin'];
            if (is_file($chemin)) {
                @unlink($chemin);
            }
            $total -= (int) $ligne['octets'];
            $this->pdo->prepare('UPDATE sources_cache SET evince_le = NOW(), octets = 0 WHERE id = ?')
                ->execute([(int) $ligne['id']]);
            ++$evincees;
        }

        return $evincees;
    }

    /** Vide le cache (artefacts seulement) : les lignes restent comme trace, marquées évincées. */
    public function vider(): int
    {
        $requete = $this->pdo->query('SELECT id, chemin FROM sources_cache WHERE evince_le IS NULL');
        $n = 0;
        while ($ligne = $requete->fetch(PDO::FETCH_ASSOC)) {
            $chemin = (string) $ligne['chemin'];
            if (is_file($chemin)) {
                @unlink($chemin);
            }
            $this->pdo->prepare('UPDATE sources_cache SET evince_le = NOW(), octets = 0 WHERE id = ?')
                ->execute([(int) $ligne['id']]);
            ++$n;
        }

        return $n;
    }

    /** @return array{occupation:int, quota:int, artefacts:int, dossier:string} */
    public function etat(): array
    {
        try {
            $artefacts = (int) $this->pdo->query('SELECT COUNT(*) FROM sources_cache WHERE evince_le IS NULL')->fetchColumn();

            return ['occupation' => $this->occupation(), 'quota' => $this->quotaOctets,
                'artefacts' => $artefacts, 'dossier' => $this->dossier];
        } catch (Throwable) {
            return ['occupation' => 0, 'quota' => $this->quotaOctets, 'artefacts' => 0, 'dossier' => $this->dossier];
        }
    }

    private function quotaDepuisConfig(): int
    {
        $go = (float) $this->config->get('SOURCES_CACHE_GO', '2');
        if ($go <= 0) {
            $go = 2.0;
        }

        return (int) round($go * 1024 * 1024 * 1024);
    }

    private function svg(string $nom, string $mime): string
    {
        $nom = mb_substr(trim($nom), 0, 60);
        $nom = htmlspecialchars($nom !== '' ? $nom : 'Document', ENT_QUOTES | ENT_XML1, 'UTF-8');
        $mime = htmlspecialchars(mb_substr($mime !== '' ? $mime : 'fichier', 0, 40), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $initiale = mb_strtoupper(mb_substr($nom, 0, 1));

        return '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="200" viewBox="0 0 160 200" role="img"'
            . ' aria-label="' . $nom . '"><rect width="160" height="200" rx="10" fill="#f3f3f3"/>'
            . '<rect x="18" y="18" width="124" height="164" rx="6" fill="#ffffff" stroke="#d1d1d1"/>'
            . '<text x="80" y="94" text-anchor="middle" font-family="Segoe UI, sans-serif" font-size="42"'
            . ' fill="#0f6cbd">' . $initiale . '</text>'
            . '<text x="80" y="128" text-anchor="middle" font-family="Segoe UI, sans-serif" font-size="11"'
            . ' fill="#616161">' . $mime . '</text></svg>';
    }
}
