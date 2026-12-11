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

    /** @return array{destination:string, quotidiennes:int, hebdomadaires:int, mensuelles:int, heure:int, seuil_disque:float} */
    public function lire(): array
    {
        $destination = trim($this->config->get('SAUVEGARDE_DESTINATION'));
        $valeurs = [
            'destination' => $destination !== '' ? $destination : 'var/sauvegardes',
            'quotidiennes' => self::entier($this->config->get('SAUVEGARDE_QUOTIDIENNES'), 7, 0, 3650),
            'hebdomadaires' => self::entier($this->config->get('SAUVEGARDE_HEBDOMADAIRES'), 4, 0, 520),
            'mensuelles' => self::entier($this->config->get('SAUVEGARDE_MENSUELLES'), 12, 0, 120),
            'heure' => self::entier($this->config->get('SAUVEGARDE_HEURE'), 2, 0, 23),
            'seuil_disque' => self::reel($this->config->get('SAUVEGARDE_DISQUE_MIN_POURCENT'), 20.0, 1.0, 99.0),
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
        foreach (['quotidiennes' => [0, 3650], 'hebdomadaires' => [0, 520], 'mensuelles' => [0, 120], 'heure' => [0, 23]] as $cle => [$min, $max]) {
            if (isset($decode[$cle]) && is_numeric($decode[$cle])) {
                $valeurs[$cle] = self::entier((string) $decode[$cle], $valeurs[$cle], $min, $max);
            }
        }
        if (isset($decode['seuil_disque']) && is_numeric($decode['seuil_disque'])) {
            $valeurs['seuil_disque'] = self::reel((string) $decode['seuil_disque'], $valeurs['seuil_disque'], 1.0, 99.0);
        }

        return $valeurs;
    }

    /** Destination résolue en chemin absolu (UNC et lecteurs Windows conservés). */
    public function destination(): string
    {
        return self::resoudre($this->lire()['destination'], $this->config->racine());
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
        $nouveaux = [
            'destination' => $destination,
            'quotidiennes' => self::entier((string) ($valeurs['quotidiennes'] ?? $actuels['quotidiennes']), $actuels['quotidiennes'], 0, 3650),
            'hebdomadaires' => self::entier((string) ($valeurs['hebdomadaires'] ?? $actuels['hebdomadaires']), $actuels['hebdomadaires'], 0, 520),
            'mensuelles' => self::entier((string) ($valeurs['mensuelles'] ?? $actuels['mensuelles']), $actuels['mensuelles'], 0, 120),
            'heure' => self::entier((string) ($valeurs['heure'] ?? $actuels['heure']), $actuels['heure'], 0, 23),
            'seuil_disque' => self::reel((string) ($valeurs['seuil_disque'] ?? $actuels['seuil_disque']), $actuels['seuil_disque'], 1.0, 99.0),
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
