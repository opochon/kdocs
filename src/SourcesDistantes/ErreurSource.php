<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use RuntimeException;

/**
 * Erreur d'une source distante, NOMMÉE : fournisseur, statut HTTP, corps court, `Retry-After`.
 * Le message ne contient jamais un jeton, une URL signée ou un secret : les adaptateurs ne mettent
 * dans le corps que les champs publics de l'erreur (code, message du fournisseur).
 */
final class ErreurSource extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statut = 0,
        public readonly ?int $retryAfter = null,
        public readonly string $fournisseur = '',
        public readonly bool $reessayable = false,
        public readonly string $corpsPublic = '',
    ) {
        parent::__construct($message, $statut);
    }

    public static function http(string $fournisseur, int $statut, string $corps, ?int $retryAfter = null): self
    {
        $public = self::corpsPublic($corps);
        $reessayable = $statut === 429 || $statut === 408 || ($statut >= 500 && $statut <= 599);
        $message = sprintf('%s a répondu %d%s', $fournisseur, $statut, $public !== '' ? ' : ' . $public : '');

        return new self($message, $statut, $retryAfter, $fournisseur, $reessayable, $public);
    }

    public static function reseau(string $fournisseur, string $cause): self
    {
        return new self($fournisseur . ' injoignable : ' . self::nettoyer($cause), 0, null, $fournisseur, true);
    }

    public static function jetonInvalide(string $fournisseur): self
    {
        return new self($fournisseur . ' : le jeton de synchronisation a expiré, reprise complète nécessaire',
            410, null, $fournisseur, false);
    }

    /**
     * Réduit le corps à un message public : JSON `error.message` ou `message`, sinon texte tronqué.
     * Une URL signée, un `Bearer` ou un champ `token` n'est jamais recopié.
     */
    private static function corpsPublic(string $corps): string
    {
        $texte = trim($corps);
        if ($texte === '') {
            return '';
        }
        $json = json_decode($texte, true);
        if (is_array($json)) {
            $erreur = $json['error'] ?? null;
            if (is_array($erreur)) {
                $texte = (string) ($erreur['message'] ?? $erreur['code'] ?? '');
            } elseif (is_string($erreur)) {
                $texte = $erreur;
            } else {
                $texte = (string) ($json['message'] ?? $json['code'] ?? '');
            }
        }

        return self::nettoyer(mb_substr($texte, 0, 300));
    }

    private static function nettoyer(string $texte): string
    {
        $texte = preg_replace('#https?://[^\s"\'<>]+#i', '[url]', $texte) ?? $texte;
        $texte = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]+/i', 'Bearer [masqué]', $texte) ?? $texte;
        $texte = preg_replace('/\b(access_token|refresh_token|token|secret|code_verifier)\b\s*[=:]\s*[^\s,;&}]+/i',
            '$1=[masqué]', $texte) ?? $texte;

        return trim($texte);
    }
}
