<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

/**
 * DÉPÔT SÉPARÉ : la garantie des versions, des fichiers déplacés et des fichiers supprimés hors GED.
 *
 * Le dossier masqué `.<fichier>` est le confort, à côté du document ; il peut être effacé par un
 * malveillant, il n'est donc PAS la garantie. Ce dépôt séparé (une autre racine, idéalement un autre
 * support) conserve chaque contenu adressé par son empreinte sha256, avec la correspondance vers
 * l'emplacement d'origine sur le stockage et les métadonnées associées. Aucune suppression : un
 * contenu déjà conservé est idempotent.
 *
 * Portable Windows/Linux : arborescence dérivée de l'empreinte, séparateurs `/`.
 */
final class DepotSepare
{
    public function __construct(private readonly string $racine)
    {
    }

    public function racine(): string
    {
        return rtrim(str_replace('\\', '/', $this->racine), '/');
    }

    /** Chemin de l'objet adressé par contenu (`objets/ab/cd/<sha256>`), partagé par tous les provenances. */
    public function cheminObjet(string $empreinte): string
    {
        return $this->racine() . '/objets/' . substr($empreinte, 0, 2) . '/' . substr($empreinte, 2, 2) . '/' . $empreinte;
    }

    public function aCopie(string $empreinte): bool
    {
        return $empreinte !== '' && is_file($this->cheminObjet($empreinte));
    }

    /**
     * Conserve le contenu d'un fichier dans le dépôt séparé (idempotent par empreinte) et met à jour
     * la correspondance vers son emplacement d'origine et ses métadonnées fournies.
     *
     * Un second relevé sans changement ne relit PAS la source : si l'objet adressé par l'empreinte
     * est déjà là, aucune empreinte n'est recalculée, et la correspondance n'est pas réécrite
     * lorsque ce chemin y figure déjà (les vues ne gonflent plus à chaque passage).
     *
     * @param array<string,mixed> $metadonnees
     */
    public function conserver(string $absoluSource, string $empreinte, string $cheminOrigine, array $metadonnees, ?string $instant): void
    {
        if (!is_file($absoluSource)) {
            throw new \RuntimeException('dépôt séparé : source absente ' . $absoluSource);
        }
        $objet = $this->cheminObjet($empreinte);
        if (!is_file($objet)) {
            $calculee = Arborescence::empreinte($absoluSource);
            if ($calculee !== $empreinte) {
                throw new \RuntimeException('dépôt séparé : empreinte incohérente pour ' . $cheminOrigine);
            }
            Arborescence::assurerDossier(dirname($objet));
            if (!@copy($absoluSource, $objet)) {
                throw new \RuntimeException('dépôt séparé : copie impossible vers ' . $objet);
            }
        }
        $this->noterCorrespondance($empreinte, $cheminOrigine, (int) filesize($absoluSource), $metadonnees, $instant);
    }

    /**
     * @param array<string,mixed> $metadonnees
     */
    private function noterCorrespondance(string $empreinte, string $cheminOrigine, int $taille, array $metadonnees, ?string $instant): void
    {
        $fichier = $this->cheminCorrespondance($empreinte);
        $existante = is_file($fichier) ? json_decode((string) file_get_contents($fichier), true) : null;
        $vues = is_array($existante) && is_array($existante['vues'] ?? null) ? $existante['vues'] : [];
        $dejaVu = false;
        foreach ($vues as $vue) {
            if (is_array($vue) && ($vue['chemin_origine'] ?? null) === $cheminOrigine) {
                $dejaVu = true;
                break;
            }
        }
        $memesMetadonnees = is_array($existante)
            && is_array($existante['meta'] ?? null)
            && $existante['meta'] == $metadonnees;
        if ($dejaVu && $memesMetadonnees) {
            return;   // rien de neuf : ne pas réécrire 2 000 correspondances à chaque passage
        }
        if (!$dejaVu) {
            $vues[] = ['chemin_origine' => $cheminOrigine, 'taille' => $taille, 'vu_le' => $instant];
        }
        Arborescence::assurerDossier(dirname($fichier));
        $contenu = Arborescence::json([
            'empreinte' => $empreinte,
            'taille' => $taille,
            'meta' => $metadonnees,
            'vues' => $vues,
        ], true) . "\n";
        if (file_put_contents($fichier, $contenu) === false) {
            throw new \RuntimeException('dépôt séparé : correspondance non écrite ' . $fichier);
        }
    }

    public function cheminCorrespondance(string $empreinte): string
    {
        return $this->racine() . '/correspondance/' . $empreinte . '.json';
    }

    /** @return array<string,mixed>|null */
    public function correspondance(string $empreinte): ?array
    {
        $fichier = $this->cheminCorrespondance($empreinte);
        if (!is_file($fichier)) {
            return null;
        }
        $donnees = json_decode((string) file_get_contents($fichier), true);

        return is_array($donnees) ? $donnees : null;
    }

    /** Combien de contenus distincts le dépôt séparé garantit. */
    public function compter(): int
    {
        $fichiers = glob($this->racine() . '/correspondance/*.json') ?: [];

        return count($fichiers);
    }

    /**
     * Contenus conservés, avec l'emplacement d'origine auquel ils correspondent : c'est ce que le
     * dépôt séparé peut RENDRE, sans le relire ni le réécrire.
     *
     * `$chemin` filtre sur un emplacement exact, `$dossier` sur un dossier et ses descendants
     * (séparateurs `/`, comme les chemins du manifeste) ; sans filtre, tout le dépôt est listé.
     * Le parcours est borné par `$limite` : l'écran n'a jamais besoin de charger un fonds entier en
     * mémoire pour afficher les derniers contenus garantis.
     *
     * @return list<array{empreinte:string, chemin_origine:string, taille:int, vu_le:?string,
     *                     meta:array<string,mixed>, objet_present:bool}>
     */
    public function versions(?string $chemin = null, ?string $dossier = null, int $limite = 2000): array
    {
        $dossier = $dossier !== null ? rtrim(str_replace('\\', '/', $dossier), '/') : null;
        $versions = [];
        foreach (glob($this->racine() . '/correspondance/*.json') ?: [] as $fichier) {
            $contenu = file_get_contents($fichier);
            $donnees = $contenu === false ? null : json_decode($contenu, true);
            if (!is_array($donnees)) {
                continue;
            }
            $empreinte = (string) ($donnees['empreinte'] ?? '');
            if ($empreinte === '') {
                continue;
            }
            $meta = is_array($donnees['meta'] ?? null) ? $donnees['meta'] : [];
            $taille = (int) ($donnees['taille'] ?? 0);
            $present = $this->aCopie($empreinte);
            foreach (is_array($donnees['vues'] ?? null) ? $donnees['vues'] : [] as $vue) {
                if (!is_array($vue)) {
                    continue;
                }
                $origine = (string) ($vue['chemin_origine'] ?? '');
                if ($origine === '' || ($chemin !== null && $origine !== $chemin)) {
                    continue;
                }
                if ($dossier !== null && $dossier !== '' && $origine !== $dossier
                    && !str_starts_with($origine, $dossier . '/')) {
                    continue;
                }
                $versions[] = [
                    'empreinte' => $empreinte,
                    'chemin_origine' => $origine,
                    'taille' => (int) ($vue['taille'] ?? $taille),
                    'vu_le' => isset($vue['vu_le']) ? (string) $vue['vu_le'] : null,
                    'meta' => $meta,
                    'objet_present' => $present,
                ];
                if (count($versions) >= $limite) {
                    return $versions;
                }
            }
        }

        return $versions;
    }

    /**
     * Emplacements d'origine connus pour une empreinte : « où est parti ce fichier ».
     *
     * @return list<string>
     */
    public function origines(string $empreinte): array
    {
        $correspondance = $this->correspondance($empreinte);
        if ($correspondance === null || !is_array($correspondance['vues'] ?? null)) {
            return [];
        }
        $origines = [];
        foreach ($correspondance['vues'] as $vue) {
            if (is_array($vue) && is_string($vue['chemin_origine'] ?? null)) {
                $origines[] = $vue['chemin_origine'];
            }
        }

        return array_values(array_unique($origines));
    }
}
