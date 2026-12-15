<?php

declare(strict_types=1);

/**
 * Active ou met à jour la connexion Active Directory / LDAP d'une instance K-GED déjà installée.
 *
 * Réutilise le connecteur existant `src/Annuaire` (`Annuaire`, `Configuration`, `DetecteurAd`,
 * `DroitsPartages`) : détection DNS SRV/rootDSE quand `--ad-domaine` est fourni, test de connexion
 * réel avant enregistrement, secret chiffré par `CoffreSecrets`, aucune donnée utilisateur modifiée.
 *
 *   php tools/installer/configurer-ad.php --ad-domaine=exemple.lan --ad-compte=svc-ged@exemple.lan \
 *       [--ad-serveur=ldaps://…] [--ad-base-dn=DC=…] [--ad-tls=ldaps|starttls]
 *       [--ad-certificat=0|1] [--ad-droits-max=0|1]
 *       [--ad-correspondance=GG-GED-Comptabilite=Comptabilité]…
 *
 * Le mot de passe du compte de service est lu sur l'ENTRÉE STANDARD (une ligne) ou dans le fichier
 * désigné par `--ad-secret-fichier=…`. Il n'est JAMAIS accepté en argument de ligne de commande.
 * La sortie est une ligne JSON sans secret ; code 0 si l'annuaire est activé, 1 avec une cause
 * nommée sinon.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
use Ged\Annuaire\DetecteurAd;
use Ged\Annuaire\DroitsPartages;
use Ged\Config;

$options = [];
$correspondances = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--ad-secret' || str_starts_with($argument, '--ad-secret=')) {
        fwrite(STDERR, "annuaire : le mot de passe ne doit jamais être passé en argument ; utilisez l’entrée standard ou --ad-secret-fichier.\n");
        exit(2);
    }
    if ($argument === '--ad-secret-stdin') {
        $options['secret-stdin'] = '1';
        continue;
    }
    if (str_starts_with($argument, '--ad-correspondance=')) {
        $paire = explode('=', substr($argument, 20), 2);
        if (count($paire) === 2 && trim($paire[0]) !== '' && trim($paire[1]) !== '') {
            $correspondances[] = ['ad' => trim($paire[0]), 'ged' => trim($paire[1])];
        }
        continue;
    }
    if (preg_match('/^--ad-([a-z-]+)=(.*)$/', $argument, $trouve) === 1) {
        $options[$trouve[1]] = $trouve[2];
    }
}

try {
    $secret = '';
    $fichierSecret = trim((string) ($options['secret-fichier'] ?? ''));
    if ($fichierSecret !== '') {
        if (!is_file($fichierSecret) || !is_readable($fichierSecret)) {
            throw new RuntimeException('Active Directory : fichier du mot de passe illisible.');
        }
        $secret = rtrim((string) file_get_contents($fichierSecret), "\r\n");
    } else {
        if (!defined('STDIN')) {
            throw new RuntimeException('Active Directory : mot de passe attendu sur l’entrée standard ou via --ad-secret-fichier.');
        }
        if (function_exists('stream_isatty') && @stream_isatty(STDIN)) {
            fwrite(STDERR, 'Mot de passe du compte de service Active Directory : ');
        }
        $ligne = fgets(STDIN);
        if ($ligne !== false) {
            $secret = rtrim($ligne, "\r\n");
        }
    }

    $domaine = trim((string) ($options['domaine'] ?? ''));
    $serveur = trim((string) ($options['serveur'] ?? ''));
    $baseDn = trim((string) ($options['base-dn'] ?? ''));
    $compte = trim((string) ($options['compte'] ?? ''));
    $tls = ($options['tls'] ?? '') === 'starttls' ? 'starttls' : 'ldaps';
    $tlsFourni = array_key_exists('tls', $options);
    $verifierCertificat = ($options['certificat'] ?? '1') !== '0';
    $droitsMax = ($options['droits-max'] ?? '0') === '1';
    $port = (int) ($options['port'] ?? 0);
    $controleurs = [];

    if ($domaine !== '' && ($serveur === '' || $baseDn === '')) {
        $detection = (new DetecteurAd())->detecter($domaine, $compte !== '' ? $compte : null,
            $secret !== '' ? $secret : null, $verifierCertificat);
        if (!$detection['ok']) {
            throw new RuntimeException('Active Directory : ' . $detection['message']);
        }
        $domaine = (string) ($detection['domaine'] ?? $domaine);
        $serveur = $serveur !== '' ? $serveur : (string) $detection['serveur'];
        $baseDn = $baseDn !== '' ? $baseDn : (string) $detection['base_dn'];
        if (!$tlsFourni && (string) $detection['tls'] !== '') {
            $tls = (string) $detection['tls'];
        }
        if ($port <= 0 && (int) $detection['port'] > 0) {
            $port = (int) $detection['port'];
        }
        $controleurs = is_array($detection['controleurs'] ?? null) ? $detection['controleurs'] : [];
    }
    if ($compte === '' && $domaine !== '') {
        throw new RuntimeException('Active Directory : le compte de service (--ad-compte) est exigé pour tester la connexion.');
    }
    if ($serveur === '' || $baseDn === '' || $compte === '' || $secret === '') {
        throw new RuntimeException('Active Directory : serveur, base DN, compte de service et mot de passe sont exigés pour activer l’annuaire.');
    }

    $config = new Config($racine);
    $configuration = new ConfigurationAnnuaire($config);
    $resultat = (new Annuaire($configuration))->testerConnexion([
        'serveur' => $serveur,
        'base_dn' => $baseDn,
        'compte_service' => $compte,
        'secret' => $secret,
        'tls' => $tls,
        'verifier_certificat' => $verifierCertificat,
        'domaine' => $domaine,
        'controleurs' => $controleurs,
        'port' => $port,
    ]);
    if (!$resultat['ok']) {
        throw new RuntimeException('Active Directory : ' . $resultat['message']);
    }
    $droits = (new DroitsPartages($config))->controler($droitsMax);
    if ($droitsMax && !$droits['droits_max']) {
        throw new RuntimeException('Active Directory : ' . $droits['message']);
    }
    $configuration->enregistrer([
        'actif' => true,
        'domaine' => $domaine,
        'controleurs' => $controleurs,
        'serveur' => $serveur,
        'port' => $port,
        'base_dn' => $baseDn,
        'compte_service' => $compte,
        'secret' => $secret,
        'tls' => $tls,
        'verifier_certificat' => $verifierCertificat,
        'droits_max' => $droitsMax,
        'correspondances' => $correspondances,
    ]);
    echo (string) json_encode([
        'ok' => true,
        'domaine' => $domaine,
        'serveur' => $serveur,
        'base_dn' => $baseDn,
        'tls' => $tls,
        'message' => $resultat['message'],
        'droits' => $droits['message'],
        'correspondances' => count($correspondances),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'annuaire : ' . $e->getMessage() . "\n");
    echo (string) json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(1);
}
