<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;
use Ged\Socle\Registre;
use Ged\Sources\Montages;

/**
 * SOURCES DU DÉPÔT SURVEILLÉ — déclarations persistées dans le fonds (`.ged/depot-sources.json`).
 *
 * Une source est un dossier surveillé (scanner, export comptable) ou la boîte e-mail de dépôt :
 * dossier, règle de destination, types acceptés, doublons, OCR, séparation des lots. L'écran peut la
 * créer ou la modifier ; rien n'est jamais effacé (une source se suspend). La veille elle-même est
 * suspendable globalement, et l'adresse e-mail vient de la configuration réelle.
 */
final class Sources
{
    private const REGISTRE = 'depot-sources';

    public function __construct(private readonly Config $config)
    {
    }

    /** La veille est-elle active ? (vrai par défaut, une source suspendue ne bloque pas les autres). */
    public function active(): bool
    {
        $etat = $this->etat();

        return (bool) $etat['actif'];
    }

    public function suspendre(bool $suspendue): void
    {
        (new Registre($this->config))->modifier(self::REGISTRE, static function (array $etat) use ($suspendue): array {
            $etat['actif'] = !$suspendue;

            return $etat;
        }, ['actif' => true, 'sources' => []]);
    }

    /** @return list<array<string, mixed>> */
    public function lister(): array
    {
        return $this->etat()['sources'];
    }

    /**
     * Crée ou remplace UNE source (identifiée par `id`, à défaut par le nom). Rend la liste complète.
     *
     * @param array<string, mixed> $source
     * @return list<array<string, mixed>>
     */
    public function enregistrer(array $source): array
    {
        $propre = self::normaliser($this->modeParDefaut($source));
        if ($propre === null) {
            throw new \RuntimeException('source invalide : nommez la source et indiquez son dossier');
        }
        $etat = (new Registre($this->config))->modifier(self::REGISTRE, static function (array $etat) use ($propre): array {
            $sources = is_array($etat['sources'] ?? null) ? array_values($etat['sources']) : [];
            foreach ($sources as $index => $existante) {
                if (($existante['id'] ?? '') === $propre['id']) {
                    // L'état actif est conservé quand le formulaire ne le porte pas.
                    if (!array_key_exists('actif', $propre)) {
                        $propre['actif'] = (bool) ($existante['actif'] ?? true);
                    }
                    $sources[$index] = $propre;
                    $etat['sources'] = $sources;

                    return $etat;
                }
            }
            if (!array_key_exists('actif', $propre)) {
                $propre['actif'] = true;
            }
            $etat['sources'] = [...$sources, $propre];

            return $etat;
        }, ['actif' => true, 'sources' => []]);

        return $this->normaliserListe($etat['sources'] ?? []);
    }

    /**
     * Toute source distante (CIFS/SMB, UNC ou montage introuvable) est en lecture seule par défaut.
     * La présence explicite de `lecture_seule` (formulaire ou installateur) est la seule à permettre
     * l'écriture.
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function modeParDefaut(array $source): array
    {
        if (array_key_exists('lecture_seule', $source)) {
            return $source;
        }
        $chemin = trim(str_replace('\\', '/', (string) ($source['chemin'] ?? '')));
        if ($chemin === '') {
            return $source;
        }
        $resolu = str_starts_with($chemin, '/')
            ? $chemin
            : rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/')
                . '/' . ltrim($chemin, '/');
        if (Montages::systeme()->estDistant($resolu)) {
            $source['lecture_seule'] = true;
        }

        return $source;
    }

    /** Adresse e-mail de dépôt réellement configurée, ou null (l'écran ne l'invente jamais). */
    public function adresseDepot(): ?string
    {
        $adresse = trim($this->config->get('INGESTION_ADRESSE'));

        return $adresse === '' ? null : $adresse;
    }

    /**
     * @return array{actif:bool, sources:list<array<string, mixed>>}
     */
    private function etat(): array
    {
        try {
            $etat = (new Registre($this->config))->lire(self::REGISTRE, ['actif' => true, 'sources' => []]);
        } catch (\Throwable $e) {
            // Un registre illisible ne casse pas la veille : l'écran signale l'absence de sources.
            error_log('sources du dépôt : registre illisible — ' . $e->getMessage());
            $etat = ['actif' => true, 'sources' => []];
        }

        return [
            'actif' => (bool) ($etat['actif'] ?? true),
            'sources' => $this->normaliserListe($etat['sources'] ?? []),
        ];
    }

    /**
     * @param mixed $sources
     * @return list<array<string, mixed>>
     */
    private function normaliserListe(mixed $sources): array
    {
        if (!is_array($sources)) {
            return [];
        }
        $liste = [];
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            $propre = self::normaliser($source);
            if ($propre !== null) {
                $propre['actif'] ??= true;
                $liste[] = $propre;
            }
        }

        return $liste;
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>|null
     */
    private static function normaliser(array $source): ?array
    {
        $nom = trim((string) ($source['nom'] ?? ''));
        $chemin = trim((string) ($source['chemin'] ?? ''));
        if ($nom === '' || $chemin === '') {
            return null;
        }
        $id = trim((string) ($source['id'] ?? ''));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $id) !== 1) {
            $id = self::slug($nom);
        }
        $destination = (string) ($source['destination'] ?? 'a_traiter');
        if (!in_array($destination, ['a_traiter', 'dossier', 'type'], true)) {
            $destination = 'a_traiter';
        }
        $doublons = (string) ($source['doublons'] ?? 'signaler');
        if (!in_array($doublons, ['signaler', 'version'], true)) {
            $doublons = 'signaler';
        }
        $propre = [
            'id' => $id,
            'nom' => mb_substr($nom, 0, 120),
            'chemin' => mb_substr($chemin, 0, 500),
            'regle' => mb_substr(trim((string) ($source['regle'] ?? '')), 0, 160),
            'destination' => $destination,
            'fichiers' => mb_substr(trim((string) ($source['fichiers'] ?? 'PDF, JPG, PNG, TIFF, DOCX, XLSX')), 0, 160),
            'doublons' => $doublons,
            'ocr' => (bool) ($source['ocr'] ?? true),
            'separer' => (bool) ($source['separer'] ?? false),
            // Dossier de réception : le copieur y dépose ses scans. Il est masqué dans la
            // bibliothèque et alimente « À traiter » sans être déplacé ni supprimé.
            'reception' => (bool) ($source['reception'] ?? false),
            // Lecture seule déclarée : la garde d'exécution refuse la tâche si le montage est rw.
            'lecture_seule' => (bool) ($source['lecture_seule'] ?? false),
        ];
        if (array_key_exists('actif', $source)) {
            $propre['actif'] = (bool) $source['actif'];
        }

        return $propre;
    }

    /** Identifiant stable à partir du nom : accents retirés, espaces en tirets. */
    private static function slug(string $nom): string
    {
        $nom = mb_strtolower($nom, 'UTF-8');
        $nom = strtr($nom, ['à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e',
            'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'œ' => 'oe', 'æ' => 'ae']);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $nom), '-');

        return $slug === '' ? 'source-' . substr(hash('sha256', $nom), 0, 8) : mb_substr($slug, 0, 60);
    }
}
