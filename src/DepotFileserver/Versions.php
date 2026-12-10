<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

/**
 * Versions d'un fichier dans un dossier masqué `.<nom du fichier>` à côté de lui
 * (docs/ARCHIVAGE-FILESERVER.md). Chaque version est adressée par contenu : `vNNN_<empreinte8>.<ext>` ;
 * deux contenus égaux ne doublonnent jamais, et l'archive n'est jamais écrasée.
 *
 * L'ARCHIVE FAIT FOI PAR SON CONTENU, PAS PAR SON NOM : une copie passe par un `.part`, l'empreinte du
 * fichier copié est recalculée et comparée à celle attendue, puis un `rename` publie le nom final.
 * `contient()`/`cheminVersion()` relisent l'empreinte du fichier trouvé : une archive tronquée posée à
 * la main n'est jamais tenue pour valide, et `restaurer()` écrit par un temporaire + `rename` pour ne
 * jamais laisser un document vivant tronqué.
 *
 * Ces versions locales sont le CONFORT ; la garantie est le dépôt séparé (`DepotSepare`). L'appelant
 * (Veille) alimente les deux à chaque contenu nouveau.
 */
final class Versions
{
    public function dossier(string $absoluDocument): string
    {
        return Arborescence::dossierVersions($absoluDocument);
    }

    /**
     * Versions présentes, triées par numéro. Les copies en cours (`.part`) ne sont jamais listées :
     * une copie non publiée n'est pas une version.
     *
     * @return list<array{numero:int, empreinte:string, fichier:string, taille:int}>
     */
    public function lister(string $absoluDocument): array
    {
        $dossier = $this->dossier($absoluDocument);
        $versions = [];
        foreach (glob($dossier . '/v*') ?: [] as $fichier) {
            if (str_ends_with(strtolower($fichier), '.part')) {
                continue;
            }
            if (preg_match('#/v(\d{3,})_([0-9a-f]{8,})#', str_replace('\\', '/', $fichier), $trouve) !== 1) {
                continue;
            }
            $versions[] = [
                'numero' => (int) $trouve[1],
                'empreinte' => (string) $trouve[2],
                'fichier' => str_replace('\\', '/', $fichier),
                'taille' => (int) (filesize($fichier) ?: 0),
            ];
        }
        usort($versions, static fn (array $a, array $b): int => $a['numero'] <=> $b['numero']);

        return $versions;
    }

    public function contient(string $absoluDocument, string $empreinte): bool
    {
        return $this->cheminVersion($absoluDocument, $empreinte) !== null;
    }

    /**
     * Chemin de la version dont l'empreinte commence par `$empreinte`, ou null. Le NOM ne suffit pas :
     * le contenu trouvé doit confirmer l'empreinte qui le nomme (une copie interrompue ou une archive
     * tronquée déposée à la main est refusée), et une empreinte complète doit correspondre à l'octet.
     */
    public function cheminVersion(string $absoluDocument, string $empreinte): ?string
    {
        $empreinte = strtolower(trim($empreinte));
        if ($empreinte === '') {
            return null;
        }
        foreach ($this->lister($absoluDocument) as $version) {
            if (!str_starts_with($empreinte, $version['empreinte']) && !str_starts_with($version['empreinte'], $empreinte)) {
                continue;
            }
            $reelle = hash_file('sha256', $version['fichier']);
            if ($reelle === false || !str_starts_with($reelle, $version['empreinte'])) {
                continue;
            }
            if (strlen($empreinte) === 64 && $reelle !== $empreinte) {
                continue;
            }

            return $version['fichier'];
        }

        return null;
    }

    /**
     * Archive le contenu ACTUEL du fichier comme version `$numero`, nommée par l'empreinte.
     * Idempotent : si ce contenu est déjà archivé (empreinte constatée), le fichier existant est rendu
     * tel quel. Une coupure de copie laisse au pire un `.part` : jamais de `vNNN_*` tronquée publiée.
     */
    public function archiver(string $absoluDocument, int $numero, string $empreinte): string
    {
        $existant = $this->cheminVersion($absoluDocument, substr($empreinte, 0, 8));
        if ($existant !== null) {
            return $existant;
        }
        $dossier = $this->dossier($absoluDocument);
        Arborescence::assurerDossier($dossier);
        Arborescence::cacher($dossier);
        $extension = pathinfo($absoluDocument, PATHINFO_EXTENSION);
        $archive = sprintf('%s/v%03d_%s%s', $dossier, $numero, substr($empreinte, 0, 8), $extension !== '' ? '.' . $extension : '');
        $temporaire = $archive . '.' . bin2hex(random_bytes(4)) . '.part';
        if (!@copy($absoluDocument, $temporaire)) {
            @unlink($temporaire);
            throw new \RuntimeException('version : copie impossible vers ' . $archive);
        }
        $reelle = hash_file('sha256', $temporaire);
        if ($reelle === false || !self::empreinteConforme($empreinte, $reelle)) {
            @unlink($temporaire);
            throw new \RuntimeException('version : copie incomplète pour ' . basename($archive)
                . ' (empreinte attendue ' . substr($empreinte, 0, 8) . ')');
        }
        if (!@rename($temporaire, $archive)) {
            @unlink($temporaire);
            throw new \RuntimeException('version : publication impossible de ' . $archive);
        }

        return $archive;
    }

    /** Numéro à donner à la prochaine version (au moins 1). */
    public function numeroSuivant(string $absoluDocument): int
    {
        $versions = $this->lister($absoluDocument);

        return $versions === [] ? 1 : ((int) end($versions)['numero']) + 1;
    }

    /**
     * Restaure une version : le contenu actuel est d'abord archivé (aucune perte, aucune suppression),
     * puis la version choisie revient à la place du document par un temporaire VÉRIFIÉ et un `rename`
     * atomique. Si la publication échoue, le document vivant reste intact. Rend l'empreinte restaurée.
     */
    public function restaurer(string $absoluDocument, string $empreinte): string
    {
        $source = $this->cheminVersion($absoluDocument, $empreinte);
        if ($source === null) {
            throw new \RuntimeException('version introuvable pour ' . basename($absoluDocument) . ' : ' . $empreinte);
        }
        if (is_file($absoluDocument)) {
            $this->archiver($absoluDocument, $this->numeroSuivant($absoluDocument), Arborescence::empreinte($absoluDocument));
        }
        $attendue = Arborescence::empreinte($source);
        $temporaire = $absoluDocument . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!@copy($source, $temporaire)) {
            @unlink($temporaire);
            throw new \RuntimeException('restauration : copie impossible vers ' . $absoluDocument);
        }
        $reelle = hash_file('sha256', $temporaire);
        if ($reelle === false || $reelle !== $attendue) {
            @unlink($temporaire);
            throw new \RuntimeException('restauration : copie incomplète de la version ' . substr($attendue, 0, 8)
                . ' — le document vivant est intact');
        }
        if (!@rename($temporaire, $absoluDocument)) {
            @unlink($temporaire);
            throw new \RuntimeException('restauration : publication impossible de ' . basename($absoluDocument)
                . ' — le document vivant est intact');
        }

        return Arborescence::empreinte($absoluDocument);
    }

    /** Le contenu copié porte-t-il l'empreinte attendue (complète ou abrégée) ? */
    private static function empreinteConforme(string $attendue, string $reelle): bool
    {
        $attendue = strtolower(trim($attendue));

        return $attendue !== '' && str_starts_with(strtolower($reelle), $attendue);
    }
}
