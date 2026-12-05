<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

/**
 * Un élément distant, réduit à ce que K-GED indexe : aucune donnée binaire, aucun contenu dans
 * l'objet. L'empreinte est celle du fournisseur quand elle existe (SHA-256 Graph, MD5 Google,
 * hash kDrive), sinon vide : le synchroniseur calcule alors la sienne en lisant le flux.
 */
final class ElementDistant
{
    /**
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public readonly string $source,
        public readonly string $id,
        public readonly string $nom,
        public readonly string $mime,
        public readonly int $taille,
        public readonly string $empreinte,
        public readonly ?string $parentId,
        public readonly string $chemin,
        public readonly ?string $modifieLe,
        public readonly string $lien,
        public readonly bool $dossier = false,
        public readonly bool $lisible = true,
        public readonly bool $telechargeable = true,
        public readonly ?string $raisonRefus = null,
        public readonly array $meta = [],
    ) {
    }

    public function estDossier(): bool
    {
        return $this->dossier;
    }

    public function peutEtreLu(): bool
    {
        return $this->lisible && !$this->dossier;
    }

    /** @return array<string, mixed> */
    public function enTableau(): array
    {
        return [
            'source' => $this->source,
            'id' => $this->id,
            'nom' => $this->nom,
            'mime' => $this->mime,
            'taille' => $this->taille,
            'empreinte' => $this->empreinte,
            'parent_id' => $this->parentId,
            'chemin' => $this->chemin,
            'modifie_le' => $this->modifieLe,
            'lien' => $this->lien,
            'dossier' => $this->dossier,
            'lisible' => $this->lisible,
            'telechargeable' => $this->telechargeable,
            'raison_refus' => $this->raisonRefus,
            'meta' => $this->meta,
        ];
    }
}
