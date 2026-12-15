<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use RuntimeException;

/**
 * Chiffrement au repos du secret du compte de service.
 *
 * Le secret n'est JAMAIS écrit en clair : le fichier de configuration ne contient qu'un jeton
 * `ad1:<base64(nonce + chiffré)>`. La clé vient d'abord de `ANNUAIRE_CLE` (32 octets en base64) ;
 * à défaut, une clé locale est créée dans `SECURITE_DOSSIER/annuaire.key` en 0600. En production,
 * poser `ANNUAIRE_CLE` hors du dépôt et hors du dossier de configuration est recommandé : la clé
 * locale protège le fichier en cas de copie, pas contre un accès complet au serveur.
 *
 * Aucune méthode ne journalise le clair ni la clé.
 */
final class CoffreSecrets
{
    private const PREFIXE = 'ad1:';

    private ?string $cle = null;

    public function __construct(
        private readonly string $fichierCle,
        private readonly string $cleEnvironnement = '',
    ) {
    }

    public function chiffrer(string $clair): string
    {
        if ($clair === '') {
            throw new RuntimeException('annuaire : secret vide');
        }
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('annuaire : l’extension sodium est requise pour chiffrer le secret');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $chiffre = sodium_crypto_secretbox($clair, $nonce, $this->cle());

        return self::PREFIXE . base64_encode($nonce . $chiffre);
    }

    public function dechiffrer(string $jeton): string
    {
        if (!str_starts_with($jeton, self::PREFIXE)) {
            throw new RuntimeException('annuaire : secret chiffré illisible (format inconnu)');
        }
        $brut = base64_decode(substr($jeton, strlen(self::PREFIXE)), true);
        if (!is_string($brut) || strlen($brut) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('annuaire : secret chiffré illisible (contenu invalide)');
        }
        $nonce = substr($brut, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $chiffre = substr($brut, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $clair = sodium_crypto_secretbox_open($chiffre, $nonce, $this->cle());
        if (!is_string($clair)) {
            throw new RuntimeException('annuaire : secret illisible (clé différente ou donnée altérée)');
        }

        return $clair;
    }

    /** La clé de 32 octets, jamais rendue à l'extérieur. */
    private function cle(): string
    {
        if ($this->cle !== null) {
            return $this->cle;
        }
        $environnement = trim($this->cleEnvironnement);
        if ($environnement !== '') {
            $brut = base64_decode($environnement, true);
            if (!is_string($brut) || strlen($brut) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('annuaire : ANNUAIRE_CLE doit être 32 octets encodés en base64');
            }

            return $this->cle = $brut;
        }
        if (is_file($this->fichierCle)) {
            @chmod($this->fichierCle, 0600);
            $brut = file_get_contents($this->fichierCle);
            if (!is_string($brut) || strlen($brut) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('annuaire : fichier de clé illisible ou de mauvaise taille');
            }

            return $this->cle = $brut;
        }
        $dossier = dirname($this->fichierCle);
        if (!is_dir($dossier) && !mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            throw new RuntimeException('annuaire : dossier de clé impossible à créer');
        }
        $brut = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $poignee = fopen($this->fichierCle, 'xb');
        if ($poignee === false) {
            // Course entre deux processus : relire la clé créée par l'autre.
            $existant = file_get_contents($this->fichierCle);
            if (!is_string($existant) || strlen($existant) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('annuaire : clé locale impossible à créer');
            }

            return $this->cle = $existant;
        }
        try {
            @chmod($this->fichierCle, 0600);
            if (fwrite($poignee, $brut) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('annuaire : clé locale incomplète');
            }
        } finally {
            fclose($poignee);
        }

        return $this->cle = $brut;
    }
}
