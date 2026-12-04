<?php

declare(strict_types=1);

namespace Ged\Ui;

use RuntimeException;

/**
 * URL des ressources statiques avec EMPREINTE du contenu (`/assets/css/ged.css?v=3f2a1c…`).
 *
 * L'URL change dès que le fichier change : le navigateur peut donc garder la réponse un an
 * (`Cache-Control: immutable`) sans jamais afficher une ancienne feuille ou un ancien module. Sans
 * empreinte, il revalidait chaque ressource à chaque page — 9 à 25 requêtes par écran (lot v3-perf).
 */
final class Assets
{
    public function __construct(private readonly string $racinePublique)
    {
    }

    /** URL publique versionnée d'une ressource de `public/` (chemin sans slash initial accepté). */
    public function url(string $chemin): string
    {
        $propre = ltrim(str_replace('\\', '/', $chemin), '/');
        $absolu = $this->absolu($propre);
        if ($absolu === null) {
            throw new RuntimeException('ressource statique introuvable : ' . $chemin);
        }

        return '/' . $propre . '?v=' . self::empreinte($absolu);
    }

    /**
     * Versionne d'un coup les `href`/`src` de `public/assets/` et `favicon.svg` du HTML rendu. Une seule
     * règle, donc aucun gabarit oublié ; une URL déjà empreintée (`?v=`) n'est jamais retouchée.
     */
    public function reviser(string $html): string
    {
        $revise = preg_replace_callback(
            '~(href|src)="(/(?:assets/[^"?#]+|favicon\.svg))"~',
            function (array $trouve): string {
                try {
                    return $trouve[1] . '="' . $this->url($trouve[2]) . '"';
                } catch (RuntimeException $e) {
                    // Une ressource absente ne casse pas l'écran : elle reste servie telle quelle et
                    // l'erreur est tracée (le gabarit fautif se corrige par la trace).
                    error_log('[GEDv2 assets] ' . $e->getMessage());

                    return $trouve[0];
                }
            },
            $html,
        );

        return is_string($revise) ? $revise : $html;
    }

    /** Empreinte courte (12 hexadécimaux) du CONTENU, pas seulement de la date : un déploiement change l'URL. */
    public static function empreinte(string $fichier): string
    {
        $algorithme = in_array('xxh128', hash_algos(), true) ? 'xxh128' : 'md5';
        $hash = @hash_file($algorithme, $fichier);
        if ($hash === false) {
            throw new RuntimeException('empreinte de ressource statique impossible : ' . $fichier);
        }

        return substr($hash, 0, 12);
    }

    /** Chemin réel sous `public/`, ou null si la ressource n'existe pas ou sort du dossier public. */
    private function absolu(string $propre): ?string
    {
        $base = realpath($this->racinePublique);
        $candidat = realpath($this->racinePublique . '/' . $propre);
        if ($base === false || $candidat === false || !is_file($candidat)) {
            return null;
        }
        $base = str_replace('\\', '/', $base);
        $candidat = str_replace('\\', '/', $candidat);

        return str_starts_with($candidat, $base . '/') ? $candidat : null;
    }
}
