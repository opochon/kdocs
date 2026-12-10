<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Config;

/**
 * Planification des instantanés et de la surveillance : le bouton « Prendre un instantané », le relevé
 * et les travaux planifiés appellent les mêmes services. Windows reçoit deux tâches planifiées
 * (schtasks : instantané selon la fréquence, relevé toutes les cinq minutes), Linux deux lignes cron ;
 * aucune installation silencieuse : le résultat est nommé et journalisé comme un réglage.
 */
final class Planification
{
    private const MARQUEUR = '# K-GED instantanes';
    private const MARQUEUR_SURVEILLANCE = '# K-GED instantanes surveillance';
    private const RELEVE_CRON = '*/5 * * * *';
    private const RELEVE_WINDOWS_MINUTES = '5';

    public function __construct(
        private readonly Config $config,
        private readonly Executeur $executeur,
        private readonly DepotInstantanes $depot,
    ) {
    }

    /** @return array{planification:string,ligne_cron:string,ligne_releve:string,tache_windows:string,detail:string} */
    public function etat(): array
    {
        $planification = $this->depot->config()['planification'];

        return [
            'planification' => $planification,
            'ligne_cron' => $this->ligneCron($planification),
            'ligne_releve' => $this->ligneReleve(),
            'tache_windows' => $this->tacheWindows(),
            'detail' => $this->executeur->os() === 'Windows'
                ? 'Tâches planifiées Windows : ' . $this->tacheWindows() . ' pour l’instantané ; '
                    . $this->tacheSurveillance() . ' pour le relevé toutes les ' . self::RELEVE_WINDOWS_MINUTES . ' minutes.'
                : 'Lignes cron à poser par l’administrateur : ' . $this->ligneCron($planification)
                    . ' ; relevé de surveillance : ' . $this->ligneReleve(),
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
            return $this->poserWindows($frequence);
        }

        $actuel = $this->executeur->executer(['crontab', '-l']);
        $lignes = $this->lignesSansKged($actuel->ok() ? $actuel->sortie : '');
        $lignes[] = self::MARQUEUR;
        $lignes[] = $this->ligneCron($frequence);
        $lignes[] = self::MARQUEUR_SURVEILLANCE;
        $lignes[] = $this->ligneReleve();
        $resultat = $this->executeur->executer(['crontab', '-'], implode("\n", $lignes) . "\n");
        if (!$resultat->ok()) {
            return ['ok' => false, 'message' => 'Planification cron refusée : ' . $resultat->message()
                . '. Droits nécessaires : compte porteur de la crontab de l’application.'];
        }

        return ['ok' => true, 'message' => 'Lignes cron posées (' . $frequence . ') : ' . $this->ligneCron($frequence)
            . ' et relevé de surveillance ' . $this->ligneReleve()];
    }

    /** @return array{ok:bool,message:string} */
    private function poserWindows(string $frequence): array
    {
        $resultat = $this->executeur->executer(['schtasks', '/Create', '/SC', $frequence === 'horaire' ? 'HOURLY' : 'DAILY',
            '/TN', $this->tacheWindows(), '/TR', $this->commandeScript(), '/F']);
        if (!$resultat->ok()) {
            return ['ok' => false, 'message' => 'Planification Windows refusée : ' . $resultat->message()
                . '. Droits nécessaires : administrateur local pour créer la tâche ' . $this->tacheWindows() . '.'];
        }
        $surveillance = $this->executeur->executer(['schtasks', '/Create', '/SC', 'MINUTE', '/MO', self::RELEVE_WINDOWS_MINUTES,
            '/TN', $this->tacheSurveillance(), '/TR', $this->commandeReleve(), '/F']);
        if (!$surveillance->ok()) {
            return ['ok' => false, 'message' => 'Instantanés planifiés, mais relevé de surveillance refusé : '
                . $surveillance->message() . '. Droits nécessaires : administrateur local pour créer la tâche '
                . $this->tacheSurveillance() . '.'];
        }

        return ['ok' => true, 'message' => 'Tâches planifiées créées : ' . $this->tacheWindows() . ' (' . $frequence
            . ') et ' . $this->tacheSurveillance() . ' (toutes les ' . self::RELEVE_WINDOWS_MINUTES . ' minutes).'];
    }

    /** @return array{ok:bool,message:string} */
    private function retirer(string $auteur): array
    {
        if ($this->executeur->os() === 'Windows') {
            $messages = [];
            foreach ([$this->tacheWindows(), $this->tacheSurveillance()] as $tache) {
                $resultat = $this->executeur->executer(['schtasks', '/Delete', '/TN', $tache, '/F']);
                $messages[] = $resultat->ok() ? 'tâche ' . $tache . ' retirée' : 'aucune tâche ' . $tache . ' à retirer';
            }

            return ['ok' => true, 'message' => 'Planification manuelle : ' . implode(' ; ', $messages) . '.'];
        }
        $actuel = $this->executeur->executer(['crontab', '-l']);
        $brutes = $this->lignesBrutes($actuel->ok() ? $actuel->sortie : '');
        $restantes = $this->lignesSansKged($actuel->ok() ? $actuel->sortie : '');
        if (count($restantes) === count($brutes)) {
            return ['ok' => true, 'message' => 'Planification manuelle : aucune ligne cron K-GED à retirer.'];
        }
        $resultat = $this->executeur->executer(['crontab', '-'], implode("\n", $restantes) . "\n");
        if (!$resultat->ok()) {
            return ['ok' => false, 'message' => 'Retrait de la planification cron refusé : ' . $resultat->message()];
        }

        return ['ok' => true, 'message' => 'Planification manuelle : lignes cron K-GED (instantané et relevé) retirées.'];
    }

    public function ligneCron(string $frequence): string
    {
        // La configuration de l'instance (`GED_ENV`) voyage AVEC la commande : une tâche cron hérite
        // d'un environnement minimal et lirait sinon le `.env` du dépôt de code, donc un autre fonds.
        $commande = 'cd ' . escapeshellarg($this->config->racine()) . ' && '
            . $this->config->prefixeEnvironnementCron() . escapeshellarg(PHP_BINARY)
            . ' tools/instantanes/prendre.php';
        $planification = match ($frequence) {
            'horaire' => '0 * * * *',
            'quotidienne' => '0 2 * * *',
            default => '# manuelle',
        };

        return $planification . ' ' . $commande;
    }

    /** Relevé comparatif court : aucun démon, la ligne cron suffit sur hébergement mutualisé. */
    public function ligneReleve(): string
    {
        return self::RELEVE_CRON . ' cd ' . escapeshellarg($this->config->racine()) . ' && '
            . $this->config->prefixeEnvironnementCron() . escapeshellarg(PHP_BINARY)
            . ' tools/instantanes/relever.php';
    }

    public function tacheWindows(): string
    {
        return 'GED\\' . $this->config->get('DB_NAME', 'gedv2') . '-instantanes';
    }

    public function tacheSurveillance(): string
    {
        return 'GED\\' . $this->config->get('DB_NAME', 'gedv2') . '-surveillance';
    }

    /**
     * Commande d'une tâche Windows : configuration d'instance d'abord (`cmd /c set "GED_ENV=…" && …`),
     * puis le programme. Sans instance, la commande reste celle d'avant.
     *
     * @param string $script chemin relatif à la racine, séparateurs `/`
     */
    private function commandeWindows(string $script): string
    {
        $commande = '"' . PHP_BINARY . '" "' . rtrim(str_replace('/', '\\', $this->config->racine()), '\\')
            . '\\' . str_replace('/', '\\', $script) . '"';
        $prefixe = $this->config->prefixeEnvironnementCmd();

        return $prefixe === '' ? $commande : 'cmd /c ' . $prefixe . $commande;
    }

    private function commandeScript(): string
    {
        return $this->commandeWindows('tools/instantanes/prendre.php');
    }

    private function commandeReleve(): string
    {
        return $this->commandeWindows('tools/instantanes/relever.php');
    }

    /** @return list<string> */
    private function lignesBrutes(string $sortie): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/\R/', $sortie) ?: []),
            static fn (string $ligne): bool => $ligne !== '',
        ));
    }

    /** @return list<string> */
    private function lignesSansKged(string $sortie): array
    {
        return array_values(array_filter(
            $this->lignesBrutes($sortie),
            static fn (string $ligne): bool => !str_contains($ligne, 'tools/instantanes/prendre.php')
                && !str_contains($ligne, 'tools/instantanes/relever.php')
                && !str_contains($ligne, self::MARQUEUR),
        ));
    }
}
