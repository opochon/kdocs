<?php

declare(strict_types=1);

namespace Ged\Securite;

use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Frontière de confiance du SSO Windows (Kerberos/SPNEGO).
 *
 * Apache `mod_auth_gssapi` est le SEUL à pouvoir poser l'identité : il écrit la variable serveur
 * `REMOTE_USER` et `SetEnv GED_SSO_MODULE auth_gssapi` dans la Location protégée. Un en-tête HTTP
 * envoyé par le client devient `HTTP_REMOTE_USER` / `HTTP_GED_SSO_MODULE` dans PHP : il n'est JAMAIS
 * lu ici. Sans la variable serveur posée par le module, `REMOTE_USER` est ignoré.
 */
final class Sso
{
    public const VARIABLE_MODULE = 'GED_SSO_MODULE';
    public const MODULE = 'auth_gssapi';

    /** Identifiant Kerberos authentifié par le module, ou null si la requête ne vient pas de lui. */
    public static function identifiant(Requete $requete): ?string
    {
        $serveur = $requete->getServerParams();
        $module = $serveur[self::VARIABLE_MODULE] ?? null;
        if (!is_string($module) || !hash_equals(self::MODULE, $module)) {
            return null;
        }
        // L'identité vient uniquement de la variable serveur REMOTE_USER posée par Apache ; aucun
        // en-tête HTTP n'est consulté (HTTP_REMOTE_USER, X-Remote-User, etc. sont ignorés).
        $utilisateur = $serveur['REMOTE_USER'] ?? null;
        if (!is_string($utilisateur)) {
            return null;
        }
        $utilisateur = trim($utilisateur);
        if ($utilisateur === '' || preg_match('/[\x00-\x1f\x7f]/', $utilisateur) === 1) {
            return null;
        }

        return $utilisateur;
    }

    /** Vrai si la requête porte une tentative d'identité SSO qui n'a PAS été posée par le module. */
    public static function tentativeForgee(Requete $requete): bool
    {
        $serveur = $requete->getServerParams();
        foreach (['HTTP_REMOTE_USER', 'HTTP_GED_SSO_MODULE', 'REDIRECT_REMOTE_USER'] as $cle) {
            if (trim((string) ($serveur[$cle] ?? '')) !== '') {
                return true;
            }
        }
        foreach (['REMOTE_USER', 'X-Remote-User', 'GED-SSO-MODULE', 'GED_SSO_MODULE'] as $enTete) {
            if (trim($requete->getHeaderLine($enTete)) !== '') {
                return true;
            }
        }
        $brut = $serveur['REMOTE_USER'] ?? null;

        return is_string($brut) && trim($brut) !== '' && self::identifiant($requete) === null;
    }
}
