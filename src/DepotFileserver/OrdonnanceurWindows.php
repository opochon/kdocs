<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Socle\TacheWindows;

/**
 * Planification Windows par `schtasks` : une tâche `\GED\<base>-veille` toutes les cinq minutes,
 * qui lance `php tools/tache.php veille --base=… --env=…`. `/f` rend la pose idempotente
 * (réinstaller remplace la tâche au lieu d'en créer une seconde) ; `/delete /f` la retire sans
 * toucher aux autres.
 *
 * La tâche est enregistrée à partir de sa DÉFINITION XML (`/create /xml`) et non par `/tr` : `/tr`
 * reçoit la commande en UN argument, et `escapeshellarg()` en supprimait les guillemets internes
 * (défaut du 10.12.2026, la tâche sortait en code 1 et le fonds n'était plus relevé). Le XML sépare
 * `<Command>` et `<Arguments>` : chaque argument arrive tel quel. Voir `Socle\TacheWindows`.
 *
 * Portable : aucune dépendance à PowerShell ni à un service pour POSER. Le résultat de `schtasks`
 * est nommé, jamais avalé : un refus (droits, nom déjà pris) remonte à l'installateur et à l'écran.
 * La LECTURE du dernier code de sortie passe par les objets du planificateur (PowerShell) : le texte
 * de `schtasks /query /v` est traduit, illisible par un programme.
 */
final class OrdonnanceurWindows implements Ordonnanceur
{
    public function poser(string $nom, string $commande, int $intervalleMinutes): array
    {
        $fichier = TacheWindows::fichier(TacheWindows::xml(
            $commande,
            $intervalleMinutes,
            'K-GED — ' . $nom . ' (posée par l’installation)',
        ));
        try {
            $ligne = sprintf(
                'schtasks /Create /TN %s /XML %s /F',
                escapeshellarg($nom),
                escapeshellarg($fichier),
            );
            [$code, $sortie] = $this->executer($ligne);
        } finally {
            @unlink($fichier);
        }
        if ($code !== 0) {
            return ['ok' => false, 'message' => 'schtasks a refusé la tâche « ' . $nom . ' » (code ' . $code . ') : ' . trim($sortie)];
        }

        return ['ok' => true, 'message' => 'tâche « ' . $nom . ' » posée toutes les ' . max(1, $intervalleMinutes) . ' minutes'];
    }

    public function retirer(string $nom): array
    {
        if (!$this->installee($nom)) {
            return ['ok' => true, 'message' => 'tâche « ' . $nom . ' » déjà absente'];
        }
        [$code, $sortie] = $this->executer('schtasks /delete /tn ' . escapeshellarg($nom) . ' /f');
        if ($code !== 0) {
            return ['ok' => false, 'message' => 'schtasks n’a pas retiré « ' . $nom . ' » (code ' . $code . ') : ' . trim($sortie)];
        }

        return ['ok' => true, 'message' => 'tâche « ' . $nom . ' » retirée'];
    }

    public function installee(string $nom): bool
    {
        [$code] = $this->executer('schtasks /query /tn ' . escapeshellarg($nom));

        return $code === 0;
    }

    public function dernierResultat(string $nom): array
    {
        return TacheWindows::dernierResultat($nom);
    }

    /**
     * @return array{0:int, 1:string} code de sortie et sortie complète
     */
    private function executer(string $commande): array
    {
        $sorties = [];
        $code = 0;
        exec($commande . ' 2>&1', $sorties, $code);

        return [$code, implode("\n", $sorties)];
    }
}
