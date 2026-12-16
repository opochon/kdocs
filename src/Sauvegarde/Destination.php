<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Ged\Config;

/**
 * Destination de sauvegarde : dossier local, partage SMB/NAS monté (ou UNC), ou SFTP par clé privée.
 *
 * Le dossier local et le partage SMB écrivent directement dans le dossier résolu (le partage est monté
 * par l'installateur ou le système). SFTP fabrique l'archive dans un dossier de transit local, la
 * vérifie (manifeste SHA-256), puis l'envoie par `sftp` en mode batch avec la clé privée. Aucun secret
 * n'est journalisé, aucun shell n'est invoqué : `sftp` reçoit ses arguments en tableau.
 */
final class Destination
{
    private readonly Reglages $reglages;
    /** @var array{destination:string, type:string, smb_partage:string, sftp_hote:string, sftp_port:int,
     *   sftp_utilisateur:string, sftp_chemin:string, sftp_cle:string, quotidiennes:int, hebdomadaires:int,
     *   mensuelles:int, heure:int, seuil_disque:float} */
    private readonly array $lire;
    private readonly string $racineLocale;

    public function __construct(private readonly Config $config)
    {
        $this->reglages = new Reglages($config);
        $this->lire = $this->reglages->lire();
        $this->racineLocale = rtrim(str_replace('\\', '/', $this->reglages->destination()), '/');
    }

    public static function depuisConfig(Config $config): self
    {
        return new self($config);
    }

    /** @return array{destination:string, type:string, smb_partage:string, sftp_hote:string, sftp_port:int,
     *   sftp_utilisateur:string, sftp_chemin:string, sftp_cle:string, quotidiennes:int, hebdomadaires:int,
     *   mensuelles:int, heure:int, seuil_disque:float} */
    public function reglages(): array
    {
        return $this->lire;
    }

    public function type(): string
    {
        return $this->lire['type'];
    }

    public function estDistant(): bool
    {
        return $this->lire['type'] === 'sftp';
    }

    /** Dossier local de travail (destination directe pour dossier/SMB, transit pour SFTP). */
    public function racineLocale(): string
    {
        return $this->racineLocale;
    }

    public function libelle(): string
    {
        return $this->reglages->destinationAffichee($this->lire);
    }

    /**
     * Test de CONNEXION réel : dossier accessible et inscriptible (marqueur relu), ou session SFTP
     * ouverte sur la clé, dossier distant créé si besoin. Ne supprime rien ; le marqueur reste.
     *
     * @return array{ok:bool, message:string}
     */
    public function tester(): array
    {
        if ($this->lire['type'] === 'sftp') {
            return $this->testerSftp();
        }
        $dossier = $this->racineLocale;
        if (str_starts_with(str_replace('\\', '/', $this->lire['destination']), '//') && PHP_OS_FAMILY !== 'Windows') {
            return ['ok' => false, 'message' => 'partage SMB non monté : montez ' . $this->lire['destination']
                . ' (ou indiquez le point de montage dans la destination)'];
        }
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            return ['ok' => false, 'message' => 'dossier de sauvegarde inaccessible : ' . $dossier];
        }
        if (!is_writable($dossier)) {
            return ['ok' => false, 'message' => 'dossier de sauvegarde non inscriptible : ' . $dossier];
        }
        $sonde = $dossier . '/.kged-connexion.json';
        $contenu = (string) json_encode(['test' => 'sauvegarde', 'le' => (new \DateTimeImmutable())->format('c')]);
        if (@file_put_contents($sonde, $contenu . "\n") === false || @file_get_contents($sonde) !== $contenu . "\n") {
            return ['ok' => false, 'message' => 'écriture/lecture impossible dans ' . $dossier];
        }

        return ['ok' => true, 'message' => 'destination accessible et inscriptible : ' . $this->libelle()];
    }

    /** Envoie (SFTP) ou vérifie (dossier/SMB) une archive déjà fabriquée et vérifiée localement. */
    public function publier(string $archiveLocale, string $nom): void
    {
        if (!is_file($archiveLocale)) {
            throw new ErreurSauvegarde('publication : archive locale absente — ' . $archiveLocale);
        }
        if (!$this->estDistant()) {
            return;
        }
        $this->assurerDossierLocal();
        $partiel = '.kged-partiel-' . bin2hex(random_bytes(4)) . '-' . $nom;
        $lignes = $this->lignesConnexion();
        $lignes[] = 'cd ' . self::citer($this->lire['sftp_chemin']);
        $lignes[] = 'put ' . self::citer($archiveLocale) . ' ' . self::citer($partiel);
        $lignes[] = 'rename ' . self::citer($partiel) . ' ' . self::citer($nom);
        $resultat = $this->sftp($lignes, 900);
        if ($resultat['code'] !== 0) {
            throw new ErreurSauvegarde('envoi SFTP impossible vers ' . $this->libelle() . ' : '
                . self::cause($resultat));
        }
        if (!$this->existe($nom)) {
            throw new ErreurSauvegarde('envoi SFTP : archive introuvable après envoi — ' . $nom);
        }
    }

    /** Télécharge une archive distante vers un fichier local, ou copie une archive locale. */
    public function telecharger(string $nom, string $destinationLocale): void
    {
        $this->nomValide($nom);
        $destinationLocale = str_replace('\\', '/', $destinationLocale);
        $dossier = dirname($destinationLocale);
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurSauvegarde('téléchargement : dossier local impossible — ' . $dossier);
        }
        if (!$this->estDistant()) {
            $source = $this->racineLocale . '/' . $nom;
            if (!is_file($source)) {
                throw new ErreurSauvegarde('archive introuvable : ' . $nom);
            }
            if (str_replace('\\', '/', $source) !== $destinationLocale && !@copy($source, $destinationLocale)) {
                throw new ErreurSauvegarde('copie locale de l’archive impossible : ' . $nom);
            }

            return;
        }
        $lignes = $this->lignesConnexion();
        $lignes[] = 'cd ' . self::citer($this->lire['sftp_chemin']);
        $lignes[] = 'get ' . self::citer($nom) . ' ' . self::citer($destinationLocale);
        $resultat = $this->sftp($lignes, 900);
        if ($resultat['code'] !== 0 || !is_file($destinationLocale) || filesize($destinationLocale) === 0) {
            throw new ErreurSauvegarde('téléchargement SFTP impossible depuis ' . $this->libelle() . ' : '
                . self::cause($resultat));
        }
    }

    public function existe(string $nom): bool
    {
        $this->nomValide($nom);
        if (!$this->estDistant()) {
            return is_file($this->racineLocale . '/' . $nom);
        }
        $lignes = $this->lignesConnexion();
        $lignes[] = 'cd ' . self::citer($this->lire['sftp_chemin']);
        $lignes[] = 'ls ' . self::citer($nom);
        $resultat = $this->sftp($lignes, 60);
        if ($resultat['code'] !== 0) {
            return false;
        }

        return str_contains($resultat['sortie'], $nom);
    }

    /** Range une archive hors quota sous `.anciennes/` (jamais supprimée), localement et à distance. */
    public function rangerAncienne(string $nom, string $archiveLocale): bool
    {
        $this->nomValide($nom);
        $ok = true;
        if ($this->estDistant()) {
            $lignes = $this->lignesConnexion();
            $lignes[] = 'cd ' . self::citer($this->lire['sftp_chemin']);
            $lignes[] = '-mkdir ' . self::citer(rtrim($this->lire['sftp_chemin'], '/') . '/.anciennes');
            $lignes[] = 'rename ' . self::citer($nom) . ' ' . self::citer('.anciennes/' . $nom);
            $resultat = $this->sftp($lignes, 120);
            $ok = $resultat['code'] === 0;
        }
        if (is_file($archiveLocale)) {
            $anciennes = $this->racineLocale . '/.anciennes';
            if (!is_dir($anciennes) && !@mkdir($anciennes, 0775, true) && !is_dir($anciennes)) {
                return false;
            }
            if (!@rename($archiveLocale, $anciennes . '/' . $nom)) {
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Chemin local d'une archive à restaurer. Pour SFTP, elle est TOUJOURS téléchargée depuis le serveur
     * dans un dossier de restauration neuf : la preuve de restauration porte bien sur la copie distante.
     */
    public static function resoudreArchive(Config $config, string $nom): string
    {
        $nom = basename(str_replace('\\', '/', trim($nom)));
        if (preg_match('/^[A-Za-z0-9_.-]+\.tar\.gz$/', $nom) !== 1) {
            throw new ErreurSauvegarde('archive de sauvegarde : nom de fichier invalide');
        }
        $destination = new self($config);
        if ($destination->estDistant()) {
            $cible = $destination->racineLocale() . '/restauration-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '/' . $nom;
            $destination->telecharger($nom, $cible);

            return $cible;
        }
        $chemin = $destination->racineLocale() . '/' . $nom;
        if (!is_file($chemin)) {
            throw new ErreurSauvegarde('archive de sauvegarde introuvable : ' . $nom);
        }

        return $chemin;
    }

    /** @return array{ok:bool, message:string} */
    private function testerSftp(): array
    {
        if (!is_file($this->lire['sftp_cle']) || !is_readable($this->lire['sftp_cle'])) {
            return ['ok' => false, 'message' => 'clé privée SFTP illisible : ' . $this->lire['sftp_cle']];
        }
        $this->assurerDossierLocal();
        $lignes = $this->lignesConnexion();
        $lignes[] = '-mkdir ' . self::citer($this->lire['sftp_chemin']);
        $lignes[] = 'cd ' . self::citer($this->lire['sftp_chemin']);
        $lignes[] = 'pwd';
        $resultat = $this->sftp($lignes, 30);
        if ($resultat['code'] !== 0) {
            return ['ok' => false, 'message' => 'connexion SFTP impossible vers ' . $this->libelle() . ' : '
                . self::cause($resultat)];
        }

        return ['ok' => true, 'message' => 'connexion SFTP vérifiée : ' . $this->libelle()];
    }

    /** @return list<string> */
    private function lignesConnexion(): array
    {
        return [];
    }

    private function assurerDossierLocal(): void
    {
        if (!is_dir($this->racineLocale) && !@mkdir($this->racineLocale, 0700, true) && !is_dir($this->racineLocale)) {
            throw new ErreurSauvegarde('dossier de transit de sauvegarde impossible : ' . $this->racineLocale);
        }
        $connues = $this->racineLocale . '/.ssh';
        if (!is_dir($connues) && !@mkdir($connues, 0700, true) && !is_dir($connues)) {
            throw new ErreurSauvegarde('dossier known_hosts impossible : ' . $connues);
        }
    }

    /**
     * @param list<string> $lignes
     * @return array{code:int, erreur:string, sortie:string}
     */
    private function sftp(array $lignes, int $timeoutS): array
    {
        $this->assurerDossierLocal();
        $binaire = trim($this->config->get('SAUVEGARDE_SFTP_BINAIRE', 'sftp'));
        if ($binaire === '') {
            $binaire = 'sftp';
        }
        $batch = $this->racineLocale . '/.ssh/batch-' . bin2hex(random_bytes(4));
        if (@file_put_contents($batch, implode("\n", $lignes) . "\n", LOCK_EX) === false) {
            return ['code' => 127, 'erreur' => 'fichier batch sftp impossible', 'sortie' => ''];
        }
        $argv = [
            $binaire,
            '-b', $batch,
            '-i', $this->lire['sftp_cle'],
            '-P', (string) $this->lire['sftp_port'],
            '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=accept-new',
            '-o', 'UserKnownHostsFile=' . $this->racineLocale . '/.ssh/known_hosts',
            '-o', 'PreferredAuthentications=publickey',
            $this->lire['sftp_utilisateur'] . '@' . $this->lire['sftp_hote'],
        ];
        try {
            return Processus::executer($argv, null, null, $timeoutS);
        } finally {
            // Fichier batch technique du dossier de transit : il n'est pas une donnée utilisateur.
            @unlink($batch);
        }
    }

    /** @param array{code:int, erreur:string, sortie:string} $resultat */
    private static function cause(array $resultat): string
    {
        $texte = trim($resultat['erreur'] . ' ' . $resultat['sortie']);
        if ($texte === '') {
            return 'code ' . $resultat['code'];
        }
        $lignes = preg_split('/\R/', $texte) ?: [];
        $utiles = array_values(array_filter(array_map('trim', $lignes), static fn (string $l): bool => $l !== ''));

        return mb_substr(implode(' ; ', array_slice($utiles, -4)), 0, 400);
    }

    private function nomValide(string $nom): void
    {
        if (preg_match('/^[A-Za-z0-9_.-]+\.tar\.gz$/', $nom) !== 1) {
            throw new ErreurSauvegarde('archive de sauvegarde : nom de fichier invalide');
        }
    }

    private static function citer(string $chemin): string
    {
        return '"' . str_replace(['\\', '"'], ['/', '\\"'], $chemin) . '"';
    }
}
