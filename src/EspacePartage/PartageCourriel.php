<?php

declare(strict_types=1);

namespace Ged\EspacePartage;

use Ged\Base;
use Ged\Config;
use Ged\Jonctions\Mailer;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\JournalAudit;
use Ged\Socle\Collaboration;
use Ged\Socle\Registre;
use PDO;
use RuntimeException;

/**
 * Partage d'un document par courriel (lot v5-partage-courriel, file d'envoi v5-smtp-partage).
 *
 * Un destinataire qui correspond à un COMPTE existant reçoit un partage « Avec moi » et un courriel
 * de notification ; une adresse externe reçoit un lien public à jeton. Le courriel part par le
 * `Mailer` du secteur Jonctions (transport « fichier » en test, SMTP en production) : aucun second
 * système d'envoi.
 *
 * Le statut du courriel (en attente / envoyé / échec + cause) et les métadonnées du partage
 * (destinataire, droit, expiration, message) vivent dans le registre portable du fonds
 * `.ged/partages-courriels.json` : le dossier fait foi, l'index n'est qu'un cache. Aucun jeton n'y
 * est écrit en clair ; un renvoi externe crée un lien neuf et révoque l'ancien (trace datée, jamais
 * un DELETE).
 *
 * `envoiDiffere: true` (utilisé par l'écran) n'appelle JAMAIS le serveur SMTP : le partage est écrit
 * « en attente », puis `traiterFile()` (job court, planifié par `tools/tache.php`) crée le lien à
 * jeton au moment de l'envoi et met le statut à jour. L'écran ne bloque donc jamais sur un serveur
 * muet ; un échec reste visible et « Renvoyer » repart.
 */
final class PartageCourriel
{
    public const REGISTRE = 'partages-courriels';

    /** @var array<string, string> */
    public const DROITS = [
        'lecture' => 'Lecture',
        'commentaire' => 'Commentaire',
        'modification' => 'Modification',
    ];

    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_ENVOYE = 'envoye';
    public const STATUT_ECHEC = 'echec';

    private readonly PDO $pdo;
    private readonly Collaboration $collaboration;
    private readonly Registre $registre;
    private readonly JournalAudit $audit;
    private readonly Mailer $mailer;
    private readonly Config $config;

    public function __construct(Config $config, ?Mailer $mailer = null)
    {
        $this->config = $config;
        $this->pdo = Base::pdo($config);
        $this->collaboration = new Collaboration($config);
        $this->registre = new Registre($config);
        $this->audit = new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
        $this->mailer = $mailer ?? Mailer::depuisConfig($config);
    }

    /**
     * Partage un document avec une ou plusieurs adresses.
     *
     * @param list<string> $permissions permissions de la session (le lien externe exige
     *                                  `documents:partager-externe`, ou `*`)
     * @return array{partages:list<array<string, mixed>>, erreurs:list<array{destinataire:string, cause:string}>}
     */
    public function partager(
        int $document,
        string $auteur,
        string $destinataires,
        string $droit,
        string $expiration,
        string $message = '',
        ?int $compte = null,
        array $permissions = [],
        bool $envoiDiffere = false,
    ): array {
        $infos = $this->documentLisible($document, $compte);
        $this->exigerDroit($droit);
        $expireLe = $this->expiration($expiration);
        $message = trim($message);
        if (mb_strlen($message) > 8000) {
            throw new RuntimeException('partage : message trop long (8 000 caractères maximum)');
        }
        $adresses = $this->adresses($destinataires);
        if ($adresses === []) {
            throw new RuntimeException('partage : au moins une adresse électronique valide est requise');
        }
        if (count($adresses) > 20) {
            throw new RuntimeException('partage : 20 destinataires au plus par envoi');
        }
        if ($this->expediteurConfigure() === '') {
            throw new RuntimeException('partage : expéditeur non configuré (GED_MAIL_EXPEDITEUR)');
        }

        $internes = [];
        $externes = [];
        foreach ($adresses as $adresse) {
            $compteDestinataire = $this->comptePourAdresse($adresse);
            if ($compteDestinataire === null) {
                $externes[] = $adresse;
            } else {
                $internes[$adresse] = $compteDestinataire;
            }
        }
        if ($externes !== [] && !$this->peutPartagerExterne($permissions)) {
            throw new RuntimeException('partage externe : permission documents:partager-externe requise');
        }
        // L'écran le dit AVANT l'envoi ; le service refuse aussi, pour qu'aucun appel ne produise un
        // lien mort (localhost, .local, .localhost ou paramètre absent).
        if ($externes !== [] && $this->mailer->urlPublique() === null) {
            throw new RuntimeException('partage : lien public indisponible — renseignez APP_URL_PUBLIQUE'
                . ' avec une adresse joignable par les destinataires (localhost, .local et .localhost sont refusés)');
        }

        $partages = [];
        $erreurs = [];
        foreach ($adresses as $adresse) {
            try {
                $interne = isset($internes[$adresse]);
                if ($interne) {
                    $partageId = $this->collaboration->partagerInterne($document, 'compte', $internes[$adresse], $auteur);
                    $this->pdo->prepare('UPDATE document_collaboration SET expire_le = ? WHERE id = ?')
                        ->execute([$expireLe, $partageId]);
                    $lien = $this->mailer->gedUrl() . '/documents/' . $document;
                } elseif ($envoiDiffere) {
                    // Pas de lien à jeton tant que l'envoi n'a pas lieu : le secret ne serait pas
                    // récupérable du registre (seul son condensat est conservé en base).
                    $partageId = 0;
                    $lien = '';
                } else {
                    $lienCree = $this->collaboration->partagerExterne($document, $auteur, substr($expireLe, 0, 10));
                    $partageId = $lienCree['id'];
                    $lien = $this->mailer->urlPublique() . '/partages/' . $lienCree['jeton'];
                }

                [$statut, $cause] = $envoiDiffere
                    ? [self::STATUT_EN_ATTENTE, null]
                    : $this->envoyerCourriel($adresse, $auteur, $document, (string) $infos['titre'], $lien, $droit, $expireLe, $message);
                $entree = $this->enregistrer([
                    'document' => $document,
                    'partage' => $partageId,
                    'auteur' => $auteur,
                    'destinataire' => $adresse,
                    'interne' => $interne,
                    'droit' => $droit,
                    'expire_le' => $expireLe,
                    'message' => $message,
                    'courriel_statut' => $statut,
                    'courriel_erreur' => $cause,
                    'courriel_essais' => 0,
                    'courriel_envoye_le' => $statut === self::STATUT_ENVOYE ? date('Y-m-d H:i:s') : null,
                    'revoque_le' => null,
                ]);
                $this->audit->ajouter('partage_courriel_cree', $auteur, [
                    'partage' => $partageId,
                    'document' => $document,
                    'destinataire' => $adresse,
                    'interne' => $interne,
                    'differe' => $envoiDiffere,
                ]);
                $partages[] = $entree;
            } catch (\Throwable $e) {
                $erreurs[] = ['destinataire' => $adresse, 'cause' => $e->getMessage()];
            }
        }

        return ['partages' => $partages, 'erreurs' => $erreurs];
    }

    /** @return list<array<string, mixed>> partages actifs créés par ce compte, du plus récent au plus ancien */
    public function parMoi(string $auteur): array
    {
        $lignes = [];
        foreach ($this->etat()['partages'] as $entree) {
            if (!is_array($entree) || (string) ($entree['auteur'] ?? '') !== $auteur || ($entree['revoque_le'] ?? null) !== null) {
                continue;
            }
            $document = (int) ($entree['document'] ?? 0);
            $infos = $this->collaboration->cheminDocument($document);
            $entree['titre'] = $infos === null ? '(document retiré)' : (string) $infos['titre'];
            $lignes[] = $entree;
        }
        usort($lignes, static fn (array $a, array $b): int => strcmp((string) ($b['cree_le'] ?? ''), (string) ($a['cree_le'] ?? '')));

        return $lignes;
    }

    /**
     * Renvoie le courriel d'un partage. Un partage externe reçoit un lien NEUF (l'ancien est révoqué en
     * trace datée) ; un partage interne repayse la notification. Le statut du courriel est mis à jour.
     *
     * @return array<string, mixed>
     */
    public function renvoyer(int $id, string $auteur): array
    {
        $entree = $this->trouver($id);
        if ((string) $entree['auteur'] !== $auteur) {
            throw new RuntimeException('partage : ce partage appartient à un autre compte');
        }
        if (($entree['revoque_le'] ?? null) !== null) {
            throw new RuntimeException('partage : ce partage est révoqué, renvoyez-en un nouveau');
        }
        $document = (int) $entree['document'];
        $infos = $this->collaboration->cheminDocument($document);
        if ($infos === null) {
            throw new RuntimeException('partage : le document n’est plus disponible');
        }
        $expireLe = (string) ($entree['expire_le'] ?? '');
        if ($expireLe <= date('Y-m-d H:i:s')) {
            $expireLe = date('Y-m-d 23:59:59', strtotime('+7 days'));
        }

        if (($entree['interne'] ?? false) === true) {
            $lien = $this->mailer->gedUrl() . '/documents/' . $document;
        } else {
            if ($this->mailer->urlPublique() === null) {
                throw new RuntimeException('partage : lien public indisponible — renseignez APP_URL_PUBLIQUE'
                    . ' avec une adresse joignable par les destinataires');
            }
            $ancien = (int) ($entree['partage'] ?? 0);
            if ($ancien > 0) {
                try {
                    $this->collaboration->revoquerPartageExterne($ancien, $auteur);
                } catch (RuntimeException) {
                    // L'ancien lien était déjà révoqué : rien à fermer, on continue le renvoi.
                }
            }
            $lienCree = $this->collaboration->partagerExterne($document, $auteur, substr($expireLe, 0, 10));
            $entree['partage'] = $lienCree['id'];
            $lien = $this->mailer->urlPublique() . '/partages/' . $lienCree['jeton'];
        }

        [$statut, $cause] = $this->envoyerCourriel(
            (string) $entree['destinataire'],
            $auteur,
            (int) $entree['document'],
            (string) $infos['titre'],
            $lien,
            (string) ($entree['droit'] ?? 'lecture'),
            $expireLe,
            (string) ($entree['message'] ?? ''),
        );
        $entree['expire_le'] = $expireLe;
        $entree['courriel_statut'] = $statut;
        $entree['courriel_erreur'] = $cause;
        $entree['courriel_essais'] = ((int) ($entree['courriel_essais'] ?? 0)) + 1;
        $entree['courriel_envoye_le'] = $statut === self::STATUT_ENVOYE ? date('Y-m-d H:i:s') : null;
        $this->mettreAJour($id, $entree);

        return $entree;
    }

    /**
     * Traite une tranche BORNÉE de la file d'envoi (statut « en attente », partages non révoqués).
     * Appelée par le job court `tools/tache.php` : aucun écran n'attend un serveur SMTP. Un échec
     * laisse la ligne en base avec sa cause ; « Renvoyer » repart et crée un lien neuf.
     *
     * @return array{traites:int, envoyes:int, echecs:int, restants:int}
     */
    public function traiterFile(int $limite = 5): array
    {
        $limite = max(1, min(50, $limite));
        $file = [];
        foreach ($this->etat()['partages'] as $entree) {
            if (!is_array($entree)
                || (string) ($entree['courriel_statut'] ?? '') !== self::STATUT_EN_ATTENTE
                || ($entree['revoque_le'] ?? null) !== null) {
                continue;
            }
            $file[] = $entree;
        }
        usort($file, static fn (array $a, array $b): int => strcmp((string) ($a['cree_le'] ?? ''), (string) ($b['cree_le'] ?? '')));
        $file = array_slice($file, 0, $limite);

        $envoyes = 0;
        $echecs = 0;
        foreach ($file as $entree) {
            $id = (int) ($entree['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $document = (int) ($entree['document'] ?? 0);
            $auteur = (string) ($entree['auteur'] ?? '');
            $entree['courriel_essais'] = ((int) ($entree['courriel_essais'] ?? 0)) + 1;
            $infos = $this->collaboration->cheminDocument($document);
            if ($infos === null) {
                $entree['courriel_statut'] = self::STATUT_ECHEC;
                $entree['courriel_erreur'] = 'partage : le document n’est plus disponible';
                $this->mettreAJour($id, $entree);
                $echecs++;
                continue;
            }

            try {
                if (($entree['interne'] ?? false) === true) {
                    $lien = $this->mailer->gedUrl() . '/documents/' . $document;
                } else {
                    if ($this->mailer->urlPublique() === null) {
                        throw new RuntimeException('partage : lien public indisponible — renseignez APP_URL_PUBLIQUE'
                            . ' avec une adresse joignable par les destinataires');
                    }
                    $ancien = (int) ($entree['partage'] ?? 0);
                    if ($ancien > 0) {
                        try {
                            $this->collaboration->revoquerPartageExterne($ancien, $auteur);
                        } catch (RuntimeException) {
                            // Déjà révoqué : le nouveau lien est créé juste après.
                        }
                    }
                    $expireLe = (string) ($entree['expire_le'] ?? '');
                    $lienCree = $this->collaboration->partagerExterne($document, $auteur, substr($expireLe, 0, 10));
                    $entree['partage'] = $lienCree['id'];
                    $lien = $this->mailer->urlPublique() . '/partages/' . $lienCree['jeton'];
                }

                [$statut, $cause] = $this->envoyerCourriel(
                    (string) $entree['destinataire'],
                    $auteur,
                    $document,
                    (string) $infos['titre'],
                    $lien,
                    (string) ($entree['droit'] ?? 'lecture'),
                    (string) ($entree['expire_le'] ?? ''),
                    (string) ($entree['message'] ?? ''),
                );
            } catch (\Throwable $e) {
                $statut = self::STATUT_ECHEC;
                $cause = mb_substr($e->getMessage(), 0, 500);
                $this->audit->ajouter('partage_courriel_echec', $auteur, [
                    'destinataire' => (string) ($entree['destinataire'] ?? ''),
                    'document' => $document,
                    'cause' => $cause,
                ]);
                error_log('[GEDv2 partage] file d’envoi, échec pour ' . (string) ($entree['destinataire'] ?? '') . ' : ' . $cause);
            }

            $entree['courriel_statut'] = $statut;
            $entree['courriel_erreur'] = $cause;
            $entree['courriel_envoye_le'] = $statut === self::STATUT_ENVOYE ? date('Y-m-d H:i:s') : null;
            $this->mettreAJour($id, $entree);
            $statut === self::STATUT_ENVOYE ? $envoyes++ : $echecs++;
        }

        $restants = 0;
        foreach ($this->etat()['partages'] as $entree) {
            if (is_array($entree)
                && (string) ($entree['courriel_statut'] ?? '') === self::STATUT_EN_ATTENTE
                && ($entree['revoque_le'] ?? null) === null) {
                $restants++;
            }
        }

        return ['traites' => count($file), 'envoyes' => $envoyes, 'echecs' => $echecs, 'restants' => $restants];
    }

    /** Révoque un partage par son identifiant de registre : date de révocation, jamais un DELETE. */
    public function revoquer(int $id, string $auteur): void
    {
        $entree = $this->trouver($id);
        if ((string) $entree['auteur'] !== $auteur) {
            throw new RuntimeException('partage : ce partage appartient à un autre compte');
        }
        if (($entree['revoque_le'] ?? null) !== null) {
            throw new RuntimeException('partage : déjà révoqué');
        }
        $partageId = (int) ($entree['partage'] ?? 0);
        if ($partageId > 0) {
            if (($entree['interne'] ?? false) === true) {
                $this->collaboration->revoquerPartageInterne($partageId, $auteur);
            } else {
                $this->collaboration->revoquerPartageExterne($partageId, $auteur);
            }
        }
        // Un partage encore « en attente » n'a pas de lien en base : la date de révocation suffit à
        // empêcher la file de l'envoyer.
        $entree['revoque_le'] = date('Y-m-d H:i:s');
        $this->mettreAJour($id, $entree);
        $this->audit->ajouter('partage_courriel_revoque', $auteur, [
            'partage' => $partageId,
            'document' => (int) $entree['document'],
            'destinataire' => (string) $entree['destinataire'],
        ]);
    }

    /**
     * Adresses proposées par l'autocomplétion : comptes actifs (leur identifiant est une adresse),
     * adresses vérifiées des profils et destinataires déjà employés. Dédoublonné et trié.
     *
     * @return list<string>
     */
    public function adressesConnues(): array
    {
        $adresses = [];
        try {
            foreach ($this->pdo->query("SELECT identifiant FROM comptes WHERE actif = 1 ORDER BY identifiant")->fetchAll(PDO::FETCH_COLUMN) as $valeur) {
                $adresse = trim((string) $valeur);
                if (filter_var($adresse, FILTER_VALIDATE_EMAIL) !== false) {
                    $adresses[$adresse] = true;
                }
            }
        } catch (\PDOException $e) {
            error_log('[GEDv2 partage] comptes indisponibles pour l’autocomplétion : ' . $e->getMessage());
        }
        try {
            foreach ($this->pdo->query('SELECT adresse FROM jonctions_jetons WHERE adresse IS NOT NULL AND verifie_le IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $valeur) {
                $adresse = trim((string) $valeur);
                if ($adresse !== '' && filter_var($adresse, FILTER_VALIDATE_EMAIL) !== false) {
                    $adresses[$adresse] = true;
                }
            }
        } catch (\PDOException) {
            // Le secteur Jonctions n'est pas installé : l'autocomplétion reste utilisable.
        }
        foreach ($this->etat()['partages'] as $entree) {
            $adresse = trim((string) (is_array($entree) ? ($entree['destinataire'] ?? '') : ''));
            if ($adresse !== '' && filter_var($adresse, FILTER_VALIDATE_EMAIL) !== false) {
                $adresses[$adresse] = true;
            }
        }
        $liste = array_keys($adresses);
        sort($liste, SORT_NATURAL | SORT_FLAG_CASE);

        return array_slice($liste, 0, 200);
    }

    /** @return array<string, mixed>|null */
    public function trouverPublic(int $id): ?array
    {
        try {
            return $this->trouver($id);
        } catch (RuntimeException) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function documentLisible(int $document, ?int $compte): array
    {
        $infos = $this->collaboration->cheminDocument($document);
        if ($infos === null) {
            throw new RuntimeException('partage : document introuvable dans le fonds');
        }
        if ($compte !== null) {
            $droits = new DroitsDossiers($this->pdo);
            $dossier = $droits->dossierPourDocument($document);
            if ($dossier === null || !$droits->autorise($compte, $dossier, 'lire')) {
                throw new RuntimeException('partage : document non lisible par votre compte');
            }
        }

        return $infos;
    }

    /** @param list<string> $permissions */
    private function peutPartagerExterne(array $permissions): bool
    {
        return in_array('*', $permissions, true) || in_array('documents:partager-externe', $permissions, true);
    }

    /** @return list<string> */
    private function adresses(string $destinataires): array
    {
        $morceaux = preg_split('/[\s,;]+/', trim($destinataires)) ?: [];
        $vues = [];
        $propres = [];
        foreach ($morceaux as $morceau) {
            $adresse = strtolower(trim($morceau));
            if ($adresse === '' || isset($vues[$adresse])) {
                continue;
            }
            $vues[$adresse] = true;
            if (filter_var($adresse, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('partage : adresse électronique invalide — ' . $morceau);
            }
            $propres[] = $adresse;
        }

        return $propres;
    }

    private function exigerDroit(string $droit): void
    {
        if (!isset(self::DROITS[$droit])) {
            throw new RuntimeException('partage : droit inconnu (Lecture, Commentaire ou Modification)');
        }
    }

    private function expiration(string $valeur): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($valeur));
        if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== trim($valeur)
            || $date < new \DateTimeImmutable('today')) {
            throw new RuntimeException('partage : date d’expiration future obligatoire');
        }

        return $date->setTime(23, 59, 59)->format('Y-m-d H:i:s');
    }

    /** @return array{0:string, 1:?string} statut, cause */
    private function envoyerCourriel(string $adresse, string $auteur, int $document, string $titre, string $lien, string $droit, string $expireLe, string $message): array
    {
        try {
            $this->mailer->envoyerPartage($adresse, $auteur, $titre, $lien, self::DROITS[$droit] ?? $droit, $expireLe, $message);
            $this->audit->ajouter('partage_courriel_envoye', $auteur, ['destinataire' => $adresse, 'document' => $document]);

            return [self::STATUT_ENVOYE, null];
        } catch (\Throwable $e) {
            $cause = mb_substr($e->getMessage(), 0, 500);
            $this->audit->ajouter('partage_courriel_echec', $auteur, ['destinataire' => $adresse, 'document' => $document, 'cause' => $cause]);
            error_log('[GEDv2 partage] courriel non parti pour ' . $adresse . ' : ' . $cause);

            return [self::STATUT_ECHEC, $cause];
        }
    }

    private function expediteurConfigure(): string
    {
        return trim((string) $this->config->get('GED_MAIL_EXPEDITEUR', ''));
    }

    private function comptePourAdresse(string $adresse): ?int
    {
        $requete = $this->pdo->prepare('SELECT id FROM comptes WHERE actif = 1 AND LOWER(identifiant) = ? LIMIT 1');
        $requete->execute([$adresse]);
        $compte = (int) $requete->fetchColumn();
        if ($compte > 0) {
            return $compte;
        }
        try {
            $requete = $this->pdo->prepare('SELECT compte_id FROM jonctions_jetons WHERE nature = ? AND adresse = ? AND verifie_le IS NOT NULL AND compte_id IS NOT NULL LIMIT 1');
            $requete->execute(['verification_adresse', $adresse]);
            $compte = (int) $requete->fetchColumn();

            return $compte > 0 ? $compte : null;
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $entree
     * @return array<string, mixed>
     */
    private function enregistrer(array $entree): array
    {
        $entree['cree_le'] = date('Y-m-d H:i:s');
        $entree['id'] = 0;
        $identifiant = 0;
        $this->registre->modifier(self::REGISTRE, static function (array $etat) use (&$entree, &$identifiant): array {
            $partages = is_array($etat['partages'] ?? null) ? $etat['partages'] : [];
            foreach ($partages as $ligne) {
                $identifiant = max($identifiant, (int) (is_array($ligne) ? ($ligne['id'] ?? 0) : 0));
            }
            $identifiant++;
            $entree['id'] = $identifiant;
            $partages[] = $entree;
            $etat['partages'] = $partages;

            return $etat;
        }, ['partages' => []]);

        return $entree;
    }

    /** @param array<string, mixed> $entree */
    private function mettreAJour(int $id, array $entree): void
    {
        $this->registre->modifier(self::REGISTRE, static function (array $etat) use ($id, $entree): array {
            $partages = is_array($etat['partages'] ?? null) ? $etat['partages'] : [];
            foreach ($partages as $index => $ligne) {
                if (is_array($ligne) && (int) ($ligne['id'] ?? 0) === $id) {
                    $partages[$index] = $entree;
                    break;
                }
            }
            $etat['partages'] = $partages;

            return $etat;
        }, ['partages' => []]);
    }

    /** @return array<string, mixed> */
    private function trouver(int $id): array
    {
        foreach ($this->etat()['partages'] as $entree) {
            if (is_array($entree) && (int) ($entree['id'] ?? 0) === $id) {
                return $entree;
            }
        }
        throw new RuntimeException('partage : introuvable');
    }

    /** @return array{partages:list<mixed>} */
    private function etat(): array
    {
        $etat = $this->registre->lire(self::REGISTRE, ['partages' => []]);

        return ['partages' => is_array($etat['partages'] ?? null) ? array_values($etat['partages']) : []];
    }
}
