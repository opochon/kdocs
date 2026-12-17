<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

/**
 * Signature Ed25519 d'une version K-GED (ext-sodium, RFC 8032 / libsodium).
 *
 * La charge signée est canonique et indépendante du JSON du catalogue :
 *     "kged-ed25519-v1\n<version>\n<sha256 hexadécimal>\n"
 * (en-tête `kged-ed25519-v1`, aussi celui de `cle-publique.pub` et de la notice de diffusion).
 *
 * La clé publique est livrée dans le dépôt (`distribution/karbonic/cle-publique.pub`,
 * 32 octets bruts en Base64). La clé privée n'entre JAMAIS dans le dépôt : son chemin est
 * passé à `tools/publier-version.php` et le fichier doit être en mode 600.
 */
final class Signature
{
    public const EN_TETE = 'kged-ed25519-v1';

    public function __construct(private readonly string $clePublique)
    {
        if (strlen($this->clePublique) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new ErreurMiseAJour('clé publique Ed25519 invalide : 32 octets attendus', 'signature');
        }
    }

    public static function depuisFichier(string $fichier): self
    {
        return new self(self::lireCle($fichier, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'clé publique'));
    }

    /**
     * Charge la clé privée (64 octets) depuis un fichier hors dépôt, en mode 600.
     * Un fichier lisible par d'autres comptes est refusé : la clé de publication ne doit pas fuiter.
     */
    public static function lireClePrivee(string $fichier): string
    {
        if (!is_file($fichier)) {
            throw new ErreurMiseAJour('clé privée de signature introuvable : ' . $fichier, 'publication');
        }
        if (is_link($fichier)) {
            throw ErreurMiseAJour::refus('publication', 'clé privée de signature : lien symbolique refusé — ' . $fichier);
        }
        $permissions = fileperms($fichier);
        if ($permissions === false || (($permissions & 0777) !== 0600)) {
            throw ErreurMiseAJour::refus(
                'publication',
                'clé privée de signature : droits 600 exigés sur ' . $fichier,
            );
        }

        return self::lireCle($fichier, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 'clé privée');
    }

    /** Charge signée par la version et l'empreinte SHA-256 du fichier d'archive. */
    public static function charge(string $version, string $sha256): string
    {
        return self::EN_TETE . "\n" . $version . "\n" . strtolower($sha256) . "\n";
    }

    public static function empreinteFichier(string $fichier): string
    {
        $hash = @hash_file('sha256', $fichier);
        if (!is_string($hash)) {
            throw new ErreurMiseAJour('empreinte SHA-256 illisible : ' . $fichier, 'empreinte');
        }

        return strtolower($hash);
    }

    public static function signer(string $version, string $sha256, string $fichierClePrivee): string
    {
        $cle = self::lireClePrivee($fichierClePrivee);
        try {
            $signature = sodium_crypto_sign_detached(self::charge($version, $sha256), $cle);
        } catch (\SodiumException $e) {
            throw new ErreurMiseAJour('signature Ed25519 impossible : ' . $e->getMessage(), 'publication');
        }

        return base64_encode($signature);
    }

    public function verifier(string $version, string $sha256, string $signatureBase64): bool
    {
        $signature = base64_decode($signatureBase64, true);
        if (!is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached(
                $signature,
                self::charge($version, $sha256),
                $this->clePublique,
            );
        } catch (\SodiumException) {
            return false;
        }
    }

    /**
     * Lit un fichier de clé `kged-ed25519-v1` (une ligne Base64, commentaires `#` tolérés).
     */
    private static function lireCle(string $fichier, int $tailleAttendue, string $libelle): string
    {
        if (!is_file($fichier)) {
            throw new ErreurMiseAJour($libelle . ' introuvable : ' . $fichier, 'signature');
        }
        $lignes = file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lignes === false) {
            throw new ErreurMiseAJour($libelle . ' illisible : ' . $fichier, 'signature');
        }
        $base64 = '';
        foreach ($lignes as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '' || str_starts_with($ligne, '#') || $ligne === self::EN_TETE) {
                continue;
            }
            $base64 .= $ligne;
        }
        if ($base64 === '') {
            throw new ErreurMiseAJour($libelle . ' vide : ' . $fichier, 'signature');
        }
        $brut = base64_decode($base64, true);
        if (!is_string($brut) || strlen($brut) !== $tailleAttendue) {
            throw new ErreurMiseAJour(
                $libelle . ' invalide : ' . $tailleAttendue . ' octets attendus dans ' . $fichier,
                'signature',
            );
        }

        return $brut;
    }
}
