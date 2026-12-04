<?php

declare(strict_types=1);

namespace Ged\Instantanes;

/**
 * Cliché LVM : `lvcreate -s`. Un volume logique instantané n'est pas monté tout seul : K-GED refuse
 * de faire croire qu'il peut le parcourir et nomme le montage nécessaire.
 */
final class InstantaneLvm implements AdaptateurInstantane
{
    public function __construct(
        private readonly Executeur $executeur,
        private readonly string $volumeLogique,
        private readonly string $taille = '1G',
    ) {
    }

    public function type(): string
    {
        return 'lvm';
    }

    public function libelle(): string
    {
        return 'Instantanés LVM (volume logique)';
    }

    /** @return array<string, mixed> */
    public function creer(string $id, string $racine, string $depot): array
    {
        unset($racine);
        $nom = 'kged-' . $id;
        $resultat = $this->executeur->executer(['lvcreate', '-s', '-n', $nom, '-L', $this->taille, $this->volumeLogique]);
        if (!$resultat->ok()) {
            throw new ErreurInstantane('instantané LVM impossible : ' . $resultat->message());
        }

        return [
            'id' => $id,
            'type' => 'lvm',
            'libelle' => $this->libelle(),
            'reference' => $this->volumeLogique,
            'dossier' => $id,
            'point' => rtrim($depot, '/') . '/mnt/' . $nom,
            'fichiers' => 0,
            'octets' => 0,
            'copies' => 0,
            'detail' => 'Volume logique ' . $nom . ' (taille ' . $this->taille . ')',
        ];
    }

    /** @param array<string, mixed> $entree @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}> */
    public function parcourir(array $entree): array
    {
        $point = (string) ($entree['point'] ?? '');
        if ($point === '' || !is_dir($point)) {
            throw new ErreurInstantane('instantané LVM non monté : montez le volume sur ' . $point . ' avant de le parcourir');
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
