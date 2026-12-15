<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use Ged\Config;
use Ged\Securite\Droits;
use Throwable;

/**
 * Données de l'écran « Sécurité et connexion › Active Directory » (Personnes et groupes, et
 * Application). Centralise la lecture des réglages, la détection mémorisée et la fusion des valeurs
 * proposées, sans jamais exposer le secret du compte de service.
 */
final class Ecran
{
    /** Durée de vie d'une détection automatique avant nouveau DNS/rootDSE. */
    public const CACHE_SECONDES = 3600;

    public function __construct(
        private readonly Config $config,
        private readonly ?ResolveurDns $resolveur = null,
        private readonly ?ClientLdap $client = null,
        private readonly ?DetecteurDomaine $detecteurDomaine = null,
    ) {
    }

    /**
     * @param array<string, mixed> $parametres query string de l'écran
     * @param list<array<string, mixed>> $groupesGed groupes K-GED pour la table de correspondance
     * @param list<array{code:string, libelle:string}> $rolesGed rôles GED proposés
     * @return array<string, mixed>
     */
    public function donnees(array $parametres, array $groupesGed = [], array $rolesGed = []): array
    {
        $configuration = new Configuration($this->config);
        $reglages = $configuration->lire();
        $secretPresent = $reglages['secret_chiffre'] !== '';
        unset($reglages['secret_chiffre']);
        $reglages['secret_present'] = $secretPresent;

        $detection = $this->lireCache();
        $detectionAutomatique = false;
        if ($this->doitDetecter($reglages, $detection)) {
            $detection = $this->detecterEtMemoriser($reglages['domaine'] !== '' ? $reglages['domaine'] : null);
            $detectionAutomatique = true;
        }
        if (is_array($detection) && ($detection['ok'] ?? false) === true) {
            // Les valeurs proposées ne remplacent jamais un réglage déjà saisi ; elles remplissent
            // seulement les champs vides, puis l'administrateur enregistre.
            $reglages = self::fusionnerPropositions($reglages, $detection);
        }

        $domaineMachine = self::domaineInformatif($this->detecteurDomaine);
        $droits = (new DroitsPartages($this->config))->controler((bool) ($reglages['droits_max'] ?? false));

        $noms = [];
        foreach ($groupesGed as $groupe) {
            $nom = trim((string) ($groupe['nom'] ?? ''));
            if ($nom !== '') {
                $noms[] = $nom;
            }
        }
        $roles = [];
        foreach ($rolesGed as $role) {
            $code = trim($role['code']);
            if ($code !== '') {
                $libelle = trim($role['libelle']);
                $roles[] = ['code' => $code, 'libelle' => $libelle !== '' ? $libelle : $code];
            }
        }
        if ($roles === []) {
            try {
                $roles = (new Droits($this->config))->roles();
            } catch (Throwable) {
                $roles = [];
            }
        }
        $cibles = [];
        foreach ([...$noms, ...array_map(static fn (array $r): string => $r['code'], $roles)] as $cible) {
            $cible = trim($cible);
            if ($cible !== '' && !in_array($cible, $cibles, true)) {
                $cibles[] = $cible;
            }
        }

        $test = null;
        if (array_key_exists('test_ok', $parametres)) {
            $test = [
                'ok' => (string) $parametres['test_ok'] === '1',
                'message' => (string) ($parametres['test_message'] ?? ''),
                'utilisateurs' => (string) ($parametres['test_utilisateurs'] ?? ''),
                'groupes' => (string) ($parametres['test_groupes'] ?? ''),
                'droits_ok' => (string) ($parametres['droits_ok'] ?? '') === '1',
                'droits_message' => (string) ($parametres['droits_message'] ?? ''),
            ];
        }

        return [
            'reglages' => $reglages,
            'domaine' => $domaineMachine,
            'detection' => is_array($detection) ? $detection : null,
            'detection_automatique' => $detectionAutomatique,
            'droits' => $droits,
            'groupes_ged' => $noms,
            'roles_ged' => $roles,
            'cibles_ged' => $cibles,
            'test' => $test,
            'enregistre' => (string) ($parametres['enregistre'] ?? '') === '1',
            'detecte' => (string) ($parametres['detecte'] ?? '') === '1',
            'erreur' => (string) ($parametres['erreur'] ?? ''),
            'configuration_fichier' => $configuration->fichier(),
        ];
    }

    /**
     * Lance la détection réelle (DNS SRV + rootDSE) et la mémorise (sans secret).
     *
     * @return array<string, mixed>
     */
    public function detecter(?string $domaine = null, ?string $compte = null, ?string $secret = null, bool $verifierCertificat = true): array
    {
        $detecteur = new DetecteurAd($this->resolveur, $this->client, $this->detecteurDomaine);
        $resultat = $detecteur->detecter($domaine, $compte, $secret, $verifierCertificat);
        $this->memoriserDetection($resultat);

        return $resultat;
    }

    /** @param array<string, mixed> $resultat */
    public function memoriserDetection(array $resultat): void
    {
        $propre = [
            'ok' => (bool) ($resultat['ok'] ?? false),
            'cause' => (string) ($resultat['cause'] ?? 'dns'),
            'message' => (string) ($resultat['message'] ?? ''),
            'domaine' => (string) ($resultat['domaine'] ?? ''),
            'controleurs' => array_values(array_map('strval', is_array($resultat['controleurs'] ?? null) ? $resultat['controleurs'] : [])),
            'controleur' => (string) ($resultat['controleur'] ?? ''),
            'serveur' => (string) ($resultat['serveur'] ?? ''),
            'port' => (int) ($resultat['port'] ?? 0),
            'tls' => (string) ($resultat['tls'] ?? ''),
            'base_dn' => (string) ($resultat['base_dn'] ?? ''),
            'dns_hostname' => (string) ($resultat['dns_hostname'] ?? ''),
            'versions' => array_values(array_map('strval', is_array($resultat['versions'] ?? null) ? $resultat['versions'] : [])),
            'verifier_certificat' => (bool) ($resultat['verifier_certificat'] ?? true),
            'details' => array_values(array_map('strval', is_array($resultat['details'] ?? null) ? $resultat['details'] : [])),
        ];
        $dossier = dirname($this->fichierCache());
        if (!is_dir($dossier) && !mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            return;
        }
        $json = json_encode(['instant' => time(), 'resultat' => $propre],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        $temporaire = $this->fichierCache() . '.' . bin2hex(random_bytes(3)) . '.tmp';
        if (file_put_contents($temporaire, $json, LOCK_EX) !== false) {
            @chmod($temporaire, 0600);
            if (!rename($temporaire, $this->fichierCache())) {
                @unlink($temporaire);
            } else {
                @chmod($this->fichierCache(), 0600);
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function lireCache(): ?array
    {
        $fichier = $this->fichierCache();
        if (!is_file($fichier) || !is_readable($fichier)) {
            return null;
        }
        $decode = json_decode((string) @file_get_contents($fichier), true);
        if (!is_array($decode)) {
            return null;
        }
        $instant = (int) ($decode['instant'] ?? 0);
        $resultat = is_array($decode['resultat'] ?? null) ? $decode['resultat'] : $decode;
        if ($instant > 0 && $instant + self::CACHE_SECONDES < time()) {
            return null;
        }

        return $resultat;
    }

    public function fichierCache(): string
    {
        return $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/annuaire-detection.json';
    }

    /**
     * @param array<string, mixed> $reglages
     * @param array<string, mixed>|null $detection
     */
    private function doitDetecter(array $reglages, ?array $detection): bool
    {
        if ($detection !== null) {
            return false;
        }
        return trim((string) ($reglages['domaine'] ?? '')) === ''
            && trim((string) ($reglages['serveur'] ?? '')) === ''
            && trim((string) ($reglages['base_dn'] ?? '')) === ''
            && (is_array($reglages['controleurs'] ?? null) ? $reglages['controleurs'] : []) === [];
    }

    /** @return array<string, mixed> */
    private function detecterEtMemoriser(?string $domaine): array
    {
        try {
            return $this->detecter($domaine);

        } catch (Throwable $e) {
            return [
                'ok' => false,
                'cause' => 'erreur',
                'message' => 'Détection impossible : ' . $e->getMessage(),
                'domaine' => (string) $domaine,
                'controleurs' => [],
                'base_dn' => '',
                'details' => [],
            ];
        }
    }

    /**
     * @param array<string, mixed> $reglages
     * @param array<string, mixed> $detection
     * @return array<string, mixed>
     */
    private static function fusionnerPropositions(array $reglages, array $detection): array
    {
        if (($reglages['domaine'] ?? '') === '' && (string) ($detection['domaine'] ?? '') !== '') {
            $reglages['domaine'] = (string) $detection['domaine'];
        }
        if (($reglages['controleurs'] ?? []) === [] && is_array($detection['controleurs'] ?? null)) {
            $reglages['controleurs'] = $detection['controleurs'];
        }
        if (($reglages['serveur'] ?? '') === '' && (string) ($detection['serveur'] ?? '') !== '') {
            $reglages['serveur'] = (string) $detection['serveur'];
        }
        if ((int) ($reglages['port'] ?? 0) === 0 && (int) ($detection['port'] ?? 0) > 0) {
            $reglages['port'] = (int) $detection['port'];
        }
        if ((string) ($reglages['tls'] ?? '') === '' && (string) ($detection['tls'] ?? '') !== '') {
            $reglages['tls'] = (string) $detection['tls'];
        }
        if (($reglages['base_dn'] ?? '') === '' && (string) ($detection['base_dn'] ?? '') !== '') {
            $reglages['base_dn'] = (string) $detection['base_dn'];
        }

        return $reglages;
    }

    /** @return array{membre:bool,domaine:string,source:string,message:string} */
    private static function domaineInformatif(?DetecteurDomaine $detecteur): array
    {
        try {
            return ($detecteur ?? new DetecteurDomaine())->detecter();
        } catch (Throwable) {
            return [
                'membre' => false,
                'domaine' => '',
                'source' => 'aucune',
                'message' => 'Information indisponible.',
            ];
        }
    }
}
