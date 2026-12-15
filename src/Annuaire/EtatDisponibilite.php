<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use Ged\Config;

/**
 * Mémoire courte de la disponibilité de l'annuaire, pour l'écran de connexion.
 *
 * Quand une tentative de connexion constate que l'Active Directory est injoignable, ce fichier
 * retient l'heure de l'échec (aucun secret, aucun nom de compte) afin que l'écran de connexion
 * puisse afficher « annuaire indisponible, connexion en mode secours ». Une connexion AD réussie
 * efface l'état d'échec en écrivant une réussite plus récente.
 *
 * Écriture atomique en 0600, lecture tolérante : un fichier illisible ne casse jamais la connexion.
 */
final class EtatDisponibilite
{
    private readonly string $fichier;

    public function __construct(private readonly Config $config, ?string $fichier = null)
    {
        $this->fichier = $fichier ?? $config->chemin('SECURITE_DOSSIER', 'var/securite') . '/annuaire-etat.json';
    }

    public function fichier(): string
    {
        return $this->fichier;
    }

    public function signalerIndisponible(?float $maintenant = null): void
    {
        $etat = $this->lire();
        $etat['dernier_echec'] = $maintenant ?? microtime(true);
        $this->ecrire($etat);
    }

    public function signalerDisponible(?float $maintenant = null): void
    {
        $etat = $this->lire();
        $etat['derniere_reussite'] = $maintenant ?? microtime(true);
        $this->ecrire($etat);
    }

    /** Vrai si le dernier échec est plus récent que la dernière réussite et date de moins de 15 min. */
    public function indisponibleRecemment(int $fenetreSecondes = 900, ?float $maintenant = null): bool
    {
        $etat = $this->lire();
        $echec = (float) ($etat['dernier_echec'] ?? 0.0);
        $reussite = (float) ($etat['derniere_reussite'] ?? 0.0);
        if ($echec <= 0.0 || $echec <= $reussite) {
            return false;
        }

        return ($maintenant ?? microtime(true)) - $echec <= $fenetreSecondes;
    }

    /** @return array{dernier_echec?:float,derniere_reussite?:float} */
    private function lire(): array
    {
        if (!is_file($this->fichier)) {
            return [];
        }
        $contenu = @file_get_contents($this->fichier);
        if (!is_string($contenu) || trim($contenu) === '') {
            return [];
        }
        try {
            $decode = json_decode($contenu, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($decode)) {
            return [];
        }

        return [
            'dernier_echec' => (float) ($decode['dernier_echec'] ?? 0),
            'derniere_reussite' => (float) ($decode['derniere_reussite'] ?? 0),
        ];
    }

    /** @param array{dernier_echec?:float,derniere_reussite?:float} $etat */
    private function ecrire(array $etat): void
    {
        try {
            $dossier = dirname($this->fichier);
            if (!is_dir($dossier) && !mkdir($dossier, 0700, true) && !is_dir($dossier)) {
                return;
            }
            $json = json_encode($etat, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            $temporaire = $this->fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($temporaire, $json, LOCK_EX) === false) {
                return;
            }
            @chmod($temporaire, 0600);
            if (!@rename($temporaire, $this->fichier)) {
                @unlink($temporaire);
                return;
            }
            @chmod($this->fichier, 0600);
        } catch (\Throwable) {
            // L'état de disponibilité est une aide d'affichage : il ne bloque jamais une connexion.
        }
    }
}
