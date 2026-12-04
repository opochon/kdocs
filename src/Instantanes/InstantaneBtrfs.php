<?php

declare(strict_types=1);

namespace Ged\Instantanes;

/** Cliché Btrfs en lecture seule : `btrfs subvolume snapshot -r <source> <destination>`. */
final class InstantaneBtrfs implements AdaptateurInstantane
{
    public function __construct(private readonly Executeur $executeur)
    {
    }

    public function type(): string
    {
        return 'btrfs';
    }

    public function libelle(): string
    {
        return 'Instantanés Btrfs (sous-volume en lecture seule)';
    }

    /** @return array<string, mixed> */
    public function creer(string $id, string $racine, string $depot): array
    {
        $destination = rtrim($depot, '/') . '/' . $id;
        $resultat = $this->executeur->executer(['btrfs', 'subvolume', 'snapshot', '-r', $racine, $destination]);
        if (!$resultat->ok()) {
            throw new ErreurInstantane('instantané Btrfs impossible : ' . $resultat->message());
        }
        if (!is_dir($destination)) {
            throw new ErreurInstantane('instantané Btrfs annoncé mais absent : ' . $destination);
        }

        return [
            'id' => $id,
            'type' => 'btrfs',
            'libelle' => $this->libelle(),
            'reference' => $destination,
            'dossier' => $id,
            'point' => $destination,
            'fichiers' => 0,
            'octets' => 0,
            'copies' => 0,
            'detail' => 'Sous-volume Btrfs en lecture seule',
        ];
    }

    /** @param array<string, mixed> $entree @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}> */
    public function parcourir(array $entree): array
    {
        $point = (string) ($entree['point'] ?? '');
        if ($point === '' || !is_dir($point)) {
            throw new ErreurInstantane('instantané Btrfs non lisible : ' . $point);
        }

        return Parcours::fichiers($point, true);
    }

    /** @param array<string, mixed> $entree */
    public function chemin(array $entree, string $chemin): ?string
    {
        $chemin = Parcours::sur($chemin);
        $absolu = rtrim((string) ($entree['point'] ?? ''), '/') . '/' . $chemin;

        return is_file($absolu) ? $absolu : null;
    }

    /** @param array<string, mixed> $entree */
    public function contenu(array $entree, string $chemin): ?string
    {
        $absolu = $this->chemin($entree, $chemin);

        return $absolu !== null ? (string) file_get_contents($absolu) : null;
    }
}
