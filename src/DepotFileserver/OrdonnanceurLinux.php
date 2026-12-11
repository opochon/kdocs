<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

/**
 * Planification Linux par `crontab` : une ligne toutes les cinq minutes (`<commande> # GEDv2 veille <nom>`),
 * marquée pour être retrouvée. `fusionner()` retire d'abord toutes les lignes de même marque puis
 * ajoute la ligne : réinstaller ne duplique jamais (idempotence), et `sans()` ne touche qu'à cette
 * ligne (les autres tâches de l'utilisateur restent intactes).
 *
 * Si `crontab` est absent (hébergement mutualisé sans planificateur), la pose est REFUSÉE avec sa
 * cause : l'installateur et l'écran peuvent alors le dire, sans laisser croire que la veille tourne.
 */
final class OrdonnanceurLinux implements Ordonnanceur
{
    public function __construct(private readonly string $binaire = 'crontab')
    {
    }

    public function poser(string $nom, string $commande, int $intervalleMinutes): array
    {
        $lignes = $this->lire();
        if ($lignes === null) {
            return ['ok' => false, 'message' => 'crontab indisponible : aucune tâche système n’a pu être posée. '
                . 'Demandez à l’hébergeur un appel toutes les 5 minutes de : ' . $commande];
        }
        $nouvelles = self::fusionner($lignes, $nom, $commande, $intervalleMinutes);
        if (!$this->ecrire($nouvelles)) {
            return ['ok' => false, 'message' => 'crontab a refusé d’enregistrer la tâche « ' . $nom . ' »'];
        }

        return ['ok' => true, 'message' => 'crontab : veille « ' . $nom . ' » toutes les ' . max(1, $intervalleMinutes) . ' minutes'];
    }

    public function retirer(string $nom): array
    {
        $lignes = $this->lire();
        if ($lignes === null) {
            return ['ok' => true, 'message' => 'crontab indisponible : aucune tâche « ' . $nom . ' » à retirer'];
        }
        $restantes = self::sans($lignes, $nom);
        if ($restantes === $lignes) {
            return ['ok' => true, 'message' => 'tâche « ' . $nom . ' » déjà absente'];
        }
        if (!$this->ecrire($restantes)) {
            return ['ok' => false, 'message' => 'crontab a refusé de retirer la tâche « ' . $nom . ' »'];
        }

        return ['ok' => true, 'message' => 'tâche « ' . $nom . ' » retirée du crontab'];
    }

    public function installee(string $nom): bool
    {
        $lignes = $this->lire();

        return $lignes !== null && self::contient($lignes, $nom);
    }

    /**
     * Cron ne conserve aucun code de sortie : le contrôle le DIT au lieu de laisser croire à un
     * succès. Le journal de la tâche reste la source (`docs/INSTALL.md`, tâches courtes).
     *
     * @return array{presente:bool, code:?int, le:?string, cause:?string}
     */
    public function dernierResultat(string $nom): array
    {
        return ['presente' => $this->installee($nom), 'code' => null, 'le' => null,
            'cause' => 'résultat d’exécution non conservé par cron : vérifiez le journal de la tâche « '
                . $nom . ' »'];
    }

    /**
     * Retire les lignes de la tâche nommée puis ajoute la ligne fraîche, en dernier.
     *
     * @param list<string> $lignes
     * @return list<string>
     */
    public static function fusionner(array $lignes, string $nom, string $commande, int $intervalleMinutes): array
    {
        $propres = self::sans($lignes, $nom);
        // Cron interprète `%` comme un saut de ligne : on l'échappe dans la commande.
        $commande = str_replace('%', '\\%', $commande);
        $propres[] = sprintf('%s %s %s', self::expression($intervalleMinutes), $commande, self::marqueur($nom));

        return $propres;
    }

    /**
     * Expression cron valide pour un intervalle en minutes. Le champ minute n'accepte qu'un pas de 1 à 59 :
     * `*`/60 est refusé par cron (« step size 60 higher than possible maximum of 59 ») et la tâche horaire
     * des instantanés ne partait jamais sous Linux. Au-delà de 59 minutes, le pas passe sur le champ heure
     * (arrondi à l'heure inférieure, au moins une heure) ; au-delà d'un jour, une fois par jour.
     */
    public static function expression(int $intervalleMinutes): string
    {
        $minutes = max(1, $intervalleMinutes);
        if ($minutes < 60) {
            return sprintf('*/%d * * * *', $minutes);
        }
        $heures = intdiv($minutes, 60);
        if ($heures >= 24) {
            return '0 0 * * *';
        }

        return $heures === 1 ? '0 * * * *' : sprintf('0 */%d * * *', $heures);
    }

    /**
     * @param list<string> $lignes
     * @return list<string>
     */
    public static function sans(array $lignes, string $nom): array
    {
        $marqueur = self::marqueur($nom);

        return array_values(array_filter(
            $lignes,
            static fn (string $ligne): bool => !str_contains($ligne, $marqueur),
        ));
    }

    /** @param list<string> $lignes */
    public static function contient(array $lignes, string $nom): bool
    {
        $marqueur = self::marqueur($nom);

        return array_filter($lignes, static fn (string $ligne): bool => str_contains($ligne, $marqueur)) !== [];
    }

    public static function marqueur(string $nom): string
    {
        return '# GEDv2 veille ' . preg_replace('/[^A-Za-z0-9_.-]+/', '-', $nom);
    }

    /** @return list<string>|null lignes du crontab, `[]` s'il n'en existe pas, `null` si l'outil manque. */
    private function lire(): ?array
    {
        $ou = [];
        $code = 0;
        exec('command -v ' . escapeshellarg($this->binaire) . ' 2>/dev/null', $ou, $code);
        if ($code !== 0) {
            return null;
        }
        $lignes = [];
        exec(escapeshellarg($this->binaire) . ' -l 2>/dev/null', $lignes, $code);
        if ($code !== 0) {
            return [];   // pas encore de crontab pour cet utilisateur
        }

        return $lignes;
    }

    /**
     * Écrit le crontab par `crontab -` (entrée standard), sans passer par un shell.
     *
     * @param list<string> $lignes
     */
    private function ecrire(array $lignes): bool
    {
        $entree = $lignes === [] ? '' : implode("\n", $lignes) . "\n";
        $descripteurs = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        /** @var array<int, resource> $tuyaux */
        $tuyaux = [];
        $processus = proc_open([$this->binaire, '-'], $descripteurs, $tuyaux);
        if (!is_resource($processus)) {
            return false;
        }
        fwrite($tuyaux[0], $entree);
        fclose($tuyaux[0]);
        stream_get_contents($tuyaux[1]);
        fclose($tuyaux[1]);
        stream_get_contents($tuyaux[2]);
        fclose($tuyaux[2]);

        return proc_close($processus) === 0;
    }
}
