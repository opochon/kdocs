<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Config;
use Ged\DepotFileserver\Ordonnanceur;
use Ged\DepotFileserver\OrdonnanceurLinux;
use Ged\DepotFileserver\OrdonnanceurNeutre;
use Ged\DepotFileserver\OrdonnanceurWindows;
use Ged\Instantanes\Horloge;
use Ged\Instantanes\HorlogeSysteme;

/**
 * Planification de la sauvegarde par le planificateur EXISTANT de l'application
 * (`Ged\DepotFileserver\Ordonnanceur` : tâche Windows ou crontab). La tâche se réveille chaque
 * heure ; `tools/sauvegarde.php --auto` ne sauvegarde qu'une fois par jour, après l'heure
 * configurée (02:00 par défaut). L'état de la pose vit à côté des archives, pas en base.
 */
final class Planification
{
    public const INTERVALLE_MINUTES = 60;

    private readonly ?Horloge $horloge;

    public function __construct(
        private readonly string $destination,
        private readonly string $nomTache,
        private readonly string $base,
        private readonly string $commande,
        private readonly Ordonnanceur $ordonnanceur,
        private readonly string $systeme,
        private readonly int $heure = 2,
        ?Horloge $horloge = null,
        private readonly bool $refusSimule = false,
    ) {
        $this->horloge = $horloge;
    }

    public static function pour(
        Config $config,
        ?Ordonnanceur $ordonnanceur = null,
        int $heure = 2,
        ?Horloge $horloge = null,
        bool $refusSimule = false,
    ): self {
        $base = (string) $config->get('DB_NAME', 'gedv2');
        $destination = (new Reglages($config))->destination();
        $racine = rtrim(str_replace('\\', '/', $config->racine()), '/');
        $systeme = PHP_OS_FAMILY;
        $nom = ($systeme === 'Windows' ? '\\GED\\' : '') . $base . '-sauvegarde';
        // La configuration de l'instance (`GED_ENV`) voyage AVEC la commande, comme pour les instantan??s :
        // une t??che cron h??rite d'un environnement minimal et lirait sinon le `.env` du d??p??t de code
        // (autre base, autre compte), d'o?? un ?? Sauvegarde echec ?? chaque heure sans sauvegarde r??elle.
        $prefixe = $systeme === 'Windows' ? '' : $config->prefixeEnvironnementCron();
        $argument = $systeme === 'Windows' ? $config->argumentEnvironnement() : '';
        $commande = $prefixe . sprintf('"%s" "%s/tools/sauvegarde.php" --auto --base=%s', PHP_BINARY, $racine, $base)
            . ($argument !== '' ? ' ' . $argument : '');
        if ($ordonnanceur === null) {
            // Garde-fou : en test, aucune tâche système du poste n'est touchée.
            $ordonnanceur = ($config->get('APP_ENV', '') === 'test' || $base === 'gedv2_test')
                ? new OrdonnanceurNeutre()
                : ($systeme === 'Windows' ? new OrdonnanceurWindows() : new OrdonnanceurLinux());
        }

        return new self($destination, $nom, $base, $commande, $ordonnanceur, $systeme, $heure, $horloge, $refusSimule);
    }

    public function nom(): string
    {
        return $this->nomTache;
    }

    public function commande(): string
    {
        return $this->commande;
    }

    /** @return array{ok:bool, message:string} */
    public function poser(): array
    {
        if ($this->refusSimule) {
            $this->ecrireEtat(['posee' => false, 'cause' => 'pose refusée']);
            $this->journaliser('planification refusée', false);

            return ['ok' => false, 'message' => 'planificateur : pose refusée (aucune tâche système touchée)'];
        }
        $resultat = $this->ordonnanceur->poser($this->nomTache, $this->commande, self::INTERVALLE_MINUTES);
        $this->ecrireEtat([
            'posee' => $resultat['ok'],
            'systeme' => $this->systeme,
            'nom' => $this->nomTache,
            'base' => $this->base,
            'commande' => $this->commande,
            'intervalle_minutes' => self::INTERVALLE_MINUTES,
            'heure' => $this->heure,
            'pose_le' => $this->maintenant()->format('c'),
            'cause' => $resultat['ok'] ? null : $resultat['message'],
        ]);
        $this->journaliser($resultat['message'], $resultat['ok']);

        return $resultat;
    }

    /** @return array{ok:bool, message:string} */
    public function retirer(): array
    {
        $resultat = $this->ordonnanceur->retirer($this->nomTache);
        $etat = $this->lireEtat();
        $etat['posee'] = false;
        $etat['retire_le'] = $this->maintenant()->format('c');
        $etat['cause'] = $resultat['ok'] ? null : $resultat['message'];
        $this->ecrireEtat($etat);
        $this->journaliser($resultat['message'], $resultat['ok']);

        return $resultat;
    }

    /**
     * @return array{posee:bool, systeme:string, nom:string, base:string, commande:string, intervalle_minutes:int,
     *               heure:int, pose_le:?string, retire_le:?string, cause:?string, prochaine:string}
     */
    public function etat(): array
    {
        $etat = $this->lireEtat();
        $prochaine = $this->prochaineExecution();

        return [
            'posee' => !empty($etat['posee']),
            'systeme' => (string) ($etat['systeme'] ?? $this->systeme),
            'nom' => (string) ($etat['nom'] ?? $this->nomTache),
            'base' => (string) ($etat['base'] ?? $this->base),
            'commande' => (string) ($etat['commande'] ?? $this->commande),
            'intervalle_minutes' => (int) ($etat['intervalle_minutes'] ?? self::INTERVALLE_MINUTES),
            'heure' => (int) ($etat['heure'] ?? $this->heure),
            'pose_le' => isset($etat['pose_le']) ? (string) $etat['pose_le'] : null,
            'retire_le' => isset($etat['retire_le']) ? (string) $etat['retire_le'] : null,
            'cause' => isset($etat['cause']) ? (string) $etat['cause'] : null,
            'prochaine' => $prochaine->format('c'),
        ];
    }

    public function prochaineExecution(): DateTimeImmutable
    {
        $fuseau = new DateTimeZone('Europe/Zurich');
        $maintenant = $this->maintenant()->setTimezone($fuseau);
        $prochaine = $maintenant->setTime($this->heure, 0, 0);
        if ($prochaine <= $maintenant) {
            $prochaine = $prochaine->modify('+1 day');
        }

        return $prochaine;
    }

    public function fichierEtat(): string
    {
        return rtrim(str_replace('\\', '/', $this->destination), '/') . '/' . RegistreSauvegardes::DOSSIER . '/planification.json';
    }

    /** @return array<string, mixed> */
    private function lireEtat(): array
    {
        $fichier = $this->fichierEtat();
        if (!is_file($fichier)) {
            return [];
        }
        $decode = json_decode((string) file_get_contents($fichier), true);

        return is_array($decode) ? $decode : [];
    }

    /** @param array<string, mixed> $etat */
    private function ecrireEtat(array $etat): void
    {
        $fichier = $this->fichierEtat();
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurSauvegarde('planification : dossier impossible — ' . $dossier);
        }
        $json = json_encode($etat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || file_put_contents($fichier, $json . "\n") === false) {
            throw new ErreurSauvegarde('planification : état non écrit — ' . $fichier);
        }
    }

    private function maintenant(): DateTimeImmutable
    {
        $temps = ($this->horloge ?? new HorlogeSysteme())->maintenant();

        return (new DateTimeImmutable('@' . $temps))->setTimezone(new DateTimeZone('Europe/Zurich'));
    }

    private function journaliser(string $message, bool $ok): void
    {
        try {
            // Le journal de la planification vit À CÔTÉ DES ARCHIVES : aucune écriture dans le
            // dépôt de code quand les tests utilisent une racine éphémère.
            $fichier = rtrim(str_replace('\\', '/', $this->destination), '/')
                . '/' . RegistreSauvegardes::DOSSIER . '/audit-planification.ndjson';
            (new \Ged\Securite\JournalAudit($fichier))
                ->ajouter('sauvegarde_planification', 'systeme', ['message' => $message, 'ok' => $ok ? '1' : '0']);
        } catch (\Throwable $e) {
            error_log('[GEDv2 sauvegarde] planification non journalisée : ' . $e->getMessage());
        }
    }
}
