<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

/**
 * Scan du dépôt : empreinte sha256 de TOUS les fichiers, à un instant donné. Un scan ne modifie
 * rien ; c'est la Veille qui compare, versionne et garantit.
 *
 * REPRISE SANS TOUT RELIRE : les entrées du manifeste précédent (empreinte, taille, date de
 * modification) sont réutilisées quand la taille n'a pas bougé et que la date de modification est
 * ANTÉRIEURE au début du relevé précédent. Un fichier touché pendant ou après ce relevé est
 * toujours recomposé (fenêtre de prudence d'une seconde, la résolution de `mtime`), donc une
 * modification hors GED faite juste après un passage n'est jamais manquée.
 *
 * Portable Windows/Linux : le parcours normalise les séparateurs, l'empreinte est identique.
 */
final class Scanner
{
    public function __construct(private readonly string $racine)
    {
    }

    public function racine(): string
    {
        return rtrim(str_replace('\\', '/', $this->racine), '/');
    }

    /**
     * @param array<string, array<string, mixed>> $connues entrées du manifeste précédent
     * @param null|string $depuis début du relevé précédent (ISO 8601), seuil du cache
     * @return array<string, array{absolu:string, taille:int, mtime:int, empreinte:string}>
     */
    public function scan(array $connues = [], ?string $depuis = null): array
    {
        $fichiers = Arborescence::parcourir($this->racine());
        $seuil = $depuis !== null ? strtotime($depuis) : false;
        foreach ($fichiers as $relatif => $info) {
            $empreinte = null;
            $ancien = $connues[$relatif] ?? null;
            if (is_array($ancien)
                && (string) ($ancien['empreinte'] ?? '') !== ''
                && (int) ($ancien['taille'] ?? -1) === $info['taille']
                && isset($ancien['mtime'])
                // TAILLE + DATE DE MODIFICATION D'ABORD : un fichier dont les deux sont identiques
                // au manifeste n'est pas rouvert. La fenêtre de prudence garde le cas d'un fichier
                // touché pendant le relevé précédent.
                && (int) $ancien['mtime'] === $info['mtime']
                && $seuil !== false
                && $info['mtime'] < $seuil) {
                $empreinte = (string) $ancien['empreinte'];
            }
            $fichiers[$relatif]['empreinte'] = $empreinte ?? Arborescence::empreinte($info['absolu']);
        }

        return $fichiers;
    }
}
