<?php

declare(strict_types=1);

/**
 * Active ou met à jour la connexion Active Directory / LDAP d'une instance K-GED déjà installée.
 *
 * Réutilise le connecteur existant `src/Annuaire` (`Annuaire`, `Configuration`, `DroitsPartages`) :
 * test de connexion réel avant enregistrement, secret chiffré par `CoffreSecrets`, aucune donnée
 * utilisateur modifiée. Utilisé par `tools/installer/installer-ubuntu.sh` lors d'une réexécution ou
 * d'une mise à jour (l'installation neuve confie déjà l'annuaire à ces mêmes classes).
 *
 *   php tools/installer/configurer-ad.php --ad-serveur=ldaps://… --ad-base-dn=DC=… \
 *       --ad-compte=svc-ged@… --ad-secret=… (ou variable KGED_AD_SECRET)
 *       [--ad-tls=ldaps|starttls] [--ad-certificat=0|1] [--ad-droits-max=0|1]
 *       [--ad-correspondance=GG-GED-Comptabilite=Comptabilité]…
 *
 * La sortie est une ligne JSON sans secret ; code 0 si l'annuaire est activé, 1 avec une cause
 * nommée sinon.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
use Ged\Annuaire\DroitsPartages;
use Ged\Config;

$options = [];
$correspondances = [];
foreach (array_slice($argv, 1) as $argument) {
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
    $serveur = trim((string) ($options['serveur'] ?? ''));
    $baseDn = trim((string) ($options['base-dn'] ?? ''));
    $compte = trim((string) ($options['compte'] ?? ''));
    $secret = (string) ($options['secret'] ?? getenv('KGED_AD_SECRET') ?: '');
    if ($serveur === '' || $baseDn === '' || $compte === '' || $secret === '') {
        throw new RuntimeException('Active Directory : serveur, base DN, compte de service et mot de passe sont exigés pour activer l’annuaire.');
    }
    $tls = ($options['tls'] ?? 'ldaps') === 'starttls' ? 'starttls' : 'ldaps';
    $verifierCertificat = ($options['certificat'] ?? '1') !== '0';
    $droitsMax = ($options['droits-max'] ?? '0') === '1';

    $config = new Config($racine);
    $configuration = new ConfigurationAnnuaire($config);
    $resultat = (new Annuaire($configuration))->testerConnexion([
        'serveur' => $serveur,
        'base_dn' => $baseDn,
        'compte_service' => $compte,
        'secret' => $secret,
        'tls' => $tls,
        'verifier_certificat' => $verifierCertificat,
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
        'serveur' => $serveur,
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
        'serveur' => $serveur,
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
