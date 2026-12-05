<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use PDO;
use Throwable;

/**
 * Données de l'écran Administration › Sources distantes et de la fiche d'un élément distant.
 * L'écran ne montre que des sources lisibles par le compte (propriétaire ou administrateur) et ne
 * propose « Ouvrir » que vers le drive d'origine. Une base ou un schéma absent est NOMMÉ, jamais un 500.
 */
final class Ecran
{
    public function __construct(private readonly Config $config, private readonly PDO $pdo)
    {
    }

    public static function depuisConfig(Config $config): self
    {
        return new self($config, \Ged\Base::pdo($config));
    }

    /**
     * @param array<string, mixed> $parametres
     * @return array<string, mixed>
     */
    public function donnees(array $parametres, string $csrf, ?int $compte = null, bool $administrateur = false): array
    {
        $erreur = null;
        $sources = [];
        $journal = [];
        $taches = [];
        $cache = ['occupation' => 0, 'quota' => 0, 'artefacts' => 0, 'dossier' => ''];
        $depot = null;
        try {
            $depot = new Sources($this->config, $this->pdo, Secrets::depuisConfig($this->config));
            $sources = $this->filtrerSources($depot->lister(), $compte, $administrateur);
            $journal = $depot->journal(30);
            $taches = $depot->taches(15);
            $cache = (new CacheVignettes($this->config, $this->pdo))->etat();
        } catch (Throwable $e) {
            $erreur = 'sources distantes indisponibles : ' . $e->getMessage();
        }

        $sourceId = isset($parametres['source']) ? (int) $parametres['source'] : 0;
        $selection = $this->source($sources, $sourceId);
        $q = trim((string) ($parametres['q'] ?? ''));
        $elements = [];
        $recherche = null;
        if ($selection !== null) {
            try {
                $depot ??= new Sources($this->config, $this->pdo, Secrets::depuisConfig($this->config));
                $elements = $depot->elements((int) $selection['id'], 100, $q !== '' ? $q : null);
            } catch (Throwable $e) {
                $erreur ??= 'éléments illisibles : ' . $e->getMessage();
            }
        }
        if ($q !== '') {
            try {
                $recherche = (new RechercheDistante($this->pdo, $compte, $administrateur))
                    ->rechercher($q, $selection !== null ? (int) $selection['id'] : null, 100);
            } catch (Throwable $e) {
                $erreur ??= 'recherche distante indisponible : ' . $e->getMessage();
            }
        }

        $element = null;
        $estimation = null;
        $elementId = isset($parametres['element']) ? (int) $parametres['element'] : 0;
        if ($elementId > 0) {
            try {
                $depot ??= new Sources($this->config, $this->pdo, Secrets::depuisConfig($this->config));
                $element = $depot->element($elementId);
                if ($element !== null && !$administrateur && !$this->sourceAutorisee($element, $compte)) {
                    $element = null;
                }
                if ($element !== null) {
                    $espace = new EspaceDisque($this->config);
                    $estimation = $espace->verifier((int) $element['taille']) + [
                        'element' => (string) $element['element_id'],
                        'nom' => (string) $element['nom'],
                    ];
                }
            } catch (Throwable $e) {
                $erreur ??= 'fiche distante indisponible : ' . $e->getMessage();
            }
        }

        return [
            'ecran' => 'sources-distantes',
            'csrf' => $csrf,
            'sources' => $sources,
            'source' => $selection,
            'elements' => $elements,
            'recherche' => $recherche,
            'element' => $element,
            'estimation' => $estimation,
            'q' => $q,
            'types' => Fabrique::TYPES,
            'journal' => $journal,
            'taches' => $taches,
            'cache' => $cache,
            'quota_rapatriement_go' => (float) $this->config->get('SOURCES_QUOTA_RAPATRIEMENT_GO', '10'),
            'marge_disque' => (int) round((float) $this->config->get('SOURCES_MARGE_DISQUE', '0.20') * 100),
            'erreur' => $erreur,
            'compte' => $compte,
            'administrateur' => $administrateur,
        ];
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @return array<string, mixed>|null
     */
    private function source(array $sources, int $id): ?array
    {
        foreach ($sources as $source) {
            if ($id > 0 && (int) $source['id'] !== $id) {
                continue;
            }
            if ($id === 0) {
                return $source;
            }

            return $source;
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @return list<array<string, mixed>>
     */
    private function filtrerSources(array $sources, ?int $compte, bool $administrateur): array
    {
        if ($administrateur) {
            return $sources;
        }
        $visibles = [];
        foreach ($sources as $source) {
            $proprietaire = (string) ($source['compte'] ?? '');
            if ($proprietaire === '' || $proprietaire === (string) ($compte ?? '')) {
                $visibles[] = $source;
            }
        }

        return $visibles;
    }

    /** @param array<string, mixed> $element */
    private function sourceAutorisee(array $element, ?int $compte): bool
    {
        $proprietaire = (string) ($element['source_compte'] ?? '');

        return $proprietaire === '' || $proprietaire === (string) ($compte ?? '');
    }
}
