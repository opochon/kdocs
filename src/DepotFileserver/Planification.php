<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;

/**
 * PLANIFICATION de la veille du dépôt fichier : une tâche système toutes les cinq minutes qui
 * exécute `php tools/tache.php veille`, posée par l'installateur ET la mise à jour, idempotente
 * (réinstaller ne la duplique pas), désinstallable (`retirer()`).
 *
 * L'état de la planification vit dans le dossier du dépôt, à côté du manifeste
 * (`.depot-fileserver/planification.json`) : le dossier fait foi, l'écran lit la dernière pose
 * sans interroger le planificateur. La prochaine exécution est calculée sur la grille des cinq
 * minutes, la même que celle du planificateur.
 */
final class Planification
{
    public const INTERVALLE_MINUTES = 5;
    public const FICHIER = 'planification.json';

    public function __construct(
        private readonly string $racineDepot,
        private readonly string $nom,
        private readonly string $base,
        private readonly string $commande,
        private readonly Ordonnanceur $ordonnanceur,
        private readonly string $systeme,
        private readonly int $intervalleMinutes = self::INTERVALLE_MINUTES,
    ) {
    }

    public static function depuisConfig(Config $config, ?Ordonnanceur $ordonnanceur = null): self
    {
        $base = $config->get('DB_NAME', 'gedv2');
        $racine = rtrim(str_replace('\\', '/', $config->racine()), '/');
        $systeme = PHP_OS_FAMILY;
        $nom = ($systeme === 'Windows' ? '\\GED\\' : '') . $base . '-veille';
        $commande = sprintf('"%s" "%s" veille --base=%s', PHP_BINARY, $racine . '/tools/tache.php', $base);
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
        );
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

    public function fichierEtat(): string
    {
        return rtrim(str_replace('\\', '/', $this->racineDepot), '/') . '/' . Arborescence::INTERNE . '/' . self::FICHIER;
    }

    /**
     * Pose la tâche et note la pose dans le dépôt. Idempotent : une seconde installation remplace
     * la même tâche et réécrit le même état.
     *
     * @return array{ok:bool, message:string}
     */
    public function poser(): array
    {
        $resultat = $this->ordonnanceur->poser($this->nom, $this->commande, $this->intervalleMinutes);
        $this->ecrireEtat([
            'posee' => $resultat['ok'],
            'systeme' => $this->systeme,
            'nom' => $this->nom,
            'base' => $this->base,
            'commande' => $this->commande,
            'intervalle_minutes' => $this->intervalleMinutes,
            'pose_le' => (new \DateTimeImmutable())->format('c'),
            'cause' => $resultat['ok'] ? null : $resultat['message'],
        ]);

        return $resultat;
    }

    /**
     * Retire la tâche sans toucher aux autres, et le note. Idempotent : retirer deux fois réussit.
     *
     * @return array{ok:bool, message:string}
     */
    public function retirer(): array
    {
        $resultat = $this->ordonnanceur->retirer($this->nom);
        $etat = $this->lireEtat();
        $etat['posee'] = false;
        $etat['retire_le'] = (new \DateTimeImmutable())->format('c');
        $etat['cause'] = $resultat['ok'] ? null : $resultat['message'];
        $this->ecrireEtat($etat);

        return $resultat;
    }

    /**
     * @return array{posee:bool, systeme:string, nom:string, base:string, commande:string,
     *               intervalle_minutes:int, pose_le:?string, retire_le:?string, cause:?string, prochaine:?string}
     */
    public function etat(?\DateTimeImmutable $maintenant = null): array
    {
        $etat = $this->lireEtat();
        $posee = (bool) ($etat['posee'] ?? false);
        $intervalle = isset($etat['intervalle_minutes']) && is_numeric($etat['intervalle_minutes'])
            ? (int) $etat['intervalle_minutes'] : $this->intervalleMinutes;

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
            'prochaine' => $posee ? self::prochaineExecution($maintenant ?? new \DateTimeImmutable(), $intervalle) : null,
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
