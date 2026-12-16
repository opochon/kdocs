<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion\Ocr;

use Ged\Contrats\Depot;
use Ged\Ingestion\Decoupeur;
use Ged\Ingestion\Ocr\MoteurOcr;

/** Moteur OCR figé : rend les pages demandées et compte ses appels (aucun binaire, aucun réseau). */
final class MoteurFige implements MoteurOcr
{
    public int $appels = 0;

    /** @param list<string> $pages */
    public function __construct(
        private readonly string $nomMoteur,
        private readonly array $pages,
        private readonly bool $pret = true,
    ) {
    }

    public function nom(): string
    {
        return $this->nomMoteur;
    }

    public function disponible(): bool
    {
        return $this->pret;
    }

    public function lireFichier(string $fichier): ?array
    {
        $this->appels++;

        return $this->pages;
    }

    public function lirePage(string $fichier, int $page): ?string
    {
        return $this->pages[max(0, $page - 1)] ?? null;
    }

    public function pages(string $fichier): ?int
    {
        return count($this->pages);
    }
}

/** Découpeur d'oracle : une pièce, un texte imposé (vide pour simuler un PDF image). */
final class DecoupeurFige implements Decoupeur
{
    public function __construct(private readonly string $texte, private readonly int $pieces = 1)
    {
    }

    public function decouper(string $fichier, string $dossierSortie): array
    {
        @mkdir($dossierSortie, 0775, true);
        $sorties = [];
        for ($i = 1; $i <= $this->pieces; $i++) {
            $cible = $dossierSortie . '/piece' . $i . '.pdf';
            copy($fichier, $cible);
            $sorties[] = ['fichier' => $cible, 'pages' => [$i], 'texte' => $this->texte, 'analyse' => []];
        }

        return $sorties;
    }
}

/** Dépôt en mémoire : garde le fichier et les métadonnées déposées. */
final class DepotMemoire implements Depot
{
    /** @var list<array{fichier:string, meta:array<string, mixed>}> */
    public array $deposes = [];

    public function deposer(string $cheminFichier, array $metadonnees): int
    {
        $this->deposes[] = ['fichier' => $cheminFichier, 'meta' => $metadonnees];

        return count($this->deposes);
    }

    public function mettreAJour(int $idDocument, array $metadonnees, string $auteur, ?int $compte = null, bool $administrateur = false): void
    {
    }

    public function fiche(int $idDocument): ?array
    {
        return $this->deposes[$idDocument - 1]['meta'] ?? null;
    }

    public function lister(): array
    {
        return [];
    }

    public function cheminAbsolu(string $cheminRelatif): string
    {
        return $cheminRelatif;
    }
}

/** Dépôt d'oracle en mémoire : garde les métadonnées et applique les mises à jour (aucun disque). */
final class DepotFiche implements Depot
{
    /** @var array<int, array<string, mixed>> */
    public array $metas = [];

    /** @var list<array{id:int, meta:array<string, mixed>, auteur:string}> */
    public array $misesAJour = [];

    /** @var array<int, string> */
    public array $relatifs = [];

    public function __construct(private readonly string $racine = '')
    {
    }

    /** @param array<string, mixed> $meta */
    public function poser(int $id, array $meta, string $relatif = ''): void
    {
        $this->metas[$id] = $meta;
        if ($relatif !== '') {
            $this->relatifs[$id] = $relatif;
        }
    }

    public function deposer(string $cheminFichier, array $metadonnees): int
    {
        $id = count($this->metas) + 1;
        $this->metas[$id] = $metadonnees;

        return $id;
    }

    public function mettreAJour(int $idDocument, array $metadonnees, string $auteur, ?int $compte = null, bool $administrateur = false): void
    {
        $this->metas[$idDocument] = array_merge($this->metas[$idDocument] ?? [], $metadonnees);
        $this->misesAJour[] = ['id' => $idDocument, 'meta' => $metadonnees, 'auteur' => $auteur];
    }

    public function fiche(int $idDocument): ?array
    {
        if (!isset($this->metas[$idDocument])) {
            return null;
        }

        return ['id' => $idDocument, 'chemin_relatif' => $this->relatifs[$idDocument] ?? 'doc-' . $idDocument . '.pdf',
            'nom' => basename($this->relatifs[$idDocument] ?? 'doc-' . $idDocument . '.pdf'),
            'meta' => $this->metas[$idDocument]];
    }

    public function lister(): array
    {
        return [];
    }

    public function cheminAbsolu(string $cheminRelatif): string
    {
        return ($this->racine !== '' ? rtrim($this->racine, '/') . '/' : '') . $cheminRelatif;
    }
}

/** Classeur d'oracle : une proposition stable, pour prouver le reclassement après OCR. */
final class ClasseurFige implements \Ged\Contrats\Classeur
{
    /** @param array<string, mixed> $proposition */
    public function __construct(private readonly array $proposition)
    {
    }

    public function proposer(string $texte, array $analyse, string $nomFichier): array
    {
        return $this->proposition;
    }
}

/** Moteur OCR qui compte ses lectures page par page (aucun binaire réel). */
final class MoteurCascade implements MoteurOcr
{
    public int $appels = 0;

    /** @param list<string> $pages */
    public function __construct(
        private readonly string $nomMoteur,
        private readonly array $pages,
    ) {
    }

    public function nom(): string
    {
        return $this->nomMoteur;
    }

    public function disponible(): bool
    {
        return true;
    }

    public function lireFichier(string $fichier): ?array
    {
        $this->appels++;

        return $this->pages;
    }

    public function lirePage(string $fichier, int $page): ?string
    {
        $this->appels++;

        return $this->pages[$page - 1] ?? null;
    }

    public function pages(string $fichier): ?int
    {
        return count($this->pages);
    }
}

/** Transport de vision variable : latence, panne et textes par page, sans réseau. */
final class TransportVariable implements \Ged\Ingestion\Ocr\Transport
{
    public int $gets = 0;
    public int $posts = 0;
    public float $latence = 0.0;
    public bool $panne = false;

    /** @param list<string> $textes */
    public function __construct(public array $textes = ['texte vision'])
    {
    }

    public function appeler(string $methode, string $url, array $entetes, string $corps, int $delai): array
    {
        if ($methode === 'GET') {
            $this->gets++;

            return ['code' => 200, 'corps' => '{}', 'expire' => false];
        }
        $this->posts++;
        if ($this->latence > 0) {
            usleep((int) ($this->latence * 1_000_000));
        }
        if ($this->panne) {
            return ['code' => 500, 'corps' => '', 'expire' => false];
        }
        $texte = $this->textes[min($this->posts - 1, count($this->textes) - 1)] ?? '';

        return ['code' => 200, 'corps' => (string) json_encode([
            'choices' => [['message' => ['content' => $texte]]],
        ], JSON_UNESCAPED_UNICODE), 'expire' => false];
    }
}
