<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Config;
use Ged\Instantanes\Horloge;
use Ged\Instantanes\HorlogeSysteme;
use Ged\Securite\JournalAudit;
use Ged\Ui\Build;
use Ged\Ui\Produit;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Sauvegarde complète et cohérente d'une installation K-GED.
 *
 * Une archive datée `.tar.gz` contient : le dump de la base (`mariadb-dump --single-transaction`),
 * le fonds documentaire (fichiers, `.meta.json`, `.ged/`, `.versions/`, `.corbeille/`), la
 * configuration SANS secret en clair et le journal d'audit. Un manifeste porte l'empreinte SHA-256
 * de chaque fichier, la version/build et le nombre de documents.
 *
 * Le garde-fou disque refuse AVANT d'écrire ; la rétention range les archives hors quota sous
 * `.anciennes/` (jamais une suppression silencieuse) ; chaque issue est journalisée et lisible dans
 * le registre de la destination.
 */
final class Sauvegarde
{
    private readonly string $destination;
    private readonly RegistreSauvegardes $registre;
    private readonly Horloge $horloge;

    public function __construct(
        private readonly Config $config,
        ?Dumper $dumper = null,
        ?Horloge $horloge = null,
        ?RegistreSauvegardes $registre = null,
    ) {
        $this->dumper = $dumper ?? new DumperMariaDb($config);
        $this->horloge = $horloge ?? new HorlogeSysteme();
        $this->destination = (new Reglages($config))->destination();
        $this->registre = $registre ?? new RegistreSauvegardes($this->destination);
    }

    private readonly Dumper $dumper;

    public function destination(): string
    {
        return $this->destination;
    }

    /** @return array<string, mixed> */
    public function registre(): array
    {
        return $this->registre->lire();
    }

    /**
     * @return array<string, mixed> entrée du registre (etat = reussie)
     */
    public function lancer(string $auteur = 'systeme'): array
    {
        $travail = rtrim($this->destination, '/\\') . '/.travail-' . bin2hex(random_bytes(6));
        try {
            $this->assurerDossier($this->destination);
            $this->nettoyerTravauxAnciens();
            $reglages = (new Reglages($this->config))->lire();
            $garde = new GardeDisque((float) $reglages['seuil_disque']);
            $garde->verifier($this->destination, $this->tailleFonds() + 10 * 1024 * 1024);
            $this->assurerDossier($travail);

            $this->dumper->produire($this->config, $travail . '/base.sql');
            $this->copierDossier($this->config->chemin('STORAGE_ROOT', 'storage/documents'), $travail . '/documents');

            $modeSecrets = $this->ecrireConfiguration($travail . '/configuration');
            $this->copierJournalAudit($travail . '/journal');
            $documents = $this->compterDocuments($travail . '/documents');

            $manifeste = Manifeste::construire($travail, [
                'base' => (string) $this->config->get('DB_NAME', 'gedv2'),
                'version' => Produit::depuisRacine($this->config->racine())->version,
                'build' => Build::depuisRacine($this->config->racine())->libelle(),
                'documents' => $documents,
                'secrets' => $modeSecrets,
                'auteur' => $auteur,
                'retention' => [
                    'quotidiennes' => (int) $reglages['quotidiennes'],
                    'hebdomadaires' => (int) $reglages['hebdomadaires'],
                    'mensuelles' => (int) $reglages['mensuelles'],
                ],
                'destination' => $this->destination,
            ]);
            Manifeste::ecrire($travail, $manifeste);

            $fichier = $this->nomArchive();
            $archive = rtrim($this->destination, '/\\') . '/' . $fichier;
            Archive::creer($travail, $archive);
            $this->supprimer($travail);

            $entree = [
                'fichier' => $fichier,
                'date' => $this->maintenant()->format('c'),
                'taille' => (int) filesize($archive),
                'documents' => $documents,
                'base' => (string) $this->config->get('DB_NAME', 'gedv2'),
                'version' => (string) $manifeste['version'],
                'build' => (string) $manifeste['build'],
                'secrets' => $modeSecrets,
                'archive_sha256' => hash_file('sha256', $archive),
                'etat' => 'reussie',
            ];
            $this->registre->enregistrerReussite($entree);
            $this->appliquerRetention($reglages, $auteur);
            $this->journaliser('sauvegarde_reussie', $auteur, [
                'archive' => $fichier,
                'taille' => (int) $entree['taille'],
                'documents' => $documents,
                'secrets' => $modeSecrets,
            ]);

            return $entree;
        } catch (Throwable $e) {
            $message = $e->getMessage();
            try {
                $this->registre->enregistrerEchec($message, ['auteur' => $auteur]);
                $this->journaliser('sauvegarde_echec', $auteur, ['cause' => $message]);
            } catch (Throwable $registre) {
                // Le registre peut être inaccessible (destination refusée) : on trace la cause
                // RÉELLE, jamais celle du registre qui la masquerait.
                error_log('[GEDv2 sauvegarde] échec non enregistré : ' . $registre->getMessage()
                    . ' (cause réelle : ' . $message . ')');
            } finally {
                $this->supprimer($travail);
            }
            throw $e instanceof ErreurSauvegarde ? $e : new ErreurSauvegarde('Sauvegarde : ' . $message, 0, $e);
        }
    }

    /**
     * Exécution par le planificateur : une seule sauvegarde par jour, à l'heure configurée (02:00
     * par défaut). La tâche système peut appeler toutes les heures sans créer de doublon.
     *
     * @return array<string, mixed>|null l'entrée créée, ou null si ce n'est pas encore l'heure/le jour
     */
    public function lancerSiDue(string $auteur = 'planificateur'): ?array
    {
        $reglages = (new Reglages($this->config))->lire();
        $fuseau = new DateTimeZone('Europe/Zurich');
        $maintenant = $this->maintenant()->setTimezone($fuseau);
        if ((int) $maintenant->format('G') < (int) $reglages['heure']) {
            return null;
        }
        $derniere = $this->registre->derniereReussite();
        if ($derniere !== null) {
            $date = strtotime((string) ($derniere['date'] ?? ''));
            if ($date !== false) {
                $jour = (new DateTimeImmutable('@' . $date))->setTimezone($fuseau)->format('Y-m-d');
                if ($jour === $maintenant->format('Y-m-d')) {
                    return null;
                }
            }
        }

        return $this->lancer($auteur);
    }

    /**
     * @param array<string, mixed> $reglages
     */
    private function appliquerRetention(array $reglages, string $auteur): void
    {
        $retention = new Retention(
            (int) $reglages['quotidiennes'],
            (int) $reglages['hebdomadaires'],
            (int) $reglages['mensuelles'],
        );
        $etat = $this->registre->lire();
        $reussies = [];
        foreach ($etat['archives'] as $archive) {
            if (($archive['etat'] ?? '') === 'reussie') {
                $reussies[] = ['fichier' => (string) ($archive['fichier'] ?? ''), 'date' => (string) ($archive['date'] ?? '')];
            }
        }
        $gardees = $retention->aConserver($reussies);
        $rangees = 0;
        foreach ($etat['archives'] as &$archive) {
            if (($archive['etat'] ?? '') !== 'reussie') {
                continue;
            }
            $fichier = (string) ($archive['fichier'] ?? '');
            if (in_array($fichier, $gardees, true)) {
                $archive['retention'] = $retention->etiquette((string) ($archive['date'] ?? ''), $reussies);
                continue;
            }
            $source = rtrim($this->destination, '/\\') . '/' . $fichier;
            if ($fichier !== '' && is_file($source)) {
                $anciennes = rtrim($this->destination, '/\\') . '/.anciennes';
                $this->assurerDossier($anciennes);
                if (@rename($source, $anciennes . '/' . $fichier)) {
                    $archive['etat'] = 'ancienne';
                    $archive['ancienne_le'] = $this->maintenant()->format('c');
                    $rangees++;
                } else {
                    $archive['etat'] = 'conservee';
                    $archive['retention'] = 'rangement impossible';
                    error_log('[GEDv2 sauvegarde] archive non rangée en rétention : ' . $source);
                }
            }
        }
        unset($archive);
        $this->registre->remplacerArchives($etat['archives']);
        if ($rangees > 0) {
            $this->journaliser('sauvegarde_retention', $auteur, ['rangees' => $rangees]);
        }
    }

    private function nomArchive(): string
    {
        $base = preg_replace('/[^A-Za-z0-9_.-]+/', '_', (string) $this->config->get('DB_NAME', 'gedv2')) ?: 'gedv2';
        $horodatage = $this->maintenant()->format('Ymd-His');
        $nom = 'kged-' . $base . '-' . $horodatage . '.tar.gz';
        if (is_file(rtrim($this->destination, '/\\') . '/' . $nom)) {
            $nom = 'kged-' . $base . '-' . $horodatage . '-' . bin2hex(random_bytes(2)) . '.tar.gz';
        }

        return $nom;
    }

    private function ecrireConfiguration(string $dossier): string
    {
        $this->assurerDossier($dossier);
        $env = $this->config->racine() . '/.env';
        if (!is_file($env)) {
            file_put_contents($dossier . '/.env', "# Aucun fichier .env sur cette installation.\n");

            return 'aucun';
        }
        $resultat = Secrets::depuisConfig($this->config)->expurger((string) file_get_contents($env));
        file_put_contents($dossier . '/.env', $resultat['contenu']);

        return $resultat['mode'];
    }

    private function copierJournalAudit(string $dossier): void
    {
        $source = $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        if (!is_file($source)) {
            return;
        }
        $this->assurerDossier($dossier);
        if (!copy($source, $dossier . '/audit.ndjson')) {
            throw new ErreurSauvegarde('journal d’audit : copie impossible — ' . $source);
        }
    }

    private function compterDocuments(string $dossier): int
    {
        $nombre = 0;
        if (!is_dir($dossier)) {
            return 0;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dossier, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with(strtolower($f->getFilename()), '.meta.json')) {
                $nombre++;
            }
        }

        return $nombre;
    }

    private function copierDossier(string $source, string $destination): void
    {
        $source = str_replace('\\', '/', $source);
        if (!is_dir($source)) {
            // Un fonds absent est une erreur nommée : une sauvegarde sans documents serait trompeuse.
            throw new ErreurSauvegarde('fonds documentaire introuvable : ' . $source);
        }
        $this->assurerDossier($destination);
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            $absolu = str_replace('\\', '/', $f->getPathname());
            $relatif = ltrim(substr($absolu, strlen($source)), '/');
            $cible = rtrim($destination, '/\\') . '/' . $relatif;
            if ($f->isDir()) {
                $this->assurerDossier($cible);
                continue;
            }
            if (!is_file($absolu)) {
                continue;
            }
            $this->assurerDossier(dirname($cible));
            if (!@copy($absolu, $cible) || filesize($cible) !== filesize($absolu)) {
                throw new ErreurSauvegarde('copie du fonds impossible : ' . $relatif
                    . ' — vérifier l’espace disque, le quota et les droits');
            }
        }
    }

    private function tailleFonds(): int
    {
        $racine = $this->config->chemin('STORAGE_ROOT', 'storage/documents');
        if (!is_dir($racine)) {
            return 0;
        }
        $total = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($racine, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if ($f->isFile()) {
                $total += (int) $f->getSize();
            }
        }

        return $total;
    }

    /** Un dossier de travail abandonné (coupure) n'est jamais une archive : on le retire au passage. */
    private function nettoyerTravauxAnciens(): void
    {
        foreach (glob(rtrim($this->destination, '/\\') . '/.travail-*') ?: [] as $dossier) {
            if (is_dir($dossier) && (time() - (int) filemtime($dossier)) > 86_400) {
                $this->supprimer($dossier);
            }
        }
    }

    private function assurerDossier(string $dossier): void
    {
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurSauvegarde('dossier impossible à créer : ' . $dossier);
        }
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($chemin, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($chemin);
    }

    private function maintenant(): DateTimeImmutable
    {
        $temps = $this->horloge->maintenant();

        return (new DateTimeImmutable('@' . $temps))->setTimezone(new DateTimeZone('Europe/Zurich'));
    }

    /** @param array<string, scalar|null> $contexte */
    private function journaliser(string $action, string $auteur, array $contexte): void
    {
        try {
            (new JournalAudit($this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
                ->ajouter($action, $auteur, $contexte);
        } catch (Throwable $e) {
            // Une sauvegarde ne doit pas être perdue parce que le journal est inaccessible : la
            // cause est tracée, le registre de la destination reste la source de l'écran.
            error_log('[GEDv2 sauvegarde] journal indisponible : ' . $e->getMessage());
        }
    }
}
