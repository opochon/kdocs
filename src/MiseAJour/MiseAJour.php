<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Config;
use Ged\Ingestion\Fabrique as FabriqueIngestion;
use Ged\Sauvegarde\Reglages as ReglagesSauvegarde;

/**
 * Cœur du canal de mise à jour d'une instance K-GED.
 *
 * `verifier` interroge le catalogue ; `telecharger` récupère et vérifie l'archive (SHA-256 +
 * signature Ed25519) ; `appliquer` réalise la bascule avec sauvegarde vérifiée de la base,
 * contrôles `/sante` et parcours minimal, et retour automatique en cas d'échec ; `revenir` refait
 * le retour à la demande ; `auto` applique la nuit dans la fenêtre réglée, jamais pendant une
 * sauvegarde ou une indexation en cours.
 */
final class MiseAJour
{
    public const ACTION_VERIFIER = 'verifier';
    public const ACTION_TELECHARGER = 'telecharger';
    public const ACTION_APPLIQUER = 'appliquer';
    public const ACTION_REVENIR = 'revenir';
    public const ACTION_AUTO = 'auto';

    /** Résultats explicites consignés dans `derniere.json`. */
    public const RESULTAT_REUSSIE = 'reussie';
    public const RESULTAT_RETOUR_ARRIERE = 'retour_arriere';
    public const RESULTAT_REFUSEE = 'refusee';

    private readonly Reglages $reglages;
    private readonly Installation $installation;
    private readonly ControleHttp $controle;
    private readonly ClientCatalogue $client;

    public function __construct(
        private readonly Config $config,
        ?Reglages $reglages = null,
        ?Installation $installation = null,
        ?ControleHttp $controle = null,
        ?ClientCatalogue $client = null,
    ) {
        $this->reglages = $reglages ?? new Reglages($config);
        $this->installation = $installation ?? new Installation($config, $this->reglages);
        $this->controle = $controle ?? new ControleHttp($config, $this->reglages);
        $this->client = $client ?? new ClientCatalogue($this->reglages);
    }

    public function reglages(): Reglages
    {
        return $this->reglages;
    }

    public function installation(): Installation
    {
        return $this->installation;
    }

    /**
     * Interroge le catalogue et met à jour l'état local lu par l'administration.
     *
     * @return array<string, mixed>
     */
    public function verifier(): array
    {
        $courante = $this->installation->versionCourante();
        $etatAvant = $this->reglages->lireEtat();
        try {
            $reglages = $this->reglages->lire();
            $this->exigerCanal($reglages);
            $catalogue = $this->client->catalogue(
                $reglages['catalogue_url'],
                $reglages['instance_id'],
                $courante,
                null,
            );
            $disponible = $catalogue->plusRecente($courante);
            $etat = array_merge($etatAvant, [
                'verifie_le' => $this->horodatage(),
                'version_courante' => $courante,
                'version_disponible' => null,
                'notes' => '',
                'migrations' => [],
                'version_minimale' => null,
                'archive' => null,
                'empreinte' => null,
                'signature' => null,
                'erreur' => null,
            ]);
            if ($disponible === null) {
                $this->reglages->ecrireEtat($etat);
                $this->reglages->journaliser([
                    'action' => self::ACTION_VERIFIER,
                    'resultat' => 'a_jour',
                    'version_courante' => $courante,
                ]);

                return $etat;
            }
            if (version_compare($courante, $disponible['version_minimale'], '<')) {
                $etat['erreur'] = 'version minimale de départ non satisfaite : la version '
                    . $disponible['version'] . ' exige au moins ' . $disponible['version_minimale']
                    . ' (instance en ' . $courante . ')';
                $this->reglages->ecrireEtat($etat);
                $this->reglages->journaliser([
                    'action' => self::ACTION_VERIFIER,
                    'resultat' => 'refus',
                    'version_courante' => $courante,
                    'version_cible' => $disponible['version'],
                    'cause' => $etat['erreur'],
                ]);
                throw ErreurMiseAJour::refus('version minimale', (string) $etat['erreur']);
            }
            $etat = array_merge($etat, [
                'version_disponible' => $disponible['version'],
                'notes' => $disponible['notes'],
                'migrations' => $disponible['migrations'],
                'version_minimale' => $disponible['version_minimale'],
                'archive' => $disponible['archive'],
                'empreinte' => $disponible['empreinte'],
                'signature' => $disponible['signature'],
            ]);
            $this->reglages->ecrireEtat($etat);
            $this->reglages->journaliser([
                'action' => self::ACTION_VERIFIER,
                'resultat' => 'disponible',
                'version_courante' => $courante,
                'version_cible' => $disponible['version'],
            ]);

            return $etat;
        } catch (ErreurMiseAJour $e) {
            if ($e->etape !== 'version minimale') {
                $this->reglages->ecrireEtat(array_merge($etatAvant, [
                    'verifie_le' => $this->horodatage(),
                    'version_courante' => $courante,
                    'erreur' => $e->getMessage(),
                ]));
                $this->reglages->journaliser([
                    'action' => self::ACTION_VERIFIER,
                    'resultat' => 'echec',
                    'version_courante' => $courante,
                    'cause' => $e->getMessage(),
                ]);
            }
            throw $e;
        }
    }

    /**
     * Télécharge l'archive d'une version, vérifie empreinte et signature avant de la déposer.
     *
     * @param array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}|null $entree
     * @return array{version:string,archive:string,empreinte:string,deja_presente:bool}
     */
    public function telecharger(?string $version = null, ?array $entree = null): array
    {
        $courante = $this->installation->versionCourante();
        $reglages = $this->reglages->lire();
        $this->exigerCanal($reglages);
        if ($entree === null) {
            $catalogue = $this->client->catalogue(
                $reglages['catalogue_url'],
                $reglages['instance_id'],
                $courante,
                $version,
            );
            if ($version !== null && $version !== '') {
                $entree = $catalogue->version($version);
                if ($entree === null) {
                    throw ErreurMiseAJour::refus('telechargement', 'version inconnue du catalogue : ' . $version);
                }
            } else {
                $entree = $catalogue->plusRecente($courante);
            }
            if ($entree === null) {
                throw ErreurMiseAJour::refus('telechargement', 'aucune version plus récente n’est publiée');
            }
        }
        if (version_compare($entree['version'], $courante, '<=')) {
            throw ErreurMiseAJour::refus(
                'telechargement',
                'la version ' . $entree['version'] . ' n’est pas postérieure à la version installée ' . $courante,
            );
        }
        if (version_compare($courante, $entree['version_minimale'], '<')) {
            throw ErreurMiseAJour::refus(
                'version minimale',
                'version minimale de départ non satisfaite : la version ' . $entree['version']
                . ' exige au moins ' . $entree['version_minimale'] . ' (instance en ' . $courante . ')',
            );
        }
        $resultat = $this->telechargerEntree($entree, $courante, $reglages);

        return [
            'version' => $entree['version'],
            'archive' => $resultat['archive'],
            'empreinte' => $entree['empreinte'],
            'deja_presente' => $resultat['deja_presente'],
        ];
    }

    /**
     * Applique une version : sauvegarde vérifiée, installation côte à côte, bascule, migration,
     * contrôles ; tout échec après le début du geste déclenche le retour automatique.
     *
     * @param array{version?:string,espace_libre_simule?:int,maintenant?:string} $options
     * @return array<string, mixed>
     */
    public function appliquer(array $options = []): array
    {
        $versionDemandee = isset($options['version']) && $options['version'] !== '' ? $options['version'] : '';
        try {
            $verrou = $this->reglages->verrouiller(false);
        } catch (\Throwable $e) {
            $this->enregistrerResultat(self::RESULTAT_REFUSEE, [
                'version_nouvelle' => $versionDemandee,
                'date' => $this->horodatage(),
                'cause' => $e->getMessage(),
            ]);
            throw $e;
        }
        if ($verrou === false) {
            $refus = ErreurMiseAJour::refus('verrou', 'une autre mise à jour est déjà en cours');
            $this->enregistrerResultat(self::RESULTAT_REFUSEE, [
                'version_nouvelle' => $versionDemandee,
                'date' => $this->horodatage(),
                'cause' => $refus->getMessage(),
            ]);
            throw $refus;
        }
        try {
            return $this->appliquerVerrouille($options);
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }

    /**
     * Retour à la version précédente à la demande (mêmes étapes, même journal).
     *
     * @return array<string, mixed>
     */
    public function revenir(): array
    {
        $verrou = $this->reglages->verrouiller(false);
        if ($verrou === false) {
            throw ErreurMiseAJour::refus('verrou', 'une autre mise à jour est déjà en cours');
        }
        try {
            $occupation = $this->occupation();
            if ($occupation !== null) {
                throw ErreurMiseAJour::refus('occupation', $occupation . ' — retour arrière refusé');
            }
            $derniere = $this->lireDerniere();
            if ($derniere === null) {
                throw ErreurMiseAJour::refus('revenir', 'aucune mise à jour enregistrée : rien à annuler');
            }
            if (is_string($derniere['revenue_le'] ?? null) && $derniere['revenue_le'] !== '') {
                throw ErreurMiseAJour::refus('revenir', 'le retour arrière a déjà été effectué le ' . $derniere['revenue_le']);
            }
            // Un refus ou un retour automatique ne pointe pas la version à quitter : on reprend la
            // dernière mise à jour réussie conservée à côté, sans perdre le droit de revenir.
            $resultatDerniere = $derniere['resultat'] ?? self::RESULTAT_REUSSIE;
            if ($resultatDerniere !== self::RESULTAT_REUSSIE) {
                $snapshot = $derniere['derniere_reussie'] ?? null;
                if (!is_array($snapshot)) {
                    throw ErreurMiseAJour::refus(
                        'revenir',
                        'la dernière mise à jour n’a pas abouti (résultat : ' . (string) $resultatDerniere . ') : rien à annuler',
                    );
                }
                if (is_string($snapshot['revenue_le'] ?? null) && $snapshot['revenue_le'] !== '') {
                    throw ErreurMiseAJour::refus('revenir', 'le retour arrière a déjà été effectué le ' . $snapshot['revenue_le']);
                }
                $derniere = $snapshot;
            }
            $versionPrecedente = (string) ($derniere['version_precedente'] ?? '');
            $versionNouvelle = (string) ($derniere['version_nouvelle'] ?? '');
            $dossierPrecedent = (string) ($derniere['dossier_precedent'] ?? $this->installation->dossierVersion($versionPrecedente));
            $dossierNouvelle = (string) ($derniere['dossier_nouvelle'] ?? $this->installation->dossierVersion($versionNouvelle));
            $dump = (string) ($derniere['dump'] ?? '');
            if ($versionPrecedente === '' || !is_dir($dossierPrecedent)) {
                throw ErreurMiseAJour::refus('revenir', 'version précédente absente : ' . $dossierPrecedent);
            }
            if ($dump === '' || !is_file($dump)) {
                throw ErreurMiseAJour::refus('revenir', 'dump de la version précédente absent : ' . $dump);
            }
            $this->installation->verifierDump($dump);
            $courante = $this->installation->versionCourante();
            $base = (string) $this->config->get('DB_NAME', 'gedv2');
            $timestamp = gmdate('Ymd-His');
            $sauvegardes = $this->reglages->dossier() . '/sauvegardes';
            $dumpSecurite = $sauvegardes . '/' . $base . '-' . $courante . '-avant-retour-' . $timestamp . '.sql';
            $maintenancePrealable = $this->installation->maintenanceActive();
            $this->majEtat([
                'en_cours' => true,
                'etape' => 'retour arrière demandé',
                'version_courante' => $courante,
            ]);
            $this->installation->activerMaintenance('Retour arrière vers la version ' . $versionPrecedente . ' en cours.');
            $this->installation->suspendreTaches();
            try {
                $this->installation->sauvegarderBase($dumpSecurite);
                $this->installation->restaurerBase($dump);
                $this->installation->basculerLien($dossierPrecedent);
                $this->installation->redemarrerServices();
                $sante = $this->controle->verifierSante($versionPrecedente);
                if (!$sante['ok']) {
                    throw new ErreurMiseAJour('contrôle /sante en échec après retour : ' . (string) $sante['cause'], 'revenir');
                }
                if ($maintenancePrealable === false) {
                    $this->installation->desactiverMaintenance();
                }
                $this->installation->reprendreTaches();
                $derniere['revenue_le'] = $this->horodatage();
                $derniere['version_courante'] = $versionPrecedente;
                $derniere['resultat'] = self::RESULTAT_RETOUR_ARRIERE;
                $derniere['date'] = $this->horodatage();
                unset($derniere['derniere_reussie']);
                $this->ecrireDerniere($derniere);
                $this->majEtat([
                    'en_cours' => false,
                    'etape' => null,
                    'version_courante' => $versionPrecedente,
                    'version_disponible' => $versionNouvelle,
                    'derniere_maj' => [
                        'version' => $versionPrecedente,
                        'date' => $this->horodatage(),
                        'resultat' => 'retour',
                        'cause' => null,
                    ],
                    'erreur' => null,
                ]);
                $this->reglages->journaliser([
                    'action' => self::ACTION_REVENIR,
                    'resultat' => 'reussi',
                    'version_courante' => $versionPrecedente,
                    'version_cible' => $courante,
                ]);

                return [
                    'etat' => 'retour',
                    'version' => $versionPrecedente,
                    'version_quittee' => $courante,
                    'dump_securite' => $dumpSecurite,
                ];
            } catch (\Throwable $e) {
                // Le retour demandé a échoué : on remet la version quittée et sa base de sécurité.
                $rescue = [];
                try {
                    if (is_file($dumpSecurite)) {
                        $this->installation->restaurerBase($dumpSecurite);
                    }
                    if (is_dir($dossierNouvelle)) {
                        $this->installation->basculerLien($dossierNouvelle);
                        $this->installation->redemarrerServices();
                    }
                    if ($maintenancePrealable === false) {
                        $this->installation->desactiverMaintenance();
                    }
                    $this->installation->reprendreTaches();
                } catch (\Throwable $rescueE) {
                    $rescue[] = $rescueE->getMessage();
                }
                $this->majEtat([
                    'en_cours' => false,
                    'etape' => 'retour arrière en échec',
                    'version_courante' => $courante,
                    'derniere_maj' => [
                        'version' => $versionPrecedente,
                        'date' => $this->horodatage(),
                        'resultat' => 'echec',
                        'cause' => $e->getMessage(),
                    ],
                    'erreur' => $e->getMessage(),
                ]);
                $this->reglages->journaliser([
                    'action' => self::ACTION_REVENIR,
                    'etape' => $e instanceof ErreurMiseAJour ? $e->etape : 'revenir',
                    'resultat' => 'echec',
                    'version_courante' => $courante,
                    'version_cible' => $versionPrecedente,
                    'cause' => $e->getMessage(),
                ]);
                $suffixe = $rescue === [] ? '' : ' ; remise en état incomplète : ' . implode(' ; ', $rescue);
                throw new ErreurMiseAJour('retour arrière en échec : ' . $e->getMessage() . $suffixe, 'revenir');
            }
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }

    /**
     * Mode automatique de nuit : ne fait rien hors fenêtre, pendant une sauvegarde ou une
     * indexation en cours ; applique sinon la version disponible.
     *
     * @param array{maintenant?:string,espace_libre_simule?:int} $options
     * @return array<string, mixed>
     */
    public function auto(array $options = []): array
    {
        $reglages = $this->reglages->lire();
        if ($reglages['mode'] !== Reglages::MODE_AUTO) {
            return ['etat' => 'ignore', 'cause' => 'mode avertir : aucune mise à jour automatique'];
        }
        $maintenant = $this->reglages->maintenant($options['maintenant'] ?? null);
        if (!Reglages::dansFenetre($reglages['debut'], $reglages['fin'], $maintenant)) {
            $this->reglages->journaliser([
                'action' => self::ACTION_AUTO,
                'resultat' => 'differe',
                'cause' => 'hors fenêtre horaire ' . $reglages['debut'] . '–' . $reglages['fin'],
            ]);

            return [
                'etat' => 'differe',
                'cause' => 'hors fenêtre horaire ' . $reglages['debut'] . '–' . $reglages['fin'],
                'maintenant' => $maintenant->format(DATE_ATOM),
            ];
        }
        $occupation = $this->occupation();
        if ($occupation !== null) {
            $this->reglages->journaliser([
                'action' => self::ACTION_AUTO,
                'resultat' => 'differe',
                'cause' => $occupation,
            ]);

            return ['etat' => 'differe', 'cause' => $occupation, 'maintenant' => $maintenant->format(DATE_ATOM)];
        }
        $verrou = $this->reglages->verrouiller(false);
        if ($verrou === false) {
            return ['etat' => 'differe', 'cause' => 'une autre mise à jour est déjà en cours'];
        }
        try {
            $courante = $this->installation->versionCourante();
            $etat = $this->reglages->lireEtat();
            if (($etat['version_courante'] ?? '') !== $courante || !$this->verificationRecente($etat)) {
                $etat = $this->verifier();
            }
            $cible = is_string($etat['version_disponible'] ?? null) ? $etat['version_disponible'] : '';
            if ($cible === '' || version_compare($cible, $courante, '<=')) {
                return ['etat' => 'a_jour', 'version_courante' => $courante, 'maintenant' => $maintenant->format(DATE_ATOM)];
            }
            $resultat = $this->appliquerVerrouille([
                'version' => $cible,
                'espace_libre_simule' => $options['espace_libre_simule'] ?? null,
            ]);

            return ['etat' => 'mise_a_jour', 'maintenant' => $maintenant->format(DATE_ATOM)] + $resultat;
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }

    /**
     * @param array{version?:string,espace_libre_simule?:int,maintenant?:string} $options
     * @return array<string, mixed>
     */
    private function appliquerVerrouille(array $options): array
    {
        $courante = '';
        $version = isset($options['version']) && $options['version'] !== '' ? $options['version'] : '';
        $precedent = '';
        try {
            $occupation = $this->occupation();
            if ($occupation !== null) {
                throw ErreurMiseAJour::refus('occupation', $occupation . ' — mise à jour refusée');
            }
            $reglages = $this->reglages->lire();
            $this->exigerCanal($reglages);
            $courante = $this->installation->versionCourante();
            $cibleDemandee = isset($options['version']) && $options['version'] !== '' ? $options['version'] : null;
            $catalogue = $this->client->catalogue(
                $reglages['catalogue_url'],
                $reglages['instance_id'],
                $courante,
                $cibleDemandee,
            );
            $entree = $cibleDemandee !== null ? $catalogue->version($cibleDemandee) : $catalogue->plusRecente($courante);
            if ($entree === null) {
                throw ErreurMiseAJour::refus(
                    'catalogue',
                    $cibleDemandee !== null
                        ? 'version inconnue du catalogue : ' . $cibleDemandee
                        : 'aucune version plus récente n’est publiée',
                );
            }
            $version = $entree['version'];
            if (version_compare($version, $courante, '<=')) {
                throw ErreurMiseAJour::refus('catalogue', 'la version ' . $version . ' n’est pas postérieure à ' . $courante);
            }
            if (version_compare($courante, $entree['version_minimale'], '<')) {
                throw ErreurMiseAJour::refus(
                    'version minimale',
                    'version minimale de départ non satisfaite : la version ' . $version
                    . ' exige au moins ' . $entree['version_minimale'] . ' (instance en ' . $courante . ')',
                );
            }
            // --- Préparation : téléchargement et vérification de l'archive, contrôle disque ---
            $archive = $this->telechargerEntree($entree, $courante, $reglages);
            $archivePath = $archive['archive'];
            $this->verifierArchive($entree, $archivePath);
            $tailleArchive = (int) filesize($archivePath);
            $tailleExtraite = Archive::tailleDecompressee($archivePath);
            $tailleDump = $this->installation->tailleDumpEstimee();
            $simule = $options['espace_libre_simule'] ?? null;
            $this->installation->verifierEspaceDisque(
                $tailleArchive,
                $tailleExtraite,
                $tailleDump,
                is_int($simule) ? $simule : null,
            );
            $lienCourant = $this->reglages->courant();
            $precedent = is_link($lienCourant) ? (string) readlink($lienCourant) : $this->installation->dossierVersion($courante);
            if (!is_dir($precedent)) {
                throw ErreurMiseAJour::refus('bascule', 'version courante introuvable : ' . $precedent);
            }
        } catch (\Throwable $e) {
            $this->enregistrerResultat(self::RESULTAT_REFUSEE, array_filter([
                'version_precedente' => $courante,
                'version_nouvelle' => $version,
                'dossier_precedent' => $precedent,
                'date' => $this->horodatage(),
                'cause' => $e->getMessage(),
            ], static fn (mixed $valeur): bool => $valeur !== ''));
            throw $e;
        }

        // --- À partir d'ici, toute erreur déclenche le retour automatique ---
        $base = (string) $this->config->get('DB_NAME', 'gedv2');
        $timestamp = gmdate('Ymd-His');
        $dump = $this->reglages->dossier() . '/sauvegardes/' . $base . '-' . $courante . '-avant-' . $version . '-' . $timestamp . '.sql';
        $maintenancePrealable = $this->installation->maintenanceActive();
        $etape = 'préparation';
        $dossierNouveau = '';
        $dumpCree = false;
        $lienBascule = false;
        $migrationLancee = false;
        $tachesSuspendues = false;
        $this->reglages->journaliser([
            'action' => self::ACTION_APPLIQUER,
            'etape' => 'debut',
            'resultat' => 'en_cours',
            'version_courante' => $courante,
            'version_cible' => $version,
        ]);
        try {
            $this->majEtat([
                'en_cours' => true,
                'etape' => 'maintenance',
                'version_courante' => $courante,
                'erreur' => null,
            ]);
            $this->installation->activerMaintenance('Mise à jour de K-GED vers la version ' . $version . ' en cours.');
            $etape = 'arrêt des tâches planifiées';
            $this->installation->suspendreTaches();
            $tachesSuspendues = true;

            $etape = 'sauvegarde de la base';
            $this->installation->sauvegarderBase($dump);
            $dumpCree = true;

            $etape = 'installation de la nouvelle version';
            $this->majEtat(['etape' => $etape]);
            $dossierNouveau = $this->installation->installerVersion(
                $archivePath,
                $version,
                $this->installation->fichierEnv(),
            );

            $etape = 'bascule du lien courant';
            $this->majEtat(['etape' => $etape]);
            $this->installation->basculerLien($dossierNouveau);
            $lienBascule = true;
            $this->installation->redemarrerServices();

            $etape = 'migration de la base';
            $this->majEtat(['etape' => $etape]);
            $migrationLancee = true;
            $this->installation->executerMigrations($dossierNouveau, $base);

            $etape = 'contrôle /sante';
            $this->majEtat(['etape' => $etape]);
            $sante = $this->controle->verifierSante($version);
            if (!$sante['ok']) {
                throw new ErreurMiseAJour('contrôle /sante en échec : ' . (string) $sante['cause'], 'sante');
            }

            $etape = 'parcours minimal';
            $this->majEtat(['etape' => $etape]);
            if ($maintenancePrealable === false) {
                $this->installation->desactiverMaintenance();
            }
            $parcours = $this->controle->parcoursMinimal();
            if (!$parcours['ok']) {
                throw new ErreurMiseAJour((string) $parcours['cause'], 'parcours minimal');
            }

            $derniere = [
                'resultat' => self::RESULTAT_REUSSIE,
                'version_precedente' => $courante,
                'version_nouvelle' => $version,
                'dossier_precedent' => $precedent,
                'dossier_nouvelle' => $dossierNouveau,
                'dump' => $dump,
                'date' => $this->horodatage(),
                'migrations' => $entree['migrations'],
                'cause' => null,
            ];
            $this->ecrireDerniere($derniere);
            if ($maintenancePrealable === false) {
                $this->installation->desactiverMaintenance();
            }
            $this->installation->reprendreTaches();
            $tachesSuspendues = false;
            $this->majEtat([
                'en_cours' => false,
                'etape' => null,
                'version_courante' => $version,
                'version_disponible' => null,
                'derniere_maj' => [
                    'version' => $version,
                    'date' => $this->horodatage(),
                    'resultat' => 'reussie',
                    'cause' => null,
                ],
                'erreur' => null,
            ]);
            $this->reglages->journaliser([
                'action' => self::ACTION_APPLIQUER,
                'etape' => 'termine',
                'resultat' => 'reussie',
                'version_courante' => $version,
                'version_cible' => $version,
            ]);

            return [
                'etat' => 'mise_a_jour',
                'version_precedente' => $courante,
                'version' => $version,
                'dump' => $dump,
                'redemarre' => $lienBascule,
            ];
        } catch (\Throwable $e) {
            $retour = $this->retourAutomatique(
                $precedent,
                $dump,
                $dumpCree,
                $lienBascule || $migrationLancee,
                $maintenancePrealable,
                $tachesSuspendues,
            );
            $cause = $e->getMessage();
            $etapeReelle = $e instanceof ErreurMiseAJour ? $e->etape : $etape;
            $this->majEtat([
                'en_cours' => false,
                'etape' => null,
                'version_courante' => $courante,
                'version_disponible' => $version,
                'derniere_maj' => [
                    'version' => $version,
                    'date' => $this->horodatage(),
                    'resultat' => 'echec',
                    'cause' => $cause,
                    'retour' => $retour['ok'] ? 'effectue' : 'incomplet',
                ],
                'erreur' => $cause,
            ]);
            $this->enregistrerResultat(self::RESULTAT_RETOUR_ARRIERE, [
                'version_precedente' => $courante,
                'version_nouvelle' => $version,
                'dossier_precedent' => $precedent,
                'dossier_nouvelle' => $dossierNouveau,
                'dump' => $dumpCree ? $dump : '',
                'date' => $this->horodatage(),
                'migrations' => $entree['migrations'],
                'cause' => $cause,
                'retour_arriere' => $retour['ok'] ? 'effectue' : 'incomplet',
            ]);
            $this->reglages->journaliser([
                'action' => self::ACTION_APPLIQUER,
                'etape' => $etapeReelle,
                'resultat' => 'echec',
                'version_courante' => $courante,
                'version_cible' => $version,
                'cause' => $cause,
                'retour_arriere' => $retour['ok'] ? 'effectue' : 'incomplet',
                'retour_cause' => $retour['cause'],
            ]);
            if (!$retour['ok']) {
                throw new ErreurMiseAJour(
                    'mise à jour échouée à l’étape « ' . $etapeReelle . ' » : ' . $cause
                    . ' ; retour automatique incomplet : ' . (string) $retour['cause'],
                    $etapeReelle,
                );
            }
            throw new ErreurMiseAJour(
                'mise à jour échouée à l’étape « ' . $etapeReelle . ' » : ' . $cause
                . ' — retour automatique effectué vers la version ' . $courante . ' et la base d’avant',
                $etapeReelle,
            );
        }
    }

    /**
     * @return array{ok:bool,cause:?string}
     */
    private function retourAutomatique(
        string $precedent,
        string $dump,
        bool $dumpCree,
        bool $basePotentiellementModifiee,
        bool $maintenancePrealable,
        bool $tachesSuspendues,
    ): array {
        $erreurs = [];
        try {
            if (is_link($this->reglages->courant())) {
                $cible = (string) readlink($this->reglages->courant());
                if ($cible !== $precedent || $basePotentiellementModifiee) {
                    $this->installation->basculerLien($precedent);
                    $this->installation->redemarrerServices();
                }
            }
        } catch (\Throwable $e) {
            $erreurs[] = 'bascule : ' . $e->getMessage();
        }
        if ($dumpCree && $basePotentiellementModifiee && is_file($dump)) {
            try {
                $this->installation->restaurerBase($dump);
            } catch (\Throwable $e) {
                $erreurs[] = 'base : ' . $e->getMessage();
            }
        }
        try {
            if ($maintenancePrealable === false) {
                $this->installation->desactiverMaintenance();
            }
        } catch (\Throwable $e) {
            $erreurs[] = 'maintenance : ' . $e->getMessage();
        }
        if ($tachesSuspendues) {
            try {
                $this->installation->reprendreTaches();
            } catch (\Throwable $e) {
                $erreurs[] = 'tâches : ' . $e->getMessage();
            }
        }

        return ['ok' => $erreurs === [], 'cause' => $erreurs === [] ? null : implode(' ; ', $erreurs)];
    }

    /**
     * @param array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string} $entree
     * @param array{mode:string,debut:string,fin:string,instance_id:string,catalogue_url:string,dossier:string,opt:string,courant:string,ca_tls:string,utilisateur_cron:string,espace_libre_simule:?int} $reglages
     * @return array{archive:string,deja_presente:bool}
     */
    private function telechargerEntree(array $entree, string $courante, array $reglages): array
    {
        $dossierArchives = $this->reglages->dossier() . '/archives';
        $chemin = $dossierArchives . '/kged-' . $entree['version'] . '.tar.gz';
        if (is_file($chemin)) {
            $this->verifierArchive($entree, $chemin);

            return ['archive' => $chemin, 'deja_presente' => true];
        }
        $url = Catalogue::urlArchive($reglages['catalogue_url'], $entree);
        $temporaire = $dossierArchives . '/.tmp-' . bin2hex(random_bytes(6)) . '.tar.gz';
        try {
            $this->client->telecharger(
                $url,
                $reglages['instance_id'],
                $courante,
                $entree['version'],
                $temporaire,
            );
            $this->verifierArchive($entree, $temporaire);
        } catch (\Throwable $e) {
            @unlink($temporaire);
            $this->reglages->journaliser([
                'action' => self::ACTION_TELECHARGER,
                'resultat' => 'refus',
                'version_courante' => $courante,
                'version_cible' => $entree['version'],
                'cause' => $e->getMessage(),
            ]);
            throw $e;
        }
        if (!@rename($temporaire, $chemin)) {
            @unlink($temporaire);
            throw new ErreurMiseAJour('téléchargement : dépôt de l’archive impossible — ' . $chemin, 'telechargement');
        }
        @chmod($chemin, 0644);
        $this->reglages->journaliser([
            'action' => self::ACTION_TELECHARGER,
            'resultat' => 'reussi',
            'version_courante' => $courante,
            'version_cible' => $entree['version'],
        ]);

        return ['archive' => $chemin, 'deja_presente' => false];
    }

    /**
     * @param array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string} $entree
     */
    public function verifierArchive(array $entree, string $fichier, ?string $clePublique = null): void
    {
        if (!is_file($fichier)) {
            throw ErreurMiseAJour::refus('verification', 'archive introuvable : ' . $fichier);
        }
        $empreinte = Signature::empreinteFichier($fichier);
        if (!hash_equals($entree['empreinte'], $empreinte)) {
            throw ErreurMiseAJour::refus(
                'verification',
                'empreinte SHA-256 différente pour la version ' . $entree['version']
                . ' (attendue ' . $entree['empreinte'] . ', obtenue ' . $empreinte . ')',
            );
        }
        $cheminCle = $clePublique;
        if ($cheminCle === null || $cheminCle === '') {
            $configuree = trim($this->config->get('MAJ_CLE_PUBLIQUE'));
            $cheminCle = $configuree !== ''
                ? $configuree
                : dirname(__DIR__, 2) . '/distribution/karbonic/cle-publique.pub';
        }
        if (!is_file($cheminCle)) {
            throw ErreurMiseAJour::refus('verification', 'clé publique de vérification introuvable : ' . $cheminCle);
        }
        $signature = Signature::depuisFichier($cheminCle);
        if (!$signature->verifier($entree['version'], $empreinte, $entree['signature'])) {
            throw ErreurMiseAJour::refus(
                'verification',
                'signature Ed25519 invalide pour la version ' . $entree['version'],
            );
        }
    }

    public function occupation(): ?string
    {
        try {
            $sauvegarde = (new ReglagesSauvegarde($this->config))->destination();
            if ($this->verrouOccupe(rtrim($sauvegarde, '/\\') . '/.sauvegarde.lock')) {
                return 'sauvegarde en cours';
            }
        } catch (\Throwable) {
            $destination = rtrim((string) $this->config->get('SAUVEGARDE_DESTINATION', ''), '/\\');
            if ($destination !== '' && $this->verrouOccupe($destination . '/.sauvegarde.lock')) {
                return 'sauvegarde en cours';
            }
        }
        $travail = FabriqueIngestion::zoneTravail($this->config);
        foreach (['/tache.lock', '/ingestion.lock'] as $nom) {
            if ($this->verrouOccupe($travail . $nom)) {
                return 'indexation en cours';
            }
        }

        return null;
    }

    private function verrouOccupe(string $fichier): bool
    {
        if (!is_file($fichier)) {
            return false;
        }
        $flux = @fopen($fichier, 'rb');
        if ($flux === false) {
            return true;
        }
        $libre = flock($flux, LOCK_EX | LOCK_NB);
        if ($libre) {
            flock($flux, LOCK_UN);
        }
        fclose($flux);

        return !$libre;
    }

    /** @param array<string, mixed> $etat */
    private function verificationRecente(array $etat): bool
    {
        $verifie = $etat['verifie_le'] ?? null;
        if (!is_string($verifie) || $verifie === '') {
            return false;
        }
        try {
            $quand = new DateTimeImmutable($verifie);
        } catch (\Exception) {
            return false;
        }

        return (time() - $quand->getTimestamp()) >= 0 && (time() - $quand->getTimestamp()) < 6 * 3600;
    }

    /** @param array{mode:string,debut:string,fin:string,instance_id:string,catalogue_url:string,dossier:string,opt:string,courant:string,ca_tls:string,utilisateur_cron:string,espace_libre_simule:?int} $reglages */
    private function exigerCanal(array $reglages): void
    {
        if ($reglages['instance_id'] === '') {
            throw ErreurMiseAJour::refus('reglages', 'identifiant d’instance absent de la configuration (INSTANCE_ID)');
        }
        if ($reglages['catalogue_url'] === '') {
            throw ErreurMiseAJour::refus('reglages', 'URL du catalogue absente de la configuration (CATALOGUE_URL)');
        }
    }

    /** @return array<string, mixed>|null */
    private function lireDerniere(): ?array
    {
        $fichier = $this->reglages->cheminDerniere();
        if (!is_file($fichier)) {
            return null;
        }
        $decode = json_decode((string) file_get_contents($fichier), true);

        return is_array($decode) ? $decode : null;
    }

    /**
     * Consigne le résultat d'une tentative dans `derniere.json`. En cas de refus ou de retour
     * automatique, la dernière mise à jour réussie est conservée sous `derniere_reussie` pour que
     * `revenir` reste possible ; l'écriture ne masque jamais la cause réelle de l'échec.
     *
     * @param array<string, mixed> $donnees
     */
    private function enregistrerResultat(string $resultat, array $donnees): void
    {
        try {
            $precedente = $this->lireDerniere();
            $aConserver = null;
            if ($precedente !== null) {
                $snapshot = $precedente['derniere_reussie'] ?? null;
                if (is_array($snapshot)) {
                    $aConserver = $snapshot;
                } elseif (($precedente['resultat'] ?? self::RESULTAT_REUSSIE) === self::RESULTAT_REUSSIE
                    && is_string($precedente['version_precedente'] ?? null)
                    && $precedente['version_precedente'] !== '') {
                    $aConserver = $precedente;
                }
            }
            $enregistrement = ['resultat' => $resultat] + $donnees;
            if ($resultat !== self::RESULTAT_REUSSIE && $aConserver !== null) {
                $enregistrement['derniere_reussie'] = $aConserver;
            }
            $this->ecrireDerniere($enregistrement);
        } catch (\Throwable $e) {
            error_log('[GEDv2 mise à jour] enregistrement du résultat impossible : ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $donnees */
    private function ecrireDerniere(array $donnees): void
    {
        $fichier = $this->reglages->cheminDerniere();
        $json = json_encode($donnees, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $temporaire = $fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!is_string($json) || file_put_contents($temporaire, $json . "\n", LOCK_EX) === false) {
            @unlink($temporaire);
            throw new ErreurMiseAJour('dernière mise à jour : écriture impossible', 'etat');
        }
        @chmod($temporaire, 0600);
        if (!rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new ErreurMiseAJour('dernière mise à jour : remplacement impossible', 'etat');
        }
    }

    /** @param array<string, mixed> $modifications */
    private function majEtat(array $modifications): void
    {
        $etat = array_merge($this->reglages->lireEtat(), $modifications);
        $this->reglages->ecrireEtat($etat);
    }

    private function horodatage(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM);
    }
}
