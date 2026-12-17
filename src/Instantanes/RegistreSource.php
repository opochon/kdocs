<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\DepotFileserver\Arborescence;
use Throwable;

/**
 * REGISTRE D'UNE SOURCE MONTÉE dans un instantané : chaque fichier de la source est relevé
 * (chemin, taille, dates, SHA-256, propriétaire) SANS JAMAIS écrire dans la source.
 *
 * L'espace nécessaire à une copie complète est mesuré AVANT toute copie. Si la destination des
 * instantanés ne permet pas cette copie, le registre SEUL est conservé et la limite est nommée :
 * l'écran de santé la reprend telle quelle, jamais un succès silencieux.
 *
 * Les contenus sont dédupliqués par empreinte dans le magasin `blobs/` du dépôt d'instantanés
 * (même convention que l'instantané applicatif).
 */
final class RegistreSource
{
    /** @var (\Closure(string): (int|false))|null */
    private readonly ?\Closure $espaceLibre;

    /**
     * @param (\Closure(string): (int|false))|null $espaceLibre mesure d'espace injectable (tests)
     */
    public function __construct(?\Closure $espaceLibre = null)
    {
        $this->espaceLibre = $espaceLibre;
    }

    /**
     * @param array<string, mixed> $source ligne de `sources_dossiers` (id, nom, racine, disponible…)
     * @return array<string, mixed> résumé compact rangé dans le registre des instantanés
     */
    public function enregistrer(array $source, string $dossierInstantane, string $depot): array
    {
        $id = (int) ($source['id'] ?? 0);
        $nom = (string) ($source['nom'] ?? ('Source ' . $id));
        $racine = rtrim(str_replace('\\', '/', (string) ($source['racine'] ?? '')), '/');
        $instant = Dates::iso((int) (new HorlogeSysteme())->maintenant());
        $resume = [
            'source_id' => $id,
            'nom' => $nom,
            'racine' => $racine,
            'fichiers' => 0,
            'fichiers_avec_empreinte' => 0,
            'octets' => 0,
            'espace_requis' => 0,
            'espace_disponible' => null,
            'copie_complete' => false,
            'registre_seul' => true,
            'blobs_copies' => 0,
            'limite' => '',
            'registre' => 'sources/source-' . $id . '.json',
        ];
        if (($source['disponible'] ?? false) !== true || $racine === '' || !is_dir($racine)) {
            $resume['limite'] = 'source indisponible : le montage est absent — aucun registre de fichier';

            return $resume;
        }

        $fichiers = $this->relever($racine);
        $total = 0;
        $avecEmpreinte = 0;
        foreach ($fichiers as $fichier) {
            $total += (int) $fichier['taille'];
            if ((string) $fichier['empreinte'] !== '') {
                ++$avecEmpreinte;
            }
        }
        $resume['fichiers'] = count($fichiers);
        $resume['fichiers_avec_empreinte'] = $avecEmpreinte;
        $resume['octets'] = $total;
        $resume['espace_requis'] = $total;

        $libre = $this->espaceDisponible($depot);
        $resume['espace_disponible'] = $libre === false ? null : $libre;
        $copieComplete = $libre !== false && $libre >= $total;
        $limite = '';
        if (!$copieComplete) {
            $limite = sprintf(
                'copie complète impossible : %s requis, %s libres sur la destination — registre seul conservé',
                self::taille($total),
                $libre === false ? 'espace disque inconnu' : self::taille(max(0, $libre)),
            );
        } else {
            try {
                $resume['blobs_copies'] = $this->copierContenus($racine, $fichiers, $depot);
            } catch (Throwable $e) {
                $copieComplete = false;
                $limite = 'copie interrompue : ' . $e->getMessage() . ' — registre seul conservé';
            }
        }
        $resume['copie_complete'] = $copieComplete;
        $resume['registre_seul'] = !$copieComplete;
        $resume['limite'] = $limite;

        $dossierSources = rtrim($dossierInstantane, '/') . '/sources';
        if (!is_dir($dossierSources) && !mkdir($dossierSources, 0775, true) && !is_dir($dossierSources)) {
            throw new ErreurInstantane('instantané : dossier de registres sources impossible (' . $dossierSources . ')');
        }
        $fichier = rtrim($dossierInstantane, '/') . '/' . $resume['registre'];
        self::ecrireJson($fichier, [
            'source_id' => $id,
            'nom' => $nom,
            'racine' => $racine,
            'instant' => $instant,
            'fichiers' => $fichiers,
            'nombre' => count($fichiers),
            'octets' => $total,
            'espace_requis' => $total,
            'espace_disponible' => $libre === false ? null : $libre,
            'copie_complete' => $copieComplete,
            'registre_seul' => !$copieComplete,
            'limite' => $limite,
        ]);

        return $resume;
    }

    /**
     * Relève chaque fichier de la source : chemin relatif normalisé, taille, dates (modification,
     * changement, accès), SHA-256 et propriétaire. Lecture seule stricte.
     *
     * @return list<array{chemin:string, taille:int, mtime:int, ctime:int, atime:int,
     *   date_modification:string, date_changement:string, date_acces:string,
     *   empreinte:string, proprietaire:string}>
     */
    private function relever(string $racine): array
    {
        $fichiers = [];
        foreach (Arborescence::parcourir($racine) as $relatif => $info) {
            $absolu = (string) $info['absolu'];
            $stat = @stat($absolu);
            $mtime = (int) ($stat['mtime'] ?? $info['mtime']);
            $ctime = (int) ($stat['ctime'] ?? $mtime);
            $atime = (int) ($stat['atime'] ?? $mtime);
            $empreinte = '';
            try {
                $empreinte = Arborescence::empreinte($absolu);
            } catch (Throwable $e) {
                error_log('instantané source : empreinte impossible pour ' . $relatif . ' — ' . $e->getMessage());
            }
            $fichiers[] = [
                'chemin' => (string) $relatif,
                'taille' => (int) $info['taille'],
                'mtime' => $mtime,
                'ctime' => $ctime,
                'atime' => $atime,
                'date_modification' => gmdate('c', $mtime),
                'date_changement' => gmdate('c', $ctime),
                'date_acces' => gmdate('c', $atime),
                'empreinte' => $empreinte,
                'proprietaire' => self::proprietaire($absolu, $stat),
            ];
        }

        return $fichiers;
    }

    /**
     * @param list<array{chemin:string, taille:int, empreinte:string}> $fichiers
     */
    private function copierContenus(string $racine, array $fichiers, string $depot): int
    {
        $copies = 0;
        foreach ($fichiers as $fichier) {
            $empreinte = (string) $fichier['empreinte'];
            if ($empreinte === '') {
                continue;
            }
            $blob = InstantaneApplicatif::blob($depot, $empreinte);
            if (is_file($blob)) {
                continue;
            }
            $dossierBlob = dirname($blob);
            if (!is_dir($dossierBlob) && !mkdir($dossierBlob, 0775, true) && !is_dir($dossierBlob)) {
                throw new ErreurInstantane('instantané source : magasin de blobs impossible (' . $dossierBlob . ')');
            }
            $source = $racine . '/' . $fichier['chemin'];
            if (!@copy($source, $blob)) {
                throw new ErreurInstantane('copie impossible de ' . $fichier['chemin']);
            }
            ++$copies;
        }

        return $copies;
    }

    private function espaceDisponible(string $depot): int|false
    {
        if ($this->espaceLibre !== null) {
            return ($this->espaceLibre)($depot);
        }
        $libre = @disk_free_space($depot);

        return $libre === false ? false : (int) $libre;
    }

    /** @param array<int|string, mixed>|false $stat */
    private static function proprietaire(string $absolu, array|false $stat): string
    {
        $uid = is_array($stat) ? (int) ($stat['uid'] ?? -1) : -1;
        if ($uid < 0) {
            $owner = @fileowner($absolu);
            $uid = $owner === false ? -1 : (int) $owner;
        }
        if ($uid < 0) {
            return '';
        }
        if (function_exists('posix_getpwuid')) {
            $compte = @posix_getpwuid($uid);
            if (is_array($compte) && trim((string) $compte['name']) !== '') {
                return trim((string) $compte['name']);
            }
        }

        return (string) $uid;
    }

    private static function taille(int $octets): string
    {
        if ($octets >= 1_048_576) {
            return sprintf('%.1f Mo', $octets / 1_048_576);
        }
        if ($octets >= 1024) {
            return sprintf('%.1f Ko', $octets / 1024);
        }

        return $octets . ' o';
    }

    /** @param array<string, mixed> $donnees */
    private static function ecrireJson(string $fichier, array $donnees): void
    {
        $json = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new ErreurInstantane('registre source non encodable');
        }
        $temporaire = $fichier . '.tmp-' . bin2hex(random_bytes(3));
        if (file_put_contents($temporaire, $json . "\n", LOCK_EX) === false || !@rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new ErreurInstantane('registre source impossible à écrire : ' . $fichier);
        }
    }
}
