<?php

declare(strict_types=1);

namespace Ged\Annuaire;

/**
 * Détection PUREMENT INFORMATIVE de l'appartenance de la machine à un domaine.
 *
 * Elle ne sert jamais à activer l'annuaire : Olivier veut qu'une installation sans AD reste blanche.
 * L'information est affichée par l'installateur et l'écran d'administration pour éviter la question
 * « ce serveur est-il déjà dans le domaine ? ». Aucun mot de passe, aucun bind, aucun appel réseau.
 */
final class DetecteurDomaine
{
    public function __construct(
        private readonly ?string $fichierKrb5 = null,
        private readonly ?string $fichierSmb = null,
        private readonly ?string $environnementDnsDomaine = null,
        private readonly ?string $environnementDomaine = null,
        private readonly ?string $familleOs = null,
    ) {
    }

    /**
     * @return array{membre:bool,domaine:string,source:string,message:string}
     */
    public function detecter(): array
    {
        $famille = $this->familleOs ?? PHP_OS_FAMILY;
        if ($famille === 'Windows') {
            $dns = trim((string) ($this->environnementDnsDomaine ?? getenv('USERDNSDOMAIN')));
            $domaine = trim((string) ($this->environnementDomaine ?? getenv('USERDOMAIN')));
            if ($dns !== '') {
                return self::resultat($dns, 'variable Windows USERDNSDOMAIN');
            }
            // USERDOMAIN seul peut n'être qu'un groupe de travail : on n'annonce un domaine que si la
            // valeur ressemble à un nom DNS (contient un point) et n'est pas WORKGROUP.
            if (str_contains($domaine, '.') && !in_array(strtoupper($domaine), ['WORKGROUP', 'GROUP WORKGROUP'], true)) {
                return self::resultat($domaine, 'variable Windows USERDOMAIN');
            }

            return self::resultat('', 'aucune');
        }

        $krb5 = $this->fichierKrb5 ?? '/etc/krb5.conf';
        $realm = self::valeurIni($krb5, 'default_realm');
        if ($realm !== '') {
            return self::resultat($realm, $krb5);
        }
        $smb = $this->fichierSmb ?? '/etc/samba/smb.conf';
        $realm = self::valeurIni($smb, 'realm');
        if ($realm !== '') {
            return self::resultat($realm, $smb);
        }
        // Un `workgroup` Samba n'est PAS une appartenance à un domaine : ne jamais l'annoncer comme
        // telle. Seul `realm` (ou `default_realm`) prouve une jonction de domaine.
        return self::resultat('', 'aucune');
    }

    /** @return array{membre:bool,domaine:string,source:string,message:string} */
    private static function resultat(string $domaine, string $source): array
    {
        $domaine = strtoupper(trim($domaine));
        if ($domaine === '') {
            return [
                'membre' => false,
                'domaine' => '',
                'source' => $source,
                'message' => 'Ce serveur n’est pas membre d’un domaine (information : aucun annuaire n’est activé).',
            ];
        }

        return [
            'membre' => true,
            'domaine' => $domaine,
            'source' => $source,
            'message' => 'Ce serveur est membre du domaine « ' . $domaine . ' » (information : l’annuaire reste désactivé tant que vous ne l’activez pas).',
        ];
    }

    /** Lit `clé = valeur` dans un fichier ini, sans lever si le fichier est absent ou illisible. */
    private static function valeurIni(string $fichier, string $cle): string
    {
        if (!is_file($fichier) || !is_readable($fichier)) {
            return '';
        }
        $lignes = file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lignes === false) {
            return '';
        }
        foreach ($lignes as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '' || str_starts_with($ligne, '#') || str_starts_with($ligne, ';')) {
                continue;
            }
            if (preg_match('/^' . preg_quote($cle, '/') . '\s*=\s*(.+)$/i', $ligne, $trouve) === 1) {
                return trim($trouve[1], " \t\"'");
            }
        }

        return '';
    }
}
