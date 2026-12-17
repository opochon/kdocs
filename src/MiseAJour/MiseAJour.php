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
 * signature Ed25519) ; `appliquer` réalise la bascule avec sauvegarde vérifiée de la base :
 * maintenance, tâches suspendues, dump, extraction, MIGRATION AVANT bascule du lien, contrôles
 * `/sante` et parcours minimal, puis relance des tâches. Chaque étape est consignée dans un
 * journal persistant et atomique (`operation.json`, `fsync`) avant d'être exécutée ; un arrêt
 * brutal (kill -9, coupure de courant, OOM) est donc toujours détectable et réparable.
 *
 * `reprendre` (appelé au démarrage par l'unité systemd / `@reboot`, et implicitement au début de
 * chaque appel de l'outil) détecte une opération abandonnée (verrou libre + `en_cours:true`) :
 * elle est soit terminée proprement, soit annulée (lien d'avant, dump d'avant, maintenance levée,
 * tâches cron restaurées depuis la copie prise avant la mise à jour). `auto` et `appliquer` ne
 * répondent jamais « à jour » tant qu'une reprise n'a pas rendu l'instance cohérente.
 *
 * `revenir` refait le retour à la demande ; il refuse nommément si des écritures ont eu lieu
 * depuis la dernière mise à jour réussie (dump plus ancien), sauf option explicite
 * `--sauvegarder` qui sauvegarde d'abord l'état présent.
 */
final class MiseAJour
{
    public const ACTION_VERIFIER = 'verifier';
    public const ACTION_TELECHARGER = 'telecharger';
    public const ACTION_APPLIQUER = 'appliquer';
    public const ACTION_REVENIR = 'revenir';
    public const ACTION_AUTO = 'auto';
    public const ACTION_REPRENDRE = 'reprendre';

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
     * Reprise explicite (démarrage de l'instance ou appel direct de l'outil).
     *
     * @return array<string, mixed>
     */
    public function reprendre(): array
    {
        $verrou = $this->reglages->verrouiller(false);
        if ($verrou === false) {
            return [
                'etat' => 'en_cours',
                'cause' => 'une autre mise à jour est déjà en cours',
            ];
        }
        try {
            return $this->reprendreVerrouille();
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }

    /**
     * Interroge le catalogue et met à jour l'état local lu par l'administration.
     *
     * @return array<string, mixed>
     */
    public function verifier(): array
    {
        $this->reprendreAvantAction();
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
                (new Inventaire($this->reglages))->construire(),
            );
            $disponible = $catalogue->plusRecente($courante);
            $etat = array_merge($etatAvant, [
                'verifie_le' => $this->horodatage(),
                'version_courante' => $courante,
                'cible_poussee' => $catalogue->poussee(),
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
        $this->reprendreAvantAction();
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
     * Applique une version : sauvegarde vérifiée, installation côte à côte, migration AVANT la
     * bascule, bascule atomique, contrôles ; tout échec après le début du geste déclenche le
     * retour automatique.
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
     * Retour à la version précédente à la demande. Refuse nommément si des écritures ont eu lieu
     * depuis la dernière mise à jour réussie (le dump serait plus ancien) sauf si l'option
     * explicite `sauvegarder` est donnée : l'état présent est alors d'abord sauvegardé.
     *
     * @param array{sauvegarder?:bool} $options
     * @return array<string, mixed>
     */
    public function revenir(array $options = []): array
    {
        $sauvegarder = ($options['sauvegarder'] ?? false) === true;
        $verrou = $this->reglages->verrouiller(false);
        if ($verrou === false) {
            throw ErreurMiseAJour::refus('verrou', 'une autre mise à jour est déjà en cours');
        }
        try {
            $this->reprendreVerrouille();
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

            // Le dump restauré est antérieur à la dernière mise à jour : on vérifie d'abord que
            // des écritures n'ont pas eu lieu depuis, pour ne jamais les perdre en silence.
            $ecritures = false;
            $raisonEcritures = '';
            $temoin = $derniere['empreinte_base'] ?? null;
            if (!is_array($temoin) || !is_string($temoin['empreinte'] ?? null)) {
                $ecritures = true;
                $raisonEcritures = 'aucune empreinte de la base n’a été conservée pour cette mise à jour';
            } elseif (($derniere['reprise'] ?? false) === true) {
                // Terminée par une reprise après arrêt brutal : le témoin a été pris à la reprise,
                // pas juste après la migration ; des écritures postérieures au dump peuvent donc
                // y être déjà comptées. L'absence d'écriture n'est pas prouvée.
                $ecritures = true;
                $raisonEcritures = 'la mise à jour a été terminée par une reprise après arrêt brutal ; '
                    . 'son témoin de base ne prouve pas l’absence d’écritures depuis le dump';
            } else {
                try {
                    $actuelle = $this->installation->empreinteBase();
                    if (!Installation::memesEmpreintesBase($temoin, $actuelle)) {
                        $ecritures = true;
                        $raisonEcritures = 'l’état de la base diffère de celui de la dernière mise à jour réussie';
                    }
                } catch (\Throwable $e) {
                    $ecritures = true;
                    $raisonEcritures = 'état de la base illisible (' . $e->getMessage() . ')';
                }
            }
            if ($ecritures && !$sauvegarder) {
                throw ErreurMiseAJour::refus(
                    'revenir',
                    'des écritures ont eu lieu depuis la mise à jour du ' . (string) ($derniere['date'] ?? '?')
                    . ' : le dump ' . basename($dump) . ' est plus ancien (' . $raisonEcritures . ') — '
                    . 'retour refusé pour ne rien perdre ; relancez avec --sauvegarder pour sauvegarder '
                    . 'd’abord l’état présent',
                );
            }

            $base = (string) $this->config->get('DB_NAME', 'gedv2');
            $timestamp = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
            $sauvegardes = $this->reglages->dossier() . '/sauvegardes';
            $dumpSecurite = $sauvegardes . '/' . $base . '-' . $courante . '-avant-retour-' . $timestamp . '.sql';
            $maintenancePrealable = $this->installation->maintenanceActive();
            $operation = $this->nouvelleOperation(self::ACTION_REVENIR, [
                'version_precedente' => $versionPrecedente,
                'version_nouvelle' => $versionNouvelle,
                'dossier_precedent' => $dossierPrecedent,
                'dossier_nouvelle' => $dossierNouvelle,
                'dump' => $dump,
                'dump_securite' => $dumpSecurite,
                'ecritures_detectees' => $ecritures,
                'maintenance_prealable' => $maintenancePrealable,
            ]);
            $etape = 'maintenance';
            try {
                $this->majEtat([
                    'en_cours' => true,
                    'etape' => 'retour arrière demandé',
                    'version_courante' => $courante,
                ]);
                $this->entrerEtape($operation, 'maintenance');
                $this->installation->activerMaintenance('Retour arrière vers la version ' . $versionPrecedente . ' en cours.');
                $this->terminerEtape($operation, 'maintenance');

                $etape = 'taches';
                $this->entrerEtape($operation, 'taches');
                $suspendues = $this->installation->suspendreTaches((string) $operation['id']);
                $operation['taches_suspendues'] = $suspendues['nombre'] > 0;
                $operation['crontab_sauvegarde'] = $suspendues['sauvegarde'];
                $this->terminerEtape($operation, 'taches');

                $etape = 'sauvegarde_avant_retour';
                $this->entrerEtape($operation, 'sauvegarde_avant_retour');
                $this->installation->sauvegarderBase($dumpSecurite);
                $operation['dump_securite_cree'] = true;
                $this->terminerEtape($operation, 'sauvegarde_avant_retour');

                $etape = 'restauration_base';
                $this->entrerEtape($operation, 'restauration_base', ['base_modifiee' => true]);
                $this->installation->restaurerBase($dump);
                $this->terminerEtape($operation, 'restauration_base');

                $etape = 'bascule';
                $this->entrerEtape($operation, 'bascule');
                $this->installation->basculerLien($dossierPrecedent);
                $operation['lien_bascule'] = true;
                $this->terminerEtape($operation, 'bascule');

                $etape = 'services';
                $this->entrerEtape($operation, 'services');
                $this->installation->redemarrerServices();
                $this->terminerEtape($operation, 'services');

                $etape = 'sante';
                $this->entrerEtape($operation, 'sante');
                $sante = $this->controle->verifierSante($versionPrecedente);
                if (!$sante['ok']) {
                    throw new ErreurMiseAJour('contrôle /sante en échec après retour : ' . (string) $sante['cause'], 'revenir');
                }
                $this->terminerEtape($operation, 'sante');

                $etape = 'finalisation';
                $this->entrerEtape($operation, 'finalisation');
                $resultat = $this->finaliserRevenir($operation, $derniere, $dumpSecurite);
                $this->finaliserOperation($operation, 'termine', 'revenir_termine', '');

                return $resultat;
            } catch (\Throwable $e) {
                $cause = $e->getMessage();
                $etapeReelle = $e instanceof ErreurMiseAJour ? $e->etape : $etape;
                $this->entrerEtape($operation, 'retour_arriere');
                $rescue = $this->retourRevenir($operation);
                if ($rescue['ok']) {
                    $this->finaliserOperation($operation, 'annule', 'revenir_annule', $cause);
                } else {
                    $operation['etat'] = 'incoherent';
                    $operation['issue'] = 'revenir_incomplet';
                    $operation['cause'] = $cause . ' ; ' . (string) $rescue['cause'];
                    $this->ecrireOperation($operation);
                }
                $this->majEtat([
                    'en_cours' => !$rescue['ok'],
                    'etape' => $rescue['ok'] ? 'retour arrière en échec' : 'reprise impossible',
                    'version_courante' => $courante,
                    'derniere_maj' => [
                        'version' => $versionPrecedente,
                        'date' => $this->horodatage(),
                        'resultat' => 'echec',
                        'cause' => $cause,
                    ],
                    'erreur' => $cause,
                ]);
                $this->reglages->journaliser([
                    'action' => self::ACTION_REVENIR,
                    'etape' => $etapeReelle,
                    'resultat' => 'echec',
                    'version_courante' => $courante,
                    'version_cible' => $versionPrecedente,
                    'cause' => $cause,
                ]);
                $suffixe = $rescue['ok'] ? '' : ' ; remise en état incomplète : ' . (string) $rescue['cause'];
                throw new ErreurMiseAJour('retour arrière en échec : ' . $cause . $suffixe, 'revenir');
            }
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }

    /**
     * Mode automatique de nuit : répare d'abord une opération abandonnée, puis ne fait rien hors
     * fenêtre, pendant une sauvegarde ou une indexation en cours ; applique sinon la version
     * disponible. Ne répond JAMAIS « à jour » si la reprise a échoué.
     *
     * @param array{maintenant?:string,espace_libre_simule?:int} $options
     * @return array<string, mixed>
     */
    public function auto(array $options = []): array
    {
        $reglages = $this->reglages->lire();
        if ($reglages['mode'] !== Reglages::MODE_AUTO && $this->cibleDuPortail($this->reglages->lireEtat()) === null) {
            $this->reprendreAvantAction();

            return ['etat' => 'ignore', 'cause' => 'mode avertir : aucune mise à jour automatique'];
        }
        $verrou = $this->reglages->verrouiller(false);
        if ($verrou === false) {
            return ['etat' => 'differe', 'cause' => 'une autre mise à jour est déjà en cours'];
        }
        try {
            $reprise = $this->reprendreVerrouille();
            $maintenant = $this->reglages->maintenant($options['maintenant'] ?? null);
            $poussee = $this->cibleDuPortail($this->reglages->lireEtat());
            $immediat = $poussee !== null && $poussee['mode'] === 'immediat';
            if (!$immediat && !Reglages::dansFenetre($reglages['debut'], $reglages['fin'], $maintenant)) {
                $this->reglages->journaliser([
                    'action' => self::ACTION_AUTO,
                    'resultat' => 'differe',
                    'cause' => 'hors fenêtre horaire ' . $reglages['debut'] . '–' . $reglages['fin'],
                ]);

                return [
                    'etat' => 'differe',
                    'cause' => 'hors fenêtre horaire ' . $reglages['debut'] . '–' . $reglages['fin'],
                    'maintenant' => $maintenant->format(DATE_ATOM),
                ] + ($reprise['etat'] !== 'aucune' ? ['reprise' => $reprise] : []);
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
            $courante = $this->installation->versionCourante();
            $etat = $this->reglages->lireEtat();
            if ($reprise['etat'] !== 'aucune') {
                $etat['verifie_le'] = null;
            }
            if (($etat['version_courante'] ?? '') !== $courante || !$this->verificationRecente($etat)) {
                $etat = $this->verifier();
            }
            $poussee = $this->cibleDuPortail($etat);
            if ($poussee !== null) {
                // Version poussée depuis le portail : elle prime sur « la plus récente » ; jamais de descente de version.
                $cible = $poussee['version'];
            } elseif ($reglages['mode'] !== Reglages::MODE_AUTO) {
                return ['etat' => 'a_jour', 'version_courante' => $courante, 'maintenant' => $maintenant->format(DATE_ATOM)];
            } else {
                $cible = is_string($etat['version_disponible'] ?? null) ? $etat['version_disponible'] : '';
            }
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
        $reprise = $this->reprendreVerrouille();
        $versionDemandee = isset($options['version']) && $options['version'] !== '' ? $options['version'] : '';
        if (($reprise['etat'] ?? '') === 'termine' && ($reprise['action'] ?? '') === self::ACTION_APPLIQUER) {
            $couranteApresReprise = $this->installation->versionCourante();
            if ($versionDemandee === '' || $versionDemandee === $couranteApresReprise) {
                return [
                    'etat' => 'mise_a_jour',
                    'version_precedente' => (string) ($reprise['version_precedente'] ?? ''),
                    'version' => $couranteApresReprise,
                    'dump' => (string) ($reprise['dump'] ?? ''),
                    'redemarre' => true,
                    'reprise' => true,
                ];
            }
        }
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
                (new Inventaire($this->reglages))->construire(),
            );
            $poussee = $catalogue->poussee();
            if ($cibleDemandee === null && $poussee !== null && version_compare($poussee['version'], $courante, '>')) {
                $cibleDemandee = $poussee['version']; // « tirer » : la cible fixée par le portail pour cette instance
            }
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

        // --- À partir d'ici, chaque étape est journalisée AVANT d'être exécutée ; toute erreur
        //     déclenche le retour automatique et un arrêt brutal est repris au prochain appel. ---
        $base = (string) $this->config->get('DB_NAME', 'gedv2');
        $timestamp = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $dump = $this->reglages->dossier() . '/sauvegardes/' . $base . '-' . $courante . '-avant-' . $version . '-' . $timestamp . '.sql';
        $maintenancePrealable = $this->installation->maintenanceActive();
        $etape = 'maintenance';
        $dossierNouveau = $this->installation->dossierVersion($version);
        $operation = $this->nouvelleOperation(self::ACTION_APPLIQUER, [
            'version_precedente' => $courante,
            'version_nouvelle' => $version,
            'dossier_precedent' => $precedent,
            'dossier_nouvelle' => $this->installation->dossierVersion($version),
            'archive' => $archivePath,
            'dump' => $dump,
            'maintenance_prealable' => $maintenancePrealable,
            'migrations' => $entree['migrations'],
        ]);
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
            $this->entrerEtape($operation, 'maintenance');
            $this->installation->activerMaintenance('Mise à jour de K-GED vers la version ' . $version . ' en cours.');
            $this->terminerEtape($operation, 'maintenance');

            $etape = 'taches';
            $this->entrerEtape($operation, 'taches');
            $suspendues = $this->installation->suspendreTaches((string) $operation['id']);
            $operation['taches_suspendues'] = $suspendues['nombre'] > 0;
            $operation['crontab_sauvegarde'] = $suspendues['sauvegarde'];
            $this->terminerEtape($operation, 'taches');

            $etape = 'sauvegarde';
            $this->entrerEtape($operation, 'sauvegarde');
            $this->installation->sauvegarderBase($dump);
            $operation['dump_cree'] = true;
            $this->terminerEtape($operation, 'sauvegarde');

            $etape = 'extraction';
            $this->entrerEtape($operation, 'extraction');
            $dossierNouveau = $this->installation->installerVersion(
                $archivePath,
                $version,
                $this->installation->fichierEnv(),
            );
            $operation['dossier_nouvelle'] = $dossierNouveau;
            $this->terminerEtape($operation, 'extraction');

            // Ordre sûr : la migration est exécutée AVANT la bascule du lien. Un arrêt brutal
            // laisse alors le lien sur l'ancienne version et le dump permet d'annuler la base.
            $etape = 'migration';
            $this->entrerEtape($operation, 'migration', ['migration_lancee' => true, 'base_modifiee' => true]);
            $this->installation->executerMigrations($dossierNouveau, $base);
            $this->terminerEtape($operation, 'migration');

            $etape = 'bascule';
            $this->entrerEtape($operation, 'bascule');
            $this->installation->basculerLien($dossierNouveau);
            $operation['lien_bascule'] = true;
            $this->terminerEtape($operation, 'bascule');

            $etape = 'services';
            $this->entrerEtape($operation, 'services');
            $this->installation->redemarrerServices();
            $this->terminerEtape($operation, 'services');

            $etape = 'sante';
            $this->entrerEtape($operation, 'sante');
            $sante = $this->controle->verifierSante($version);
            if (!$sante['ok']) {
                throw new ErreurMiseAJour('contrôle /sante en échec : ' . (string) $sante['cause'], 'sante');
            }
            $this->terminerEtape($operation, 'sante');

            $etape = 'parcours';
            $this->entrerEtape($operation, 'parcours');
            if ($maintenancePrealable === false) {
                $this->installation->desactiverMaintenance();
            }
            $parcours = $this->controle->parcoursMinimal();
            if (!$parcours['ok']) {
                throw new ErreurMiseAJour((string) $parcours['cause'], 'parcours minimal');
            }
            $this->terminerEtape($operation, 'parcours');

            $etape = 'finalisation';
            $this->entrerEtape($operation, 'finalisation');
            $resultat = $this->finaliserSucces($operation, false);
            $this->finaliserOperation($operation, 'termine', 'terminee', '');

            return $resultat;
        } catch (\Throwable $e) {
            $cause = $e->getMessage();
            $etapeReelle = $e instanceof ErreurMiseAJour ? $e->etape : $etape;
            $operation['etape_avant_echec'] = $etapeReelle;
            $this->entrerEtape($operation, 'retour_arriere');
            $retour = $this->retourAutomatique($operation);
            if ($retour['ok']) {
                $this->finaliserOperation($operation, 'annule', 'retour_arriere', $cause);
            } else {
                $operation['etat'] = 'incoherent';
                $operation['issue'] = 'retour_incomplet';
                $operation['cause'] = $cause . ' ; ' . (string) $retour['cause'];
                $this->ecrireOperation($operation);
            }
            $this->majEtat([
                'en_cours' => !$retour['ok'],
                'etape' => $retour['ok'] ? null : 'retour automatique incomplet',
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
                'dump' => $operation['dump_cree'] === true ? $dump : '',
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
     * Reprise d'une opération abandonnée quand le verrou est déjà tenu par l'appelant.
     *
     * @return array<string, mixed>
     */
    private function reprendreVerrouille(): array
    {
        $operation = $this->reglages->lireOperation();
        if (!is_array($operation) || ($operation['en_cours'] ?? false) !== true) {
            $this->nettoyerEtatOrphelin();

            return ['etat' => 'aucune'];
        }
        $action = is_string($operation['action'] ?? null) ? $operation['action'] : '';
        $etape = is_string($operation['etape'] ?? null) ? $operation['etape'] : '';
        $this->reglages->journaliser([
            'action' => self::ACTION_REPRENDRE,
            'etape' => 'detection',
            'resultat' => 'en_cours',
            'operation' => $action,
            'etape_interrompue' => $etape,
            'version_courante' => (string) ($operation['version_precedente'] ?? ''),
            'version_cible' => (string) ($operation['version_nouvelle'] ?? ''),
        ]);
        try {
            return $action === self::ACTION_REVENIR
                ? $this->reprendreRevenir($operation)
                : $this->reprendreAppliquer($operation);
        } catch (\Throwable $e) {
            $this->reglages->journaliser([
                'action' => self::ACTION_REPRENDRE,
                'etape' => $etape,
                'resultat' => 'echec',
                'cause' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Détection d'une opération abandonnée avant une action qui ne tient pas encore le verrou
     * (`verifier`, `telecharger`). Si le verrou est tenu, une mise à jour réelle est en cours.
     */
    private function reprendreAvantAction(): void
    {
        $operation = $this->reglages->lireOperation();
        if (!is_array($operation) || ($operation['en_cours'] ?? false) !== true) {
            $this->nettoyerEtatOrphelin();

            return;
        }
        $verrou = $this->reglages->verrouiller(false);
        if ($verrou === false) {
            return;
        }
        try {
            $this->reprendreVerrouille();
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }

    /**
     * @param array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function reprendreAppliquer(array $operation): array
    {
        $precedent = (string) ($operation['dossier_precedent'] ?? '');
        $nouveau = (string) ($operation['dossier_nouvelle'] ?? '');
        $versionPrecedente = (string) ($operation['version_precedente'] ?? '');
        $versionNouvelle = (string) ($operation['version_nouvelle'] ?? '');
        $dump = (string) ($operation['dump'] ?? '');
        $dumpCree = ($operation['dump_cree'] ?? false) === true && $dump !== '' && is_file($dump);
        $migrationLancee = ($operation['migration_lancee'] ?? false) === true
            || ($operation['base_modifiee'] ?? false) === true
            || $this->etapeTerminee($operation, 'migration')
            || ($operation['etape'] ?? '') === 'migration';
        $etape = is_string($operation['etape'] ?? null) ? $operation['etape'] : '';
        $cibleLien = $this->installation->lienCible();
        $peutTerminer = $migrationLancee
            && $nouveau !== ''
            && $versionNouvelle !== ''
            && $this->installation->versionValide($nouveau, $versionNouvelle)
            && $cibleLien === $nouveau
            && in_array($etape, ['bascule', 'services', 'sante', 'parcours', 'finalisation'], true);

        if ($peutTerminer) {
            try {
                $this->entrerEtape($operation, 'services');
                $this->installation->redemarrerServices();
                $this->terminerEtape($operation, 'services');
                $sante = $this->controle->verifierSante($versionNouvelle);
                if (!$sante['ok']) {
                    throw new ErreurMiseAJour('contrôle /sante en échec : ' . (string) $sante['cause'], 'sante');
                }
                if (($operation['maintenance_prealable'] ?? false) === false) {
                    $this->installation->desactiverMaintenance();
                }
                $parcours = $this->controle->parcoursMinimal();
                if (!$parcours['ok']) {
                    throw new ErreurMiseAJour((string) $parcours['cause'], 'parcours minimal');
                }
                $resultat = $this->finaliserSucces($operation, true);
                $this->finaliserOperation($operation, 'termine', 'terminee_apres_interruption', 'reprise automatique');
                $this->reglages->journaliser([
                    'action' => self::ACTION_REPRENDRE,
                    'etape' => $etape,
                    'resultat' => 'termine',
                    'version_courante' => $versionNouvelle,
                    'version_cible' => $versionNouvelle,
                ]);

                return [
                    'etat' => 'termine',
                    'action' => self::ACTION_APPLIQUER,
                    'version' => $versionNouvelle,
                    'version_precedente' => $versionPrecedente,
                    'version_nouvelle' => $versionNouvelle,
                    'dump' => $dump,
                    'resultat' => $resultat,
                ];
            } catch (\Throwable $e) {
                $causeFin = $e->getMessage();
                $this->entrerEtape($operation, 'retour_arriere');
                $retour = $this->retourAutomatique($operation, true);
                if (!$retour['ok']) {
                    $operation['etat'] = 'incoherent';
                    $operation['issue'] = 'reprise_incomplete';
                    $operation['cause'] = $causeFin . ' ; ' . (string) $retour['cause'];
                    $this->ecrireOperation($operation);
                    $this->majEtat([
                        'en_cours' => true,
                        'etape' => 'reprise impossible',
                        'version_courante' => $versionPrecedente,
                        'erreur' => (string) $operation['cause'],
                    ]);
                    throw new ErreurMiseAJour(
                        'reprise de la mise à jour interrompue impossible : ' . (string) $operation['cause'],
                        'reprise',
                    );
                }
                $this->finaliserOperation($operation, 'annule', 'annulee_apres_interruption', $causeFin);
                $this->enregistrerResultat(self::RESULTAT_RETOUR_ARRIERE, [
                    'version_precedente' => $versionPrecedente,
                    'version_nouvelle' => $versionNouvelle,
                    'dossier_precedent' => $precedent,
                    'dossier_nouvelle' => $nouveau,
                    'dump' => $dumpCree ? $dump : '',
                    'date' => $this->horodatage(),
                    'migrations' => is_array($operation['migrations'] ?? null) ? $operation['migrations'] : [],
                    'cause' => 'reprise après arrêt brutal à l’étape « ' . $etape . ' » : ' . $causeFin,
                    'retour_arriere' => 'effectue',
                    'reprise' => true,
                ]);
                $this->majEtat([
                    'en_cours' => false,
                    'etape' => null,
                    'version_courante' => $versionPrecedente,
                    'version_disponible' => $versionNouvelle,
                    'derniere_maj' => [
                        'version' => $versionNouvelle,
                        'date' => $this->horodatage(),
                        'resultat' => 'echec',
                        'cause' => $causeFin,
                        'retour' => 'effectue',
                    ],
                    'erreur' => $causeFin,
                ]);
                $this->reglages->journaliser([
                    'action' => self::ACTION_REPRENDRE,
                    'etape' => $etape,
                    'resultat' => 'annule',
                    'cause' => $causeFin,
                    'version_courante' => $versionPrecedente,
                    'version_cible' => $versionNouvelle,
                ]);

                return [
                    'etat' => 'annule',
                    'action' => self::ACTION_APPLIQUER,
                    'version' => $versionPrecedente,
                    'version_precedente' => $versionPrecedente,
                    'version_nouvelle' => $versionNouvelle,
                    'dump' => $dump,
                    'resultat' => 'retour_arriere',
                ];
            }
        }

        $causeInterruption = 'mise à jour interrompue à l’étape « ' . ($etape !== '' ? $etape : 'inconnue') . ' » (arrêt brutal)';
        $this->entrerEtape($operation, 'retour_arriere');
        $retour = $this->retourAutomatique($operation, true);
        if (!$retour['ok']) {
            $operation['etat'] = 'incoherent';
            $operation['issue'] = 'reprise_incomplete';
            $operation['cause'] = $causeInterruption . ' ; ' . (string) $retour['cause'];
            $this->ecrireOperation($operation);
            $this->majEtat([
                'en_cours' => true,
                'etape' => 'reprise impossible',
                'version_courante' => $versionPrecedente,
                'erreur' => (string) $operation['cause'],
            ]);
            throw new ErreurMiseAJour(
                'reprise de la mise à jour interrompue impossible : ' . (string) $operation['cause'],
                'reprise',
            );
        }
        $this->finaliserOperation($operation, 'annule', 'annulee_apres_interruption', $causeInterruption);
        $this->enregistrerResultat(self::RESULTAT_RETOUR_ARRIERE, [
            'version_precedente' => $versionPrecedente,
            'version_nouvelle' => $versionNouvelle,
            'dossier_precedent' => $precedent,
            'dossier_nouvelle' => $nouveau,
            'dump' => $dumpCree ? $dump : '',
            'date' => $this->horodatage(),
            'migrations' => is_array($operation['migrations'] ?? null) ? $operation['migrations'] : [],
            'cause' => $causeInterruption,
            'retour_arriere' => 'effectue',
            'reprise' => true,
        ]);
        $this->majEtat([
            'en_cours' => false,
            'etape' => null,
            'version_courante' => $versionPrecedente,
            'version_disponible' => $versionNouvelle,
            'derniere_maj' => [
                'version' => $versionNouvelle,
                'date' => $this->horodatage(),
                'resultat' => 'echec',
                'cause' => $causeInterruption,
                'retour' => 'effectue',
            ],
            'erreur' => $causeInterruption,
        ]);
        $this->reglages->journaliser([
            'action' => self::ACTION_REPRENDRE,
            'etape' => $etape,
            'resultat' => 'annule',
            'cause' => $causeInterruption,
            'version_courante' => $versionPrecedente,
            'version_cible' => $versionNouvelle,
        ]);

        return [
            'etat' => 'annule',
            'action' => self::ACTION_APPLIQUER,
            'version' => $versionPrecedente,
            'version_precedente' => $versionPrecedente,
            'version_nouvelle' => $versionNouvelle,
            'dump' => $dump,
            'resultat' => 'retour_arriere',
        ];
    }

    /**
     * @param array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function reprendreRevenir(array $operation): array
    {
        $versionPrecedente = (string) ($operation['version_precedente'] ?? '');
        $versionNouvelle = (string) ($operation['version_nouvelle'] ?? '');
        $dossierCible = (string) ($operation['dossier_precedent'] ?? '');
        $dossierQuittee = (string) ($operation['dossier_nouvelle'] ?? '');
        $dumpSecurite = (string) ($operation['dump_securite'] ?? '');
        $baseModifiee = ($operation['base_modifiee'] ?? false) === true
            || $this->etapeTerminee($operation, 'restauration_base')
            || ($operation['etape'] ?? '') === 'restauration_base';
        $etape = is_string($operation['etape'] ?? null) ? $operation['etape'] : '';
        $cibleLien = $this->installation->lienCible();
        $peutTerminer = $baseModifiee
            && $dossierCible !== ''
            && $versionPrecedente !== ''
            && $this->installation->versionValide($dossierCible, $versionPrecedente)
            && $cibleLien === $dossierCible
            && in_array($etape, ['bascule', 'services', 'sante', 'finalisation'], true);
        if ($peutTerminer) {
            try {
                $this->entrerEtape($operation, 'services');
                $this->installation->redemarrerServices();
                $this->terminerEtape($operation, 'services');
                $sante = $this->controle->verifierSante($versionPrecedente);
                if (!$sante['ok']) {
                    throw new ErreurMiseAJour('contrôle /sante en échec après retour : ' . (string) $sante['cause'], 'revenir');
                }
                $derniere = $this->derniereAnnulable();
                if ($derniere === null) {
                    throw new ErreurMiseAJour('aucune mise à jour annulable à finaliser', 'revenir');
                }
                $resultat = $this->finaliserRevenir($operation, $derniere, $dumpSecurite);
                $this->finaliserOperation($operation, 'termine', 'revenir_termine_apres_interruption', 'reprise automatique');
                $this->reglages->journaliser([
                    'action' => self::ACTION_REPRENDRE,
                    'etape' => $etape,
                    'resultat' => 'termine',
                    'version_courante' => $versionPrecedente,
                    'version_cible' => $versionNouvelle,
                ]);

                return [
                    'etat' => 'termine',
                    'action' => self::ACTION_REVENIR,
                    'version' => $versionPrecedente,
                    'version_quittee' => $versionNouvelle,
                    'dump_securite' => $dumpSecurite,
                    'resultat' => $resultat,
                ];
            } catch (\Throwable $e) {
                // Le retour demandé n'a pas pu être finalisé : on remet la version quittée et sa base.
            }
        }
        $this->entrerEtape($operation, 'retour_arriere');
        $rescue = $this->retourRevenir($operation, true);
        if (!$rescue['ok']) {
            $operation['etat'] = 'incoherent';
            $operation['issue'] = 'revenir_reprise_incomplete';
            $operation['cause'] = (string) $rescue['cause'];
            $this->ecrireOperation($operation);
            $this->majEtat([
                'en_cours' => true,
                'etape' => 'reprise impossible',
                'version_courante' => $versionNouvelle,
                'erreur' => (string) $rescue['cause'],
            ]);
            throw new ErreurMiseAJour('reprise du retour arrière interrompu impossible : ' . (string) $rescue['cause'], 'reprise');
        }
        $this->finaliserOperation($operation, 'annule', 'revenir_reprise_annulee', 'retour arrière interrompu');
        $this->majEtat([
            'en_cours' => false,
            'etape' => null,
            'version_courante' => $versionNouvelle,
            'version_disponible' => null,
            'derniere_maj' => [
                'version' => $versionNouvelle,
                'date' => $this->horodatage(),
                'resultat' => 'echec',
                'cause' => 'retour arrière interrompu à l’étape « ' . $etape . ' » : état d’avant restauré',
            ],
            'erreur' => 'retour arrière interrompu : état d’avant restauré',
        ]);
        $this->reglages->journaliser([
            'action' => self::ACTION_REPRENDRE,
            'etape' => $etape,
            'resultat' => 'annule',
            'cause' => 'retour arrière interrompu',
            'version_courante' => $versionNouvelle,
            'version_cible' => $versionPrecedente,
        ]);

        return [
            'etat' => 'annule',
            'action' => self::ACTION_REVENIR,
            'version' => $versionNouvelle,
            'version_quittee' => $versionNouvelle,
            'dump_securite' => $dumpSecurite,
            'resultat' => 'echec',
        ];
    }

    /**
     * @param array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function finaliserSucces(array &$operation, bool $reprise): array
    {
        $courante = (string) ($operation['version_precedente'] ?? '');
        $version = (string) ($operation['version_nouvelle'] ?? '');
        $dump = (string) ($operation['dump'] ?? '');
        $empreinte = null;
        try {
            $empreinte = $this->installation->empreinteBase();
        } catch (\Throwable $e) {
            error_log('[GEDv2 mise à jour] empreinte de la base indisponible : ' . $e->getMessage());
        }
        $derniere = [
            'resultat' => self::RESULTAT_REUSSIE,
            'version_precedente' => $courante,
            'version_nouvelle' => $version,
            'dossier_precedent' => (string) ($operation['dossier_precedent'] ?? ''),
            'dossier_nouvelle' => (string) ($operation['dossier_nouvelle'] ?? ''),
            'dump' => $dump,
            'date' => $this->horodatage(),
            'migrations' => is_array($operation['migrations'] ?? null) ? $operation['migrations'] : [],
            'cause' => null,
        ];
        if (is_array($empreinte)) {
            $derniere['empreinte_base'] = $empreinte;
        }
        if ($reprise) {
            $derniere['reprise'] = true;
        }
        $this->ecrireDerniere($derniere);
        if (($operation['maintenance_prealable'] ?? false) === false) {
            $this->installation->desactiverMaintenance();
        }
        $copie = is_string($operation['crontab_sauvegarde'] ?? null) && $operation['crontab_sauvegarde'] !== ''
            ? $operation['crontab_sauvegarde']
            : null;
        $this->installation->reprendreTaches($copie);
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
            'reprise' => $reprise,
        ]);

        return [
            'etat' => 'mise_a_jour',
            'version_precedente' => $courante,
            'version' => $version,
            'dump' => $dump,
            'redemarre' => true,
        ];
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $derniere
     * @return array<string, mixed>
     */
    private function finaliserRevenir(array $operation, array $derniere, string $dumpSecurite): array
    {
        $versionPrecedente = (string) ($operation['version_precedente'] ?? '');
        $versionNouvelle = (string) ($operation['version_nouvelle'] ?? '');
        $courante = (string) ($operation['version_nouvelle'] ?? '');
        if (($operation['maintenance_prealable'] ?? false) === false) {
            $this->installation->desactiverMaintenance();
        }
        $copie = is_string($operation['crontab_sauvegarde'] ?? null) && $operation['crontab_sauvegarde'] !== ''
            ? $operation['crontab_sauvegarde']
            : null;
        $this->installation->reprendreTaches($copie);
        $derniere['revenue_le'] = $this->horodatage();
        $derniere['version_courante'] = $versionPrecedente;
        $derniere['resultat'] = self::RESULTAT_RETOUR_ARRIERE;
        $derniere['date'] = $this->horodatage();
        $derniere['ecritures_sauvegardees'] = ($operation['ecritures_detectees'] ?? false) === true;
        $derniere['dump_securite'] = $dumpSecurite;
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
            'ecritures_sauvegardees' => ($operation['ecritures_detectees'] ?? false) === true,
        ]);

        return [
            'etat' => 'retour',
            'version' => $versionPrecedente,
            'version_quittee' => $courante,
            'dump_securite' => $dumpSecurite,
            'ecritures_detectees' => ($operation['ecritures_detectees'] ?? false) === true,
        ];
    }

    /**
     * Remise en état après l'échec d'une opération : lien d'avant, base d'avant si modifiée,
     * maintenance levée, tâches restaurées depuis la copie prise avant l'opération.
     *
     * @param array<string, mixed> $operation
     * @return array{ok:bool,cause:?string}
     */
    private function retourAutomatique(array $operation, bool $forcerServices = false): array
    {
        $precedent = (string) ($operation['dossier_precedent'] ?? '');
        $dump = (string) ($operation['dump'] ?? '');
        $dumpCree = ($operation['dump_cree'] ?? false) === true && $dump !== '' && is_file($dump);
        $baseModifiee = ($operation['migration_lancee'] ?? false) === true
            || ($operation['base_modifiee'] ?? false) === true
            || $this->etapeTerminee($operation, 'migration');
        $maintenancePrealable = ($operation['maintenance_prealable'] ?? false) === true;
        $tachesSuspendues = ($operation['taches_suspendues'] ?? false) === true;
        $copie = is_string($operation['crontab_sauvegarde'] ?? null) && $operation['crontab_sauvegarde'] !== ''
            ? $operation['crontab_sauvegarde']
            : null;
        $erreurs = [];
        try {
            $actuel = $this->installation->lienCible();
            $servicesARedemarrer = $forcerServices;
            if ($precedent !== '' && $actuel !== $precedent) {
                if (is_dir($precedent)) {
                    $this->installation->basculerLien($precedent);
                    $servicesARedemarrer = true;
                } else {
                    $erreurs[] = 'bascule : version précédente absente — ' . $precedent;
                }
            }
            if ($servicesARedemarrer) {
                $this->installation->redemarrerServices();
            }
        } catch (\Throwable $e) {
            $erreurs[] = 'bascule : ' . $e->getMessage();
        }
        if ($baseModifiee && $dumpCree) {
            try {
                // Un kill -9 du processus de mise à jour ne tue pas son enfant de migration : il
                // continuerait d'écrire après la restauration. On l'arrête, puis on laisse finir
                // côté serveur toute requête encore en vol (le DDL MariaDB n'est pas transactionnel)
                // avant de retirer les tables créées et de rejouer le dump.
                $nouveau = rtrim((string) ($operation['dossier_nouvelle'] ?? ''), '/\\');
                if ($nouveau !== '') {
                    $this->installation->arreterProcessusOrphelins($nouveau . '/tools/mettre-a-niveau.php');
                }
                $this->installation->attendreRequetesEnVol(30);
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
        if ($tachesSuspendues || $copie !== null) {
            try {
                $this->installation->reprendreTaches($copie);
            } catch (\Throwable $e) {
                $erreurs[] = 'tâches : ' . $e->getMessage();
            }
        }

        return ['ok' => $erreurs === [], 'cause' => $erreurs === [] ? null : implode(' ; ', $erreurs)];
    }

    /**
     * @param array<string, mixed> $operation
     * @return array{ok:bool,cause:?string}
     */
    private function retourRevenir(array $operation, bool $forcerServices = false): array
    {
        $dossierQuittee = (string) ($operation['dossier_nouvelle'] ?? '');
        $dumpSecurite = (string) ($operation['dump_securite'] ?? '');
        $dumpSecuriteCree = ($operation['dump_securite_cree'] ?? false) === true && $dumpSecurite !== '' && is_file($dumpSecurite);
        $baseModifiee = ($operation['base_modifiee'] ?? false) === true
            || $this->etapeTerminee($operation, 'restauration_base');
        $maintenancePrealable = ($operation['maintenance_prealable'] ?? false) === true;
        $copie = is_string($operation['crontab_sauvegarde'] ?? null) && $operation['crontab_sauvegarde'] !== ''
            ? $operation['crontab_sauvegarde']
            : null;
        $erreurs = [];
        try {
            $actuel = $this->installation->lienCible();
            $servicesARedemarrer = $forcerServices;
            if ($dossierQuittee !== '' && $actuel !== $dossierQuittee) {
                if (is_dir($dossierQuittee)) {
                    $this->installation->basculerLien($dossierQuittee);
                    $servicesARedemarrer = true;
                } else {
                    $erreurs[] = 'bascule : version quittée absente — ' . $dossierQuittee;
                }
            }
            if ($servicesARedemarrer) {
                $this->installation->redemarrerServices();
            }
        } catch (\Throwable $e) {
            $erreurs[] = 'bascule : ' . $e->getMessage();
        }
        if ($baseModifiee && $dumpSecuriteCree) {
            try {
                $this->installation->restaurerBase($dumpSecurite);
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
        try {
            $this->installation->reprendreTaches($copie);
        } catch (\Throwable $e) {
            $erreurs[] = 'tâches : ' . $e->getMessage();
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

    /**
     * Cible poussée par le portail, lue à la dernière vérification. N'est honorée que si cette
     * vérification est récente (une heure) : un portail injoignable ou une cible retirée depuis ne
     * déclenche jamais une mise à jour sur une information périmée.
     *
     * @param array<string, mixed> $etat
     * @return array{version:string,mode:string}|null
     */
    private function cibleDuPortail(array $etat): ?array
    {
        $poussee = $etat['cible_poussee'] ?? null;
        if (!is_array($poussee) || !is_string($poussee['version'] ?? null) || $poussee['version'] === '') {
            return null;
        }
        $verifie = $etat['verifie_le'] ?? null;
        $quand = is_string($verifie) && $verifie !== '' ? strtotime($verifie) : false;
        if ($quand === false || time() - $quand > 3600 || time() - $quand < -60) {
            return null;
        }

        return ['version' => $poussee['version'], 'mode' => ($poussee['mode'] ?? '') === 'immediat' ? 'immediat' : 'nuit'];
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

    /** @return array<string, mixed>|null */
    private function derniereAnnulable(): ?array
    {
        $derniere = $this->lireDerniere();
        if ($derniere === null) {
            return null;
        }
        if (is_string($derniere['revenue_le'] ?? null) && $derniere['revenue_le'] !== '') {
            return null;
        }
        $resultat = $derniere['resultat'] ?? self::RESULTAT_REUSSIE;
        if ($resultat !== self::RESULTAT_REUSSIE) {
            $snapshot = $derniere['derniere_reussie'] ?? null;
            if (!is_array($snapshot)) {
                return null;
            }
            if (is_string($snapshot['revenue_le'] ?? null) && $snapshot['revenue_le'] !== '') {
                return null;
            }

            return $snapshot;
        }

        return $derniere;
    }

    /**
     * L'état dit « en cours » sans opération journalisée n'est qu'un marqueur d'interface laissé
     * par un lancement qui n'a jamais commencé (aucune modification n'a eu lieu) : on l'efface.
     */
    private function nettoyerEtatOrphelin(): void
    {
        $etat = $this->reglages->lireEtat();
        if (($etat['en_cours'] ?? false) !== true) {
            return;
        }
        $etape = is_string($etat['etape'] ?? null) ? $etat['etape'] : '';
        if (!in_array($etape, ['', 'mise à jour demandée', 'retour arrière demandé'], true)) {
            return;
        }
        if ($this->installation->maintenanceActive()) {
            return;
        }
        $pause = $this->reglages->dossier() . '/crontab-pause.json';
        if (is_file($pause)) {
            $decode = json_decode((string) @file_get_contents($pause), true);
            if (is_array($decode) && ($decode['actif'] ?? false) === true) {
                return;
            }
        }
        $this->majEtat(['en_cours' => false, 'etape' => null]);
    }

    /**
     * Crée un journal d'opération neuf (étape « préparation » déjà franchie).
     *
     * @param array<string, mixed> $champs
     * @return array<string, mixed>
     */
    private function nouvelleOperation(string $action, array $champs): array
    {
        $maintenant = $this->horodatage();

        return array_merge([
            'id' => gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)),
            'action' => $action,
            'en_cours' => true,
            'etat' => 'en_cours',
            'etape' => 'preparation',
            'etape_debut' => $maintenant,
            'etapes_terminees' => ['preparation'],
            'debut' => $maintenant,
            'pid' => getmypid(),
            'processus' => Reglages::identiteProcessus(),
            'maintenance_prealable' => false,
            'taches_suspendues' => false,
            'crontab_sauvegarde' => '',
            'migration_lancee' => false,
            'base_modifiee' => false,
            'lien_bascule' => false,
            'dump_cree' => false,
            'dump_securite_cree' => false,
        ], $champs);
    }

    /** @param array<string, mixed> $operation */
    private function ecrireOperation(array $operation): void
    {
        $this->reglages->ecrireOperation($operation);
    }

    /**
     * Journalise l'entrée dans une étape AVANT de l'exécuter (`fsync`).
     *
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $champs
     */
    private function entrerEtape(array &$operation, string $etape, array $champs = []): void
    {
        $operation['etape'] = $etape;
        $operation['etape_debut'] = $this->horodatageOperation();
        foreach ($champs as $cle => $valeur) {
            $operation[$cle] = $valeur;
        }
        $this->ecrireOperation($operation);
    }

    /** @param array<string, mixed> $operation */
    private function terminerEtape(array &$operation, string $etape): void
    {
        $terminees = is_array($operation['etapes_terminees'] ?? null) ? $operation['etapes_terminees'] : [];
        if (!in_array($etape, $terminees, true)) {
            $terminees[] = $etape;
        }
        $operation['etapes_terminees'] = array_values($terminees);
        $operation['etape_fin'] = $this->horodatageOperation();
        $this->ecrireOperation($operation);
    }

    /** @param array<string, mixed> $operation */
    private function etapeTerminee(array $operation, string $etape): bool
    {
        $terminees = $operation['etapes_terminees'] ?? [];

        return is_array($terminees) && in_array($etape, $terminees, true);
    }

    /** @param array<string, mixed> $operation */
    private function finaliserOperation(array &$operation, string $etat, string $issue, string $cause): void
    {
        $operation['en_cours'] = false;
        $operation['etat'] = $etat;
        $operation['issue'] = $issue;
        $operation['fin'] = $this->horodatage();
        if ($cause !== '') {
            $operation['cause'] = $cause;
        }
        $this->ecrireOperation($operation);
    }

    private function horodatageOperation(): string
    {
        return $this->horodatage();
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
        $this->reglages->ecrireJsonAtomique($fichier, $donnees, 0600, false);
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
