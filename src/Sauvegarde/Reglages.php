<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Ged\Config;

/**
 * Réglages de sauvegarde : destination (dossier local ou partage UNC), rétention en trois classes,
 * heure de la sauvegarde automatique et seuil du garde-fou disque. Les valeurs viennent de
 * l'environnement, puis d'un petit JSON dans le dépôt (`var/sauvegarde.json`) que l'écran peut
 * modifier sans réécrire le `.env` (les secrets n'y sont jamais recopiés).
 */
final class Reglages
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @return array{destination:string, type:string, smb_partage:string, sftp_hote:string, sftp_port:int,
     *   sftp_utilisateur:string, sftp_chemin:string, sftp_cle:string, quotidiennes:int, hebdomadaires:int,
     *   mensuelles:int, heure:int, seuil_disque:float}
     */
    public function lire(): array
    {
        $destination = trim($this->config->get('SAUVEGARDE_DESTINATION'));
        $type = strtolower(trim($this->config->get('SAUVEGARDE_TYPE')));
        if (!in_array($type, ['dossier', 'smb', 'sftp'], true)) {
            $type = str_starts_with(str_replace('\\', '/', $destination), '//') ? 'smb' : 'dossier';
        }
        $valeurs = [
            'destination' => $destination !== '' ? $destination : 'var/sauvegardes',
            'type' => $type,
            'smb_partage' => trim($this->config->get('SAUVEGARDE_SMB_PARTAGE')),
            'sftp_hote' => trim($this->config->get('SAUVEGARDE_SFTP_HOTE')),
            'sftp_port' => self::entier($this->config->get('SAUVEGARDE_SFTP_PORT'), 22, 1, 65535),
            'sftp_utilisateur' => trim($this->config->get('SAUVEGARDE_SFTP_UTILISATEUR')),
            'sftp_chemin' => '/' . ltrim(trim($this->config->get('SAUVEGARDE_SFTP_CHEMIN')), '/'),
            'sftp_cle' => trim($this->config->get('SAUVEGARDE_SFTP_CLE')),
            'quotidiennes' => self::entier($this->config->get('SAUVEGARDE_QUOTIDIENNES'), 7, 0, 3650),
            'hebdomadaires' => self::entier($this->config->get('SAUVEGARDE_HEBDOMADAIRES'), 4, 0, 520),
            'mensuelles' => self::entier($this->config->get('SAUVEGARDE_MENSUELLES'), 12, 0, 120),
            'heure' => self::entier($this->config->get('SAUVEGARDE_HEURE'), 2, 0, 23),
            // 100 % est un seuil valide : il refuse toute sauvegarde (garantie du garde-fou).
            'seuil_disque' => self::reel($this->config->get('SAUVEGARDE_DISQUE_MIN_POURCENT'), 20.0, 1.0, 100.0),
        ];
        $fichier = $this->fichier();
        if (!is_file($fichier)) {
            return $valeurs;
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode)) {
            error_log('[GEDv2 sauvegarde] réglages illisibles : ' . $fichier);

            return $valeurs;
        }
        if (is_string($decode['destination'] ?? null) && trim($decode['destination']) !== '') {
            $valeurs['destination'] = trim($decode['destination']);
        }
        if (is_string($decode['type'] ?? null) && in_array($decode['type'], ['dossier', 'smb', 'sftp'], true)) {
            $valeurs['type'] = $decode['type'];
        }
        foreach (['smb_partage', 'sftp_hote', 'sftp_utilisateur', 'sftp_chemin', 'sftp_cle'] as $cleTexte) {
            if (is_string($decode[$cleTexte] ?? null)) {
                $valeur = trim($decode[$cleTexte]);
                $valeurs[$cleTexte] = $cleTexte === 'sftp_chemin' ? '/' . ltrim($valeur, '/') : $valeur;
            }
        }
        if (isset($decode['sftp_port']) && is_numeric($decode['sftp_port'])) {
            $valeurs['sftp_port'] = self::entier((string) $decode['sftp_port'], $valeurs['sftp_port'], 1, 65535);
        }
        foreach (['quotidiennes' => [0, 3650], 'hebdomadaires' => [0, 520], 'mensuelles' => [0, 120], 'heure' => [0, 23]] as $cle => [$min, $max]) {
            if (isset($decode[$cle]) && is_numeric($decode[$cle])) {
                $valeurs[$cle] = self::entier((string) $decode[$cle], $valeurs[$cle], $min, $max);
            }
        }
        if (isset($decode['seuil_disque']) && is_numeric($decode['seuil_disque'])) {
            $valeurs['seuil_disque'] = self::reel((string) $decode['seuil_disque'], $valeurs['seuil_disque'], 1.0, 100.0);
        }

        return $valeurs;
    }

    /**
     * Destination de TRAVAIL locale : le dossier résolu pour un dossier/partage monté, ou le dossier
     * local de transit pour une destination SFTP (l'archive y est fabriquée et vérifiée avant l'envoi).
     */
    public function destination(): string
    {
        $lire = $this->lire();
        if ($lire['type'] === 'sftp') {
            return rtrim(str_replace('\\', '/', $this->config->chemin('SAUVEGARDE_SPOOL', 'var/sauvegardes-sftp')), '/')
                . '/' . substr(hash('sha256', $this->sftpIdentite($lire)), 0, 12);
        }

        return self::resoudre($lire['destination'], $this->config->racine());
    }

    /**
     * Libellé de la destination tel que l'écran et les journaux le montrent (jamais de secret).
     *
     * @param array{destination:string, type:string, smb_partage:string, sftp_hote:string, sftp_port:int,
     *   sftp_utilisateur:string, sftp_chemin:string, sftp_cle:string, quotidiennes:int, hebdomadaires:int,
     *   mensuelles:int, heure:int, seuil_disque:float}|null $lire
     */
    public function destinationAffichee(?array $lire = null): string
    {
        $lire ??= $this->lire();
        if ($lire['type'] === 'sftp') {
            $utilisateur = $lire['sftp_utilisateur'] !== '' ? rawurlencode($lire['sftp_utilisateur']) . '@' : '';

            return 'sftp://' . $utilisateur . $lire['sftp_hote'] . ':' . $lire['sftp_port'] . '/'
                . ltrim($lire['sftp_chemin'], '/');
        }
        if ($lire['type'] === 'smb' && $lire['smb_partage'] !== '') {
            return $lire['smb_partage'] . ' (monté sur ' . self::resoudre($lire['destination'], $this->config->racine()) . ')';
        }

        return self::resoudre($lire['destination'], $this->config->racine());
    }

    /** @param array{destination:string, type:string, smb_partage:string, sftp_hote:string, sftp_port:int,
     *   sftp_utilisateur:string, sftp_chemin:string, sftp_cle:string, quotidiennes:int, hebdomadaires:int,
     *   mensuelles:int, heure:int, seuil_disque:float} $lire */
    private function sftpIdentite(array $lire): string
    {
        return $lire['sftp_utilisateur'] . '@' . $lire['sftp_hote'] . ':' . $lire['sftp_port'] . '/' . $lire['sftp_chemin'];
    }

    /**
     * @param array<string, mixed> $valeurs
     * @return array<string, mixed> réglages effectivement enregistrés
     */
    public function enregistrer(array $valeurs): array
    {
        $actuels = $this->lire();
        $destination = trim((string) ($valeurs['destination'] ?? $actuels['destination']));
        if ($destination === '') {
            throw new ErreurSauvegarde('réglages de sauvegarde : la destination ne peut pas être vide');
        }
        if (preg_match('#[\r\n\0]#', $destination) === 1) {
            throw new ErreurSauvegarde('réglages de sauvegarde : destination invalide (retour à la ligne interdit)');
        }
        $type = strtolower(trim((string) ($valeurs['type'] ?? $actuels['type'])));
        if (!in_array($type, ['dossier', 'smb', 'sftp'], true)) {
            throw new ErreurSauvegarde('réglages de sauvegarde : type de destination invalide (dossier, smb ou sftp)');
        }
        $sftpHote = trim((string) ($valeurs['sftp_hote'] ?? $actuels['sftp_hote']));
        $sftpUtilisateur = trim((string) ($valeurs['sftp_utilisateur'] ?? $actuels['sftp_utilisateur']));
        $sftpChemin = '/' . ltrim(trim((string) ($valeurs['sftp_chemin'] ?? $actuels['sftp_chemin'])), '/');
        $sftpCle = trim((string) ($valeurs['sftp_cle'] ?? $actuels['sftp_cle']));
        if ($type === 'sftp' && ($sftpHote === '' || $sftpUtilisateur === '' || $sftpCle === '')) {
            throw new ErreurSauvegarde('réglages de sauvegarde : SFTP exige l’hôte, le compte et la clé privée');
        }
        $nouveaux = [
            'destination' => $destination,
            'type' => $type,
            'smb_partage' => trim((string) ($valeurs['smb_partage'] ?? $actuels['smb_partage'])),
            'sftp_hote' => $sftpHote,
            'sftp_port' => self::entier((string) ($valeurs['sftp_port'] ?? $actuels['sftp_port']), $actuels['sftp_port'], 1, 65535),
            'sftp_utilisateur' => $sftpUtilisateur,
            'sftp_chemin' => $sftpChemin,
            'sftp_cle' => $sftpCle,
            'quotidiennes' => self::entier((string) ($valeurs['quotidiennes'] ?? $actuels['quotidiennes']), $actuels['quotidiennes'], 0, 3650),
            'hebdomadaires' => self::entier((string) ($valeurs['hebdomadaires'] ?? $actuels['hebdomadaires']), $actuels['hebdomadaires'], 0, 520),
            'mensuelles' => self::entier((string) ($valeurs['mensuelles'] ?? $actuels['mensuelles']), $actuels['mensuelles'], 0, 120),
            'heure' => self::entier((string) ($valeurs['heure'] ?? $actuels['heure']), $actuels['heure'], 0, 23),
            'seuil_disque' => self::reel((string) ($valeurs['seuil_disque'] ?? $actuels['seuil_disque']), $actuels['seuil_disque'], 1.0, 100.0),
        ];
        $fichier = $this->fichier();
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurSauvegarde('réglages de sauvegarde : dossier impossible — ' . $dossier);
        }
        $json = json_encode($nouveaux, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || file_put_contents($fichier, $json . "\n") === false) {
            throw new ErreurSauvegarde('réglages de sauvegarde : écriture impossible — ' . $fichier);
        }

        return $nouveaux;
    }

    public function fichier(): string
    {
        return $this->config->chemin('SAUVEGARDE_REGLAGES', 'var/sauvegarde.json');
    }

    public static function resoudre(string $chemin, string $racine): string
    {
        $valeur = trim($chemin);
        $lettreLecteur = strlen($valeur) >= 3 && ctype_alpha($valeur[0]) && $valeur[1] === ':'
            && ($valeur[2] === DIRECTORY_SEPARATOR || $valeur[2] === '/');
        // Un partage UNC commence par deux séparateurs : `\\serveur\partage` sur Windows, `//serveur/
        // partage` sur un lecteur monté sous Linux. Les DEUX formes sont absolues sur TOUS les systèmes :
        // comparer au seul séparateur local préfixait un partage Windows par la racine du projet.
        $unc = str_starts_with($valeur, '//') || str_starts_with($valeur, '\\\\');
        if (str_starts_with($valeur, '/') || $lettreLecteur || $unc) {
            return $valeur;
        }

        return rtrim(str_replace(DIRECTORY_SEPARATOR, '/', $racine), '/') . '/' . ltrim($valeur, '/');
    }

    private function entier(string $valeur, int $defaut, int $min, int $max): int
    {
        if ($valeur === '' || !is_numeric($valeur)) {
            return $defaut;
        }

        return max($min, min($max, (int) $valeur));
    }

    private function reel(string $valeur, float $defaut, float $min, float $max): float
    {
        if ($valeur === '' || !is_numeric($valeur)) {
            return $defaut;
        }

        return max($min, min($max, (float) $valeur));
    }
}
