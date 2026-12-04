<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

/**
 * Planification Windows par `schtasks` : une tâche `\GED\<base>-veille` toutes les cinq minutes,
 * qui lance `php tools/tache.php veille`. `/f` rend la pose idempotente (réinstaller remplace la
 * tâche au lieu d'en créer une seconde) ; `/delete /f` la retire sans toucher aux autres.
 *
 * Portable : aucune dépendance à PowerShell ni à un service. Le résultat de `schtasks` est nommé,
 * jamais avalé : un refus (droits, nom déjà pris) remonte à l'installateur et à l'écran.
 */
final class OrdonnanceurWindows implements Ordonnanceur
{
    public function poser(string $nom, string $commande, int $intervalleMinutes): array
    {
        $ligne = sprintf(
            'schtasks /create /tn %s /tr %s /sc minute /mo %d /it /f',
            escapeshellarg($nom),
            escapeshellarg($commande),
            max(1, $intervalleMinutes),
        );
        [$code, $sortie] = $this->executer($ligne);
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
