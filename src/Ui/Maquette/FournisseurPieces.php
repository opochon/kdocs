<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Config;
use Ged\Explorateur\Liste;
use Ged\Ui\Document;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran PIECES : rend EXACTEMENT la clé `p` de
 * `renderVals()` (`templates/maquette/donnees/Pieces.js`), calculée depuis les
 * documents réels du fonds.
 *
 * Chaque pièce porte le vocabulaire de la maquette : kind, émetteur, numéro,
 * date, montant, couleur, intitulé et description de la pièce. Les pièces
 * affichées sont les documents demandés (`?ids=12,13`) ou, à défaut, les cinq
 * dernières pièces visibles du périmètre.
 */
final class FournisseurPieces implements Fournisseur
{
    /** @var list<string> */
    private const COULEURS = ['#0f6cbd', '#038387', '#8764b8', '#ca5010', '#c4314b'];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array{p: list<array<string, string>>} */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        [$compte, $administrateur] = self::lecteur($requete);
        $parametres = $requete->getQueryParams();

        $documents = [];
        try {
            $donnees = (new Liste($config, $compte, $administrateur))->donnees([
                'dossier' => '',
                'limite' => 5,
                'facettes' => '0',
            ]);
            $documents = is_array($donnees['documents'] ?? null) ? $donnees['documents'] : [];
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Pieces] liste indisponible : ' . $e->getMessage());
        }

        $ids = self::ids($parametres['ids'] ?? ($parametres['document'] ?? []));
        if ($ids !== []) {
            $documents = [];
            foreach ($ids as $id) {
                try {
                    $document = Document::depuisRacine($racine)->donnees($id, $compte, $administrateur);
                } catch (Throwable) {
                    $document = null;
                }
                if (is_array($document)) {
                    $documents[] = $document;
                }
            }
        }

        $pieces = [];
        foreach ($documents as $index => $document) {
            $kind = self::kind($document);
            $pieces[] = [
                'k' => $kind,
                'e' => (string) ($document['emetteur'] ?? '—'),
                'n' => self::numero($document),
                'd' => self::date((string) ($document['date'] ?? '')),
                'm' => self::montant($document['montant'] ?? null,
                    isset($document['devise']) && is_string($document['devise']) ? $document['devise'] : null),
                'c' => self::COULEURS[$index % count(self::COULEURS)],
                't' => self::intitule($kind),
                's' => self::description($kind, $document),
            ];
        }

        return ['p' => $pieces];
    }

    /** @return array{0:?int, 1:bool} */
    private static function lecteur(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $compte = is_int($session['compte'] ?? null) && $session['compte'] > 0 ? (int) $session['compte'] : null;
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));

        return [$compte, in_array('*', $permissions, true)];
    }

    /** @param array<string, mixed> $document */
    private static function numero(array $document): string
    {
        foreach (['numero', 'num'] as $cle) {
            $valeur = $document[$cle] ?? null;
            if (is_scalar($valeur) && trim((string) $valeur) !== '') {
                return trim((string) $valeur);
            }
        }

        return (string) ($document['nom_fichier'] ?? $document['fichier'] ?? $document['id'] ?? '—');
    }

    /** @param array<string, mixed> $document */
    private static function kind(array $document): string
    {
        $type = mb_strtolower((string) ($document['type'] ?? ''));
        $extension = mb_strtolower(pathinfo((string) ($document['nom_fichier'] ?? ''), PATHINFO_EXTENSION));
        if (str_contains($type, 'contrat')) {
            return 'contrat';
        }
        if (str_contains($type, 'courrier') || $extension === 'eml') {
            return 'courrier';
        }
        if (str_contains($type, 'relev')) {
            return 'releve';
        }
        if (str_contains($type, 'scan') || in_array($extension, ['png', 'jpg', 'jpeg', 'tif', 'tiff', 'webp'], true)) {
            return 'scan';
        }

        return 'facture';
    }

    private static function intitule(string $kind): string
    {
        return match ($kind) {
            'courrier' => 'Courrier signé',
            'contrat' => 'Contrat multipage',
            'releve' => 'Relevé dense',
            'scan' => 'Scan de travers',
            default => 'Facture QR suisse',
        };
    }

    /** @param array<string, mixed> $document */
    private static function description(string $kind, array $document): string
    {
        return match ($kind) {
            'courrier' => 'formule, signature manuscrite',
            'contrat' => 'page 1 sur ' . max(1, (int) ($document['pages'] ?? 1)) . ', pages empilées',
            'releve' => 'lignes, chiffres alignés',
            'scan' => 'gris, légèrement pivoté',
            default => 'section paiement et QR en bas',
        };
    }

    private static function date(string $valeur): string
    {
        if ($valeur === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($valeur))->format('d.m.Y');
        } catch (Throwable) {
            return $valeur;
        }
    }

    private static function montant(mixed $valeur, ?string $devise = null): string
    {
        if ($valeur === null || $valeur === '' || !is_numeric($valeur)) {
            return '';
        }
        $nombre = number_format((float) $valeur, 2, '.', ' ');
        $devise = strtoupper(trim((string) $devise));

        return $devise !== '' ? $nombre . ' ' . $devise : $nombre;
    }

    /** @return list<int> */
    private static function ids(mixed $brut): array
    {
        if (is_string($brut)) {
            $brut = explode(',', $brut);
        }
        if (!is_array($brut)) {
            $brut = [$brut];
        }

        return array_values(array_unique(array_filter(array_map('intval', $brut), static fn (int $id): bool => $id > 0)));
    }
}
