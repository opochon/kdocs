<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use Ged\Base;
use Ged\Config;
use RuntimeException;

/**
 * Réglages de l'annuaire, FACULTATIFS et désactivés par défaut.
 *
 * Le fichier vit à côté du journal de sécurité (`SECURITE_DOSSIER/annuaire.json`), pas dans `.env` :
 * l'administration peut donc activer ou désactiver l'AD sans réinstaller ni redémarrer. Le secret du
 * compte de service n'y figure QUE chiffré (`CoffreSecrets`).
 *
 * Aucun autre composant ne lit ce fichier : `Annuaire` en est le seul consommateur, ce qui garantit
 * qu'une installation sans AD ne dépend de rien.
 */
final class Configuration
{
    /** Durée par défaut du vérificateur de secours hors ligne (jours). */
    private const JOURS_REPLI_DEFAUT = 14;

    /** @var array<string, mixed> */
    private const DEFAUT = [
        'actif' => false,
        'domaine' => '',
        'controleurs' => [],
        'serveur' => '',
        'port' => 0,
        'base_dn' => '',
        'compte_service' => '',
        'secret_chiffre' => '',
        'tls' => 'ldaps',
        'verifier_certificat' => true,
        'droits_max' => false,
        'repli_jours' => self::JOURS_REPLI_DEFAUT,
        'correspondances' => [],
    ];

    private readonly string $fichier;
    private readonly CoffreSecrets $coffre;

    public function __construct(private readonly Config $config, ?string $fichier = null)
    {
        $this->fichier = $fichier ?? $config->chemin('SECURITE_DOSSIER', 'var/securite') . '/annuaire.json';
        $this->coffre = new CoffreSecrets(
            $config->chemin('SECURITE_DOSSIER', 'var/securite') . '/annuaire.key',
            $config->get('ANNUAIRE_CLE', ''),
        );
    }

    public function fichier(): string
    {
        return $this->fichier;
    }

    /**
     * @return array{actif:bool,domaine:string,controleurs:list<string>,serveur:string,port:int,
     *               base_dn:string,compte_service:string,secret_chiffre:string,
     *               tls:string,verifier_certificat:bool,droits_max:bool,repli_jours:int,
     *               correspondances:list<array{ad:string,ged:string}>}
     */
    public function lire(): array
    {
        $brut = $this->lireFichier();
        $reglages = array_merge(self::DEFAUT, $brut);
        $correspondances = [];
        foreach (is_array($reglages['correspondances'] ?? null) ? $reglages['correspondances'] : [] as $paire) {
            if (!is_array($paire)) {
                continue;
            }
            $ad = self::texte($paire['ad'] ?? '', 255);
            $ged = self::texte($paire['ged'] ?? '', 128);
            if ($ad !== '' && $ged !== '') {
                $correspondances[] = ['ad' => $ad, 'ged' => $ged];
            }
        }

        return [
            'actif' => (bool) ($reglages['actif'] ?? false),
            'domaine' => DetecteurAd::normaliserDomaine((string) ($reglages['domaine'] ?? '')),
            'controleurs' => self::controleurs($reglages['controleurs'] ?? []),
            'serveur' => self::serveur((string) ($reglages['serveur'] ?? '')),
            'port' => self::port($reglages['port'] ?? 0),
            'base_dn' => self::dn((string) ($reglages['base_dn'] ?? '')),
            'compte_service' => self::texte($reglages['compte_service'] ?? '', 255),
            'secret_chiffre' => (string) ($reglages['secret_chiffre'] ?? ''),
            'tls' => (string) ($reglages['tls'] ?? 'ldaps') === 'starttls' ? 'starttls' : 'ldaps',
            'verifier_certificat' => (bool) ($reglages['verifier_certificat'] ?? true),
            'droits_max' => (bool) ($reglages['droits_max'] ?? false),
            'repli_jours' => self::jours((string) ($reglages['repli_jours'] ?? self::JOURS_REPLI_DEFAUT)),
            'correspondances' => $correspondances,
        ];
    }

    public function actif(): bool
    {
        $reglages = $this->lire();

        return $reglages['actif'] && $reglages['serveur'] !== '' && $reglages['base_dn'] !== '';
    }

    /**
     * Enregistre une modification partielle. Un secret VIDE conserve le secret existant ; un secret
     * fourni est chiffré avant écriture. Aucune valeur reçue n'est concaténée dans du SQL.
     *
     * @param array<string, mixed> $modifications
     */
    public function enregistrer(array $modifications): void
    {
        $actuel = $this->lire();
        $etaitActif = $actuel['actif'];
        $secret = trim((string) ($modifications['secret'] ?? ''));
        if ($secret !== '') {
            $actuel['secret_chiffre'] = $this->coffre->chiffrer($secret);
        }
        foreach ([
            'actif' => static fn (mixed $v): bool => (bool) $v,
            'droits_max' => static fn (mixed $v): bool => (bool) $v,
            'verifier_certificat' => static fn (mixed $v): bool => (bool) $v,
        ] as $cle => $conversion) {
            if (array_key_exists($cle, $modifications)) {
                $actuel[$cle] = $conversion($modifications[$cle]);
            }
        }
        if (array_key_exists('domaine', $modifications)) {
            $actuel['domaine'] = DetecteurAd::normaliserDomaine((string) $modifications['domaine']);
        }
        if (array_key_exists('controleurs', $modifications)) {
            $actuel['controleurs'] = self::controleurs($modifications['controleurs']);
        }
        if (array_key_exists('port', $modifications)) {
            $actuel['port'] = self::port($modifications['port']);
        }
        if (array_key_exists('serveur', $modifications)) {
            $actuel['serveur'] = self::serveur((string) $modifications['serveur']);
        }
        if ($actuel['serveur'] === '' && $actuel['controleurs'] !== []) {
            // Le contrôleur détecté et le port/TLS suffisent à composer l'adresse quand l'écran n'a
            // pas saisi d'URI explicite.
            $port = $actuel['port'] > 0 ? $actuel['port'] : ($actuel['tls'] === 'starttls' ? 389 : 636);
            $actuel['serveur'] = self::serveur(($actuel['tls'] === 'starttls' ? 'ldap://' : 'ldaps://')
                . $actuel['controleurs'][0] . ':' . $port);
        }
        if (array_key_exists('base_dn', $modifications)) {
            $actuel['base_dn'] = self::dn((string) $modifications['base_dn']);
        }
        if (array_key_exists('compte_service', $modifications)) {
            $actuel['compte_service'] = self::texte($modifications['compte_service'], 255);
        }
        if (array_key_exists('repli_jours', $modifications)) {
            $actuel['repli_jours'] = self::jours((string) $modifications['repli_jours']);
        }
        if (array_key_exists('tls', $modifications)) {
            $actuel['tls'] = (string) $modifications['tls'] === 'starttls' ? 'starttls' : 'ldaps';
        }
        if (array_key_exists('correspondances', $modifications) && is_array($modifications['correspondances'])) {
            $paires = [];
            foreach ($modifications['correspondances'] as $paire) {
                if (!is_array($paire)) {
                    continue;
                }
                $ad = self::texte($paire['ad'] ?? '', 255);
                $ged = self::texte($paire['ged'] ?? '', 128);
                if ($ad !== '' && $ged !== '') {
                    $paires[] = ['ad' => $ad, 'ged' => $ged];
                }
            }
            $actuel['correspondances'] = array_slice($paires, 0, 200);
        }
        if ($etaitActif && (!$actuel['actif'] || $actuel['serveur'] === '' || $actuel['base_dn'] === '')) {
            // Les ACL, partages et listes utilisent ce marqueur. Une nouvelle connexion AD
            // resynchronisera les appartenances si l'annuaire est réactivé.
            Base::pdo($this->config)->prepare('UPDATE securite_groupes_comptes SET actif = 0 WHERE source = ? AND actif = 1')
                ->execute(['annuaire']);
        }
        $this->ecrire($actuel);
    }

    /** Le secret en clair, uniquement pour une connexion LDAP ; jamais journalisé ni rendu à l'écran. */
    public function secret(): ?string
    {
        $jeton = $this->lire()['secret_chiffre'];
        if ($jeton === '') {
            return null;
        }

        return $this->coffre->dechiffrer($jeton);
    }

    /** @return array<string, string> groupe AD (sAMAccountName, cn ou DN) => nom du groupe K-GED */
    public function correspondances(): array
    {
        $carte = [];
        foreach ($this->lire()['correspondances'] as $paire) {
            $carte[$paire['ad']] = $paire['ged'];
        }

        return $carte;
    }

    /** @return array<string, mixed> */
    private function lireFichier(): array
    {
        if (!is_file($this->fichier)) {
            return [];
        }
        $contenu = file_get_contents($this->fichier);
        if (!is_string($contenu) || trim($contenu) === '') {
            return [];
        }
        try {
            $decode = json_decode($contenu, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('annuaire : fichier de configuration illisible');
        }

        return is_array($decode) ? $decode : [];
    }

    /** @param array<string, mixed> $reglages */
    private function ecrire(array $reglages): void
    {
        $dossier = dirname($this->fichier);
        if (!is_dir($dossier) && !mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            throw new RuntimeException('annuaire : dossier de configuration impossible à créer');
        }
        $json = json_encode($reglages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        $temporaire = $this->fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporaire, $json, LOCK_EX) === false) {
            throw new RuntimeException('annuaire : écriture de la configuration impossible');
        }
        @chmod($temporaire, 0600);
        if (!rename($temporaire, $this->fichier)) {
            @unlink($temporaire);
            throw new RuntimeException('annuaire : remplacement de la configuration impossible');
        }
        @chmod($this->fichier, 0600);
    }

    /** Nombre de jours du vérificateur de secours, borné à [1, 90], 14 par défaut. */
    private static function jours(string $valeur): int
    {
        $valeur = trim($valeur);
        if (preg_match('/^[0-9]{1,3}$/', $valeur) !== 1) {
            return self::JOURS_REPLI_DEFAUT;
        }
        $jours = (int) $valeur;

        return $jours < 1 ? self::JOURS_REPLI_DEFAUT : min(RepliHorsLigne::JOURS_MAX, $jours);
    }

    private static function texte(mixed $valeur, int $maximum): string
    {
        $texte = trim(str_replace(["\r", "\n", "\0"], ' ', (string) $valeur));

        return mb_substr($texte, 0, $maximum);
    }

    private static function serveur(string $serveur): string
    {
        $serveur = trim($serveur);
        if ($serveur === '') {
            return '';
        }
        if (preg_match('#^ldaps?://[A-Za-z0-9._:\-\[\]]+(:[0-9]{1,5})?$#', $serveur) !== 1) {
            throw new RuntimeException('annuaire : le serveur doit être une adresse ldap:// ou ldaps:// (sans chemin)');
        }

        return $serveur;
    }

    /** @return list<string> contrôleurs (noms DNS ou adresses), bornés et dédupliqués */
    private static function controleurs(mixed $valeur): array
    {
        $bruts = [];
        if (is_array($valeur)) {
            foreach ($valeur as $element) {
                if (is_scalar($element)) {
                    $bruts[] = (string) $element;
                }
            }
        } elseif (is_scalar($valeur)) {
            $bruts = preg_split('/[\s,;]+/', (string) $valeur) ?: [];
        }
        $propres = [];
        foreach ($bruts as $brut) {
            $hote = strtolower(trim((string) $brut, " \t\n\r\0\x0B.[]"));
            if ($hote !== '' && preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $hote) === 1
                && !in_array($hote, $propres, true)) {
                $propres[] = $hote;
            }
        }

        return array_slice($propres, 0, 20);
    }

    private static function port(mixed $valeur): int
    {
        $port = (int) $valeur;

        return $port >= 1 && $port <= 65535 ? $port : 0;
    }

    private static function dn(string $dn): string
    {
        $dn = trim($dn);
        if ($dn === '') {
            return '';
        }
        if (mb_strlen($dn) > 512 || preg_match('/[\r\n\0]/', $dn) === 1) {
            throw new RuntimeException('annuaire : base DN invalide');
        }

        return $dn;
    }
}
