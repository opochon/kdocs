<?php

declare(strict_types=1);

namespace Ged\Instantanes;

/**
 * Repli toujours disponible : manifeste de la bibliothèque + magasin d'objets adressé par empreinte.
 * Un fichier inchangé n'est jamais recopié d'un instantané à l'autre (déduplication par SHA-256).
 */
final class InstantaneApplicatif implements AdaptateurInstantane
{
    public function __construct(private readonly Horloge $horloge)
    {
    }

    public function type(): string
    {
        return 'applicatif';
    }

    public function libelle(): string
    {
        return 'Instantané applicatif (manifeste + empreintes)';
    }

    /** @return array<string, mixed> */
    public function creer(string $id, string $racine, string $depot): array
    {
        $dossier = rtrim($depot, '/') . '/' . $id;
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurInstantane('instantané applicatif : dossier impossible à créer (' . $dossier . ')');
        }
        $fichiers = Parcours::fichiers($racine, true);
        $manifeste = [
            'id' => $id,
            'date' => Dates::iso($this->horloge->maintenant()),
            'type' => 'applicatif',
            'libelle' => $this->libelle(),
            'racine' => $racine,
            'fichiers' => [],
        ];
        $octets = 0;
        $copies = 0;
        foreach ($fichiers as $fichier) {
            $blob = self::blob($depot, $fichier['empreinte']);
            if (!is_file($blob)) {
                $dossierBlob = dirname($blob);
                if (!is_dir($dossierBlob) && !mkdir($dossierBlob, 0775, true) && !is_dir($dossierBlob)) {
                    throw new ErreurInstantane('instantané applicatif : magasin de blobs impossible (' . $dossierBlob . ')');
                }
                $source = rtrim(str_replace('\\', '/', $racine), '/') . '/' . $fichier['chemin'];
                if (!@copy($source, $blob)) {
                    throw new ErreurInstantane('instantané applicatif : copie impossible de ' . $fichier['chemin']);
                }
                ++$copies;
            }
            $manifeste['fichiers'][] = $fichier;
            $octets += $fichier['taille'];
        }
        self::ecrireJson($dossier . '/manifeste.json', $manifeste);

        return [
            'id' => $id,
            'type' => 'applicatif',
            'libelle' => $this->libelle(),
            'reference' => $id,
            'dossier' => $id,
            'depot' => $depot,
            'point' => $dossier,
            'fichiers' => count($fichiers),
            'octets' => $octets,
            'copies' => $copies,
            'detail' => $copies . ' contenu(s) copié(s), ' . (count($fichiers) - $copies) . ' déjà présent(s) par empreinte',
        ];
    }

    /** @param array<string, mixed> $entree @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}> */
    public function parcourir(array $entree): array
    {
        $manifeste = $this->manifeste($entree);
        /** @var list<array{chemin:string,taille:int,mtime:int,empreinte:string}> $fichiers */
        $fichiers = is_array($manifeste['fichiers'] ?? null) ? $manifeste['fichiers'] : [];

        return $fichiers;
    }

    /** @param array<string, mixed> $entree */
    public function chemin(array $entree, string $chemin): ?string
    {
        $chemin = Parcours::sur($chemin);
        foreach ($this->parcourir($entree) as $fichier) {
            if ($fichier['chemin'] === $chemin) {
                $blob = self::blob((string) ($entree['depot'] ?? ''), $fichier['empreinte']);

                return is_file($blob) ? $blob : null;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $entree */
    public function contenu(array $entree, string $chemin): ?string
    {
        $absolu = $this->chemin($entree, $chemin);

        return $absolu !== null ? (string) file_get_contents($absolu) : null;
    }

    public static function blob(string $depot, string $empreinte): string
    {
        return rtrim($depot, '/') . '/blobs/' . substr($empreinte, 0, 2) . '/' . $empreinte;
    }

    /**
     * @param array<string, mixed> $entree
     * @return array<string, mixed>
     */
    private function manifeste(array $entree): array
    {
        $fichier = (string) ($entree['point'] ?? '') . '/manifeste.json';
        if (!is_file($fichier)) {
            throw new ErreurInstantane('manifeste d’instantané absent : ' . $fichier);
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode)) {
            throw new ErreurInstantane('manifeste d’instantané illisible : ' . $fichier);
        }

        return $decode;
    }

    /** @param array<string, mixed> $donnees */
    private static function ecrireJson(string $fichier, array $donnees): void
    {
        $json = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new ErreurInstantane('manifeste d’instantané non encodable');
        }
        $temporaire = $fichier . '.tmp-' . bin2hex(random_bytes(3));
        if (file_put_contents($temporaire, $json . "\n", LOCK_EX) === false || !@rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new ErreurInstantane('manifeste d’instantané impossible à écrire : ' . $fichier);
        }
    }
}
