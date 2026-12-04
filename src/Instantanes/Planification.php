<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Config;

/**
 * Planification des instantanés : le bouton « Prendre un instantané » et le travail planifié appellent
 * le même service. Windows reçoit une tâche planifiée (schtasks), Linux une ligne cron ; aucune
 * installation silencieuse : le résultat est nommé et journalisé comme un réglage.
 */
final class Planification
{
    public function __construct(
        private readonly Config $config,
        private readonly Executeur $executeur,
        private readonly DepotInstantanes $depot,
    ) {
    }

    /** @return array{planification:string,ligne_cron:string,tache_windows:string,detail:string} */
    public function etat(): array
    {
        $planification = $this->depot->config()['planification'];

        return [
            'planification' => $planification,
            'ligne_cron' => $this->ligneCron($planification),
            'tache_windows' => $this->tacheWindows(),
            'detail' => $this->executeur->os() === 'Windows'
                ? 'Tâche planifiée Windows : ' . $this->tacheWindows()
                : 'Ligne cron à poser par l’administrateur : ' . $this->ligneCron($planification),
        ];
    }

    /** @return array{ok:bool,message:string} */
    public function poser(string $frequence, string $auteur = 'systeme'): array
    {
        if (!in_array($frequence, ['manuelle', 'horaire', 'quotidienne'], true)) {
            throw new ErreurInstantane('planification invalide : manuelle, horaire ou quotidienne');
        }
        $config = $this->depot->config();
        $config['planification'] = $frequence;
        $this->depot->enregistrerConfig($config, $auteur);
        if ($frequence === 'manuelle') {
            return $this->retirer($auteur);
        }
        if ($this->executeur->os() === 'Windows') {
            $resultat = $this->executeur->executer(['schtasks', '/Create', '/SC', $frequence === 'horaire' ? 'HOURLY' : 'DAILY',
                '/TN', $this->tacheWindows(), '/TR', $this->commandeScript(), '/F']);
            if (!$resultat->ok()) {
                return ['ok' => false, 'message' => 'Planification Windows refusée : ' . $resultat->message()
                    . '. Droits nécessaires : administrateur local pour créer la tâche ' . $this->tacheWindows() . '.'];
            }

            return ['ok' => true, 'message' => 'Tâche planifiée ' . $this->tacheWindows() . ' créée (' . $frequence . ').'];
        }

        $actuel = $this->executeur->executer(['crontab', '-l']);
        $lignes = $actuel->ok() ? (preg_split('/\R/', trim($actuel->sortie)) ?: []) : [];
        $lignes = array_values(array_filter($lignes, static fn (string $l): bool => !str_contains($l, 'tools/instantanes/prendre.php')
            && !str_contains($l, '# K-GED instantanes')));
        $lignes[] = '# K-GED instantanes';
        $lignes[] = $this->ligneCron($frequence);
        $resultat = $this->executeur->executer(['crontab', '-'], implode("\n", $lignes) . "\n");
        if (!$resultat->ok()) {
            return ['ok' => false, 'message' => 'Planification cron refusée : ' . $resultat->message()
                . '. Droits nécessaires : compte porteur de la crontab de l’application.'];
        }

        return ['ok' => true, 'message' => 'Ligne cron posée (' . $frequence . ') : ' . $this->ligneCron($frequence)];
    }

    /** @return array{ok:bool,message:string} */
    private function retirer(string $auteur): array
    {
        if ($this->executeur->os() === 'Windows') {
            $resultat = $this->executeur->executer(['schtasks', '/Delete', '/TN', $this->tacheWindows(), '/F']);
            if (!$resultat->ok()) {
                return ['ok' => true, 'message' => 'Planification manuelle : aucune tâche ' . $this->tacheWindows() . ' à retirer.'];
            }

            return ['ok' => true, 'message' => 'Planification manuelle : tâche ' . $this->tacheWindows() . ' retirée.'];
        }
        $actuel = $this->executeur->executer(['crontab', '-l']);
        $lignes = $actuel->ok() ? (preg_split('/\R/', trim($actuel->sortie)) ?: []) : [];
        $restantes = array_values(array_filter($lignes, static fn (string $l): bool => !str_contains($l, 'tools/instantanes/prendre.php')
            && !str_contains($l, '# K-GED instantanes')));
        if ($restantes === $lignes) {
            return ['ok' => true, 'message' => 'Planification manuelle : aucune ligne cron K-GED à retirer.'];
        }
        $resultat = $this->executeur->executer(['crontab', '-'], implode("\n", $restantes) . "\n");
        if (!$resultat->ok()) {
            return ['ok' => false, 'message' => 'Retrait de la planification cron refusé : ' . $resultat->message()];
        }

        return ['ok' => true, 'message' => 'Planification manuelle : ligne cron K-GED retirée.'];
    }

    public function ligneCron(string $frequence): string
    {
        $commande = 'cd ' . escapeshellarg($this->config->racine()) . ' && ' . escapeshellarg(PHP_BINARY)
            . ' tools/instantanes/prendre.php';
        $planification = match ($frequence) {
            'horaire' => '0 * * * *',
            'quotidienne' => '0 2 * * *',
            default => '# manuelle',
        };

        return $planification . ' ' . $commande;
    }

    public function tacheWindows(): string
    {
        return 'GED\\' . $this->config->get('DB_NAME', 'gedv2') . '-instantanes';
    }

    private function commandeScript(): string
    {
        return '"' . PHP_BINARY . '" "' . $this->config->racine() . '\\tools\\instantanes\\prendre.php"';
    }
}
