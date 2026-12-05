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

    public function __construct(private readonly string $fichier)
    {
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
        // l'ajout se font sous le MÊME verrou, pour que deux écrivains ne puissent pas chaîner la
        // même ligne. Une ligne réécrite ne correspond plus à l'empreinte de la suivante.
        $poignee = fopen($this->fichier, 'c+');
        if ($poignee === false || !flock($poignee, LOCK_EX)) {
            if (is_resource($poignee)) {
                fclose($poignee);
            }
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
            if (fwrite($poignee, $ligne) === false || !fflush($poignee)) {
                throw new RuntimeException('Impossible d’ajouter l’entrée d’audit.');
            }
        } finally {
            flock($poignee, LOCK_UN);
            fclose($poignee);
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
