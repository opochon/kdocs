<?php

declare(strict_types=1);

namespace Ged\Contrats;

/**
 * Écriture explicite vers un drive (geste « Envoyer en ligne »). Le contrat est séparé de
 * `SourceDistante` : la lecture seule reste le mode par défaut, et un adaptateur qui ne sait pas
 * publier n'expose simplement pas cette interface. Aucun appelant ne publie sans demande utilisateur.
 */
interface Publicateur
{
    /**
     * Publie un fichier local dans un dossier distant.
     *
     * `$nouvelleVersion = false` refuse un nom déjà présent (jamais d'écrasement silencieux).
     * `$nouvelleVersion = true` publie une nouvelle version/révision du fichier existant.
     *
     * @return array{id:string, lien:string, nouvelle_version:bool, version:int}
     */
    public function publier(string $dossierId, string $nom, string $fichier, bool $nouvelleVersion): array;
}
