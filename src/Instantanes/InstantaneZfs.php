<?php

declare(strict_types=1);

namespace Ged\Instantanes;

/** Cliché ZFS : `zfs snapshot jeu@nom` ; parcours par le dossier caché `.zfs/snapshot`. */
final class InstantaneZfs implements AdaptateurInstantane
{
    public function __construct(
        private readonly Executeur $executeur,
        private readonly string $jeu,
        private readonly string $pointMontage,
    ) {
    }

    public function type(): string
    {
        return 'zfs';
    }

    public function libelle(): string
    {
        return 'Instantanés ZFS';
    }

    /** @return array<string, mixed> */
    public function creer(string $id, string $racine, string $depot): array
    {
        unset($racine, $depot);
        $nom = 'kged-' . $id;
        $reference = $this->jeu . '@' . $nom;
        $resultat = $this->executeur->executer(['zfs', 'snapshot', $reference]);
        if (!$resultat->ok()) {
            throw new ErreurInstantane('instantané ZFS impossible : ' . $resultat->message());
        }

        return [
            'id' => $id,
            'type' => 'zfs',
            'libelle' => $this->libelle(),
            'reference' => $reference,
            'dossier' => $id,
            'point' => rtrim($this->pointMontage, '/') . '/.zfs/snapshot/' . $nom,
            'fichiers' => 0,
            'octets' => 0,
            'copies' => 0,
            'detail' => 'Cliché ZFS ' . $reference,
        ];
    }

    /** @param array<string, mixed> $entree @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}> */
    public function parcourir(array $entree): array
    {
        $point = (string) ($entree['point'] ?? '');
        if ($point === '' || !is_dir($point)) {
            throw new ErreurInstantane('instantané ZFS non visible : ' . $point . ' (dossier .zfs masqué ou cliché détruit)');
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
