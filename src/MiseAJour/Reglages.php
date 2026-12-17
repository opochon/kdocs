<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Ged\Config;

/**
 * Réglages du canal de mise à jour d'une instance.
 *
 * Les valeurs de base viennent de `instance.env` (`INSTANCE_ID`, `CATALOGUE_URL`,
 * `MISE_A_JOUR_MODE`, `MISE_A_JOUR_DEBUT`, `MISE_A_JOUR_FIN`, `MAJ_DOSSIER`, `MAJ_OPT`,
 * `MAJ_COURANT`, `MAJ_CA_TLS`). L'écran d'administration peut modifier le mode et la fenêtre
 * horaire : ils sont alors écrits dans `$MAJ_DOSSIER/reglages.json`, hors code et hors fonds.
 * Par défaut : mode « avertir », fenêtre 02:00–05:00 (heure Europe/Zurich).
 */
final class Reglages
{
    public const MODE_AVERTIR = 'avertir';
    public const MODE_AUTO = 'auto';

    /** Taille fixe de la déclaration du détenteur dans le fichier de verrou. */
    private const TAILLE_DECLARATION = 512;

    public function __construct(private readonly Config $config)
    {
    }

    public function instanceId(): string
    {
        $id = trim($this->config->get('INSTANCE_ID'));
        if ($id === '' || preg_match('/^[A-Za-z0-9._-]{3,80}$/', $id) !== 1) {
            return '';
        }

        return $id;
    }

    /** Libellé du client tel que déclaré dans instance.env (CLIENT_LIBELLE) ; envoyé au portail avec l'inventaire. */
    public function libelleClient(): string
    {
        $libelle = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($this->config->get('CLIENT_LIBELLE')));

        return mb_substr($libelle ?? '', 0, 80);
    }

    public function catalogueUrl(): string
    {
        $url = trim($this->config->get('CATALOGUE_URL'));
        if ($url !== '' && preg_match('#^https?://[^\s]+$#i', $url) !== 1) {
            throw new ErreurMiseAJour('URL de catalogue invalide : ' . $url, 'reglages');
        }

        return $url;
    }

    public function dossier(): string
    {
        return rtrim($this->config->chemin('MAJ_DOSSIER', 'var/maj'), '/\\');
    }

    public function opt(): string
    {
        $opt = trim($this->config->get('MAJ_OPT'));
        if ($opt !== '') {
            return rtrim($opt, '/\\');
        }

        return '/opt/kged';
    }

    public function courant(): string
    {
        $courant = trim($this->config->get('MAJ_COURANT'));
        if ($courant !== '') {
            return rtrim($courant, '/\\');
        }

        return $this->opt() . '/courant';
    }

    public function caTls(): string
    {
        return trim($this->config->get('MAJ_CA_TLS'));
    }

    /** Fichier (0600, hors racine web) contenant la clé d'accès au catalogue karbonic.net. */
    public function catalogueCleFichier(): string
    {
        $fichier = trim($this->config->get('MAJ_CATALOGUE_CLE_FICHIER'));

        return $fichier !== '' ? $fichier : '/etc/kged/catalogue.cle';
    }

    /** Clé d'accès au catalogue ; chaîne vide si le fichier est absent ou illisible. Ne jamais la journaliser. */
    public function catalogueCle(): string
    {
        $fichier = $this->catalogueCleFichier();
        if (!is_file($fichier) || !is_readable($fichier)) {
            return '';
        }

        return trim((string) @file_get_contents($fichier));
    }

    public function utilisateurCron(): string
    {
        $utilisateur = trim($this->config->get('MAJ_UTILISATEUR_CRON', 'www-data'));

        return preg_match('/^[a-z_][a-z0-9_-]*$/i', $utilisateur) === 1 ? $utilisateur : 'www-data';
    }

    public function espaceLibreSimule(): ?int
    {
        $valeur = trim($this->config->get('MAJ_ESPACE_LIBRE_SIMULE'));
        if ($valeur === '' || !ctype_digit($valeur)) {
            return null;
        }

        return (int) $valeur;
    }

    public function cheminEtat(): string
    {
        return $this->dossier() . '/etat.json';
    }

    public function cheminJournal(): string
    {
        return $this->dossier() . '/journal.log';
    }

    public function cheminDerniere(): string
    {
        return $this->dossier() . '/derniere.json';
    }

    public function cheminReglages(): string
    {
        return $this->dossier() . '/reglages.json';
    }

    public function cheminVerrou(): string
    {
        return $this->dossier() . '/mise-a-jour.lock';
    }

    /**
     * Journal d'étapes de l'opération en cours (ou de la dernière opération). Écrit de façon
     * atomique et synchronisé sur disque (`fsync`) AVANT chaque étape, pour qu'un arrêt brutal
     * laisse toujours un état lisible et reprenable.
     */
    public function cheminOperation(): string
    {
        return $this->dossier() . '/operation.json';
    }

    /** @return array<string, mixed>|null */
    public function lireOperation(): ?array
    {
        $fichier = $this->cheminOperation();
        if (!is_file($fichier)) {
            return null;
        }
        $decode = json_decode((string) @file_get_contents($fichier), true);

        return is_array($decode) ? $decode : null;
    }

    /** @param array<string, mixed> $operation */
    public function ecrireOperation(array $operation): void
    {
        $this->assurerDossier();
        $this->ecrireJsonAtomique($this->cheminOperation(), $operation, 0640, true);
    }

    /**
     * Écriture atomique (fichier temporaire, `fflush`, `fsync`, `rename`) : un arrêt brutal ne
     * laisse jamais un JSON tronqué.
     *
     * @param array<string, mixed> $donnees
     */
    public function ecrireJsonAtomique(string $fichier, array $donnees, int $mode = 0600, bool $proprietaireWeb = false): void
    {
        $json = json_encode($donnees, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new ErreurMiseAJour('écriture JSON impossible : ' . $fichier, 'etat');
        }
        $this->ecrireTexteAtomique($fichier, $json . "\n", $mode, $proprietaireWeb);
    }

    public function ecrireTexteAtomique(string $fichier, string $contenu, int $mode = 0600, bool $proprietaireWeb = false): void
    {
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurMiseAJour('dossier inaccessible : ' . $dossier, 'etat');
        }
        $temporaire = $fichier . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $flux = @fopen($temporaire, 'wb');
        if ($flux === false) {
            throw new ErreurMiseAJour('écriture impossible : ' . $fichier, 'etat');
        }
        try {
            $longueur = strlen($contenu);
            $ecrit = 0;
            while ($ecrit < $longueur) {
                $bloc = fwrite($flux, substr($contenu, $ecrit));
                if ($bloc === false || $bloc === 0) {
                    throw new ErreurMiseAJour('écriture incomplète : ' . $fichier, 'etat');
                }
                $ecrit += $bloc;
            }
            if (!fflush($flux)) {
                throw new ErreurMiseAJour('vidage du tampon impossible : ' . $fichier, 'etat');
            }
            if (function_exists('fsync') && !fsync($flux)) {
                throw new ErreurMiseAJour('synchronisation disque impossible : ' . $fichier, 'etat');
            }
        } catch (\Throwable $e) {
            fclose($flux);
            @unlink($temporaire);
            if ($e instanceof ErreurMiseAJour) {
                throw $e;
            }
            throw new ErreurMiseAJour('écriture impossible : ' . $fichier . ' — ' . $e->getMessage(), 'etat');
        }
        fclose($flux);
        @chmod($temporaire, $mode);
        if (!@rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new ErreurMiseAJour('remplacement impossible : ' . $fichier, 'etat');
        }
        if ($proprietaireWeb) {
            $this->proprietaireWeb($fichier);
        }
    }

    public function cheminMaintenance(): string
    {
        return $this->dossier() . '/maintenance';
    }

    /**
     * @return array{mode:string,debut:string,fin:string,instance_id:string,catalogue_url:string,dossier:string,opt:string,courant:string,ca_tls:string,utilisateur_cron:string,espace_libre_simule:?int}
     */
    public function lire(): array
    {
        $mode = strtolower(trim($this->config->get('MISE_A_JOUR_MODE', self::MODE_AVERTIR)));
        if ($mode === 'automatique' || $mode === 'automatique_la_nuit') {
            $mode = self::MODE_AUTO;
        }
        if (!in_array($mode, [self::MODE_AVERTIR, self::MODE_AUTO], true)) {
            $mode = self::MODE_AVERTIR;
        }
        $debut = self::heure($this->config->get('MISE_A_JOUR_DEBUT', '02:00'), '02:00');
        $fin = self::heure($this->config->get('MISE_A_JOUR_FIN', '05:00'), '05:00');
        $fichier = $this->cheminReglages();
        if (is_file($fichier)) {
            $decode = json_decode((string) file_get_contents($fichier), true);
            if (is_array($decode)) {
                $modeLu = strtolower(trim((string) ($decode['mode'] ?? '')));
                if ($modeLu === 'automatique') {
                    $modeLu = self::MODE_AUTO;
                }
                if (in_array($modeLu, [self::MODE_AVERTIR, self::MODE_AUTO], true)) {
                    $mode = $modeLu;
                }
                if (is_string($decode['debut'] ?? null)) {
                    $debut = self::heure($decode['debut'], $debut);
                }
                if (is_string($decode['fin'] ?? null)) {
                    $fin = self::heure($decode['fin'], $fin);
                }
            }
        }

        return [
            'mode' => $mode,
            'debut' => $debut,
            'fin' => $fin,
            'instance_id' => $this->instanceId(),
            'catalogue_url' => $this->catalogueUrl(),
            'dossier' => $this->dossier(),
            'opt' => $this->opt(),
            'courant' => $this->courant(),
            'ca_tls' => $this->caTls(),
            'utilisateur_cron' => $this->utilisateurCron(),
            'espace_libre_simule' => $this->espaceLibreSimule(),
        ];
    }

    /**
     * Enregistre le mode et la fenêtre horaire dans `$MAJ_DOSSIER/reglages.json`.
     *
     * @param array<string, mixed> $valeurs
     * @return array{mode:string,debut:string,fin:string}
     */
    public function enregistrer(array $valeurs): array
    {
        $actuels = $this->lire();
        $mode = strtolower(trim((string) ($valeurs['mode'] ?? $actuels['mode'])));
        if ($mode === 'automatique') {
            $mode = self::MODE_AUTO;
        }
        if (!in_array($mode, [self::MODE_AVERTIR, self::MODE_AUTO], true)) {
            throw new ErreurMiseAJour('mode de mise à jour invalide : avertir ou auto attendu', 'reglages');
        }
        $debut = self::heure((string) ($valeurs['debut'] ?? $actuels['debut']), $actuels['debut']);
        $fin = self::heure((string) ($valeurs['fin'] ?? $actuels['fin']), $actuels['fin']);
        if ($debut === $fin) {
            throw new ErreurMiseAJour('fenêtre horaire invalide : le début et la fin doivent différer', 'reglages');
        }
        $contenu = [
            'mode' => $mode,
            'debut' => $debut,
            'fin' => $fin,
            'modifie_le' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format(DATE_ATOM),
        ];
        $this->assurerDossier();
        $this->ecrireJsonAtomique($this->cheminReglages(), $contenu, 0640, false);

        return ['mode' => $mode, 'debut' => $debut, 'fin' => $fin];
    }

    /** Vrai si l'instant tombe dans la fenêtre (une fenêtre qui enjambe minuit est acceptée). */
    public static function dansFenetre(string $debut, string $fin, DateTimeInterface $maintenant): bool
    {
        $m = self::minutes($debut);
        $f = self::minutes($fin);
        $t = (int) $maintenant->format('G') * 60 + (int) $maintenant->format('i');
        if ($m <= $f) {
            return $t >= $m && $t < $f;
        }

        return $t >= $m || $t < $f;
    }

    /** Instant de référence : `--maintenant`/KGED_MAJ_MAINTENANT (test à horloge figée), sinon l'heure réelle. */
    public function maintenant(?string $figee = null): DateTimeImmutable
    {
        $fuseau = new DateTimeZone('Europe/Zurich');
        $valeur = $figee;
        if ($valeur === null || trim($valeur) === '') {
            $env = getenv('KGED_MAJ_MAINTENANT');
            if (is_string($env) && trim($env) !== '') {
                $valeur = $env;
            }
        }
        if ($valeur !== null && trim($valeur) !== '') {
            try {
                return (new DateTimeImmutable(trim($valeur), $fuseau))->setTimezone($fuseau);
            } catch (\Exception $e) {
                throw new ErreurMiseAJour('horloge de mise à jour illisible : ' . $valeur, 'horloge');
            }
        }

        return new DateTimeImmutable('now', $fuseau);
    }

    /** @return array<string, mixed> */
    public function lireEtat(): array
    {
        $defaut = [
            'verifie_le' => null,
            'version_courante' => '',
            'version_disponible' => null,
            'notes' => '',
            'migrations' => [],
            'version_minimale' => null,
            'archive' => null,
            'empreinte' => null,
            'signature' => null,
            'en_cours' => false,
            'etape' => null,
            'erreur' => null,
            'derniere_maj' => null,
            'cible_poussee' => null,
        ];
        $fichier = $this->cheminEtat();
        if (!is_file($fichier)) {
            return $defaut;
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode)) {
            return $defaut;
        }

        return array_merge($defaut, $decode);
    }

    /** @param array<string, mixed> $etat */
    public function ecrireEtat(array $etat): void
    {
        $this->assurerDossier();
        $this->ecrireJsonAtomique($this->cheminEtat(), $etat, 0644, true);
    }

    /**
     * Journal local du canal de mise à jour (une ligne JSON par événement ; aucun secret, aucune
     * donnée documentaire). Le journal ne contient que des faits d'exploitation.
     *
     * @param array<string, mixed> $evenement
     */
    public function journaliser(array $evenement): void
    {
        $this->assurerDossier();
        $ligne = array_merge([
            'date' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
        ], $evenement);
        $json = json_encode($ligne, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return;
        }
        $fichier = $this->cheminJournal();
        @file_put_contents($fichier, $json . "\n", FILE_APPEND | LOCK_EX);
        @chmod($fichier, 0640);
        $this->proprietaireWeb($fichier);
    }

    /**
     * Verrou de la mise à jour (`flock`).
     *
     * flock(2) attache le verrou à la description de fichier ouverte : tout descripteur dupliqué
     * par fork/exec le garde vivant. Le fichier est donc ouvert en close-on-exec (mode `e`) pour
     * qu'aucun processus lancé pendant l'opération (mariadb-dump, migration, PHP-FPM ou Apache
     * relancés) n'hérite du verrou et ne le tienne après la mort du processus de mise à jour.
     *
     * Le détenteur se déclare dans le fichier (PID, date de démarrage du processus, amorçage).
     * Si le verrou est tenu alors que ce détenteur est mort (verrou hérité par un démon d'une
     * version antérieure), le fichier est écarté sous `mise-a-jour.lock.mort-…` (jamais supprimé)
     * et un verrou neuf est pris : un verrou mort ne bloque plus la reprise.
     *
     * @return resource|false verrou non bloquant de la mise à jour
     */
    public function verrouiller(bool $bloquant = false)
    {
        $this->assurerDossier();
        $garde = @fopen($this->cheminVerrou() . '.garde', 'c+be');
        if ($garde !== false) {
            $this->proprietaireWeb($this->cheminVerrou() . '.garde');
        }
        if ($garde !== false && !flock($garde, LOCK_EX)) {
            fclose($garde);
            $garde = false;
        }
        try {
            $flux = $this->prendreVerrou($bloquant, $garde);
            if ($flux === false && $this->ecarterVerrouMort()) {
                $flux = $this->prendreVerrou($bloquant, $garde);
            }

            return $flux;
        } finally {
            if ($garde !== false) {
                flock($garde, LOCK_UN);
                fclose($garde);
            }
        }
    }

    /**
     * @param resource|false $garde
     * @return resource|false
     */
    private function prendreVerrou(bool $bloquant, $garde)
    {
        $flux = @fopen($this->cheminVerrou(), 'c+be');
        if ($flux === false) {
            return false;
        }
        $this->proprietaireWeb($this->cheminVerrou());
        // En mode bloquant, la garde n'est pas tenue pendant l'attente (sinon personne ne
        // pourrait écarter un verrou mort ni libérer le verrou).
        if ($bloquant && $garde !== false) {
            flock($garde, LOCK_UN);
        }
        $obtenu = flock($flux, $bloquant ? LOCK_EX : (LOCK_EX | LOCK_NB));
        if ($bloquant && $garde !== false) {
            flock($garde, LOCK_EX);
        }
        if (!$obtenu) {
            fclose($flux);

            return false;
        }
        $this->declarerDetenteur($flux);

        return $flux;
    }

    /**
     * Identité du processus courant : PID, date de démarrage (champ 22 de /proc/<pid>/stat) et
     * identifiant d'amorçage. Un PID réutilisé après un redémarrage n'est jamais pris pour le
     * détenteur d'origine.
     *
     * @return array{pid:int,demarrage:string,amorcage:string}
     */
    public static function identiteProcessus(?int $pid = null): array
    {
        $pid ??= (int) getmypid();

        return [
            'pid' => $pid,
            'demarrage' => self::demarrageProcessus($pid) ?? '',
            'amorcage' => self::amorcage(),
        ];
    }

    /**
     * Vrai si le processus décrit est certainement mort (absent, ou PID réutilisé par un autre
     * processus, ou autre amorçage). Dans le doute (pas de /proc ni de posix), il est réputé vivant.
     *
     * @param array<string, mixed> $identite
     */
    public static function processusMort(array $identite): bool
    {
        $pid = (int) ($identite['pid'] ?? 0);
        if ($pid <= 0) {
            return false;
        }
        $amorcage = is_string($identite['amorcage'] ?? null) ? $identite['amorcage'] : '';
        if ($amorcage !== '' && self::amorcage() !== '' && $amorcage !== self::amorcage()) {
            return true;
        }
        if (is_dir('/proc/self')) {
            $demarrage = self::demarrageProcessus($pid);
            if ($demarrage === null) {
                return true;
            }
            $attendu = is_string($identite['demarrage'] ?? null) ? $identite['demarrage'] : '';

            return $attendu !== '' && $attendu !== $demarrage;
        }
        if (function_exists('posix_kill')) {
            return !@posix_kill($pid, 0) && function_exists('posix_get_last_error') && posix_get_last_error() === 3;
        }

        return false;
    }

    private static function demarrageProcessus(int $pid): ?string
    {
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        if (!is_string($stat) || $stat === '') {
            return null;
        }
        $fin = strrpos($stat, ')');
        if ($fin === false) {
            return null;
        }
        // Après « pid (comm) », le champ 3 (état) est le premier : la date de démarrage est le 22e.
        $champs = preg_split('/\s+/', trim(substr($stat, $fin + 1)));
        if (!is_array($champs) || !isset($champs[19])) {
            return null;
        }

        return $champs[19];
    }

    private static function amorcage(): string
    {
        $id = @file_get_contents('/proc/sys/kernel/random/boot_id');

        return is_string($id) ? trim($id) : '';
    }

    /** @param resource $flux */
    private function declarerDetenteur($flux): void
    {
        $json = json_encode(self::identiteProcessus() + ['depuis' => gmdate(DATE_ATOM)], JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return;
        }
        // Longueur fixe (complétée d'espaces, ignorés par json_decode) : la déclaration recouvre
        // toujours entièrement la précédente sans avoir à raccourcir le fichier.
        @rewind($flux);
        @fwrite($flux, str_pad($json, self::TAILLE_DECLARATION - 1) . "\n");
        @fflush($flux);
    }

    /**
     * Verrou tenu mais détenteur mort : le fichier est écarté (renommé, jamais supprimé) pour
     * qu'un verrou neuf puisse être pris. Appelé sous la garde, donc sans course avec un
     * détenteur qui se déclare. Sans détenteur déclaré (fichier d'une version antérieure), le
     * PID de l'opération en cours fait foi.
     */
    private function ecarterVerrouMort(): bool
    {
        $chemin = $this->cheminVerrou();
        $detenteur = json_decode((string) @file_get_contents($chemin), true);
        if (!is_array($detenteur) || (int) ($detenteur['pid'] ?? 0) <= 0) {
            $operation = $this->lireOperation();
            if (!is_array($operation) || ($operation['en_cours'] ?? false) !== true) {
                return false;
            }
            $identite = is_array($operation['processus'] ?? null) ? $operation['processus'] : [];
            $detenteur = $identite + ['pid' => (int) ($operation['pid'] ?? 0)];
        }
        if (!self::processusMort($detenteur)) {
            return false;
        }
        $ecart = $chemin . '.mort-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        if (!@rename($chemin, $ecart)) {
            return false;
        }
        $this->journaliser([
            'action' => 'verrou',
            'resultat' => 'verrou_mort_ecarte',
            'cause' => 'verrou tenu après la mort de son détenteur (PID ' . (int) ($detenteur['pid'] ?? 0)
                . ') : descripteur hérité par un processus lancé pendant l’opération',
            'ecarte_vers' => basename($ecart),
        ]);

        return true;
    }

    public function assurerDossier(): void
    {
        $dossier = $this->dossier();
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurMiseAJour('dossier de mise à jour inaccessible : ' . $dossier, 'reglages');
        }
    }

    public static function heure(string $valeur, string $defaut): string
    {
        $valeur = trim($valeur);
        if (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $valeur, $trouve) === 1) {
            return $trouve[1] . ':' . $trouve[2];
        }
        if (preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/', $valeur, $trouve) === 1) {
            return sprintf('%02d:%s', (int) $trouve[1], $trouve[2]);
        }

        return $defaut;
    }

    public static function minutes(string $heure): int
    {
        $parties = explode(':', self::heure($heure, '00:00'));

        return (int) $parties[0] * 60 + (int) ($parties[1] ?? 0);
    }

    /** Écrit l'état et le journal sous un propriétaire lisible par PHP-FPM quand on tourne en root. */
    private function proprietaireWeb(string $fichier): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($fichier, 'www-data');
            @chgrp($fichier, 'www-data');
        }
    }
}
