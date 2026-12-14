<?php

declare(strict_types=1);

namespace Ged\Securite;

use RuntimeException;

/**
 * Journal NDJSON écrit exclusivement en ajout : aucun code de modification ou de purge n'est exposé.
 *
 * Valeur probante : chaque entrée porte un acteur NOMMÉ (le compte connu, sinon « anonyme »),
 * un horodatage UTC et un contexte dont l'objet est toujours lisible. Un refus non connecté
 * ajoute son adresse IP s'il n'en a pas déjà une : jamais « ? », jamais un acteur vide.
 */
final class JournalAudit
{
    public const ACTEUR_ANONYME = 'anonyme';
    public const IP_INCONNUE = 'inconnue';

    private readonly ?RotationJournal $rotation;

    /**
     * `$rotation` est injectable pour les oracles ; par défaut la rotation est celle de l'instance
     * (`SECURITE_JOURNAL_TAILLE` / `SECURITE_JOURNAL_ARCHIVES`, désactivable par
     * `SECURITE_JOURNAL_ROTATION=0`). Le verrou, lui, est TOUJOURS pris : deux écrivains ne peuvent
     * pas chaîner la même ligne, même si la rotation est désactivée.
     */
    public function __construct(private readonly string $fichier, ?RotationJournal $rotation = null)
    {
        $this->rotation = $rotation ?? (RotationJournal::activee() ? RotationJournal::depuisFichier($fichier) : null);
    }

    /** @param array<string, scalar|null> $contexte */
    public function ajouter(string $action, ?string $utilisateur, array $contexte = [], ?int $maintenant = null): void
    {
        $acteur = trim((string) $utilisateur);
        if ($acteur === '' || $acteur === '?') {
            $acteur = self::ACTEUR_ANONYME;
        }
        if ($acteur === self::ACTEUR_ANONYME && !isset($contexte['ip'])) {
            $contexte['ip'] = self::IP_INCONNUE;
        }

        $dossier = dirname($this->fichier);
        if (!is_dir($dossier) && !mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            throw new RuntimeException('Impossible de créer le journal d’audit.');
        }
        // Chaîne d'intégrité : chaque entrée mémoire l'empreinte de la ligne précédente. Le calcul et
        // l'ajout se font sous le MÊME verrou PARTAGÉ avec la rotation, pour que deux écrivains ne
        // puissent pas chaîner la même ligne et qu'une rotation ne renomme jamais le fichier entre
        // l'ouverture et l'écriture. Une ligne réécrite ne correspond plus à l'empreinte de la suivante.
        $verrou = RotationJournal::verrouiller($this->fichier);
        // Mode ajout seul : une écriture ne peut jamais revenir sur les octets déjà présents, même si
        // la position du pointeur était erronée. La lecture de la dernière ligne reste possible.
        $poignee = fopen($this->fichier, 'a+b');
        if ($poignee === false) {
            RotationJournal::deverrouiller($verrou);
            throw new RuntimeException('Impossible d’ajouter l’entrée d’audit.');
        }
        try {
            $precedent = $this->empreintePrecedente($poignee);
            $entree = ['horodatage' => gmdate('c', $maintenant ?? time()), 'action' => $action,
                'utilisateur' => $acteur, 'contexte' => $contexte, 'precedent' => $precedent];
            $ligne = json_encode($entree, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            $stat = fstat($poignee);
            $debut = is_array($stat) ? (int) $stat['size'] : 0;
            $longueur = strlen($ligne);
            $attendu = $debut + $longueur;
            $erreur = null;
            // La ligne complète est écrite en ajout ; la taille finale est confrontée à la taille
            // attendue. Un échec ou un compte d'octets différent est NOMMÉ, jamais réparé en effaçant
            // des octets : une écriture partielle est terminée puis marquée (voir plus bas).
            try {
                $restant = $ligne;
                while ($restant !== '') {
                    $ecrits = fwrite($poignee, $restant);
                    if ($ecrits === false || $ecrits === 0) {
                        throw new RuntimeException('Impossible d’ajouter l’entrée d’audit.');
                    }
                    $restant = substr($restant, $ecrits);
                }
                if (!fflush($poignee)) {
                    throw new RuntimeException('Impossible d’ajouter l’entrée d’audit.');
                }
            } catch (\Throwable $e) {
                $erreur = $e;
            }
            $stat = fstat($poignee);
            $taille = is_array($stat) ? (int) $stat['size'] : 0;
            if ($erreur === null && $taille !== $attendu) {
                $erreur = new RuntimeException('Impossible d’ajouter l’entrée d’audit : écriture incomplète.');
            }
            if ($erreur !== null) {
                $this->marquerEcriturePartielle($poignee, $debut, $longueur, $action, $acteur, $precedent);
                throw $erreur;
            }
        } finally {
            fclose($poignee);
            RotationJournal::deverrouiller($verrou);
        }
        // Rotation best-effort APRÈS l'écriture : la ligne est déjà à l'abri. Un échec de rotation
        // est nommé dans le journal d'erreurs PHP, il ne transforme pas une écriture réussie en échec.
        if ($this->rotation !== null) {
            try {
                $this->rotation->tourner();
            } catch (\Throwable $e) {
                error_log('[GEDv2 audit] rotation du journal impossible : ' . $e->getMessage());
            }
        }
    }

    /** @param resource $flux */
    private function empreintePrecedente($flux): string
    {
        $stat = fstat($flux);
        if ($stat === false) {
            throw new RuntimeException('Taille du journal indisponible.');
        }
        $position = $stat['size'];
        if ($position === 0) {
            $archives = ($this->rotation ?? new RotationJournal($this->fichier))->historique();
            if ($archives === []) {
                return '';
            }
            $chemin = end($archives);
            $archive = fopen(str_ends_with($chemin, '.gz') ? 'compress.zlib://' . $chemin : $chemin, 'rb');
            if ($archive === false) {
                throw new RuntimeException('Archive d’audit illisible.');
            }
            try {
                $derniere = '';
                while (($ligne = fgets($archive)) !== false) {
                    $derniere = rtrim($ligne, "\r\n");
                }
                if (!feof($archive) || $derniere === '') {
                    throw new RuntimeException('Archive d’audit incomplète.');
                }

                return hash('sha256', $derniere);
            } finally {
                fclose($archive);
            }
        }

        // Remonter par blocs pour inclure aussi les entrées de plus de 64 Kio.
        $queue = '';
        do {
            $taille = min(65536, $position);
            $position -= $taille;
            if (fseek($flux, $position) !== 0 || ($bloc = fread($flux, $taille)) === false || strlen($bloc) !== $taille) {
                throw new RuntimeException('Lecture du journal d’audit impossible.');
            }
            $queue = rtrim($bloc . $queue, "\r\n");
            $fin = strrpos($queue, "\n");
        } while ($fin === false && $position > 0);

        return hash('sha256', $fin === false ? $queue : substr($queue, $fin + 1));
    }

    /**
     * Marque, SANS RIEN EFFACER, une ligne dont l'écriture s'est interrompue : la ligne coupée est
     * terminée par un saut de ligne, puis une entrée valide `ecriture_partielle` la déclare (action
     * interrompue, octets attendus et écrits). La chaîne d'intégrité reprend au précédent connu :
     * l'écran des journaux signale la ligne illisible au lieu de la masquer.
     *
     * @param resource $poignee
     */
    private function marquerEcriturePartielle(
        $poignee,
        int $debut,
        int $longueur,
        string $action,
        string $acteur,
        string $precedent,
    ): void {
        try {
            $stat = fstat($poignee);
            $ecrits = is_array($stat) ? max(0, (int) $stat['size'] - $debut) : 0;
            if ($ecrits <= 0 || $ecrits >= $longueur) {
                return;   // rien n'est resté sur le disque : aucune marque à ajouter
            }
            $marque = [
                'horodatage' => gmdate('c'),
                'action' => 'ecriture_partielle',
                'utilisateur' => $acteur,
                'contexte' => [
                    'action_interrompue' => $action,
                    'octets_attendus' => $longueur,
                    'octets_ecrits' => $ecrits,
                ],
                'precedent' => $precedent,
            ];
            $bloc = PHP_EOL . json_encode($marque, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            $restant = $bloc;
            while ($restant !== '') {
                $n = @fwrite($poignee, $restant);
                if ($n === false || $n === 0) {
                    return;
                }
                $restant = substr($restant, $n);
            }
            @fflush($poignee);
        } catch (\Throwable) {
            // La marque est un dernier recours : l'échec d'écriture reste nommé par l'appelant.
        }
    }

    /** Enveloppe dédiée pour que toute future administration des droits soit auditée sans ambiguïté. */
    public function changementDroit(string $auteur, string $cible, string $permission, bool $accordee, ?int $maintenant = null): void
    {
        $this->ajouter('changement_droit', $auteur, [
            'cible' => $cible,
            'permission' => $permission,
            'accordee' => $accordee,
        ], $maintenant);
    }
}
