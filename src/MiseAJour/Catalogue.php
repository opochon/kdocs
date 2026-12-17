<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

/**
 * Catalogue de diffusion `versions.json` servi par karbonic.net.
 *
 * Chaque version porte : version, date, empreinte SHA-256 de l'archive, signature Ed25519 de
 * (version, empreinte), chemin relatif de l'archive, migrations incluses, notes et version
 * minimale de départ (une instance plus ancienne est refusée en le nommant).
 */
final class Catalogue
{
    /**
     * @param list<array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}> $versions
     * @param array{version:string,mode:string}|null $poussee
     */
    private function __construct(private readonly array $versions, private readonly ?array $poussee = null)
    {
    }

    public static function depuisJson(string $json): self
    {
        $decode = json_decode($json, true);
        if (!is_array($decode)) {
            throw new ErreurMiseAJour('catalogue illisible : JSON invalide', 'catalogue');
        }
        $brutes = $decode['versions'] ?? null;
        if (!is_array($brutes)) {
            throw new ErreurMiseAJour('catalogue invalide : tableau « versions » absent', 'catalogue');
        }
        $versions = [];
        foreach ($brutes as $index => $brute) {
            $versions[] = self::validerEntree($brute, (string) $index);
        }
        usort($versions, static fn (array $a, array $b): int => version_compare($a['version'], $b['version']));

        return new self($versions, self::lirePoussee($decode['poussee'] ?? null, $versions));
    }

    /**
     * Cible poussée par le portail pour CETTE instance : acceptée seulement si elle nomme une version
     * présente au catalogue (l'archive reste de toute façon soumise à la vérification d'empreinte et
     * de signature Ed25519 avant toute installation). Toute autre forme est ignorée.
     *
     * @param list<array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}> $versions
     * @return array{version:string,mode:string}|null
     */
    private static function lirePoussee(mixed $brute, array $versions): ?array
    {
        if (!is_array($brute) || !is_string($brute['version'] ?? null)) {
            return null;
        }
        foreach ($versions as $entree) {
            if ($entree['version'] === $brute['version']) {
                return ['version' => $entree['version'], 'mode' => ($brute['mode'] ?? '') === 'immediat' ? 'immediat' : 'nuit'];
            }
        }

        return null;
    }

    /** @return array{version:string,mode:string}|null */
    public function poussee(): ?array
    {
        return $this->poussee;
    }

    public static function vide(): self
    {
        return new self([]);
    }

    /** @return list<array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}> */
    public function versions(): array
    {
        return $this->versions;
    }

    /** @return array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}|null */
    public function version(string $version): ?array
    {
        foreach ($this->versions as $entree) {
            if ($entree['version'] === $version) {
                return $entree;
            }
        }

        return null;
    }

    /**
     * Version la plus récente STRICTEMENT postérieure à la version installée.
     *
     * @return array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}|null
     */
    public function plusRecente(string $versionCourante): ?array
    {
        $choisie = null;
        foreach ($this->versions as $entree) {
            if (version_compare($entree['version'], $versionCourante, '<=')) {
                continue;
            }
            if ($choisie === null || version_compare($entree['version'], $choisie['version'], '>')) {
                $choisie = $entree;
            }
        }

        return $choisie;
    }

    /** @param array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string} $entree */
    public function exigeVersionMinimale(string $versionCourante, array $entree): void
    {
        $minimale = $entree['version_minimale'];
        if ($minimale !== '' && version_compare($versionCourante, $minimale, '<')) {
            throw ErreurMiseAJour::refus(
                'version minimale',
                'version minimale de départ non satisfaite : la version ' . $entree['version']
                . ' exige au moins ' . $minimale . ' (instance en ' . $versionCourante . ')',
            );
        }
    }

    /**
     * URL absolue de l'archive : le chemin du catalogue est relatif à son dossier, sauf URL complète.
     *
     * @param array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string} $entree
     */
    public static function urlArchive(string $catalogueUrl, array $entree): string
    {
        $archive = $entree['archive'];
        if (preg_match('#^https?://#i', $archive) === 1) {
            return $archive;
        }
        $base = preg_replace('#/[^/]*$#', '/', $catalogueUrl);
        if (!is_string($base) || $base === '') {
            throw new ErreurMiseAJour('URL de catalogue invalide : ' . $catalogueUrl, 'catalogue');
        }

        return $base . ltrim($archive, '/');
    }

    /**
     * @param mixed $brute
     * @return array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}
     */
    public static function validerEntree(mixed $brute, string $index = ''): array
    {
        if (!is_array($brute)) {
            throw new ErreurMiseAJour('catalogue invalide : entrée ' . $index . ' non objet', 'catalogue');
        }
        $version = self::texte($brute, 'version', $index);
        if (preg_match('/^[A-Za-z0-9._+-]+$/', $version) !== 1) {
            throw new ErreurMiseAJour('catalogue invalide : version « ' . $version . ' » refusée', 'catalogue');
        }
        $date = self::texte($brute, 'date', $index);
        $empreinte = strtolower(self::texte($brute, 'empreinte', $index));
        if (preg_match('/^[a-f0-9]{64}$/', $empreinte) !== 1) {
            throw new ErreurMiseAJour('catalogue invalide : empreinte SHA-256 de ' . $version . ' mal formée', 'catalogue');
        }
        $signature = self::texte($brute, 'signature', $index);
        $decode = base64_decode($signature, true);
        if (!is_string($decode) || strlen($decode) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new ErreurMiseAJour('catalogue invalide : signature Ed25519 de ' . $version . ' mal formée', 'catalogue');
        }
        $archive = self::texte($brute, 'archive', $index);
        if (str_contains($archive, '..') || str_starts_with($archive, '/')) {
            throw new ErreurMiseAJour('catalogue invalide : chemin d’archive refusé pour ' . $version, 'catalogue');
        }
        $migrationsBrutes = $brute['migrations'] ?? [];
        if (!is_array($migrationsBrutes)) {
            throw new ErreurMiseAJour('catalogue invalide : migrations de ' . $version . ' non liste', 'catalogue');
        }
        $migrations = [];
        foreach ($migrationsBrutes as $migration) {
            if (!is_string($migration) || $migration === '') {
                throw new ErreurMiseAJour('catalogue invalide : migration vide pour ' . $version, 'catalogue');
            }
            $migrations[] = basename($migration);
        }
        $notes = $brute['notes'] ?? '';
        if (!is_string($notes)) {
            throw new ErreurMiseAJour('catalogue invalide : notes de ' . $version . ' non texte', 'catalogue');
        }
        $minimale = $brute['version_minimale'] ?? '0.0.0';
        if (!is_string($minimale) || preg_match('/^[A-Za-z0-9._+-]+$/', $minimale) !== 1) {
            throw new ErreurMiseAJour('catalogue invalide : version minimale de ' . $version . ' mal formée', 'catalogue');
        }
        if (version_compare($minimale, $version, '>')) {
            throw new ErreurMiseAJour(
                'catalogue invalide : version minimale ' . $minimale . ' postérieure à la version ' . $version,
                'catalogue',
            );
        }

        return [
            'version' => $version,
            'date' => $date,
            'empreinte' => $empreinte,
            'signature' => $signature,
            'archive' => $archive,
            'migrations' => $migrations,
            'notes' => $notes,
            'version_minimale' => $minimale,
        ];
    }

    /** @param array<string, mixed> $brute */
    private static function texte(array $brute, string $cle, string $index): string
    {
        $valeur = $brute[$cle] ?? null;
        if (!is_string($valeur) || trim($valeur) === '') {
            throw new ErreurMiseAJour(
                'catalogue invalide : champ « ' . $cle . ' » absent pour l’entrée ' . $index,
                'catalogue',
            );
        }

        return trim($valeur);
    }

    /**
     * Sérialisation stable et lisible du catalogue.
     *
     * @param array{produit:string,genere_le:string,versions:list<array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}>} $catalogue
     */
    public static function encoder(array $catalogue): string
    {
        $json = json_encode($catalogue, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new ErreurMiseAJour('catalogue : sérialisation JSON impossible', 'catalogue');
        }

        return $json . "\n";
    }
}
