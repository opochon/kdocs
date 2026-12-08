<?php

declare(strict_types=1);

namespace Ged\Apercu;

use Ged\Config;
use Ged\Ingestion\ProcessusBorne;

/**
 * Conversion d'un message Outlook `.msg` en `.eml` lisible par `Jonctions\Courriel` (donc nettoyé par
 * le même lecteur que les `.eml`). Deux fournisseurs facultatifs, essayés dans cet ordre :
 *
 *   1. `msgconvert` (Perl Email::Outlook::Message) ;
 *   2. `python3 tools/apercu/msg-vers-eml.py` avec le paquet `extract-msg`.
 *
 * Aucun n'est obligatoire : sans eux, l'aperçu affiche une cause NOMMÉE. Le résultat est un fichier
 * temporaire, jamais publié : `Miniature` ne met en cache que le HTML nettoyé.
 */
final class ConvertisseurMsg
{
    public const MSG_ABSENT = 'aperçu indisponible : convertisseur .msg absent (installez extract-msg ou msgconvert)';
    public const MSG_ECHEC = 'aperçu indisponible : conversion du message .msg impossible';

    private static ?string $python = null;
    private static ?string $script = null;

    public static function configurer(?string $python = null, ?string $script = null): void
    {
        $python = trim((string) $python);
        $script = trim((string) $script);
        self::$python = $python === '' ? null : $python;
        self::$script = $script === '' ? null : $script;
    }

    public static function depuisConfig(Config $config): void
    {
        self::configurer($config->get('MSG_PYTHON', 'python3'), $config->get('MSG_CONVERTISSEUR'));
    }

    /**
     * Convertit `$source` en EML dans `$dest`. Renvoie null en cas de succès, sinon un message nommé.
     */
    public static function versEml(string $source, string $dest): ?string
    {
        if (!is_file($source)) {
            return self::MSG_ECHEC;
        }

        $msgconvert = self::binaire('msgconvert');
        $tente = false;
        if ($msgconvert !== null) {
            $tente = true;
            $resultat = ProcessusBorne::executer([$msgconvert, '--outfile=' . $dest, $source], 60);
            if (!$resultat['interrompu'] && $resultat['code'] === 0 && is_file($dest)) {
                return null;
            }
            error_log('[GEDv2 apercu] msgconvert a échoué : ' . mb_substr(trim($resultat['sortie']), 0, 300));
        }

        $python = self::$python ?? 'python3';
        $script = self::$script ?? dirname(__DIR__, 2) . '/tools/apercu/msg-vers-eml.py';
        $binairePython = self::binaire($python);
        if ($binairePython !== null && is_file($script)) {
            $tente = true;
            $resultat = ProcessusBorne::executer([$binairePython, $script, $source, $dest], 60);
            if (!$resultat['interrompu'] && $resultat['code'] === 0 && is_file($dest)) {
                return null;
            }
            error_log('[GEDv2 apercu] extraction .msg (extract-msg) impossible : '
                . mb_substr(trim($resultat['sortie']), 0, 300));
        }

        return $tente ? self::MSG_ECHEC : self::MSG_ABSENT;
    }

    /** Cherche un exécutable dans le PATH, avec les suffixes Windows quand c'est utile. */
    private static function binaire(string $nom): ?string
    {
        if ($nom === '') {
            return null;
        }
        if (is_file($nom)) {
            return $nom;
        }
        $suffixes = PHP_OS_FAMILY === 'Windows' ? ['', '.exe', '.cmd', '.bat'] : [''];
        foreach (array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH'))) as $dossier) {
            foreach ($suffixes as $suffixe) {
                $candidat = rtrim($dossier, '/\\') . DIRECTORY_SEPARATOR . $nom . $suffixe;
                if (is_file($candidat)) {
                    return $candidat;
                }
            }
        }

        return null;
    }
}
