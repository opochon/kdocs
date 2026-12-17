<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

use Closure;
use Ged\Base;
use Ged\Config;
use Ged\Migrations\RestaurationTables;
use Ged\Sauvegarde\DumperMariaDb;
use Ged\Sauvegarde\Processus;
use Ged\Sauvegarde\RestaurateurMariaDb;
use Ged\Socle\BaseYii;
use Ged\Ui\Build;
use Ged\Ui\Produit;

/**
 * Opérations système de la mise à jour d'une instance : chemins de versions, disque, maintenance,
 * tâches planifiées, bascule du lien, sauvegarde/restauration de la base, redémarrage des services.
 *
 * La mise à jour ne lit ni n'écrit JAMAIS dans les sources montées ni dans le fonds documentaire :
 * seuls le code sous `/opt/kged`, la base de l'instance, ses réglages (`/etc/kged/instance.env`) et
 * son dossier technique `$MAJ_DOSSIER` (hors fonds) sont touchés.
 */
final class Installation
{
    /** @var Closure(string): (int|float|false)|null */
    private readonly ?Closure $espaceLibre;

    /** @var (Closure(list<string>, ?string, int): array{code:int,sortie:string,erreur:string})|null */
    private readonly ?Closure $executeur;

    /**
     * @param (Closure(string): (int|float|false))|null $espaceLibre
     * @param (Closure(list<string>, ?string, int): array{code:int,sortie:string,erreur:string})|null $executeur
     */
    public function __construct(
        private readonly Config $config,
        private readonly Reglages $reglages,
        ?Closure $espaceLibre = null,
        ?Closure $executeur = null,
    ) {
        $this->espaceLibre = $espaceLibre;
        $this->executeur = $executeur;
    }

    public function versionCourante(): string
    {
        $courant = $this->reglages->courant();
        if (is_link($courant)) {
            $cible = readlink($courant);
            if (is_string($cible)) {
                $cible = rtrim($cible, '/\\');
                if ($cible !== '') {
                    $version = basename($cible);
                    if ($version !== '.' && $version !== '..') {
                        return $version;
                    }
                }
            }
        }

        return Produit::depuisRacine($this->config->racine())->version;
    }

    public function dossierVersion(string $version): string
    {
        if (preg_match('/^[A-Za-z0-9._+-]+$/', $version) !== 1 || $version === '.' || $version === '..') {
            throw ErreurMiseAJour::refus('version', 'nom de version refusé : ' . $version);
        }

        return $this->reglages->opt() . '/' . $version;
    }

    public function lireVersionProduit(string $dossier): string
    {
        $fichier = rtrim($dossier, '/\\') . '/produit.json';
        $donnees = is_file($fichier) ? json_decode((string) file_get_contents($fichier), true) : null;
        $version = is_array($donnees) && is_string($donnees['version'] ?? null) ? trim($donnees['version']) : '';
        if ($version === '') {
            throw new ErreurMiseAJour('produit.json illisible dans ' . $dossier, 'version');
        }

        return $version;
    }

    /**
     * Contrôle l'espace libre de TOUTES les destinations réellement écrites (nouvelle version
     * sous `MAJ_OPT`, archive téléchargée, dump de sauvegarde, et volume de données MariaDB pour
     * la migration) AVANT de commencer. Refus nommé si insuffisant, ou mesure illisible.
     *
     * Plusieurs destinations peuvent partager un même volume : leurs besoins sont alors additionnés
     * avant comparaison, pour ne pas accepter un volume qui ne porterait qu'une partie des écritures.
     */
    public function verifierEspaceDisque(int $tailleArchive, int $tailleExtraite, int $tailleDump, ?int $simule = null): void
    {
        $opt = $this->reglages->opt();
        $dossier = $this->reglages->dossier();
        $archives = $dossier . '/archives';
        $sauvegardes = $dossier . '/sauvegardes';
        $this->assurerDossier($dossier);
        $this->assurerDossier($archives);
        $this->assurerDossier($sauvegardes);
        $simule ??= $this->reglages->espaceLibreSimule();
        $besoinArchive = max(0, $tailleArchive);
        $besoinDump = max(0, $tailleDump);
        $besoinVersion = max(0, $tailleExtraite);
        $besoinTotal = $besoinArchive + $besoinDump + $besoinVersion;
        $datadir = $this->dossierDonneesBase();
        $detail = 'archive ' . self::octets($tailleArchive) . ', dump ' . self::octets($tailleDump)
            . ', nouvelle version ' . self::octets($tailleExtraite)
            . ($datadir !== null ? ', base ' . self::octets($besoinDump) : '');

        if ($simule !== null) {
            if ($simule < $besoinTotal + ($datadir !== null ? $besoinDump : 0)) {
                throw ErreurMiseAJour::refus(
                    'espace disque',
                    'espace disque insuffisant : il faut ' . self::octets($besoinTotal + ($datadir !== null ? $besoinDump : 0))
                    . ' (' . $detail . '), il ne reste que ' . self::octets($simule)
                    . ' — mise à jour refusée avant toute modification',
                );
            }

            return;
        }

        /** @var array<string, array{chemins:list<string>, besoin:int}> $volumes */
        $volumes = [];
        $destinations = $this->besoinsParDestination($tailleArchive, $tailleExtraite, $tailleDump);
        foreach ($destinations as $chemin => $besoin) {
            $stat = @stat($chemin);
            $cle = is_array($stat) ? 'dev:' . (string) $stat['dev'] : 'chemin:' . $chemin;
            if (!isset($volumes[$cle])) {
                $volumes[$cle] = ['chemins' => [], 'besoin' => 0];
            }
            $volumes[$cle]['chemins'][] = $chemin;
            $volumes[$cle]['besoin'] += $besoin;
        }
        foreach ($volumes as $volume) {
            $cheminMesure = $volume['chemins'][0];
            $libre = $this->mesurerEspace($cheminMesure);
            if ($libre < $volume['besoin']) {
                throw ErreurMiseAJour::refus(
                    'espace disque',
                    'espace disque insuffisant : il faut ' . self::octets($volume['besoin'])
                    . ' (' . $detail . '), il ne reste que ' . self::octets($libre)
                    . ' sur ' . $cheminMesure . ' — mise à jour refusée avant toute modification',
                );
            }
        }
    }

    /**
     * Destinations réellement écrites par une mise à jour et octets nécessaires sur chacune :
     * nouvelle version sous `MAJ_OPT`, archive téléchargée, dump de sauvegarde, et volume de
     * données MariaDB (migration).
     *
     * @return array<string, int>
     */
    public function besoinsParDestination(int $tailleArchive, int $tailleExtraite, int $tailleDump): array
    {
        $dossier = $this->reglages->dossier();
        $destinations = [
            $this->reglages->opt() => max(0, $tailleExtraite),
            rtrim($dossier, '/\\') . '/archives' => max(0, $tailleArchive),
            rtrim($dossier, '/\\') . '/sauvegardes' => max(0, $tailleDump),
        ];
        $datadir = $this->dossierDonneesBase();
        if ($datadir !== null) {
            $destinations[$datadir] = max(0, $tailleDump);
        }

        return $destinations;
    }

    /** Volume de données de MariaDB (destination des écritures de migration), s'il est lisible. */
    public function dossierDonneesBase(): ?string
    {
        try {
            $pdo = Base::pdo($this->config);
            $requete = $pdo->query('SELECT @@datadir');
            $valeur = $requete === false ? false : $requete->fetchColumn();
            if (is_string($valeur) && $valeur !== '' && is_dir($valeur)) {
                return rtrim($valeur, '/\\');
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    public function mesurerEspace(string $chemin): int
    {
        $valeur = $this->espaceLibre !== null ? ($this->espaceLibre)($chemin) : @disk_free_space($chemin);
        if (!is_int($valeur) && !is_float($valeur)) {
            throw ErreurMiseAJour::refus('espace disque', 'espace disque illisible pour ' . $chemin . ' — mise à jour refusée');
        }
        if ($valeur < 0) {
            throw ErreurMiseAJour::refus('espace disque', 'espace disque négatif pour ' . $chemin . ' — mise à jour refusée');
        }

        return (int) $valeur;
    }

    /** Estimation du dump : taille des tables + 20 % + 2 Mo (le dump SQL est plus verbeux que les données). */
    public function tailleDumpEstimee(): int
    {
        try {
            $pdo = Base::pdo($this->config);
            $requete = $pdo->prepare(
                'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()',
            );
            $requete->execute();
            $octets = (int) $requete->fetchColumn();
        } catch (\Throwable) {
            $octets = 0;
        }

        return max(2 * 1024 * 1024, (int) ceil($octets * 1.2) + 2 * 1024 * 1024);
    }

    public function maintenanceActive(): bool
    {
        return is_file($this->reglages->cheminMaintenance());
    }

    public function activerMaintenance(string $message): void
    {
        $this->reglages->assurerDossier();
        $fichier = $this->reglages->cheminMaintenance();
        if (file_put_contents($fichier, $message . "\n", LOCK_EX) === false) {
            throw new ErreurMiseAJour('maintenance : écriture du témoin impossible', 'maintenance');
        }
        @chmod($fichier, 0644);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($fichier, 'www-data');
            @chgrp($fichier, 'www-data');
        }
    }

    public function desactiverMaintenance(): void
    {
        $fichier = $this->reglages->cheminMaintenance();
        if (is_file($fichier)) {
            @unlink($fichier);
        }
    }

    /**
     * Lignes du crontab de l'instance à suspendre pendant une mise à jour : tout ce qui est marqué
     * K-GED/GEDv2, SAUF la vérification et la tâche de mise à jour elles-mêmes.
     *
     * @param list<string> $lignes
     * @return list<string>
     */
    public static function lignesTaches(array $lignes): array
    {
        $taches = [];
        foreach ($lignes as $ligne) {
            if ($ligne === '' || str_starts_with(ltrim($ligne), '#')) {
                continue;
            }
            $marquee = str_contains($ligne, '# K-GED') || str_contains($ligne, '# GEDv2 veille');
            if ($marquee && !str_contains($ligne, 'mise-a-jour.php')) {
                $taches[] = $ligne;
            }
        }

        return $taches;
    }

    /**
     * Suspend les tâches K-GED du crontab. IDEMPOTENT : si une suspension est déjà active, elle
     * est conservée telle quelle (jamais écrasée par une liste vide). Une copie horodatée du
     * crontab complet est prise AVANT toute modification, pour la reprise après arrêt brutal.
     *
     * @return array{nombre:int,fichier:string,sauvegarde:string,deja_suspendues:bool}
     */
    public function suspendreTaches(?string $identifiant = null): array
    {
        $fichier = $this->reglages->dossier() . '/crontab-pause.json';
        $existant = $this->lireJson($fichier);
        if (is_array($existant) && ($existant['actif'] ?? false) === true) {
            $lignesExistantes = [];
            foreach ((array) ($existant['lignes'] ?? []) as $ligne) {
                if (is_string($ligne) && $ligne !== '') {
                    $lignesExistantes[] = $ligne;
                }
            }
            $copie = is_string($existant['sauvegarde'] ?? null) ? $existant['sauvegarde'] : '';

            return [
                'nombre' => count($lignesExistantes),
                'fichier' => $fichier,
                'sauvegarde' => $copie,
                'deja_suspendues' => true,
            ];
        }
        $utilisateur = $this->reglages->utilisateurCron();
        $lignes = $this->lireCrontab($utilisateur);
        $taches = self::lignesTaches($lignes);
        $suffixe = $identifiant !== null && preg_match('/^[A-Za-z0-9._-]+$/', $identifiant) === 1
            ? $identifiant
            : gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $copie = $this->reglages->dossier() . '/crontab-avant-' . $suffixe . '.json';
        while (file_exists($copie)) {
            $copie = $this->reglages->dossier() . '/crontab-avant-' . $suffixe . '-' . bin2hex(random_bytes(2)) . '.json';
        }
        $this->ecrireJson0600($copie, [
            'utilisateur' => $utilisateur,
            'lignes' => $lignes,
            'taches' => $taches,
            'copie_le' => gmdate(DATE_ATOM),
        ]);
        $etat = [
            'utilisateur' => $utilisateur,
            'lignes' => $taches,
            'sauvegarde' => $copie,
            'pause_le' => gmdate(DATE_ATOM),
            'actif' => $taches !== [],
        ];
        $this->ecrireJson0600($fichier, $etat);
        if ($taches === []) {
            return ['nombre' => 0, 'fichier' => $fichier, 'sauvegarde' => $copie, 'deja_suspendues' => false];
        }
        $restantes = array_values(array_filter(
            $lignes,
            static fn (string $ligne): bool => !in_array($ligne, $taches, true),
        ));
        $this->ecrireCrontab($utilisateur, $restantes);

        return ['nombre' => count($taches), 'fichier' => $fichier, 'sauvegarde' => $copie, 'deja_suspendues' => false];
    }

    /**
     * Reprend les tâches suspendues. Utilise la copie `crontab-pause.json` si elle est active,
     * sinon la copie complète prise avant la mise à jour (`$copie`) pour ne jamais perdre les
     * tâches après un arrêt brutal. Ne supprime ni la copie ni le journal.
     */
    public function reprendreTaches(?string $copie = null): int
    {
        $fichier = $this->reglages->dossier() . '/crontab-pause.json';
        $decode = $this->lireJson($fichier);
        $actif = is_array($decode) && ($decode['actif'] ?? false) === true;
        $utilisateur = is_array($decode) && is_string($decode['utilisateur'] ?? null)
            ? $decode['utilisateur']
            : $this->reglages->utilisateurCron();
        $aReprendre = [];
        if ($actif) {
            foreach ((array) ($decode['lignes'] ?? []) as $ligne) {
                if (is_string($ligne) && $ligne !== '') {
                    $aReprendre[] = $ligne;
                }
            }
        }
        if ($aReprendre === [] && $copie !== null && $copie !== '' && is_file($copie)) {
            $sauvegarde = $this->lireJson($copie);
            if (is_array($sauvegarde)) {
                if (is_string($sauvegarde['utilisateur'] ?? null) && $sauvegarde['utilisateur'] !== '') {
                    $utilisateur = $sauvegarde['utilisateur'];
                }
                $lignesCopie = [];
                foreach ((array) ($sauvegarde['lignes'] ?? []) as $ligne) {
                    if (is_string($ligne) && $ligne !== '') {
                        $lignesCopie[] = $ligne;
                    }
                }
                $aReprendre = self::lignesTaches($lignesCopie);
            }
        }
        if (!$actif && $aReprendre === []) {
            return 0;
        }
        $lignes = $this->lireCrontab($utilisateur);
        $opt = $this->reglages->opt();
        // Les tâches d'une instance doivent viser le lien `courant`, pas une version figée :
        // après bascule (ou retour), elles exécutent donc toujours le code courant.
        foreach ($lignes as $index => $existante) {
            $lignes[$index] = self::normaliserLigneTache($existante, $opt);
        }
        $lignes = array_values(array_unique($lignes));
        foreach ($aReprendre as $ligne) {
            $ligne = self::normaliserLigneTache($ligne, $opt);
            $marqueur = self::marqueurTache($ligne);
            if ($marqueur !== '' && self::contientMarqueur($lignes, $marqueur)) {
                // La tâche a déjà été reposée par la nouvelle version (ex. veille) : pas de doublon.
                continue;
            }
            if (!in_array($ligne, $lignes, true)) {
                $lignes[] = $ligne;
            }
        }
        if ($aReprendre !== []) {
            $this->ecrireCrontab($utilisateur, $lignes);
        }
        if (is_array($decode)) {
            $decode['actif'] = false;
            $decode['reprise_le'] = gmdate(DATE_ATOM);
            $this->ecrireJson0600($fichier, $decode);
        }

        return count($aReprendre);
    }

    /** @return array<string, mixed>|null */
    private function lireJson(string $fichier): ?array
    {
        if (!is_file($fichier)) {
            return null;
        }
        $decode = json_decode((string) @file_get_contents($fichier), true);

        return is_array($decode) ? $decode : null;
    }

    /** Marqueur de fin d'une ligne planifiée K-GED (`# K-GED …` ou `# GEDv2 veille …`). */
    public static function marqueurTache(string $ligne): string
    {
        $positions = [];
        foreach (['# K-GED', '# GEDv2 veille'] as $motif) {
            $position = strpos($ligne, $motif);
            if ($position !== false) {
                $positions[] = $position;
            }
        }
        if ($positions === []) {
            return '';
        }

        return trim(substr($ligne, min($positions)));
    }

    /** @param list<string> $lignes */
    private static function contientMarqueur(array $lignes, string $marqueur): bool
    {
        foreach ($lignes as $ligne) {
            if (self::marqueurTache($ligne) === $marqueur) {
                return true;
            }
        }

        return false;
    }

    /** Remplace `/opt/kged/<version>/…` par `/opt/kged/courant/…` dans une ligne planifiée. */
    public static function normaliserLigneTache(string $ligne, string $opt): string
    {
        $opt = rtrim($opt, '/\\');
        if ($opt === '') {
            return $ligne;
        }
        $remplacee = preg_replace('#' . preg_quote($opt, '#') . '/[^/\s"]+#', $opt . '/courant', $ligne);

        return is_string($remplacee) ? $remplacee : $ligne;
    }

    /** @return list<string> */
    public function lireCrontab(string $utilisateur): array
    {
        $resultat = $this->commande(['crontab', '-u', $utilisateur, '-l'], 20);
        if ($resultat['code'] !== 0) {
            return [];
        }

        return array_values(array_filter(explode("\n", trim($resultat['sortie'])), static fn (string $l): bool => $l !== ''));
    }

    /** @param list<string> $lignes */
    private function ecrireCrontab(string $utilisateur, array $lignes): void
    {
        $contenu = $lignes === [] ? '' : implode("\n", $lignes) . "\n";
        $temporaire = tempnam(sys_get_temp_dir(), 'kged-crontab-');
        if ($temporaire === false) {
            throw new ErreurMiseAJour('tâches planifiées : fichier temporaire impossible', 'taches');
        }
        @chmod($temporaire, 0600);
        file_put_contents($temporaire, $contenu);
        try {
            $resultat = $this->commande(['crontab', '-u', $utilisateur, '-'], 30, $temporaire);
        } finally {
            @unlink($temporaire);
        }
        if ($resultat['code'] !== 0) {
            throw new ErreurMiseAJour(
                'tâches planifiées : écriture du crontab de ' . $utilisateur . ' impossible — ' . $resultat['erreur'],
                'taches',
            );
        }
    }

    public function basculerLien(string $dossierVersion): void
    {
        if (!is_dir($dossierVersion)) {
            throw new ErreurMiseAJour('bascule : dossier de version absent — ' . $dossierVersion, 'bascule');
        }
        $opt = $this->reglages->opt();
        if (!is_dir($opt) && !@mkdir($opt, 0755, true) && !is_dir($opt)) {
            throw new ErreurMiseAJour('bascule : dossier ' . $opt . ' inaccessible', 'bascule');
        }
        $courant = $this->reglages->courant();
        $temporaire = $opt . '/.courant.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (!@symlink($dossierVersion, $temporaire)) {
            throw new ErreurMiseAJour('bascule : lien temporaire impossible vers ' . $dossierVersion, 'bascule');
        }
        if (!@rename($temporaire, $courant)) {
            @unlink($temporaire);
            throw new ErreurMiseAJour('bascule : remplacement de ' . $courant . ' impossible', 'bascule');
        }
    }

    /** Vrai si le dossier de version contient un code complet et la version annoncée. */
    public function versionValide(string $dossier, string $version): bool
    {
        if (!is_dir($dossier) || is_link($dossier)) {
            return false;
        }
        foreach ([
            'public/index.php', 'vendor/autoload.php', 'tools/mettre-a-niveau.php',
            'produit.json', 'distribution/karbonic/cle-publique.pub',
        ] as $requis) {
            if (!is_file(rtrim($dossier, '/\\') . '/' . $requis)) {
                return false;
            }
        }
        try {
            return $this->lireVersionProduit($dossier) === $version;
        } catch (ErreurMiseAJour) {
            return false;
        }
    }

    /**
     * Installe la version à côté du lien courant. Une version déjà présente et INTÈGRE est
     * réutilisée (aucune suppression, pratique après un retour arrière) ; un dossier incomplet
     * est écarté par renommage (`<version>.essai-…`), jamais supprimé.
     */
    public function installerVersion(string $archive, string $version, string $fichierEnv): string
    {
        $cible = $this->dossierVersion($version);
        if (file_exists($cible) || is_link($cible)) {
            if ($this->versionValide($cible, $version)) {
                $this->finaliserDossierVersion($cible, $version, $fichierEnv);

                return $cible;
            }
            $ecart = $cible . '.essai-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
            if (!@rename($cible, $ecart)) {
                throw new ErreurMiseAJour(
                    'installation : dossier existant impossible à écarter — ' . $cible,
                    'installation',
                );
            }
        }

        return $this->extraireVersion($archive, $version, $fichierEnv);
    }

    /**
     * Installe l'archive extraite dans un dossier de version À CÔTÉ (`/opt/kged/<version>`), crée
     * `var` et le lien `.env`, sans toucher à la version courante.
     */
    public function extraireVersion(string $archive, string $version, string $fichierEnv): string
    {
        $cible = $this->dossierVersion($version);
        if (file_exists($cible) || is_link($cible)) {
            throw ErreurMiseAJour::refus(
                'installation de la version',
                'la version ' . $version . ' est déjà présente dans ' . $cible . ' — aucune suppression n’est faite',
            );
        }
        $opt = $this->reglages->opt();
        if (!is_dir($opt) && !@mkdir($opt, 0755, true) && !is_dir($opt)) {
            throw new ErreurMiseAJour('installation : dossier ' . $opt . ' inaccessible', 'installation');
        }
        $temporaire = $opt . '/.kged-maj-' . bin2hex(random_bytes(6));
        if (!@mkdir($temporaire, 0755, true)) {
            throw new ErreurMiseAJour('installation : dossier temporaire impossible dans ' . $opt, 'installation');
        }
        try {
            Archive::extraire($archive, $temporaire);
            foreach ([
                'public/index.php', 'vendor/autoload.php', 'tools/mettre-a-niveau.php',
                'produit.json', 'distribution/karbonic/cle-publique.pub',
            ] as $requis) {
                if (!is_file($temporaire . '/' . $requis)) {
                    throw new ErreurMiseAJour('archive incomplète : ' . $requis . ' est absent', 'installation');
                }
            }
            $versionLue = $this->lireVersionProduit($temporaire);
            if ($versionLue !== $version) {
                throw new ErreurMiseAJour(
                    'archive incohérente : produit.json annonce ' . $versionLue . ' au lieu de ' . $version,
                    'installation',
                );
            }
            $var = $temporaire . '/var';
            if (!is_dir($var) && !@mkdir($var, 0775, true)) {
                throw new ErreurMiseAJour('installation : dossier var impossible', 'installation');
            }
            $build = Build::calculer($version, time());
            file_put_contents($var . '/build.txt', $build . "\n");
            if (is_file($fichierEnv)) {
                @symlink($fichierEnv, $temporaire . '/.env');
            }
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $this->chownRecursifProprietaire($temporaire, 'root', 'root');
                @chown($var, 'www-data');
                @chgrp($var, 'www-data');
                @chown($var . '/build.txt', 'www-data');
                @chgrp($var . '/build.txt', 'www-data');
                @chmod($temporaire, 0755);
                @chmod($var, 0775);
            }
            if (!@rename($temporaire, $cible)) {
                throw new ErreurMiseAJour('installation : renommage vers ' . $cible . ' impossible', 'installation');
            }
        } catch (\Throwable $e) {
            $this->nettoyerTemporaire($temporaire);
            throw $e;
        }

        return $cible;
    }

    /** Prépare `var` (www-data) et le lien `.env` d'un dossier de version réutilisé. */
    private function finaliserDossierVersion(string $dossier, string $version, string $fichierEnv): void
    {
        $var = rtrim($dossier, '/\\') . '/var';
        if (!is_dir($var) && !@mkdir($var, 0775, true)) {
            throw new ErreurMiseAJour('installation : dossier var impossible', 'installation');
        }
        $build = $var . '/build.txt';
        if (!is_file($build)) {
            file_put_contents($build, Build::calculer($version, time()) . "\n");
        }
        $env = rtrim($dossier, '/\\') . '/.env';
        if (is_file($fichierEnv) && !file_exists($env)) {
            @symlink($fichierEnv, $env);
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($var, 'www-data');
            @chgrp($var, 'www-data');
            @chmod($var, 0775);
            @chown($build, 'www-data');
            @chgrp($build, 'www-data');
        }
    }

    public function executerMigrations(string $dossierVersion, string $base): string
    {
        $script = rtrim($dossierVersion, '/\\') . '/tools/mettre-a-niveau.php';
        if (!is_file($script)) {
            throw new ErreurMiseAJour('migration : ' . $script . ' absent', 'migration');
        }
        $php = $this->binairePhp();
        $env = $this->config->fichierInstance() ?? '';
        $commande = [];
        $runuser = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser'
            : (is_executable('/usr/bin/runuser') ? '/usr/bin/runuser' : null);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0 && $runuser !== null) {
            $commande = [$runuser, '-u', 'www-data', '--'];
        }
        if ($env !== '') {
            $commande[] = '/usr/bin/env';
            $commande[] = 'GED_ENV=' . $env;
        }
        $commande[] = $php;
        $commande[] = $script;
        $commande[] = $base;
        // Aucune écriture dans le fonds documentaire : la planification de veille y vit.
        $commande[] = '--sans-planification';
        $resultat = $this->commande($commande, 900);
        $sortie = trim($resultat['sortie'] . "\n" . $resultat['erreur']);
        if ($resultat['code'] !== 0) {
            $cause = $sortie !== '' ? preg_replace('/\s+/', ' ', mb_substr($sortie, 0, 400)) : 'cause non fournie';
            throw new ErreurMiseAJour(
                'migration de la base en échec (code ' . $resultat['code'] . ') : ' . (string) $cause,
                'migration',
            );
        }

        return $sortie;
    }

    /**
     * Dump vérifié de la base. Le fichier final n'apparaît que complet (dump dans un `.part`,
     * vérification, `fsync`, puis `rename` atomique) : un arrêt brutal ne laisse jamais un dump
     * tronqué sous le nom définitif.
     */
    public function sauvegarderBase(string $fichier): int
    {
        $dossier = dirname($fichier);
        if (!is_dir($dossier) && !@mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            throw new ErreurMiseAJour('sauvegarde de la base : dossier inaccessible — ' . $dossier, 'sauvegarde');
        }
        $partiel = $fichier . '.part-' . bin2hex(random_bytes(4));
        try {
            (new DumperMariaDb($this->config))->produire($this->config, $partiel);
            @chmod($partiel, 0600);
            $this->verifierDump($partiel);
            $flux = @fopen($partiel, 'rb');
            if ($flux === false) {
                throw new ErreurMiseAJour('sauvegarde de la base : relecture du dump impossible', 'sauvegarde');
            }
            try {
                if (function_exists('fsync') && !fsync($flux)) {
                    throw new ErreurMiseAJour('sauvegarde de la base : synchronisation disque impossible', 'sauvegarde');
                }
            } finally {
                fclose($flux);
            }
            if (!@rename($partiel, $fichier)) {
                throw new ErreurMiseAJour('sauvegarde de la base : dépôt du dump impossible — ' . $fichier, 'sauvegarde');
            }
        } catch (\Throwable $e) {
            @unlink($partiel);
            throw $e;
        }
        @chmod($fichier, 0600);
        $taille = filesize($fichier);

        return $taille === false ? 0 : $taille;
    }

    /** Cible actuelle du lien `courant` (chemin absolu), ou chaîne vide s'il est absent. */
    public function lienCible(): string
    {
        $courant = $this->reglages->courant();
        if (!is_link($courant)) {
            return '';
        }
        $cible = readlink($courant);

        return is_string($cible) ? rtrim($cible, '/\\') : '';
    }

    /**
     * Empreinte de l'état des tables de la base (comptes + CHECKSUM par table). Sert de témoin
     * pour savoir si des écritures ont eu lieu depuis une mise à jour réussie avant `revenir`.
     *
     * @return array{empreinte:string,tables:array<string,array{nombre:int,somme:string}>}
     */
    public function empreinteBase(): array
    {
        $pdo = Base::pdo($this->config);
        $requete = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        if ($requete === false) {
            throw new ErreurMiseAJour('empreinte de la base : liste des tables illisible', 'revenir');
        }
        $noms = $requete->fetchAll(\PDO::FETCH_COLUMN, 0);
        $noms = array_values(array_filter($noms, 'is_string'));
        sort($noms, SORT_STRING);
        $tables = [];
        $lignes = [];
        foreach ($noms as $nom) {
            if (preg_match('/^[A-Za-z0-9_$]+$/', $nom) !== 1) {
                throw new ErreurMiseAJour('empreinte de la base : nom de table inattendu — ' . $nom, 'revenir');
            }
            // Identifiant échappé par le quoteur de yiisoft/db (QuoterInterface::quoteTableName), pas concaténé.
            $table = BaseYii::connexionPourPdo($pdo)->getQuoter()->quoteTableName($nom);
            $compte = $pdo->query(sprintf('SELECT COUNT(*) FROM %s', $table));
            $nombre = $compte === false ? 0 : (int) $compte->fetchColumn();
            $somme = '';
            try {
                $checksum = $pdo->query(sprintf('CHECKSUM TABLE %s', $table));
                $ligne = $checksum === false ? false : $checksum->fetch(\PDO::FETCH_NUM);
                if (is_array($ligne) && array_key_exists(1, $ligne)) {
                    $somme = (string) $ligne[1];
                }
            } catch (\Throwable) {
                $somme = 'indisponible';
            }
            $tables[$nom] = ['nombre' => $nombre, 'somme' => $somme];
            $lignes[] = $nom . ':' . $nombre . ':' . $somme;
        }

        return [
            'empreinte' => hash('sha256', implode("\n", $lignes)),
            'tables' => $tables,
        ];
    }

    /**
     * @param array<string, mixed> $temoin
     * @param array<string, mixed> $actuel
     * @return bool Vrai si l'état actuel est strictement identique au témoin (aucune écriture).
     */
    public static function memesEmpreintesBase(array $temoin, array $actuel): bool
    {
        $avant = $temoin['empreinte'] ?? null;
        $apres = $actuel['empreinte'] ?? null;

        return is_string($avant) && $avant !== '' && is_string($apres) && hash_equals($avant, $apres);
    }

    public function verifierDump(string $fichier): void
    {
        if (!is_file($fichier) || filesize($fichier) === 0) {
            throw new ErreurMiseAJour('dump de la base vide ou absent — sauvegarde refusée', 'sauvegarde');
        }
        if (!$this->fichierContient($fichier, RestaurationTables::MARQUE_TABLE) || !$this->fichierContient($fichier, '-- Dump completed on')) {
            throw new ErreurMiseAJour('dump de la base incomplet : marques SQL de fin ou de tables absentes', 'sauvegarde');
        }
    }

    public function restaurerBase(string $fichier): void
    {
        $this->verifierDump($fichier);
        // On retire d'abord les tables absentes du dump (DDL rangé dans migrations/, hors HTTP), puis on rejoue le dump.
        $tablesDump = $this->tablesDansDump($fichier);
        $pdo = Base::pdo($this->config);
        try {
            RestaurationTables::retirerSupplementaires($pdo, $tablesDump);
        } catch (\RuntimeException $e) {
            throw new ErreurMiseAJour($e->getMessage(), 'restauration');
        }
        (new RestaurateurMariaDb($this->config))->rejouer($fichier, $this->config);
    }

    /** @return array<string, true> noms des tables créées par le dump SQL */
    private function tablesDansDump(string $fichier): array
    {
        $flux = @fopen($fichier, 'rb');
        if ($flux === false) {
            throw new ErreurMiseAJour('dump de la base illisible — ' . $fichier, 'restauration');
        }
        $tables = [];
        try {
            while (($ligne = fgets($flux)) !== false) {
                if (preg_match(RestaurationTables::MOTIF_TABLE, $ligne, $trouve) === 1) {
                    $tables[$trouve[1]] = true;
                }
            }
        } finally {
            fclose($flux);
        }
        if ($tables === []) {
            throw new ErreurMiseAJour('dump de la base sans création de table lisible — ' . $fichier, 'restauration');
        }

        return $tables;
    }

    /**
     * Arrête les processus survivants d'une opération tuée dont la ligne de commande contient
     * `$motif` (chemin absolu propre à l'opération, par exemple le script de migration de la
     * version en cours d'installation) : SIGTERM, puis SIGKILL après 5 s. Renvoie le nombre de
     * processus trouvés. Sans /proc (hors Linux), rien n'est fait.
     */
    public function arreterProcessusOrphelins(string $motif): int
    {
        if ($motif === '' || !str_starts_with($motif, '/') || !is_dir('/proc/self')) {
            return 0;
        }
        $trouves = $this->processusContenant($motif);
        if ($trouves === [] || !function_exists('posix_kill')) {
            return count($trouves);
        }
        foreach ($trouves as $pid) {
            @posix_kill($pid, 15);
        }
        for ($i = 0; $i < 50; ++$i) {
            $restants = array_values(array_filter($trouves, static fn (int $pid): bool => is_dir('/proc/' . $pid)
                && !str_contains((string) @file_get_contents('/proc/' . $pid . '/stat'), ') Z ')));
            if ($restants === []) {
                break;
            }
            if ($i === 49) {
                foreach ($restants as $pid) {
                    @posix_kill($pid, 9);
                }
            }
            usleep(100_000);
        }
        $this->reglages->journaliser([
            'action' => MiseAJour::ACTION_REPRENDRE,
            'etape' => 'orphelins',
            'resultat' => 'arretes',
            'cause' => count($trouves) . ' processus survivant(s) de l’opération interrompue arrêté(s)',
        ]);

        return count($trouves);
    }

    /** @return list<int> */
    private function processusContenant(string $motif): array
    {
        $moi = (int) getmypid();
        $pids = [];
        foreach ((array) @scandir('/proc') as $entree) {
            if (!is_string($entree) || preg_match('/^[0-9]+$/', $entree) !== 1 || (int) $entree === $moi) {
                continue;
            }
            $ligne = @file_get_contents('/proc/' . $entree . '/cmdline');
            if (is_string($ligne) && $ligne !== '' && str_contains(str_replace("\0", ' ', $ligne), $motif)) {
                $pids[] = (int) $entree;
            }
        }

        return $pids;
    }

    /**
     * Attend (au plus `$delaiS` secondes) que plus aucune requête d'une autre connexion ne
     * s'exécute sur la base de l'instance : une requête DDL lancée par un processus tué se
     * termine côté serveur (le DDL MariaDB n'est pas transactionnel) ; on la laisse finir avant
     * de retirer les tables créées et de rejouer le dump. Sans droit de lecture, on n'attend pas.
     */
    public function attendreRequetesEnVol(int $delaiS): void
    {
        try {
            $pdo = Base::pdo($this->config);
            $requete = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.PROCESSLIST'
                . ' WHERE DB = ? AND COMMAND = ? AND ID <> CONNECTION_ID()',
            );
            $base = (string) $this->config->get('DB_NAME', 'gedv2');
            $limite = microtime(true) + max(0, $delaiS);
            do {
                $requete->execute([$base, 'Query']);
                if ((int) $requete->fetchColumn() === 0) {
                    return;
                }
                $requete->closeCursor();
                usleep(250_000);
            } while (microtime(true) < $limite);
        } catch (\Throwable $e) {
            error_log('[GEDv2 mise à jour] attente des requêtes en vol impossible : ' . $e->getMessage());
        }
    }

    /** Redémarre PHP-FPM puis Apache pour que le lien `courant` soit relu (même règle que l'installateur). */
    public function redemarrerServices(): void
    {
        $systemd = is_dir('/run/systemd/system') && is_executable('/usr/bin/systemctl');
        if ($systemd) {
            foreach (['php8.4-fpm', 'apache2'] as $service) {
                $resultat = $this->commande(['/usr/bin/systemctl', 'restart', $service], 60);
                if ($resultat['code'] !== 0) {
                    throw new ErreurMiseAJour(
                        'redémarrage de ' . $service . ' impossible — ' . $resultat['erreur'],
                        'services',
                    );
                }
            }
            return;
        }
        $this->commande(['service', 'php8.4-fpm', 'stop'], 30);
        for ($i = 0; $i < 20; ++$i) {
            $resultat = $this->commande(['service', 'php8.4-fpm', 'status'], 10);
            if ($resultat['code'] !== 0) {
                break;
            }
            usleep(500_000);
        }
        // Le maître peut disparaître en laissant des enfants orphelins qui gardent le socket et
        // l'ancien chemin realpath de /opt/kged/courant : on les termine avant de redémarrer.
        for ($i = 0; $i < 20; ++$i) {
            $restants = $this->commande(['pgrep', '-x', 'php-fpm8.4'], 10);
            if ($restants['code'] !== 0 || trim($restants['sortie']) === '') {
                break;
            }
            if ($i === 0) {
                $this->commande(['pkill', '-TERM', '-x', 'php-fpm8.4'], 10);
            } elseif ($i === 10) {
                $this->commande(['pkill', '-KILL', '-x', 'php-fpm8.4'], 10);
            }
            usleep(500_000);
        }
        $resultat = $this->commande(['service', 'php8.4-fpm', 'start'], 30);
        if ($resultat['code'] !== 0) {
            $resultat = $this->commande(['/usr/sbin/php-fpm8.4', '-D'], 30);
        }
        if ($resultat['code'] !== 0) {
            throw new ErreurMiseAJour(
                'redémarrage de php8.4-fpm impossible — ' . $resultat['erreur'],
                'services',
            );
        }
        for ($i = 0; $i < 30; ++$i) {
            if (file_exists('/run/php/php8.4-fpm-kged.sock') && @filetype('/run/php/php8.4-fpm-kged.sock') === 'socket') {
                break;
            }
            usleep(500_000);
        }
        $this->commande(['service', 'apache2', 'stop'], 30);
        for ($i = 0; $i < 20; ++$i) {
            $resultat = $this->commande(['service', 'apache2', 'status'], 10);
            if ($resultat['code'] !== 0) {
                break;
            }
            usleep(500_000);
        }
        $resultat = $this->commande(['service', 'apache2', 'start'], 30);
        if ($resultat['code'] !== 0) {
            throw new ErreurMiseAJour('redémarrage d’apache2 impossible — ' . $resultat['erreur'], 'services');
        }
    }

    /**
     * @param list<string> $argv
     * @return array{code:int,sortie:string,erreur:string}
     */
    public function commande(array $argv, int $timeout = 600, ?string $entreeFichier = null): array
    {
        if ($this->executeur !== null) {
            return ($this->executeur)($argv, $entreeFichier, $timeout);
        }
        $resultat = Processus::executer($argv, $entreeFichier, null, $timeout);

        return ['code' => $resultat['code'], 'sortie' => $resultat['sortie'], 'erreur' => $resultat['erreur']];
    }

    public function binairePhp(): string
    {
        $configure = trim($this->config->get('MAJ_PHP'));
        if ($configure !== '' && is_executable($configure)) {
            return $configure;
        }
        if (is_executable('/usr/bin/php8.4')) {
            return '/usr/bin/php8.4';
        }

        return PHP_BINARY;
    }

    public function fichierEnv(): string
    {
        $fichier = $this->config->fichierInstance();
        if ($fichier !== null && is_file($fichier)) {
            return $fichier;
        }
        if (is_file('/etc/kged/instance.env')) {
            return '/etc/kged/instance.env';
        }

        return $this->config->racine() . '/.env';
    }

    public static function octets(int $octets): string
    {
        $valeur = (float) max(0, $octets);
        foreach (['o', 'Ko', 'Mo', 'Go', 'To'] as $unite) {
            if ($valeur < 1024 || $unite === 'To') {
                return round($valeur, 1) . ' ' . $unite;
            }
            $valeur /= 1024;
        }

        return round($valeur, 1) . ' o';
    }

    private function assurerDossier(string $dossier): void
    {
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurMiseAJour('dossier inaccessible : ' . $dossier, 'disque');
        }
    }

    private function fichierContient(string $fichier, string $motif): bool
    {
        $flux = @fopen($fichier, 'rb');
        if ($flux === false) {
            return false;
        }
        $reste = '';
        $longueur = strlen($motif);
        try {
            while (!feof($flux)) {
                $bloc = fread($flux, 65536);
                if ($bloc === false) {
                    return false;
                }
                $zone = $reste . $bloc;
                if (str_contains($zone, $motif)) {
                    return true;
                }
                $reste = $longueur > 1 ? substr($zone, -($longueur - 1)) : '';
            }
        } finally {
            fclose($flux);
        }

        return false;
    }

    /** @param array<string, mixed> $donnees */
    private function ecrireJson0600(string $fichier, array $donnees): void
    {
        $this->reglages->ecrireJsonAtomique($fichier, $donnees, 0600, false);
    }

    private function chownRecursifProprietaire(string $dossier, string $utilisateur, string $groupe): void
    {
        @chown($dossier, $utilisateur);
        @chgrp($dossier, $groupe);
        $elements = scandir($dossier);
        if ($elements === false) {
            return;
        }
        foreach ($elements as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $element;
            if (is_link($chemin)) {
                @lchown($chemin, $utilisateur);
                @lchgrp($chemin, $groupe);
                continue;
            }
            @chown($chemin, $utilisateur);
            @chgrp($chemin, $groupe);
            if (is_dir($chemin)) {
                $this->chownRecursifProprietaire($chemin, $utilisateur, $groupe);
            }
        }
    }

    private function nettoyerTemporaire(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $elements = scandir($dossier);
        if ($elements === false) {
            return;
        }
        foreach ($elements as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $dossier . '/' . $element;
            if (is_dir($chemin) && !is_link($chemin)) {
                $this->nettoyerTemporaire($chemin);
                continue;
            }
            @unlink($chemin);
        }
        @rmdir($dossier);
    }
}
