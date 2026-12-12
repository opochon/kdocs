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
        $poignee = fopen($this->fichier, 'c+');
        if ($poignee === false) {
            RotationJournal::deverrouiller($verrou);
            throw new RuntimeException('Impossible d’ajouter l’entrée d’audit.');
        }
        try {
            $precedent = '';
            $taille = (int) (fstat($poignee)['size'] ?? 0);
            if ($taille > 0) {
                fseek($poignee, max(0, $taille - 65536));
                $queue = stream_get_contents($poignee);
                if (is_string($queue)) {
                    $lignes = preg_split('/\R/', trim($queue));
                    $derniere = $lignes === false ? '' : (string) end($lignes);
                    if ($derniere !== '') {
                        $precedent = hash('sha256', $derniere);
                    }
                }
            }
            $entree = ['horodatage' => gmdate('c', $maintenant ?? time()), 'action' => $action,
                'utilisateur' => $acteur, 'contexte' => $contexte, 'precedent' => $precedent];
            fseek($poignee, 0, SEEK_END);
            $ligne = json_encode($entree, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            $debut = (int) (fstat($poignee)['size'] ?? 0);
            $restant = $ligne;
            try {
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
                // Jamais de ligne coupée : un échec d'écriture ramène le journal à sa taille d'avant.
                @ftruncate($poignee, $debut);
                throw $e;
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
