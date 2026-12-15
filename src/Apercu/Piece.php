<?php

declare(strict_types=1);

namespace Ged\Apercu;

/**
 * Une pièce documentaire telle qu'elle existe sur le disque : le fichier fait foi, ses métadonnées
 * sont lues dans son `.meta.json` voisin (convention du secteur Socle).
 */
final class Piece
{
    public function __construct(
        public readonly int $id,
        public readonly string $chemin,
        public readonly string $titre,
        public readonly string $categorie,
        public readonly string $extension,
        public readonly int $pages,
        /**
         * Empreinte du contenu (sha256) quand elle est connue de l'index. Elle clé le cache d'aperçu :
         * une nouvelle version du document obtient une nouvelle clé, l'ancienne n'est jamais servie.
         */
        public readonly ?string $empreinte = null,
        /** Racine de la source documentaire d'où vient la pièce (cache d'aperçu séparé par source). */
        public readonly ?string $racineSource = null,
    ) {
    }

    public function existe(): bool
    {
        return is_file($this->chemin);
    }

    public function nom(): string
    {
        return basename($this->chemin);
    }

    public function estPdf(): bool
    {
        return $this->categorie === 'pdf';
    }

    public function estImage(): bool
    {
        return $this->categorie === 'image';
    }

    public function estBureautique(): bool
    {
        return $this->categorie === 'bureautique';
    }

    /** Un message `.eml` ou `.msg` : l'aperçu est le rendu HTML nettoyé, jamais le fichier brut. */
    public function estMessage(): bool
    {
        return $this->categorie === 'message';
    }

    /** Un message Outlook `.msg` : il exige une conversion côté serveur, mise en cache. */
    public function estMsg(): bool
    {
        return $this->estMessage() && $this->extension === 'msg';
    }

    /** Un fichier texte : lu directement, rendu échappé, sans outil externe. */
    public function estTexte(): bool
    {
        return $this->categorie === 'texte';
    }

    /** Un scan TIFF n'est pas affichable tel quel par un navigateur : il passe par une conversion PNG. */
    public function estTiff(): bool
    {
        return in_array($this->extension, ['tif', 'tiff'], true);
    }
}
