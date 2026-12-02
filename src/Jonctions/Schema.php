<?php

declare(strict_types=1);

namespace Ged\Jonctions;

use Ged\Migrations\M261203000700JonctionsEtatInitial;
use PDO;

/**
 * UNE seule table pour tout le secteur Jonctions (V2-08d) : les secrets à usage limité de l'API
 * d'entrée et de l'appairage partagent `jonctions_jetons`, discriminés par leur `nature`.
 *
 *   - `application`          : jeton d'une application (portée `depot`), empreinte sha256 ;
 *   - `appareil`             : jeton d'un appareil appairé, lié à un COMPTE et à un poste ;
 *   - `verification_adresse` : adresse saisie du profil, vérifiée par un lien à usage unique ;
 *   - `appairage_en_attente` : code d'échange 24 h remis à CMM (empreinte + code court de comparaison).
 *
 * Le plafond de l'oracle V2-01 tient en 20 tables : Jonctions en tient UNE. Toujours sha256, jamais un
 * secret en clair ; aucune ligne n'est supprimée (révocation, usage et remplacement sont des traces).
 * Le SQL vit dans la migration `M261203000700JonctionsEtatInitial` ; cette classe ne construit plus de DDL.
 */
final class Schema
{
    public const NATURE_APPLICATION = 'application';
    public const NATURE_APPAREIL = 'appareil';
    public const NATURE_PROFIL = 'verification_adresse';
    public const NATURE_APPAIRAGE = 'appairage_en_attente';

    public static function installer(PDO $pdo): void
    {
        M261203000700JonctionsEtatInitial::installer($pdo);
    }
}
