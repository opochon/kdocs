<?php

declare(strict_types=1);

namespace Ged\Sources;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\DossiersReception;
use PDO;
use Throwable;

/**
 * GARDE À L'EXÉCUTION : une source déclarée en lecture seule dans la GED (dossier source ou dossier
 * de réception) DOIT être montée en lecture seule au niveau du noyau (`ro` dans `/proc/mounts`).
 *
 * Si le montage effectif est en écriture (`rw`), une tâche qui démarrerait pourrait écrire dans le
 * partage malgré la déclaration — c'est exactement le risque constaté chez Waelti quand le compte
 * de service hérite des droits Windows. La garde refuse donc la tâche avec une cause nommée au lieu
 * de poursuivre, et l'écran de santé affiche le même écart.
 *
 * La garde se ferme en cas de doute : si la table des montages (`/proc/1/mounts` et `/proc/mounts`)
 * est illisible ou vide, ou si un chemin déclaré en lecture seule n'est couvert par aucun montage,
 * elle refuse au lieu de laisser passer.
 *
 * Le contrôle ne s'applique qu'aux sources réellement montées par un chemin explicite et présentes
 * sur le disque ; la source interne `Documents` (chemin NULL) et les sources absentes ne sont pas
 * jugées ici (l'absence est déjà signalée par la santé).
 */
final class GardeMontage
{
    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
        private readonly ?Montages $montages = null,
    ) {
    }

    public static function depuisConfig(Config $config, ?PDO $pdo = null, ?Montages $montages = null): self
    {
        return new self($config, $pdo, $montages);
    }

    private function montages(): Montages
    {
        return $this->montages ?? Montages::systeme();
    }

    /**
     * Cause nommée quand la table des montages est illisible, ou null quand elle est exploitable.
     * Une table illisible ferme la garde : aucune preuve de lecture seule n'est possible.
     */
    public function problemeLecture(): ?string
    {
        $cause = $this->montages()->causeIllisible();
        if ($cause === null) {
            return null;
        }

        return 'garde de montage : ' . $cause
            . ' — impossible de vérifier les sources en lecture seule, tâche refusée';
    }

    /**
     * Sources déclarées en lecture seule dont le montage effectif est en écriture, ou dont le
     * montage est introuvable dans la table (doute). Vide si la table elle-même est illisible : le
     * refus est alors porté par `problemeLecture()` / `refus()`.
     *
     * @return list<array{genre:string, id:string, nom:string, chemin:string, point:string, mode:string}>
     */
    public function ecarts(): array
    {
        $montages = $this->montages();
        if (!$montages->lisible()) {
            return [];
        }
        $pdo = $this->pdo;
        if ($pdo === null) {
            try {
                $pdo = Base::pdo($this->config);
            } catch (Throwable) {
                return [];
            }
        }
        $ecarts = [];

        foreach ((new Sources($this->config, $pdo, $montages))->tous() as $source) {
            if (!$source['lecture_seule'] || $source['chemin'] === null || !$source['disponible']) {
                continue;
            }
            $montage = $montages->pour($source['racine']);
            if ($montage !== null && $montage['lecture_seule']) {
                continue;
            }
            $ecarts[] = [
                'genre' => 'source',
                'id' => (string) $source['id'],
                'nom' => $source['nom'],
                'chemin' => $source['racine'],
                'point' => $montage['point'] ?? '',
                'mode' => $montage === null ? 'inconnu' : 'rw',
            ];
        }

        foreach ((new DossiersReception($this->config))->sourcesAbsolues() as $reception) {
            if (!$reception['lecture_seule'] || !is_dir($reception['chemin'])) {
                continue;
            }
            $montage = $montages->pour($reception['chemin']);
            if ($montage !== null && $montage['lecture_seule']) {
                continue;
            }
            $ecarts[] = [
                'genre' => 'reception',
                'id' => $reception['id'],
                'nom' => $reception['nom'] !== '' ? $reception['nom'] : 'Dossier de réception',
                'chemin' => $reception['chemin'],
                'point' => $montage['point'] ?? '',
                'mode' => $montage === null ? 'inconnu' : 'rw',
            ];
        }

        return $ecarts;
    }

    /**
     * Cause de refus lisible, ou null si tous les montages déclarés en lecture seule sont bien `ro`
     * et que la table des montages est exploitable.
     */
    public function refus(): ?string
    {
        $probleme = $this->problemeLecture();
        if ($probleme !== null) {
            return $probleme;
        }
        $ecarts = $this->ecarts();
        if ($ecarts === []) {
            return null;
        }
        $causes = [];
        foreach ($ecarts as $ecart) {
            $genre = $ecart['genre'] === 'reception' ? 'réception' : 'source';
            if ($ecart['mode'] === 'inconnu') {
                $causes[] = sprintf(
                    '%s « %s » (%s) déclarée en lecture seule mais aucun montage ne la couvre dans la table des montages',
                    $genre,
                    $ecart['nom'],
                    $ecart['chemin'],
                );
                continue;
            }
            $causes[] = sprintf(
                '%s « %s » (%s) déclarée en lecture seule mais montée en écriture (rw) sur %s',
                $genre,
                $ecart['nom'],
                $ecart['chemin'],
                $ecart['point'],
            );
        }

        return 'garde de montage : ' . implode(' ; ', $causes) . ' — tâche refusée';
    }
}
