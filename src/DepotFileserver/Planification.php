<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;

/**
 * PLANIFICATION de la veille du dépôt fichier : une tâche système toutes les cinq minutes qui
 * exécute `php tools/tache.php veille`, posée par l'installateur ET la mise à jour, idempotente
 * (réinstaller ne la duplique pas), désinstallable (`retirer()`).
 *
 * La commande posée PORTE LA CONFIGURATION DE L'INSTANCE (`GED_ENV`) : sans elle, la tâche lit le
 * `.env` du dépôt de code et surveille `storage/documents` au lieu du fonds du client — c'était le
 * défaut constaté le 10.12.2026 (dernier relevé du vrai fonds figé au 09.12). Windows : forme
 * documentée `cmd /c set "GED_ENV=…" && …` dans la commande de la tâche ; Linux : préfixe
 * d'environnement de la ligne cron.
 *
 * L'instantané applicatif (une prise par heure par défaut) est posé PAR LE MÊME GESTE et le MÊME
 * ordonnanceur : une installation protège le fonds des deux façons, sans service à activer.
 *
 * L'état de la planification vit dans le dossier du dépôt, à côté du manifeste
 * (`.depot-fileserver/planification.json`) : le dossier fait foi, l'écran lit la dernière pose
 * sans interroger le planificateur. La prochaine exécution est calculée sur la grille de
 * l'intervalle, la même que celle du planificateur.
 */
final class Planification
{
    public const INTERVALLE_MINUTES = 5;
    public const FICHIER = 'planification.json';

    /** Intervalle par défaut de l'instantané applicatif : une prise par heure. */
    public const INSTANTANE_MINUTES = 60;

    public function __construct(
        private readonly string $racineDepot,
        private readonly string $nom,
        private readonly string $base,
        private readonly string $commande,
        private readonly Ordonnanceur $ordonnanceur,
        private readonly string $systeme,
        private readonly int $intervalleMinutes = self::INTERVALLE_MINUTES,
        private readonly string $nomInstantane = '',
        private readonly string $commandeInstantane = '',
        private readonly int $instantaneMinutes = 0,
    ) {
    }

    public static function depuisConfig(Config $config, ?Ordonnanceur $ordonnanceur = null): self
    {
        $base = $config->get('DB_NAME', 'gedv2');
        $racine = rtrim(str_replace('\\', '/', $config->racine()), '/');
        $systeme = PHP_OS_FAMILY;
        $instance = $config->fichierInstance();
        $nom = ($systeme === 'Windows' ? '\\GED\\' : '') . $base . '-veille';
        $nomInstantane = ($systeme === 'Windows' ? '\\GED\\' : '') . $base . '-instantanes';
        $commande = self::commandeOutil($systeme, $racine, 'tools/tache.php', 'veille --base=' . $base, $instance);
        $commandeInstantane = self::commandeOutil($systeme, $racine, 'tools/instantanes/prendre.php', '', $instance);
        // `INSTANTANE_INTERVALLE_MINUTES=0` désactive la prise planifiée ; défaut : une fois par heure.
        $instantaneMinutes = max(0, (int) $config->get('INSTANTANE_INTERVALLE_MINUTES', (string) self::INSTANTANE_MINUTES));
        // Garde-fou : en environnement de test, aucune commande ne doit toucher au crontab du poste.
        if ($ordonnanceur === null && ($config->get('APP_ENV', '') === 'test' || $base === 'gedv2_test')) {
            $ordonnanceur = new OrdonnanceurNeutre();
        }
        $ordonnanceur ??= $systeme === 'Windows' ? new OrdonnanceurWindows() : new OrdonnanceurLinux();

        return new self(
            $config->chemin('STORAGE_ROOT', 'storage/documents'),
            $nom,
            $base,
            $commande,
            $ordonnanceur,
            $systeme,
            self::INTERVALLE_MINUTES,
            $instantaneMinutes > 0 ? $nomInstantane : '',
            $instantaneMinutes > 0 ? $commandeInstantane : '',
            $instantaneMinutes,
        );
    }

    /**
     * Commande planifiée d'un outil du dépôt, préfixée par la configuration de l'instance quand elle
     * existe : `cmd /c set "GED_ENV=…" && "php" "script"` sous Windows, `GED_ENV='…' "php" "script"`
     * sous Linux. Sans instance, la forme d'avant est rendue telle quelle.
     */
    public static function commandeOutil(string $systeme, string $racine, string $script, string $arguments, ?string $instance): string
    {
        $commande = sprintf('"%s" "%s" %s', PHP_BINARY, rtrim(str_replace('\\', '/', $racine), '/') . '/' . $script, $arguments);
        $commande = rtrim($commande);
        if ($instance === null || trim($instance) === '') {
            return $commande;
        }
        $prefixe = $systeme === 'Windows'
            ? 'cmd /c set "GED_ENV=' . $instance . '" && '
            : 'GED_ENV=' . escapeshellarg($instance) . ' ';

        return $prefixe . $commande;
    }

    public function nom(): string
    {
        return $this->nom;
    }

    public function commande(): string
    {
        return $this->commande;
    }

    public function intervalleMinutes(): int
    {
        return $this->intervalleMinutes;
    }

    public function nomInstantane(): string
    {
        return $this->nomInstantane;
    }

    public function commandeInstantane(): string
    {
        return $this->commandeInstantane;
    }

    public function instantaneMinutes(): int
    {
        return $this->instantaneMinutes;
    }

    public function fichierEtat(): string
    {
        return rtrim(str_replace('\\', '/', $this->racineDepot), '/') . '/' . Arborescence::INTERNE . '/' . self::FICHIER;
    }

    /**
     * Pose la tâche de veille ET, quand elle est armée, celle de l'instantané applicatif ; note la
     * pose dans le dépôt. Idempotent : une seconde installation remplace les mêmes tâches et
     * réécrit le même état.
     *
     * @return array{ok:bool, message:string}
     */
    public function poser(): array
    {
        $resultat = $this->ordonnanceur->poser($this->nom, $this->commande, $this->intervalleMinutes);
        $instantane = null;
        if ($this->instantaneMinutes > 0 && $this->nomInstantane !== '') {
            $instantane = $this->ordonnanceur->poser($this->nomInstantane, $this->commandeInstantane, $this->instantaneMinutes);
        }
        $ok = $resultat['ok'] && ($instantane === null || $instantane['ok']);
        $messages = [$resultat['message']];
        if ($instantane !== null) {
            $messages[] = $instantane['message'];
        }
        $this->ecrireEtat([
            'posee' => $resultat['ok'],
            'systeme' => $this->systeme,
            'nom' => $this->nom,
            'base' => $this->base,
            'commande' => $this->commande,
            'intervalle_minutes' => $this->intervalleMinutes,
            'instantane_posee' => $instantane === null ? false : $instantane['ok'],
            'nom_instantane' => $this->nomInstantane,
            'commande_instantane' => $this->commandeInstantane,
            'instantane_intervalle_minutes' => $this->instantaneMinutes,
            'pose_le' => (new \DateTimeImmutable())->format('c'),
            'cause' => $ok ? null : implode(' ; ', $messages),
        ]);

        return ['ok' => $ok, 'message' => implode(' ; ', $messages)];
    }

    /**
     * Retire les tâches (veille et instantané) sans toucher aux autres, et le note. Idempotent :
     * retirer deux fois réussit.
     *
     * @return array{ok:bool, message:string}
     */
    public function retirer(): array
    {
        $resultat = $this->ordonnanceur->retirer($this->nom);
        $messages = [$resultat['message']];
        $ok = $resultat['ok'];
        if ($this->nomInstantane !== '') {
            $instantane = $this->ordonnanceur->retirer($this->nomInstantane);
            $ok = $ok && $instantane['ok'];
            $messages[] = $instantane['message'];
        }
        $etat = $this->lireEtat();
        $etat['posee'] = false;
        $etat['instantane_posee'] = false;
        $etat['retire_le'] = (new \DateTimeImmutable())->format('c');
        $etat['cause'] = $ok ? null : implode(' ; ', $messages);
        $this->ecrireEtat($etat);

        return ['ok' => $ok, 'message' => implode(' ; ', $messages)];
    }

    /**
     * @return array{posee:bool, systeme:string, nom:string, base:string, commande:string,
     *               intervalle_minutes:int, pose_le:?string, retire_le:?string, cause:?string,
     *               prochaine:?string, instantane:array{posee:bool, nom:string, commande:string,
     *               intervalle_minutes:int, prochaine:?string}}
     */
    public function etat(?\DateTimeImmutable $maintenant = null): array
    {
        $etat = $this->lireEtat();
        $posee = (bool) ($etat['posee'] ?? false);
        $intervalle = isset($etat['intervalle_minutes']) && is_numeric($etat['intervalle_minutes'])
            ? (int) $etat['intervalle_minutes'] : $this->intervalleMinutes;
        $maintenant ??= new \DateTimeImmutable();
        $instantaneMinutes = isset($etat['instantane_intervalle_minutes']) && is_numeric($etat['instantane_intervalle_minutes'])
            ? (int) $etat['instantane_intervalle_minutes'] : $this->instantaneMinutes;
        $instantanePosee = (bool) ($etat['instantane_posee'] ?? false);

        return [
            'posee' => $posee,
            'systeme' => (string) ($etat['systeme'] ?? $this->systeme),
            'nom' => (string) ($etat['nom'] ?? $this->nom),
            'base' => (string) ($etat['base'] ?? $this->base),
            'commande' => (string) ($etat['commande'] ?? $this->commande),
            'intervalle_minutes' => $intervalle,
            'pose_le' => isset($etat['pose_le']) ? (string) $etat['pose_le'] : null,
            'retire_le' => isset($etat['retire_le']) ? (string) $etat['retire_le'] : null,
            'cause' => isset($etat['cause']) ? (string) $etat['cause'] : null,
            'prochaine' => $posee ? self::prochaineExecution($maintenant, $intervalle) : null,
            'instantane' => [
                'posee' => $instantanePosee,
                'nom' => (string) ($etat['nom_instantane'] ?? $this->nomInstantane),
                'commande' => (string) ($etat['commande_instantane'] ?? $this->commandeInstantane),
                'intervalle_minutes' => $instantaneMinutes,
                'prochaine' => $instantanePosee && $posee && $instantaneMinutes > 0
                    ? self::prochaineExecution($maintenant, $instantaneMinutes) : null,
            ],
        ];
    }

    /** Prochaine exécution sur la grille de l'intervalle, en ISO 8601 avec le fuseau courant. */
    public static function prochaineExecution(\DateTimeImmutable $maintenant, int $intervalleMinutes): string
    {
        $pas = max(1, $intervalleMinutes) * 60;
        $instant = $maintenant->getTimestamp();
        $prochain = intdiv($instant, $pas) * $pas + $pas;

        return (new \DateTimeImmutable('@' . $prochain))
            ->setTimezone($maintenant->getTimezone())
            ->format('c');
    }

    /** @return array<string, mixed> */
    private function lireEtat(): array
    {
        $fichier = $this->fichierEtat();
        if (!is_file($fichier)) {
            return [];
        }
        $donnees = json_decode((string) file_get_contents($fichier), true);

        return is_array($donnees) ? $donnees : [];
    }

    /** @param array<string, mixed> $etat */
    private function ecrireEtat(array $etat): void
    {
        $dossier = dirname($this->fichierEtat());
        Arborescence::assurerDossier($dossier);
        Arborescence::cacher($dossier);
        $temporaire = $this->fichierEtat() . '.tmp';
        if (file_put_contents($temporaire, Arborescence::json($etat, true) . "\n") === false
            || !@rename($temporaire, $this->fichierEtat())) {
            @unlink($temporaire);
            throw new \RuntimeException('planification : état non écrit dans ' . $dossier);
        }
    }
}
