<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

/**
 * Configuration sauvegardée SANS SECRET EN CLAIR : les clés sensibles sont chiffrées AES-256-GCM
 * avec `SAUVEGARDE_CLE` ; sans clé, elles sont remplacées par une mention explicite. Les autres
 * lignes gardent leur valeur : la configuration reste lisible et vérifiable.
 */
final class Secrets
{
    private const PREFIXE = 'enc:v1:';
    private const REMPLACE = '«non sauvegardé : SAUVEGARDE_CLE absente»';

    public function __construct(private readonly string $cle = '')
    {
    }

    public static function depuisConfig(\Ged\Config $config): self
    {
        return new self((string) $config->get('SAUVEGARDE_CLE'));
    }

    /** Une clé dont le NOM annonce un secret. On ne devine jamais sur la valeur. */
    public static function estSecret(string $cle): bool
    {
        $nom = mb_strtoupper(trim($cle));

        return preg_match('/(?:^|_)(?:PASS|PASSWORD|MOT_DE_PASSE|SECRET|TOKEN|KEY|CLE)(?:_|$)/', $nom) === 1
            || str_contains($nom, 'API_KEY')
            || str_contains($nom, 'APIKEY')
            || str_contains($nom, 'MOT_DE_PASSE');
    }

    /**
     * @return array{contenu:string, secrets:int, mode:string} mode = chiffres | remplaces
     */
    public function expurger(string $env): array
    {
        $lignes = preg_split('/\R/', $env) ?: [];
        $sortie = [];
        $secrets = 0;
        $chiffres = 0;
        foreach ($lignes as $ligne) {
            $brute = rtrim($ligne, "\r");
            $trim = trim($brute);
            if ($trim === '' || str_starts_with($trim, '#') || !str_contains($trim, '=')) {
                $sortie[] = $brute;
                continue;
            }
            [$cle, $valeur] = explode('=', $trim, 2);
            $cle = trim($cle);
            $valeur = trim(trim($valeur), "\"'");
            if (!self::estSecret($cle) || $valeur === '') {
                $sortie[] = $brute;
                continue;
            }
            $secrets++;
            if ($this->cle !== '') {
                $sortie[] = $cle . '=' . $this->chiffrer($valeur);
                $chiffres++;
            } else {
                $sortie[] = $cle . '=' . self::REMPLACE;
            }
        }

        return [
            'contenu' => implode("\n", $sortie) . "\n",
            'secrets' => $secrets,
            'mode' => $secrets > 0 && $chiffres === $secrets ? 'chiffres' : 'remplaces',
        ];
    }

    public function chiffrer(string $valeur): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $chiffre = openssl_encrypt($valeur, 'aes-256-gcm', $this->cleDerivee(), OPENSSL_RAW_DATA, $iv, $tag);
        if (!is_string($chiffre)) {
            throw new ErreurSauvegarde('configuration : chiffrement du secret impossible');
        }

        return self::PREFIXE . base64_encode($iv . $tag . $chiffre);
    }

    public function dechiffrer(string $valeur): ?string
    {
        if (!str_starts_with($valeur, self::PREFIXE)) {
            return null;
        }
        $brut = base64_decode(substr($valeur, strlen(self::PREFIXE)), true);
        if (!is_string($brut) || strlen($brut) < 29) {
            return null;
        }
        $iv = substr($brut, 0, 12);
        $tag = substr($brut, 12, 16);
        $chiffre = substr($brut, 28);
        $clair = openssl_decrypt($chiffre, 'aes-256-gcm', $this->cleDerivee(), OPENSSL_RAW_DATA, $iv, $tag);

        return is_string($clair) ? $clair : null;
    }

    private function cleDerivee(): string
    {
        return hash('sha256', 'kged-sauvegarde:' . $this->cle, true);
    }
}
