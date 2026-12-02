<?php

declare(strict_types=1);

namespace Ged\Ui;

/**
 * Identité du produit livré : nom commercial, version (x.y.z ou x.y.z-rcN) et date de release, lues dans
 * `produit.json` à la racine. Même principe que K-Time (fichier VERSION) : la version est un fichier du
 * dépôt, montée par un commit, jamais calculée.
 *
 * À ne pas confondre avec GED_VERSION : celle-là est la version Paperless annoncée aux applications
 * compatibles par /api (contrat d'API), pas la version du produit.
 */
final class Produit
{
    private function __construct(
        public readonly string $nom,
        public readonly string $version,
        public readonly ?string $release,
    ) {
    }

    public static function depuisRacine(string $racine): self
    {
        $fichier = $racine . '/produit.json';
        if (!is_file($fichier)) {
            return new self('K-GED', 'dev', null);
        }
        // Un éditeur Windows ajoute volontiers une marque d'ordre d'octets : elle ne doit pas casser l'application.
        $donnees = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($fichier)) ?? '', true);
        if (!is_array($donnees) || !is_string($donnees['version'] ?? null) || $donnees['version'] === '') {
            throw new \RuntimeException("produit.json illisible ou sans version : $fichier");
        }
        $nom = is_string($donnees['nom'] ?? null) && $donnees['nom'] !== '' ? $donnees['nom'] : 'K-GED';
        $release = is_string($donnees['release'] ?? null) && $donnees['release'] !== '' ? $donnees['release'] : null;

        return new self($nom, $donnees['version'], $release);
    }

    public function libelle(): string
    {
        return $this->nom . ' ' . $this->version . ($this->release !== null ? ' · ' . $this->release : '');
    }

    /** @return array{nom:string, version:string, release:?string, libelle:string} */
    public function enTableau(): array
    {
        return ['nom' => $this->nom, 'version' => $this->version, 'release' => $this->release, 'libelle' => $this->libelle()];
    }
}
