<?php

declare(strict_types=1);

namespace Ged\Socle;

/**
 * Les seules bases sur lesquelles un outil de la GED écrit un schéma : gedv2 (développement), gedv2_test
 * (tests et harness) et les bases d'instance déployée `kged_<nom>` (minuscules, chiffres, souligné ; par
 * exemple kged_local pour k-ged.local). Jamais la base d'un autre produit.
 */
final class BasesAutorisees
{
    public const FORMES = 'gedv2, gedv2_test ou kged_<nom> (minuscules, chiffres, _)';

    public static function accepte(string $base): bool
    {
        return in_array($base, ['gedv2', 'gedv2_test'], true)
            || preg_match('/^kged_[a-z0-9][a-z0-9_]{0,39}$/D', $base) === 1;
    }

    public static function exiger(string $base, string $outil): void
    {
        if (!self::accepte($base)) {
            throw new \RuntimeException("$outil refuse la base « $base » : seules " . self::FORMES . ' sont permises');
        }
    }
}
