<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use Ged\Config;

/**
 * Contrôle EFFECTIF des droits du compte qui fait tourner le service.
 *
 * Question posée à l'installation : « le compte de service doit-il avoir les droits les plus élevés
 * sur les partages pour servir tous les fichiers ? ». Répondre oui implique que le service peut lire
 * tous les dossiers du serveur de fichiers : les droits fins restent ceux de la GED, mais un dossier
 * inaccessible au compte du service restera invisible (affiché « accès réservé »).
 *
 * La réponse est vérifiée, pas déclarative : lecture, écriture, exécution sur le fonds, et appartenance
 * au groupe administrateurs du poste (Windows) ou uid 0 (Unix).
 */
final class DroitsPartages
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @return array{ok:bool,lecture:bool,ecriture:bool,execution:bool,droits_max:bool,chemin:string,message:string}
     */
    public function controler(bool $droitsMax, ?string $chemin = null): array
    {
        $chemin = $chemin ?? $this->config->chemin('STORAGE_ROOT', 'storage/documents');
        $existe = is_dir($chemin);
        $lecture = $existe && is_readable($chemin);
        $ecriture = $existe && is_writable($chemin);
        $execution = $existe && is_executable($chemin);
        $effectif = self::droitsMaxEffectifs();
        $ok = $lecture && $execution && (!$droitsMax || $effectif);

        if (!$existe) {
            $message = 'Le dossier du serveur de fichiers n’existe pas encore : créez-le, ou vérifiez STORAGE_ROOT.';
        } elseif (!$lecture || !$execution) {
            $message = 'Le compte du service ne peut pas parcourir le dossier du serveur de fichiers : les dossiers concernés seront affichés « accès réservé ».';
        } elseif ($droitsMax && !$effectif) {
            $message = 'Les droits les plus élevés ne sont PAS effectifs pour ce compte : il ne pourra servir que les fichiers auxquels il a accès ; les autres seront affichés « accès réservé ».';
        } elseif ($droitsMax) {
            $message = 'Droits les plus élevés effectifs : le service peut parcourir tous les partages. Les droits fins de la GED continuent de décider qui voit quoi.';
        } else {
            $message = 'Le service utilise les droits de son compte : les dossiers qu’il ne peut pas lire seront affichés « accès réservé » sans faire échouer un écran ni une indexation.';
        }

        return [
            'ok' => $ok,
            'lecture' => $lecture,
            'ecriture' => $ecriture,
            'execution' => $execution,
            'droits_max' => $effectif,
            'chemin' => $chemin,
            'message' => $message,
        ];
    }

    /** Le compte du processus est-il administrateur du poste ? */
    public static function droitsMaxEffectifs(): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $sortie = [];
            @exec('whoami /groups 2>&1', $sortie);
            $texte = mb_strtolower(implode("\n", $sortie));

            return str_contains($texte, 's-1-5-32-544')
                || str_contains($texte, 'administrateurs')
                || str_contains($texte, 'administrators');
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return true;
        }
        if (function_exists('posix_getgroups')) {
            return in_array(0, posix_getgroups(), true);
        }

        return false;
    }
}
