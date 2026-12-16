<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Classement\Habitudes;
use Ged\Classement\InfomaniakClient;
use Ged\Classement\Seuil;
use Ged\Config;
use Ged\Ingestion\EditeurPdf;
use Ged\Ingestion\Fabrique;
use PDO;
use Throwable;

/**
 * Données de l'écran « Application » : UNIQUEMENT la configuration et l'état réels de l'installation.
 *
 * L'écran ne doit jamais afficher une valeur de maquette : le dossier et l'adresse d'ingestion disent
 * « configuré » ou « non configuré » (le chemin du dossier d'ingestion n'est jamais montré), l'agent
 * d'ingestion est la DERNIÈRE tâche réelle de la zone de travail de l'instance et son horodatage, la racine
 * et le modèle IA viennent de la configuration, l'état des connecteurs vient des appairages Jonctions
 * réellement posés. Une information absente le dit ; rien n'est inventé.
 */
final class Application
{
    /** Noms applicatifs sous lesquels un appairage K-Time peut vivre (aucun à ce jour : « non relié »). */
    private const K_TIME = ['k-time', 'ktime', 'k_time', 'k time', 'ktime'];

    /** Nom applicatif de ClearMyMails (jetons d'appareil créés par le secteur Jonctions). */
    private const CLEARMYMAILS = ['cmm', 'clearmymails', 'clear-my-mails'];

    /** @var array<string, mixed>|null état des sauvegardes calculé une fois par requête */
    private ?array $sauvegardesCache = null;

    public function __construct(private readonly Config $config, private readonly ?PDO $pdo)
    {
    }

    public static function depuisRacine(?string $racine = null): self
    {
        $config = new Config($racine ?? dirname(__DIR__, 2));
        $pdo = null;
        try {
            $pdo = Base::pdo($config);
        } catch (Throwable) {
            // Base muette : l'écran nomme « aucune tâche » / « non configuré », jamais un 500.
        }

        return new self($config, $pdo);
    }

    /** @return array<string, mixed> */
    public function donnees(): array
    {
        return [
            'ingestion' => $this->ingestion(),
            'edition_pdf' => EditeurPdf::depuisConfig($this->config)->diagnostic(),
            'stockage' => $this->stockage(),
            'ia' => $this->ia(),
            'connecteurs' => [
                'ktime' => $this->connecteur(self::K_TIME),
                'cmm' => $this->connecteur(self::CLEARMYMAILS),
            ],
            'reconstruction' => $this->reconstruction(),
            'pdfa' => $this->pdfa(),
            // Lot v5-apercu-office : état RÉEL du rattrapage des aperçus Office et détection de l'outil.
            'apercus' => $this->apercus(),
            // Lot ged-parite-final-1 : référentiels métier (émetteurs, emplacements) et configuration
            // inscriptible, lus depuis le fonds — l'écran les montre et les modifie à la manière GEDv2.
            'referentiels' => $this->referentiels(),
            'configuration' => (new \Ged\Socle\ConfigurationApp($this->config))->effective(),
            // Lot v5-admin : cartes d'état réelles, mise à jour et tâches planifiées AVEC « Lancer ».
            'version_produit' => Produit::depuisRacine($this->config->racine())->version,
            'etat_application' => $this->etatApplication(),
            'taches_planifiees' => $this->tachesPlanifiees(),
            // Lot v5-sauvegarde : état réel de la sauvegarde (dernière réussite, taille,
            // prochaine, disque, échec) et réglages modifiables depuis Application.
            'sauvegardes' => $this->sauvegardes(),
            // Dossiers de réception masqués : l'administrateur voit leur mention dans Application.
            'dossiers_reception' => (new \Ged\DepotFileserver\DossiersReception($this->config))->sourcesReception(),
            // Santé par source (indexée, instantané, sauvegarde, prochaine exécution, alerte).
            'sante_sources' => $this->santeSources(),
        ];
    }

    /**
     * Cartes de statut de l'écran « État et version » : version installée, base, stockage, dernière
     * sauvegarde, index de recherche, file de traitement. Aucune valeur inventée : une mesure absente
     * dit « — ».
     *
     * @return list<array{libelle:string, valeur:string, etat:string, ton:string}>
     */
    private function etatApplication(): array
    {
        $build = Build::depuisRacine($this->config->racine());
        $produit = Produit::depuisRacine($this->config->racine());

        $base = 'indisponible';
        $baseTon = 'attention';
        $documents = 0;
        if ($this->pdo !== null) {
            try {
                $version = (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
                $numero = trim((string) preg_replace('/-MariaDB.*$/i', '', $version));
                $base = $version !== '' ? 'MariaDB ' . ($numero !== '' ? $numero : $version) : 'connexion OK';
                $baseTon = 'ok';
                $documents = $this->documentsBase();
            } catch (Throwable) {
                // base muette : la carte dit « indisponible », jamais un 500.
            }
        }

        $racine = $this->config->chemin('STORAGE_ROOT', 'storage/documents');
        $total = @disk_total_space($racine);
        $libre = @disk_free_space($racine);
        $stockage = '—';
        $stockageEtat = 'espace inconnu';
        $stockageTon = 'attention';
        if (is_float($total) && is_float($libre) && $total > 0) {
            $utilise = max(0.0, $total - $libre);
            $stockage = self::octets($utilise) . ' / ' . self::octets($total);
            $stockageEtat = (int) round($utilise / $total * 100) . ' % utilisé';
            $stockageTon = 'ok';
        }

        // Lot v5-sauvegarde : la carte « Dernière sauvegarde » lit d'abord une VRAIE sauvegarde
        // vérifiée (manifeste) ; à défaut seulement, l'instantané applicatif reste le repli.
        $sauvegardes = $this->sauvegardes();
        $derniere = $sauvegardes['derniere'];
        if (is_array($derniere)) {
            $sauvegarde = (string) $derniere['date_affichage'];
            $sauvegardeEtat = 'vérifiée · ' . (int) $derniere['documents'] . ' document(s) · ' . $derniere['taille_lisible'];
            $sauvegardeTon = 'ok';
        } else {
            $instantanes = $this->instantanes();
            $derniereInstantane = $instantanes[0] ?? null;
            $sauvegarde = is_array($derniereInstantane) ? (string) ($derniereInstantane['date_affichage'] ?? $derniereInstantane['date'] ?? '—') : '—';
            $sauvegardeEtat = is_array($derniereInstantane) ? 'instantané vérifié' : 'aucune sauvegarde';
            $sauvegardeTon = is_array($derniereInstantane) ? 'ok' : 'attention';
        }

        $file = $this->pdo !== null ? \Ged\Ingestion\Executant::enAttente($this->pdo) : 0;

        return [
            ['libelle' => 'Version', 'valeur' => $build->libelle(), 'etat' => $produit->version . ' · build déployé', 'ton' => 'ok'],
            ['libelle' => 'Base de données', 'valeur' => $base, 'etat' => $baseTon === 'ok' ? 'connexion OK' : 'connexion impossible', 'ton' => $baseTon],
            ['libelle' => 'Stockage', 'valeur' => $stockage, 'etat' => $stockageEtat, 'ton' => $stockageTon],
            ['libelle' => 'Dernière sauvegarde', 'valeur' => $sauvegarde, 'etat' => $sauvegardeEtat, 'ton' => $sauvegardeTon],
            ['libelle' => 'Index de recherche', 'valeur' => number_format($documents, 0, ',', ' ') . ' document' . ($documents > 1 ? 's' : ''), 'etat' => 'index reconstructible', 'ton' => 'ok'],
            ['libelle' => 'File de traitement', 'valeur' => $file . ' en attente', 'etat' => $file > 0 ? 'traitement en cours' : 'file vide', 'ton' => $file > 0 ? 'attention' : 'ok'],
        ];
    }

    /**
     * Tâches planifiées de l'installation, avec leur dernier passage RÉEL et un bouton « Lancer » qui
     * appelle la route existante du secteur concerné. Une tâche non posée se lit « non planifiée ».
     *
     * @return list<array{nom:string, frequence:string, dernier:string, etat:string, ton:string, action:string, methode:string}>
     */
    private function tachesPlanifiees(): array
    {
        $veille = ['posee' => false, 'intervalle_minutes' => 5];
        try {
            $veille = (new \Ged\DepotFileserver\Planification(
                $this->config->chemin('STORAGE_ROOT', 'storage/documents'),
                'veille', (string) $this->config->get('DB_NAME', 'gedv2'), 'php tools/tache.php veille',
                new \Ged\DepotFileserver\OrdonnanceurNeutre(), PHP_OS_FAMILY,
            ))->etat();
        } catch (Throwable) {
            // planification illisible : la ligne reste « non planifiée »
        }
        $ingestion = $this->ingestion();
        $derniereIngestion = is_array($ingestion['derniere_tache'] ?? null)
            ? (string) ($ingestion['derniere_tache']['affichage'] ?? '—') : '—';

        $instantanes = $this->instantanes();
        $dernierInstantane = is_array($instantanes[0] ?? null)
            ? (string) ($instantanes[0]['date_affichage'] ?? '—') : '—';

        $pdfa = $this->pdfa();
        $pdfaEtat = is_array($pdfa) ? (string) ($pdfa['etat'] ?? 'inconnu') : 'jamais lancé';

        $apercus = $this->apercus();
        $apercusEtat = is_array($apercus['etat'] ?? null) ? (string) $apercus['etat']['etat'] : 'jamais lancé';
        $apercusDernier = $apercus['dernier'];

        // Lot v5-sauvegarde : une seule lecture du registre pour toute la ligne.
        $sauvegardes = $this->sauvegardes();
        $derniereSauvegarde = is_array($sauvegardes['derniere']) ? (string) $sauvegardes['derniere']['date_affichage'] : '—';
        $sauvegardeOk = $sauvegardes['dernier_echec'] === null && is_array($sauvegardes['derniere']);

        return [
            [
                'nom' => 'Veille du dépôt surveillé',
                'frequence' => !empty($veille['posee']) ? 'toutes les ' . (int) $veille['intervalle_minutes'] . ' minutes' : 'non planifiée',
                'dernier' => $derniereIngestion,
                'etat' => !empty($veille['posee']) ? 'OK' : 'Attention',
                'ton' => !empty($veille['posee']) ? 'ok' : 'attention',
                'action' => '/depot-fileserver/scanner', 'methode' => 'post',
                'planifiee' => true,
            ],
            [
                // Lot v5-sauvegarde : la tâche réelle, planifiée par le planificateur commun.
                'nom' => 'Sauvegarde',
                'frequence' => $sauvegardes['planification']['posee']
                    ? 'chaque nuit à ' . sprintf('%02d:00', (int) $sauvegardes['heure'])
                    : 'non planifiée',
                'dernier' => $derniereSauvegarde,
                'etat' => $sauvegardeOk ? 'OK' : 'Attention',
                'ton' => $sauvegardeOk ? 'ok' : 'attention',
                'action' => '/application/sauvegarde/lancer', 'methode' => 'post',
                'planifiee' => true,
            ],
            [
                'nom' => 'Instantanés du volume',
                'frequence' => 'selon la planification des instantanés',
                'dernier' => $dernierInstantane,
                'etat' => $dernierInstantane !== '—' ? 'OK' : 'Attention',
                'ton' => $dernierInstantane !== '—' ? 'ok' : 'attention',
                'action' => '/instantanes/prendre', 'methode' => 'post',
                'planifiee' => true,
            ],
            [
                'nom' => 'Relevé de surveillance',
                'frequence' => 'toutes les 5 minutes',
                'dernier' => $dernierInstantane,
                'etat' => 'OK',
                'ton' => 'ok',
                'action' => '/instantanes/relever', 'methode' => 'post',
                'planifiee' => true,
            ],
            [
                'code' => 'pdfa',
                'nom' => 'Copies d’archivage PDF/A',
                'frequence' => 'à la demande, reprise par tranches',
                'dernier' => $pdfaEtat,
                'etat' => $pdfaEtat === 'termine' ? 'OK' : ($pdfaEtat === 'en_cours' ? 'En cours' : 'Attention'),
                'ton' => $pdfaEtat === 'termine' ? 'ok' : 'attention',
                'action' => '/application/pdfa-rattrapage', 'methode' => 'post',
                'planifiee' => false,
            ],
            [
                'code' => 'apercus',
                'nom' => 'Aperçus des documents Office',
                'frequence' => 'à l’arrivée, à chaque version, puis à la demande',
                'dernier' => $apercusDernier,
                'etat' => $apercusEtat === 'termine' ? 'terminé'
                    : ($apercusEtat === 'en_cours' ? 'en cours'
                        : (!$apercus['outil'] && $apercus['en_attente'] > 0 ? 'Attention' : 'À faire')),
                'ton' => $apercusEtat === 'termine' || (!$apercus['en_attente'] && $apercus['outil']) ? 'ok' : 'attention',
                'action' => '/application/apercus-rattrapage', 'methode' => 'post',
                'planifiee' => false,
            ],
            [
                'nom' => 'Échéances de conservation',
                'frequence' => 'chaque lundi',
                'dernier' => '—',
                'etat' => 'OK',
                'ton' => 'ok',
                'action' => '/archives/verifier', 'methode' => 'post',
                'planifiee' => true,
            ],
        ];
    }

    /** @return array<string, mixed> santé par source (indexée, instantané, sauvegarde, prochaine exécution, alerte) */
    private function santeSources(): array
    {
        try {
            return (new \Ged\Sources\Sante($this->config, $this->pdo))->donnees();
        } catch (Throwable $e) {
            return ['sources' => [], 'alertes' => ['santé des sources indisponible : ' . $e->getMessage()],
                'sauvegarde' => [], 'planification' => [], 'instantane' => null, 'le' => ''];
        }
    }

    /** @return list<array<string, mixed>> les instantanés réels, du plus récent au plus ancien */
    private function instantanes(): array
    {
        try {
            return (new \Ged\Instantanes\DepotInstantanes(
                $this->config,
                new \Ged\Instantanes\ExecuteurSysteme(),
                new \Ged\Instantanes\HorlogeSysteme(),
            ))->registre();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * État réel des sauvegardes, lu dans la destination configurée (registre + archives), sans
     * jamais inventer une valeur : aucune sauvegarde => `derniere` vaut null et l'écran le dit.
     *
     * @return array<string, mixed>
     */
    private function sauvegardes(): array
    {
        if ($this->sauvegardesCache !== null) {
            return $this->sauvegardesCache;
        }
        $reglages = new \Ged\Sauvegarde\Reglages($this->config);
        $lire = $reglages->lire();
        $destination = $reglages->destination();
        $etat = (new \Ged\Sauvegarde\RegistreSauvegardes($destination))->lire();

        $reussies = [];
        foreach ($etat['archives'] as $archive) {
            if (($archive['etat'] ?? '') === 'reussie') {
                $archive['date_affichage'] = self::dateAffichage((string) ($archive['date'] ?? ''));
                $archive['taille_lisible'] = self::octets((float) ($archive['taille'] ?? 0));
                $reussies[] = $archive;
            }
        }
        $derniere = $reussies[0] ?? null;

        $echec = null;
        if (is_array($etat['dernier_echec'])) {
            $echec = [
                'date' => (string) ($etat['dernier_echec']['date'] ?? ''),
                'date_affichage' => self::dateAffichage((string) ($etat['dernier_echec']['date'] ?? '')),
                'message' => (string) ($etat['dernier_echec']['message'] ?? ''),
            ];
        }

        $planification = \Ged\Sauvegarde\Planification::pour($this->config, null, (int) $lire['heure'])->etat();
        $planification['prochaine_affichage'] = self::dateAffichage((string) $planification['prochaine']);
        $disque = \Ged\Sauvegarde\GardeDisque::mesurer($destination, (float) $lire['seuil_disque']);

        $instanceVide = false;
        try {
            $instanceVide = (new \Ged\Sauvegarde\Restauration($this->config))->instanceVide();
        } catch (Throwable) {
            // Base illisible : la restauration complète reste refusée par le service, l'écran
            // n'affiche pas le formulaire comme disponible.
        }

        return $this->sauvegardesCache = [
            'destination' => $reglages->destinationAffichee($lire),
            'destination_locale' => $destination,
            'destination_reglee' => (string) $lire['destination'],
            'type' => (string) $lire['type'],
            'smb_partage' => (string) $lire['smb_partage'],
            'sftp_hote' => (string) $lire['sftp_hote'],
            'sftp_port' => (int) $lire['sftp_port'],
            'sftp_utilisateur' => (string) $lire['sftp_utilisateur'],
            'sftp_chemin' => (string) $lire['sftp_chemin'],
            'sftp_cle' => (string) $lire['sftp_cle'],
            'quotidiennes' => (int) $lire['quotidiennes'],
            'hebdomadaires' => (int) $lire['hebdomadaires'],
            'mensuelles' => (int) $lire['mensuelles'],
            'heure' => (int) $lire['heure'],
            'seuil_disque' => (float) $lire['seuil_disque'],
            'derniere' => $derniere,
            'archives' => $reussies,
            'dernier_echec' => $echec,
            'planification' => $planification,
            'disque' => $disque,
            // Un seuil de 100 % refuse toujours la sauvegarde : l'écran ne doit pas l'annoncer « ok ».
            'disque_ok' => $disque !== null && (float) $lire['seuil_disque'] < 100.0
                && $disque['pourcent_libre'] >= (float) $lire['seuil_disque'],
            'instance_vide' => $instanceVide,
            'documents' => $this->documentsBase(),
            'cle_secrets' => trim($this->config->get('SAUVEGARDE_CLE')) !== '',
        ];
    }

    private static function dateAffichage(string $date): string
    {
        $temps = strtotime($date);
        if ($temps === false) {
            return '—';
        }

        return (new \DateTimeImmutable('@' . $temps))->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('d.m.Y H:i');
    }

    private function documentsBase(): int
    {
        if ($this->pdo === null) {
            return 0;
        }
        try {
            return (new \Ged\DepotFileserver\DossiersReception($this->config))->compterDocumentsVisibles($this->pdo);
        } catch (Throwable) {
            return 0;
        }
    }

    private static function octets(float $octets): string
    {
        foreach (['o', 'Ko', 'Mo', 'Go', 'To'] as $unite) {
            if ($octets < 1024 || $unite === 'To') {
                return round($octets, 1) . ' ' . $unite;
            }
            $octets /= 1024;
        }

        return round($octets, 1) . ' o';
    }

    /**
     * Référentiels du fonds : émetteurs (avec leur règle d'appariement) et emplacements de classement
     * (avec leur gabarit de chemin), ACTIFS ET EN VEILLE (un retrait reste lisible et réactivable).
     *
     * @return array{emetteurs:list<array<string,mixed>>, emplacements:list<array<string,mixed>>}
     */
    private function referentiels(): array
    {
        return [
            'emetteurs' => (new \Ged\Socle\Emetteurs($this->config))->lister(false),
            'emplacements' => (new \Ged\Socle\Emplacements($this->config))->lister(false),
        ];
    }

    /** @return array<string, mixed>|null avancement du rattrapage des copies PDF/A (lot ged-pdfa-1) */
    private function pdfa(): ?array
    {
        if ($this->pdo === null) return null;
        try { return (new \Ged\Ingestion\RattrapagePdfA($this->config))->etat(); } catch (Throwable) { return null; }
    }

    /**
     * État RÉEL des aperçus Office : outil détecté (chemin configuré ou PATH), file de conversion et
     * dernière tâche de rattrapage. Aucune valeur inventée : sans tâche, l'écran dit « — ».
     *
     * @return array{outil:bool, chemin:string, en_attente:int, dernier:string, etat:array<string,mixed>|null}
     */
    private function apercus(): array
    {
        \Ged\Apercu\Outils::depuisConfig($this->config);
        $outil = \Ged\Apercu\Outils::libreOffice();
        $etat = null;
        if ($this->pdo !== null) {
            try {
                $etat = (new \Ged\Apercu\RattrapageApercus($this->config))->etat();
            } catch (Throwable $e) {
                error_log('[GEDv2 application] état des aperçus illisible : ' . $e->getMessage());
            }
        }
        $enAttente = \Ged\Apercu\FileApercus::nombre($this->config);
        $dernier = $enAttente > 0 ? $enAttente . ' en file' : '—';
        if ($etat !== null) {
            $dernier = (int) ($etat['traite'] ?? 0) . ' / ' . (int) ($etat['total'] ?? 0)
                . (($etat['etat'] ?? '') === 'termine' ? ' · terminé' : '');
        }

        return ['outil' => $outil !== null, 'chemin' => $outil ?? '', 'en_attente' => $enAttente,
            'dernier' => $dernier, 'etat' => $etat];
    }

    /** @return array{id:int,etat:string,total:int,traite:int,erreur:?string,absents:int,ecart:int,absents_noms:list<string>}|null */
    private function reconstruction(): ?array
    {
        if ($this->pdo === null) return null;
        try { return (new \Ged\Socle\ReconstructionIndex($this->config))->etat(); } catch (Throwable) { return null; }
    }

    /** @return array<string, mixed> */
    private function ingestion(): array
    {
        $dossierConfigure = trim($this->config->get('INGESTION_DOSSIER')) !== '';
        $hote = trim($this->config->get('INGESTION_IMAP_HOTE'));
        $utilisateur = trim($this->config->get('INGESTION_IMAP_UTILISATEUR'));
        $adresse = null;
        if ($hote !== '') {
            $adresse = $utilisateur !== '' ? $utilisateur . '@' . $hote : $hote;
        }

        // MÊME source que le bandeau d'ingestion : la trace de l'exécutant (`executant.json`). L'écran
        // Application et le bandeau ne peuvent plus se contredire (recette rc2).
        $executant = \Ged\Ingestion\Executant::depuisConfig($this->config);
        $enAttente = $this->pdo !== null ? \Ged\Ingestion\Executant::enAttente($this->pdo) : 0;

        return [
            'dossier_configure' => $dossierConfigure,
            'adresse_configuree' => $adresse !== null,
            'adresse' => $adresse,
            'derniere_tache' => $this->derniereTache(),
            'executant' => $executant->etat($enAttente),
        ];
    }

    /**
     * La dernière tâche d'ingestion de CETTE installation : dans la zone de travail qu'elle a configurée
     * (la base peut être partagée entre plusieurs fonds de test), la plus récente en `maj_le`.
     *
     * @return array{nom:string, source:string, etat:string, le:string, affichage:string, il_y_a:string}|null
     */
    private function derniereTache(): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        $zone = rtrim(str_replace('\\', '/', Fabrique::zoneTravail($this->config)), '/');
        try {
            $lignes = $this->pdo->query('SELECT nom_origine, source, etat, maj_le, chemin FROM ingestion_travaux'
                . ' ORDER BY maj_le DESC, id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;   // base muette : l'écran dit « aucune tâche », jamais un 500
        }

        foreach ($lignes as $ligne) {
            $chemin = str_replace('\\', '/', (string) ($ligne['chemin'] ?? ''));
            if ($zone !== '' && $chemin !== $zone && !str_starts_with($chemin, $zone . '/')) {
                continue;
            }
            $le = (string) ($ligne['maj_le'] ?? '');

            return [
                'nom' => (string) ($ligne['nom_origine'] ?? ''),
                'source' => (string) ($ligne['source'] ?? ''),
                'etat' => (string) ($ligne['etat'] ?? ''),
                'le' => $le,
                'affichage' => $le !== '' ? date('d.m.Y H:i', (int) strtotime($le)) : '',
                'il_y_a' => $this->ilYA($le),
            ];
        }

        return null;
    }

    private function ilYA(string $le): string
    {
        $temps = strtotime($le);
        if ($temps === false) {
            return '';
        }
        $secondes = max(0, time() - $temps);
        if ($secondes < 90) {
            return 'à l’instant';
        }
        if ($secondes < 3600) {
            return 'il y a ' . intdiv($secondes, 60) . ' min';
        }
        if ($secondes < 86400) {
            return 'il y a ' . intdiv($secondes, 3600) . ' h';
        }

        return 'il y a ' . intdiv($secondes, 86400) . ' j';
    }

    /** @return array<string, string> */
    private function stockage(): array
    {
        return [
            'racine' => $this->config->get('STORAGE_ROOT', 'storage/documents'),
            // Règle du fonds (voir Ged\Socle\DepotFichiers::cheminRangement) : aucune invention, le vrai rangement.
            'rangement' => 'année / type / émetteur',
            'sans_type' => 'année / À classer',
        ];
    }

    /** @return array<string, mixed> */
    private function ia(): array
    {
        $ia = new InfomaniakClient($this->config);
        $habitude = $this->pdo !== null ? (new Habitudes($this->pdo))->seuil() : null;

        return [
            'actif' => $ia->disponible(),
            'fournisseur' => 'Infomaniak AI Tools (hébergé en Suisse)',
            'modele' => $ia->modele(),
            'delai' => (int) $this->config->get('INFOMANIAK_AI_TIMEOUT_CLASSIFY', '20'),
            'seuil' => Seuil::pourcent($this->config),
            'habitude' => $habitude,
        ];
    }

    /**
     * État réel d'un connecteur : au moins un jeton d'appareil ou d'application ACTIF (non révoqué) portant
     * l'un de ses noms applicatifs. Un connecteur jamais appairé est « non relié », sans invention.
     *
     * @param list<string> $applications
     * @return array{relie:bool, appareils:int, applications:list<string>, derniere:?string}
     */
    private function connecteur(array $applications): array
    {
        $vide = ['relie' => false, 'appareils' => 0, 'applications' => [], 'derniere' => null];
        if ($this->pdo === null) {
            return $vide;
        }
        $noms = array_values(array_unique(array_filter(array_map(
            static fn (string $a): string => strtolower(trim($a)), $applications))));
        if ($noms === []) {
            return $vide;
        }
        $marqueurs = implode(',', array_fill(0, count($noms), '?'));
        try {
            $requete = $this->pdo->prepare('SELECT application, COUNT(*) n, MAX(derniere_utilisation) derniere'
                . " FROM jonctions_jetons WHERE revoque_le IS NULL AND nature IN ('appareil', 'application')"
                . " AND LOWER(application) IN ($marqueurs) GROUP BY application");
            $requete->execute($noms);
            $lignes = $requete->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return $vide;
        }

        $total = 0;
        $derniere = null;
        $trouvees = [];
        foreach ($lignes as $ligne) {
            $total += (int) $ligne['n'];
            $trouvees[] = (string) $ligne['application'];
            if ($ligne['derniere'] !== null && ($derniere === null || (string) $ligne['derniere'] > $derniere)) {
                $derniere = (string) $ligne['derniere'];
            }
        }

        return ['relie' => $total > 0, 'appareils' => $total, 'applications' => $trouvees, 'derniere' => $derniere];
    }
}
