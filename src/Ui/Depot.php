<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Ingestion\Fabrique;
use Ged\Ingestion\SourceDossier;
use Ged\Ingestion\Travaux;
use Ged\Jonctions\DepotDossier;
use Ged\Jonctions\Dossiers;
use Ged\Jonctions\SourceApi;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use PDO;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\UploadedFile;
use Throwable;

/**
 * Dépôt de fichiers par l'interface, quelle que soit la destination (lot v3-depot-partout).
 *
 * Une SEULE couche d'écriture, trois destinations décidées par le contexte de l'écran :
 *   - un dossier de Documents : `Ged\Jonctions\DepotDossier` range le fichier DANS ce dossier, sans
 *     découpe ni reclassement (il y reste quand les métadonnées sont complétées) ;
 *   - la fiche d'un document : `POST /documents/{id}/versions` (route existante) archive une version ;
 *   - tout autre écran : la file d'ingestion habituelle (`Ged\Jonctions\SourceApi` + `Travaux`).
 *
 * Aucun doublon n'est écrasé en silence : l'empreinte sha256 déjà connue rend un refus NOMMÉ
 * (`statut = doublon`) que l'écran transforme en choix « Nouvelle version / Garder les deux / Ignorer ».
 * « Garder les deux » force un second document dans un dossier choisi, ou dans le rangement « À classer »
 * quand la destination est la file d'ingestion.
 */
final class Depot
{
    public function __construct(private readonly Config $config)
    {
    }

    public static function depuisRacine(?string $racine = null): self
    {
        return new self(new Config($racine ?? dirname(__DIR__, 2)));
    }

    /**
     * Cause HUMAINE d'un échec de transfert PHP. Aucun code brut (`code 4`) n'atteint l'écran : le
     * message dit ce qui s'est passé et ce que l'utilisateur peut faire.
     */
    public static function messageTransfert(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_NO_FILE => 'Aucun fichier choisi',
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Fichier trop volumineux pour le serveur',
            UPLOAD_ERR_PARTIAL => 'Transfert interrompu : recommencez l’envoi',
            UPLOAD_ERR_NO_TMP_DIR => 'Espace temporaire du serveur indisponible',
            UPLOAD_ERR_CANT_WRITE => 'Écriture du fichier impossible sur le serveur',
            UPLOAD_ERR_EXTENSION => 'Envoi arrêté par une extension du serveur',
            default => 'Transfert du fichier impossible',
        };
    }

    /**
     * Dépôt historique (écran « Déposer », photo du téléphone) : file d'ingestion seulement.
     *
     * @param list<UploadedFileInterface> $fichiers
     * @return list<array{nom:string, travail:?int, erreur:?string, doublon:?string}> `doublon` : titre de la pièce
     *         déjà classée qui a le même contenu, ou null
     */
    public function recevoir(array $fichiers, string $auteur): array
    {
        if (!class_exists(SourceApi::class)) {
            throw new \RuntimeException('chaîne d’ingestion indisponible (secteur Jonctions absent)');
        }
        $pdo = Base::pdo($this->config);
        $source = new SourceApi(Fabrique::zoneTravail($this->config) . '/api', new Travaux($pdo), $pdo);

        $resultats = [];
        foreach ($fichiers as $fichier) {
            $nom = $fichier->getClientFilename() ?? 'depot';
            try {
                if ($fichier->getError() !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException(self::messageTransfert($fichier->getError()));
                }
                if (SourceApi::extensionAutorisee($nom) === null) {
                    throw new \RuntimeException(sprintf('type refusé : « %s » (types acceptés : %s)', $nom,
                        implode(', ', SourceApi::EXTENSIONS)));
                }
                // Un fichier déjà dans la GED (même contenu) n'est jamais ajouté une seconde fois : la personne
                // en est PRÉVENUE tout de suite, au lieu d'attendre une pièce qui n'arrivera pas.
                $doublon = $this->pieceConnue($pdo, $fichier);
                $reception = $source->recevoir($fichier, $nom, ['source' => 'interface', 'auteur' => $auteur], 'web');
                $resultats[] = ['nom' => $nom, 'travail' => (int) $reception['travail'], 'erreur' => null, 'doublon' => $doublon];
            } catch (Throwable $e) {
                $resultats[] = ['nom' => $nom, 'travail' => null, 'erreur' => $e->getMessage(), 'doublon' => null];
            }
        }

        return $resultats;
    }

    /** Titre de la pièce déjà dans la GED (hors corbeille) qui a exactement le contenu du fichier reçu, ou null. */
    private function pieceConnue(PDO $pdo, UploadedFileInterface $fichier): ?string
    {
        $flux = $fichier->getStream();
        $flux->rewind();
        $contexte = hash_init('sha256');
        while (!$flux->eof()) {
            hash_update($contexte, $flux->read(1048576));
        }
        $flux->rewind();
        $requete = $pdo->prepare('SELECT titre, nom FROM documents WHERE empreinte = ? AND supprime_le IS NULL ORDER BY id LIMIT 1');
        $requete->execute([hash_final($contexte)]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);
        if (!is_array($ligne)) {
            return null;
        }

        return trim((string) ($ligne['titre'] ?? '')) !== '' ? (string) $ligne['titre'] : (string) $ligne['nom'];
    }

    /**
     * Destination proposée par l'écran courant, et si elle est autorisée pour CE compte.
     *
     * @param list<string> $permissions permissions de session
     * @return array{type:string, dossier:string, document:?array{id:int,titre:string,dossier?:string,chemin?:string,meme_dossier?:bool}, autorise:bool, libelle:string, cause:string, source_id:int}
     * @throws ErreurDepot
     */
    public function contexte(?int $compte, array $permissions, string $dossier, int $document, ?int $sourceId = null): array
    {
        $dossier = self::normaliserDossier($dossier);
        $peutDeposer = self::permission($permissions, 'documents:deposer');
        $peutModifier = self::permission($permissions, 'documents:modifier');
        $administrateur = self::permission($permissions, '*');
        $gestionSources = new \Ged\Sources\Sources($this->config, Base::pdo($this->config));

        if ($document > 0) {
            $fiche = (new DepotFichiers($this->config))->fiche($document);
            if ($fiche === null || $fiche['supprime_le'] !== null) {
                throw new ErreurDepot(404, sprintf('document %d introuvable ou à la corbeille', $document));
            }
            $sourceDocument = (int) ($fiche['source_id'] ?? 1);
            try {
                $source = $gestionSources->exigerAcces($sourceDocument, $compte, $administrateur, 'dépôt version',
                    $compte !== null ? 'compte:' . $compte : '');
            } catch (\Ged\Sources\ErreurSource $e) {
                throw new ErreurDepot($e->statut, $e->cause);
            }
            $titre = (string) ($fiche['titre'] ?? $fiche['nom'] ?? 'document');
            $cause = '';
            $autorise = $peutModifier;
            if (!$autorise) {
                $cause = 'permission « documents:modifier » absente';
            } elseif (!$source['disponible']) {
                $autorise = false;
                $cause = 'source « ' . $source['nom'] . ' » indisponible : le montage est absent';
            } elseif ($source['lecture_seule']) {
                $autorise = false;
                $cause = 'source « ' . $source['nom'] . ' » en lecture seule : dépôt de version désactivé';
            }

            return [
                'type' => 'version',
                'dossier' => '',
                'document' => ['id' => $document, 'titre' => $titre],
                'autorise' => $autorise,
                'libelle' => sprintf('Déposer comme nouvelle version de « %s »', $titre),
                'cause' => $cause,
                'source_id' => $sourceDocument,
            ];
        }

        if ($dossier !== '') {
            $sourceId = $sourceId !== null && $sourceId > 0 ? $sourceId : 1;
            try {
                $source = $gestionSources->exigerAcces($sourceId, $compte, $administrateur, 'dépôt',
                    $compte !== null ? 'compte:' . $compte : '');
            } catch (\Ged\Sources\ErreurSource $e) {
                throw new ErreurDepot($e->statut, $e->cause);
            }
            $cause = '';
            $autorise = $peutDeposer;
            if (!$autorise) {
                $cause = 'permission « documents:deposer » absente';
            } elseif (!$source['disponible']) {
                $autorise = false;
                $cause = 'source « ' . $source['nom'] . ' » indisponible : le montage est absent';
            } elseif ($source['lecture_seule']) {
                $autorise = false;
                $cause = 'source « ' . $source['nom'] . ' » en lecture seule : dépôt désactivé';
            } elseif (!is_dir((new DepotFichiers($this->config, null, $sourceId))->cheminAbsolu($dossier))) {
                $autorise = false;
                $cause = sprintf('dossier « %s » introuvable', $dossier);
            } elseif (!$administrateur && !$this->ecritureDossierAutorisee($compte, $dossier)) {
                $autorise = false;
                $cause = sprintf('droit d’écriture insuffisant sur le dossier « %s »', $dossier);
            }

            return [
                'type' => 'dossier',
                'dossier' => $dossier,
                'document' => null,
                'autorise' => $autorise,
                'libelle' => sprintf('Déposer dans « %s »', $dossier),
                'cause' => $cause,
                'source_id' => $sourceId,
            ];
        }

        return [
            'type' => 'ingestion',
            'dossier' => '',
            'document' => null,
            'autorise' => $peutDeposer,
            'libelle' => 'Ajouter à la file « À classer »',
            'cause' => $peutDeposer ? '' : 'permission « documents:deposer » absente',
            'source_id' => 1,
        ];
    }

    /**
     * Empreinte déjà connue ? Rend le document (ou le travail en cours) qui la porte, sans rien écrire.
     *
     * @return array{empreinte:string, doublon:bool, document:?array{id:int,titre:string,dossier?:string,chemin?:string,meme_dossier?:bool}, travail:?int, nom:string}
     */
    public function verifier(string $empreinte, ?int $sourceId = null): array
    {
        $empreinte = strtolower(preg_replace('/[^0-9a-f]/i', '', $empreinte) ?? '');
        if (strlen($empreinte) !== 64) {
            throw new ErreurDepot(400, 'empreinte sha256 invalide (64 caractères hexadécimaux attendus)');
        }
        $pdo = Base::pdo($this->config);
        [$document, $nom] = $this->documentParEmpreinte($pdo, $empreinte, $sourceId);
        $travail = $this->travailParEmpreinte($pdo, $empreinte);
        if ($document === null && $travail !== null && $travail['document'] !== null) {
            $document = $travail['document'];
        }
        if ($nom === '' && $travail !== null) {
            $nom = $travail['nom'];
        }

        return [
            'empreinte' => $empreinte,
            'doublon' => $document !== null || $travail !== null,
            'document' => $document,
            'travail' => $travail['id'] ?? null,
            'nom' => $nom,
        ];
    }

    /**
     * Reçoit des fichiers pour l'écran courant. Un fichier en échec n'empêche pas les autres d'entrer ;
     * chaque résultat est nommé et rattaché à son document (ou à son travail d'ingestion).
     *
     * @param list<UploadedFileInterface> $fichiers
     * @param list<string> $permissions
     * @param list<string> $chemins chemins d'origine (webkitdirectory), alignés sur `$fichiers`
     * @return list<array{nom:string, statut:string, empreinte:?string, travail:?int,
     *                    document:?array{id:int,titre:string,dossier?:string,chemin?:string,meme_dossier?:bool}, erreur:?string, dossier:string}>
     * @throws ErreurDepot
     */
    public function recevoirGlobal(
        array $fichiers,
        string $auteur,
        ?int $compte,
        array $permissions,
        string $destination,
        string $dossier,
        string $doublon,
        array $chemins = [],
        ?int $importId = null,
        ?int $sourceId = null,
    ): array {
        $destination = $destination === '' ? 'ingestion' : $destination;
        if (!in_array($destination, ['ingestion', 'dossier'], true)) {
            throw new ErreurDepot(400, sprintf('destination inconnue : « %s » (ingestion | dossier)', $destination));
        }
        if (!in_array($doublon, ['refuser', 'garder'], true)) {
            throw new ErreurDepot(400, sprintf('choix de doublon inconnu : « %s » (refuser | garder)', $doublon));
        }
        $dossier = self::normaliserDossier($dossier);
        $sourceId = $destination === 'dossier' && $sourceId !== null && $sourceId > 0 ? $sourceId : 1;
        // Le contexte est revalidé ICI : un client ne décide jamais seul d'une destination autorisée.
        $contexte = $this->contexte(
            $compte, $permissions, $destination === 'dossier' ? $dossier : '', 0,
            $destination === 'dossier' ? $sourceId : null,
        );
        if (!$contexte['autorise']) {
            throw new ErreurDepot(403, $contexte['cause'] !== '' ? $contexte['cause'] : 'dépôt non autorisé ici');
        }
        if (!class_exists(SourceApi::class) || !class_exists(DepotDossier::class)) {
            throw new ErreurDepot(503, 'chaîne d’ingestion indisponible (secteur Jonctions absent)');
        }

        $pdo = Base::pdo($this->config);
        $fonds = new DepotFichiers($this->config, null, $sourceId);
        $depotDossier = new DepotDossier($fonds, Fabrique::zoneTravail($this->config) . '/api', $pdo, $sourceId);
        $source = new SourceApi(Fabrique::zoneTravail($this->config) . '/api', new Travaux($pdo), $pdo);

        $resultats = [];
        foreach ($fichiers as $index => $fichier) {
            // Le navigateur ne transmet pas toujours le chemin relatif d'un envoi de dossier dans le
            // nom multipart : le client l'ajoute donc dans un champ parallèle `chemins[]`.
            $nomComplet = trim((string) ($chemins[$index] ?? '')) !== ''
                ? (string) $chemins[$index]
                : ($fichier->getClientFilename() ?? 'depot');
            $temporaire = null;
            try {
                if ($fichier->getError() !== UPLOAD_ERR_OK) {
                    throw new \RuntimeException(self::messageTransfert($fichier->getError()));
                }
                [$sousChemin, $nom] = self::separerChemin($nomComplet);
                if (SourceApi::extensionAutorisee($nom) === null) {
                    throw new \RuntimeException(sprintf('type refusé : « %s » (types acceptés : %s)', $nom,
                        implode(', ', SourceApi::EXTENSIONS)));
                }
                $temporaire = tempnam(sys_get_temp_dir(), 'gedv2-depot-');
                if ($temporaire === false) {
                    throw new \RuntimeException('espace temporaire du serveur indisponible');
                }
                $fichier->moveTo($temporaire);
                $empreinte = hash_file('sha256', $temporaire);
                if ($empreinte === false) {
                    throw new \RuntimeException('empreinte du fichier illisible');
                }

                $connu = $this->verifier((string) $empreinte, $destination === 'dossier' ? $sourceId : null);
                // 11.12 : un original que CE compte ne peut pas lire n'est jamais révélé (ni titre, ni dossier,
                // ni existence) : le dépôt suit son cours comme un fichier nouveau pour lui.
                $masque = $connu['document'] !== null && !self::permission($permissions, '*')
                    && !$this->lectureCheminAutorisee($compte, (string) ($connu['document']['chemin'] ?? ''));
                if ($masque) {
                    $connu = ['doublon' => false, 'document' => null, 'travail' => null] + $connu;
                }
                // Où est l'original ? Dans CE dossier, ou ailleurs (dit en clair à l'écran).
                if ($connu['document'] !== null) {
                    $connu['document']['meme_dossier'] = $destination === 'dossier'
                        && self::normaliserDossier((string) ($connu['document']['dossier'] ?? '')) === $dossier;
                    unset($connu['document']['chemin']);
                }
                if ($connu['doublon'] && $doublon !== 'garder') {
                    // Le fichier est GARDÉ pour que le bilan puisse proposer « Importer quand même ».
                    // Aucune donnée utilisateur n'est supprimée ; le temporaire disparaît à la fin.
                    $tenu = null;
                    if ($importId !== null && $importId > 0) {
                        $tenu = $this->garderDoublon($temporaire, $nomComplet, $importId);
                    }
                    $resultats[] = [
                        'nom' => $nomComplet, 'statut' => 'doublon', 'empreinte' => (string) $empreinte,
                        'travail' => $connu['travail'], 'document' => $connu['document'],
                        'erreur' => null, 'dossier' => $dossier, 'tenu' => $tenu,
                    ];
                    continue;
                }

                // Même NOM, contenu DIFFÉRENT, dans le dossier visé : c'est l'Excel retravaillé et
                // redéposé (cas Waelti). On ne crée pas un second document en suffixant le nom :
                // l'écran demande « Nouvelle version / Garder les deux / Annuler ». Aucune écriture ici.
                if ($destination === 'dossier' && $doublon !== 'garder') {
                    $cible = self::sousDossier($dossier, $sousChemin);
                    $homonyme = $this->documentHomonyme($pdo, $cible, $nom, $sourceId);
                    $visible = $homonyme !== null && ($compte === null || $compte < 1
                        || self::permission($permissions, '*')
                        || $this->lectureCheminAutorisee($compte, (string) $homonyme['chemin']));
                    if ($visible) {
                        // Le chemin interne ne sort jamais vers l'écran.
                        $public = $homonyme;
                        unset($public['chemin']);
                        $resultats[] = [
                            'nom' => $nomComplet, 'statut' => 'homonyme', 'empreinte' => (string) $empreinte,
                            'travail' => null, 'document' => $public,
                            'erreur' => null, 'dossier' => $cible,
                        ];
                        continue;
                    }
                }

                // Original masqué : le dépôt est FORCÉ comme un fichier nouveau (second document), sinon la
                // couche de rangement retrouverait l'original par son empreinte et le renverrait.
                if ($destination === 'dossier' || $connu['doublon'] || $masque) {
                    $cible = $destination === 'dossier' ? self::sousDossier($dossier, $sousChemin) : '';
                    $document = $depotDossier->deposer(
                        new UploadedFile($temporaire, $nom, null, (int) filesize($temporaire)),
                        $nom,
                        ['source' => 'interface', 'auteur' => $auteur, 'depot_interface' => $destination],
                        $cible,
                        'POST /deposer',
                        $connu['doublon'] || $masque,
                    );
                    $resultats[] = [
                        'nom' => $nomComplet, 'statut' => 'recu', 'empreinte' => (string) $empreinte,
                        'travail' => null, 'document' => ['id' => $document['document'], 'titre' => self::titre($fonds, $document['document'])],
                        'erreur' => null, 'dossier' => $cible !== '' ? $cible : self::dossierDe($fonds, $document['document']),
                    ];
                    continue;
                }

                $reception = $source->recevoir(
                    new UploadedFile($temporaire, $nom, null, (int) filesize($temporaire)),
                    $nom,
                    ['source' => 'interface', 'auteur' => $auteur]
                        + ($sousChemin !== '' ? ['arborescence' => $sousChemin] : [])
                        + ($importId !== null && $importId > 0 ? ['import' => $importId] : []),
                    'web',
                );
                $resultats[] = [
                    'nom' => $nomComplet, 'statut' => 'recu', 'empreinte' => (string) $empreinte,
                    'travail' => (int) $reception['travail'], 'document' => null, 'erreur' => null, 'dossier' => '',
                ];
            } catch (Throwable $e) {
                $resultats[] = [
                    'nom' => $nomComplet, 'statut' => 'erreur', 'empreinte' => null, 'travail' => null,
                    'document' => null, 'erreur' => $e->getMessage(), 'dossier' => $dossier,
                ];
            } finally {
                if (is_string($temporaire) && is_file($temporaire)) {
                    @unlink($temporaire);
                }
            }
        }

        return $resultats;
    }

    /**
     * Garde une copie du doublon dans le dossier de l'import (le fichier temporaire disparaît à la
     * fin de la requête). Le bilan peut alors proposer « Importer quand même » sans rien réclamer à
     * l'utilisateur. Un échec est tracé, jamais muet ; la ligne reste un doublon consultable.
     */
    private function garderDoublon(string $temporaire, string $nom, int $importId): ?string
    {
        try {
            $dossier = Fabrique::zoneTravail($this->config) . '/imports/' . max(1, $importId);
            if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
                throw new \RuntimeException('dossier des doublons inutilisable : ' . $dossier);
            }
            $nomPropre = basename(str_replace('\\', '/', $nom));
            $nomPropre = preg_replace('/[^A-Za-z0-9._-]+/u', '_', $nomPropre) ?: 'fichier';
            $cible = $dossier . '/' . substr(hash_file('sha256', $temporaire) ?: bin2hex(random_bytes(8)), 0, 12) . '-' . $nomPropre;
            if (!copy($temporaire, $cible)) {
                throw new \RuntimeException('copie du doublon impossible : ' . $cible);
            }

            return $cible;
        } catch (Throwable $e) {
            error_log('[GEDv2 import] doublon non gardé : ' . $e->getMessage());

            return null;
        }
    }

    /** @param list<string> $permissions */
    private static function permission(array $permissions, string $permission): bool
    {
        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }

    private function lectureCheminAutorisee(?int $compte, string $chemin): bool
    {
        if ($compte === null || $compte < 1 || $chemin === '') {
            return false;
        }
        try {
            $pdo = Base::pdo($this->config);

            return (new Dossiers($pdo, new DroitsDossiers($pdo)))->lectureAutorisee($compte, $chemin);
        } catch (Throwable $e) {
            error_log('[GEDv2 depot] droits de lecture de « ' . $chemin . ' » indisponibles : ' . $e->getMessage());

            return false;   // refus par défaut : l'original n'est pas révélé
        }
    }

    private function ecritureDossierAutorisee(?int $compte, string $dossier): bool
    {
        if ($compte === null || $compte < 1) {
            return false;
        }
        try {
            $pdo = Base::pdo($this->config);

            return (new Dossiers($pdo, new DroitsDossiers($pdo)))->ecritureAutorisee($compte, $dossier);
        } catch (Throwable $e) {
            // ACL illisible : refus par défaut (jamais un passage silencieux), cause journalisée.
            error_log('[GEDv2 depot] droits du dossier « ' . $dossier . ' » indisponibles : ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Document DÉJÀ rangé sous ce nom exact dans ce dossier. C'est l'homonyme (même nom, autre
     * contenu) que le dépôt doit annoncer au lieu de suffixer silencieusement en second document.
     *
     * @return array{id:int,titre:string,dossier:string,chemin:string}|null
     */
    private function documentHomonyme(PDO $pdo, string $dossier, string $nom, ?int $sourceId = null): ?array
    {
        $nomRange = Fichiers::nomRangé(pathinfo($nom, PATHINFO_FILENAME), (string) pathinfo($nom, PATHINFO_EXTENSION));
        $cheminRelatif = ($dossier === '' ? '' : $dossier . '/') . $nomRange;
        $sourceId = $sourceId !== null && $sourceId > 0 ? $sourceId : 1;
        try {
            $requete = $pdo->prepare('SELECT id, titre, nom, chemin_relatif FROM documents'
                . ' WHERE chemin_relatif = ? AND source_id = ? AND supprime_le IS NULL ORDER BY id DESC LIMIT 1');
            $requete->execute([$cheminRelatif, $sourceId]);
            $ligne = $requete->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return null;   // index absent : le dossier fait foi, le dépôt continue
        }
        if (!is_array($ligne)) {
            return null;
        }
        $chemin = trim(str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? '')), '/');
        if ($chemin === '' || !is_file((new DepotFichiers($this->config, null, $sourceId))->cheminAbsolu($chemin))) {
            return null;
        }
        $titre = trim((string) ($ligne['titre'] ?? '')) ?: (string) ($ligne['nom'] ?? '');
        $dossierLigne = str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '';

        return ['id' => (int) $ligne['id'], 'titre' => $titre, 'dossier' => $dossierLigne, 'chemin' => $chemin];
    }

    /** @return array{0:?array{id:int,titre:string}, 1:string} */
    private function documentParEmpreinte(PDO $pdo, string $empreinte, ?int $sourceId = null): array
    {
        $sourceId = $sourceId !== null && $sourceId > 0 ? $sourceId : null;
        try {
            if ($sourceId !== null) {
                $requete = $pdo->prepare('SELECT id, titre, nom, chemin_relatif FROM documents'
                    . ' WHERE empreinte = ? AND supprime_le IS NULL AND source_id = ? ORDER BY id DESC LIMIT 1');
                $requete->execute([$empreinte, $sourceId]);
            } else {
                $requete = $pdo->prepare('SELECT id, titre, nom, chemin_relatif FROM documents'
                    . ' WHERE empreinte = ? AND supprime_le IS NULL ORDER BY id DESC LIMIT 1');
                $requete->execute([$empreinte]);
            }
            $ligne = $requete->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [null, ''];   // index absent : le dossier fait foi
        }
        if (!is_array($ligne)) {
            return [null, ''];
        }
        $titre = trim((string) ($ligne['titre'] ?? '')) ?: (string) ($ligne['nom'] ?? '');

        $chemin = trim(str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? '')), '/');
        $dossier = str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '';

        return [['id' => (int) $ligne['id'], 'titre' => $titre, 'dossier' => $dossier, 'chemin' => $chemin], $titre];
    }

    /** @return array{id:int, nom:string, document:?array{id:int,titre:string}}|null */
    private function travailParEmpreinte(PDO $pdo, string $empreinte): ?array
    {
        try {
            $requete = $pdo->prepare('SELECT id, nom_origine, document_id FROM ingestion_travaux WHERE empreinte = ? AND parent_id = 0 ORDER BY id DESC LIMIT 1');
            $requete->execute([$empreinte]);
            $ligne = $requete->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return null;   // table absente : aucun travail connu
        }
        if (!is_array($ligne)) {
            return null;
        }
        $document = null;
        if ((int) ($ligne['document_id'] ?? 0) > 0) {
            $document = ['id' => (int) $ligne['document_id'], 'titre' => self::titre(new DepotFichiers($this->config), (int) $ligne['document_id'])];
        }

        return ['id' => (int) $ligne['id'], 'nom' => (string) ($ligne['nom_origine'] ?? ''), 'document' => $document];
    }

    private static function titre(DepotFichiers $fonds, int $document): string
    {
        $fiche = $fonds->fiche($document);

        return $fiche === null ? '' : (string) ($fiche['titre'] ?? $fiche['nom'] ?? '');
    }

    private static function dossierDe(DepotFichiers $fonds, int $document): string
    {
        $fiche = $fonds->fiche($document);
        if ($fiche === null) {
            return '';
        }
        $chemin = str_replace('\\', '/', (string) ($fiche['chemin_relatif'] ?? ''));

        return str_contains($chemin, '/') ? dirname($chemin) : '';
    }

    /** Chemin relatif d'un dossier, séparateurs uniques, sans sortie de racine. */
    private static function normaliserDossier(string $dossier): string
    {
        $dossier = trim(str_replace('\\', '/', $dossier), '/');
        if ($dossier === '' || $dossier === '.') {
            return '';
        }
        foreach (explode('/', $dossier) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
                throw new ErreurDepot(400, sprintf('dossier invalide : « %s »', $dossier));
            }
        }

        return $dossier;
    }

    /**
     * Sépare le chemin fourni par un envoi de dossier (webkitdirectory) du nom du fichier.
     *
     * @return array{0:string, 1:string} sous-chemin et nom du fichier
     */
    private static function separerChemin(string $nom): array
    {
        $nom = str_replace('\\', '/', $nom);
        $segments = array_values(array_filter(explode('/', $nom), static fn (string $s): bool => $s !== '' && $s !== '.'));
        foreach ($segments as $segment) {
            if ($segment === '..' || str_starts_with($segment, '.')) {
                throw new \RuntimeException(sprintf('chemin d’envoi invalide : « %s »', $nom));
            }
        }
        $fichier = $segments === [] ? 'depot' : (string) array_pop($segments);

        return [implode('/', $segments), $fichier];
    }

    /** Dossier de destination d'une pièce, arborescence conservée sous le dossier choisi. */
    private static function sousDossier(string $dossier, string $sousChemin): string
    {
        if ($sousChemin === '') {
            return $dossier;
        }
        $segments = array_map(static fn (string $s): string => SourceDossier::nomSur($s), explode('/', $sousChemin));

        return ($dossier === '' ? '' : $dossier . '/') . implode('/', $segments);
    }
}
