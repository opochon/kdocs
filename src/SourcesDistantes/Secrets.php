<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use RuntimeException;

/**
 * Chiffrement des secrets de sources (jetons OAuth) au repos : AES-256-GCM.
 *
 * La clé ne vit JAMAIS dans le dépôt : variable d'environnement `GED_SECRETS_CLE` (base64 ou hex)
 * ou fichier `var/secrets/sources.key` créé en 0600. Un jeton n'est jamais journalisé ; `chiffrer()`
 * ne rend que du base64 préfixé `v1:`. La clé de test est fournie par le test (dossier temporaire).
 */
final class Secrets
{
    private const PREFIXE = 'v1:';

    public function __construct(private readonly string $cle)
    {
        if (strlen($this->cle) !== 32) {
            throw new RuntimeException('clé de chiffrement des sources invalide (32 octets attendus)');
        }
    }

    public static function depuisConfig(Config $config): self
    {
        $brute = trim($config->get('GED_SECRETS_CLE', ''));
        if ($brute !== '') {
            $cle = self::decoderCle($brute);
            if ($cle !== null) {
                return new self($cle);
            }
            throw new RuntimeException('GED_SECRETS_CLE doit être 32 octets en base64 ou 64 caractères hexadécimaux');
        }
        $fichier = $config->chemin('GED_SECRETS_FICHIER', 'var/secrets/sources.key');
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !@mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            throw new RuntimeException('dossier des secrets impossible à créer : ' . $dossier);
        }
        if (!is_file($fichier)) {
            $cle = random_bytes(32);
            if (@file_put_contents($fichier, base64_encode($cle), LOCK_EX) === false) {
                throw new RuntimeException('clé des secrets impossible à écrire : ' . $fichier);
            }
            @chmod($fichier, 0600);
        }
        $contenu = trim((string) @file_get_contents($fichier));
        $cle = self::decoderCle($contenu);
        if ($cle === null) {
            throw new RuntimeException('fichier de clé des secrets illisible ou invalide : ' . $fichier);
        }

        return new self($cle);
    }

    public function chiffrer(string $clair): string
    {
        if ($clair === '') {
            return '';
        }
        $nonce = random_bytes(12);
        $tag = '';
        $chiffre = openssl_encrypt($clair, 'aes-256-gcm', $this->cle, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($chiffre === false) {
            throw new RuntimeException('chiffrement des secrets indisponible');
        }

        return self::PREFIXE . base64_encode($nonce . $tag . $chiffre);
    }

    public function dechiffrer(string $valeur): string
    {
        if ($valeur === '') {
            return '';
        }
        if (!str_starts_with($valeur, self::PREFIXE)) {
            throw new RuntimeException('secret de source au format inconnu');
        }
        $brut = base64_decode(substr($valeur, strlen(self::PREFIXE)), true);
        if ($brut === false || strlen($brut) < 28) {
            throw new RuntimeException('secret de source corrompu');
        }
        $nonce = substr($brut, 0, 12);
        $tag = substr($brut, 12, 16);
        $chiffre = substr($brut, 28);
        $clair = openssl_decrypt($chiffre, 'aes-256-gcm', $this->cle, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($clair === false) {
            throw new RuntimeException('secret de source indéchiffrable (clé différente ?)');
        }

        return $clair;
    }

    private static function decoderCle(string $valeur): ?string
    {
        $valeur = trim($valeur);
        if (preg_match('/^[0-9a-fA-F]{64}$/', $valeur) === 1) {
            $binaire = hex2bin($valeur);

            return $binaire !== false && strlen($binaire) === 32 ? $binaire : null;
        }
        $binaire = base64_decode($valeur, true);

        return $binaire !== false && strlen($binaire) === 32 ? $binaire : null;
    }
}
