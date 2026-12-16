<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

use Closure;

/**
 * Publication d'une version K-GED côté Karbonic :
 *   1. copie le code utile (sans .git, sans tests, sans var, sans .env) dans un dossier de travail ;
 *   2. y installe le `vendor` de PRODUCTION (`composer install --no-dev --optimize-autoloader`) ;
 *   3. construit une archive `.tar.gz` reproductible ;
 *   4. calcule son SHA-256, la signe en Ed25519 avec une clé privée HORS dépôt (mode 600) ;
 *   5. met à jour `versions.json` (version, date, empreinte, signature, archive, migrations,
 *      notes, version minimale de départ).
 */
final class Publication
{
    /** Éléments du produit livrés dans l'archive (le reste du dépôt n'est pas déployé). */
    public const ELEMENTS = [
        'src', 'public', 'templates', 'migrations', 'tools', 'agent', 'distribution',
        'composer.json', 'composer.lock', 'produit.json',
    ];

    /** @param (Closure(string):void)|null $composerInstall remplace l'appel Composer dans les tests */
    public function __construct(private readonly ?Closure $composerInstall = null)
    {
    }

    /**
     * @return array{version:string,archive:string,empreinte:string,signature:string,migrations:list<string>,version_minimale:string,catalogue:string,deja_publiee:bool}
     */
    public function publier(
        string $source,
        string $sortie,
        ?string $version = null,
        string $notes = '',
        ?string $versionMinimale = null,
        string $clePrivee = '/root/.kged-signature/cle.sec',
        ?string $date = null,
        ?string $clePublique = null,
        ?string $composer = null,
    ): array {
        $racineSource = realpath($source);
        if ($racineSource === false || !is_dir($racineSource)) {
            throw ErreurMiseAJour::refus('publication', 'source introuvable : ' . $source);
        }
        foreach (['produit.json', 'composer.json', 'composer.lock', 'public/index.php', 'src'] as $requis) {
            if (!file_exists($racineSource . '/' . $requis)) {
                throw ErreurMiseAJour::refus('publication', 'source incomplète : ' . $requis . ' est absent');
            }
        }
        $version ??= self::versionProduit($racineSource);
        if (preg_match('/^[A-Za-z0-9._+-]+$/', $version) !== 1) {
            throw ErreurMiseAJour::refus('publication', 'version invalide : ' . $version);
        }
        if ($date === null || trim($date) === '') {
            $date = gmdate('Y-m-d\TH:i:s\Z');
        }
        $sortie = rtrim($sortie, '/\\');
        if (!is_dir($sortie) && !@mkdir($sortie, 0755, true) && !is_dir($sortie)) {
            throw new ErreurMiseAJour('publication : dossier de diffusion inaccessible — ' . $sortie, 'publication');
        }
        $racineSortie = realpath($sortie);
        if ($racineSortie === false) {
            throw new ErreurMiseAJour('publication : dossier de diffusion irrésolu — ' . $sortie, 'publication');
        }
        $cleReelle = realpath($clePrivee);
        if ($cleReelle !== false && str_starts_with($cleReelle, $racineSource . DIRECTORY_SEPARATOR)) {
            throw ErreurMiseAJour::refus(
                'publication',
                'la clé privée ne doit JAMAIS être dans le dépôt : ' . $clePrivee,
            );
        }
        if ($cleReelle !== false && str_starts_with($cleReelle, $racineSortie . DIRECTORY_SEPARATOR)) {
            throw ErreurMiseAJour::refus(
                'publication',
                'la clé privée ne doit pas vivre dans le dossier de diffusion : ' . $clePrivee,
            );
        }
        // Vérifie les droits (600) et la lisibilité de la clé AVANT de construire l'archive.
        Signature::lireClePrivee($clePrivee);

        $travail = sys_get_temp_dir() . '/kged-publication-' . bin2hex(random_bytes(6));
        if (!@mkdir($travail, 0700, true)) {
            throw new ErreurMiseAJour('publication : dossier de travail temporaire impossible', 'publication');
        }
        try {
            $this->copierElements($racineSource, $travail);
            $this->installerVendorProduction($travail, $composer);
            if (!is_file($travail . '/vendor/autoload.php')) {
                throw new ErreurMiseAJour('publication : vendor de production absent après Composer', 'publication');
            }
            foreach (['vendor/phpunit', 'vendor/phpstan', 'vendor/shipmonk'] as $dev) {
                if (is_dir($travail . '/' . $dev)) {
                    throw new ErreurMiseAJour(
                        'publication : dépendance de développement présente dans le vendor (' . $dev . ')',
                        'publication',
                    );
                }
            }
            $migrations = self::migrationsIncluses($travail);
            $archives = $sortie . '/archives';
            if (!is_dir($archives) && !@mkdir($archives, 0755, true) && !is_dir($archives)) {
                throw new ErreurMiseAJour('publication : dossier des archives inaccessible — ' . $archives, 'publication');
            }
            $nomArchive = 'kged-' . $version . '.tar.gz';
            $archive = $archives . '/' . $nomArchive;
            $temporaire = $archives . '/.tmp-' . bin2hex(random_bytes(6)) . '.tar.gz';
            Archive::empaqueter($travail, $temporaire);
            $empreinte = Signature::empreinteFichier($temporaire);
            $signature = Signature::signer($version, $empreinte, $clePrivee);
            if ($clePublique !== null && $clePublique !== '') {
                $verificateur = Signature::depuisFichier($clePublique);
                if (!$verificateur->verifier($version, $empreinte, $signature)) {
                    throw ErreurMiseAJour::refus(
                        'publication',
                        'la clé privée ne correspond pas à la clé publique livrée : ' . $clePublique,
                    );
                }
            }

            $fichierCatalogue = $sortie . '/versions.json';
            $catalogueExistant = is_file($fichierCatalogue)
                ? Catalogue::depuisJson((string) file_get_contents($fichierCatalogue))
                : Catalogue::vide();
            $dejaPubliee = false;
            $ancienne = $catalogueExistant->version($version);
            if ($ancienne !== null) {
                if (!hash_equals($ancienne['empreinte'], $empreinte)) {
                    throw ErreurMiseAJour::refus(
                        'publication',
                        'version ' . $version . ' déjà publiée avec une autre empreinte : refusez d’écraser une version signée',
                    );
                }
                $dejaPubliee = true;
                $entree = $ancienne;
            } else {
                $minimale = $versionMinimale ?? self::versionPrecedente($catalogueExistant->versions(), $version);
                if (preg_match('/^[A-Za-z0-9._+-]+$/', $minimale) !== 1 || version_compare($minimale, $version, '>')) {
                    throw ErreurMiseAJour::refus('publication', 'version minimale invalide : ' . $minimale);
                }
                $entree = [
                    'version' => $version,
                    'date' => $date,
                    'empreinte' => $empreinte,
                    'signature' => $signature,
                    'archive' => 'archives/' . $nomArchive,
                    'migrations' => $migrations,
                    'notes' => $notes,
                    'version_minimale' => $minimale,
                ];
            }

            if (!@rename($temporaire, $archive)) {
                @unlink($temporaire);
                throw new ErreurMiseAJour('publication : dépôt de l’archive impossible — ' . $archive, 'publication');
            }
            @chmod($archive, 0644);

            if (!$dejaPubliee) {
                $versions = [];
                foreach ($catalogueExistant->versions() as $existante) {
                    if ($existante['version'] !== $version) {
                        $versions[] = $existante;
                    }
                }
                $versions[] = $entree;
                usort($versions, static fn (array $a, array $b): int => version_compare($a['version'], $b['version']));
                $contenu = Catalogue::encoder([
                    'produit' => 'K-GED',
                    'genere_le' => $date,
                    'versions' => $versions,
                ]);
                self::ecrireAtomique($fichierCatalogue, $contenu);
            }

            return [
                'version' => $entree['version'],
                'archive' => $archive,
                'empreinte' => $entree['empreinte'],
                'signature' => $entree['signature'],
                'migrations' => $entree['migrations'],
                'version_minimale' => $entree['version_minimale'],
                'catalogue' => $fichierCatalogue,
                'deja_publiee' => $dejaPubliee,
            ];
        } finally {
            self::supprimerDossier($travail);
        }
    }

    public static function versionProduit(string $racine): string
    {
        $fichier = $racine . '/produit.json';
        $donnees = is_file($fichier) ? json_decode((string) file_get_contents($fichier), true) : null;
        $version = is_array($donnees) && is_string($donnees['version'] ?? null) ? trim($donnees['version']) : '';
        if ($version === '') {
            throw new ErreurMiseAJour('produit.json illisible ou sans version dans ' . $racine, 'publication');
        }

        return $version;
    }

    /**
     * @param list<array{version:string,date:string,empreinte:string,signature:string,archive:string,migrations:list<string>,notes:string,version_minimale:string}> $versions
     */
    private static function versionPrecedente(array $versions, string $version): string
    {
        $precedente = '0.0.0';
        foreach ($versions as $existante) {
            if (version_compare($existante['version'], $version, '<')
                && version_compare($existante['version'], $precedente, '>')) {
                $precedente = $existante['version'];
            }
        }

        return $precedente;
    }

    private function copierElements(string $source, string $destination): void
    {
        foreach (self::ELEMENTS as $element) {
            $chemin = $source . '/' . $element;
            if (!file_exists($chemin)) {
                continue;
            }
            $this->copier($chemin, $destination . '/' . $element, $element);
        }
    }

    private function copier(string $source, string $destination, string $relatif): void
    {
        if (self::exclu($relatif)) {
            return;
        }
        if (is_link($source)) {
            $reel = realpath($source);
            if ($reel === false || !is_file($reel)) {
                return;
            }
            $this->copier($reel, $destination, $relatif);
            return;
        }
        if (is_file($source)) {
            $parent = dirname($destination);
            if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
                throw new ErreurMiseAJour('publication : dossier impossible — ' . $parent, 'publication');
            }
            if (!copy($source, $destination)) {
                throw new ErreurMiseAJour('publication : copie impossible — ' . $relatif, 'publication');
            }
            @chmod($destination, (fileperms($source) & 0111) !== 0 ? 0755 : 0644);
            return;
        }
        if (!is_dir($source)) {
            return;
        }
        if (!is_dir($destination) && !@mkdir($destination, 0755, true) && !is_dir($destination)) {
            throw new ErreurMiseAJour('publication : dossier impossible — ' . $destination, 'publication');
        }
        $enfants = scandir($source);
        if ($enfants === false) {
            throw new ErreurMiseAJour('publication : dossier illisible — ' . $source, 'publication');
        }
        foreach ($enfants as $enfant) {
            if ($enfant === '.' || $enfant === '..') {
                continue;
            }
            $this->copier($source . '/' . $enfant, $destination . '/' . $enfant, $relatif . '/' . $enfant);
        }
    }

    private static function exclu(string $relatif): bool
    {
        $relatif = str_replace('\\', '/', $relatif);
        if (preg_match('#(^|/)(\.git|\.env|\.DS_Store|node_modules|tests|var)$#', $relatif) === 1) {
            return true;
        }
        if ($relatif === 'tools/composer.phar' || $relatif === 'distribution/karbonic/config.php') {
            return true;
        }
        if (preg_match('#^distribution/karbonic/(journal|donnees|archives)(/|$)#', $relatif) === 1) {
            return true;
        }
        if ($relatif === 'distribution/karbonic/versions.json') {
            return true;
        }

        return false;
    }

    private function installerVendorProduction(string $travail, ?string $composer): void
    {
        if ($this->composerInstall !== null) {
            ($this->composerInstall)($travail);
            return;
        }
        $commande = self::commandeComposer($composer);
        $arguments = array_merge($commande, [
            'install', '--no-dev', '--no-interaction', '--prefer-dist', '--no-progress', '--optimize-autoloader',
        ]);
        $descripteurs = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $tuyaux = [];
        $avantAllow = getenv('COMPOSER_ALLOW_SUPERUSER');
        $avantInteraction = getenv('COMPOSER_NO_INTERACTION');
        putenv('COMPOSER_ALLOW_SUPERUSER=1');
        putenv('COMPOSER_NO_INTERACTION=1');
        $processus = @proc_open($arguments, $descripteurs, $tuyaux, $travail);
        if (!is_resource($processus)) {
            self::restaurerEnv('COMPOSER_ALLOW_SUPERUSER', $avantAllow);
            self::restaurerEnv('COMPOSER_NO_INTERACTION', $avantInteraction);
            throw new ErreurMiseAJour('publication : lancement de Composer impossible', 'publication');
        }
        if (isset($tuyaux[0]) && is_resource($tuyaux[0])) {
            fclose($tuyaux[0]);
        }
        $sortie = isset($tuyaux[1]) && is_resource($tuyaux[1]) ? (string) stream_get_contents($tuyaux[1]) : '';
        $erreur = isset($tuyaux[2]) && is_resource($tuyaux[2]) ? (string) stream_get_contents($tuyaux[2]) : '';
        if (isset($tuyaux[1]) && is_resource($tuyaux[1])) {
            fclose($tuyaux[1]);
        }
        if (isset($tuyaux[2]) && is_resource($tuyaux[2])) {
            fclose($tuyaux[2]);
        }
        $code = proc_close($processus);
        self::restaurerEnv('COMPOSER_ALLOW_SUPERUSER', $avantAllow);
        self::restaurerEnv('COMPOSER_NO_INTERACTION', $avantInteraction);
        if ($code !== 0) {
            $cause = trim($erreur !== '' ? $erreur : $sortie);
            $cause = $cause !== '' ? preg_replace('/\s+/', ' ', mb_substr($cause, 0, 400)) : 'cause non fournie';
            throw new ErreurMiseAJour(
                'publication : composer install --no-dev a échoué (code ' . $code . ') : ' . (string) $cause,
                'publication',
            );
        }
    }

    /** @return list<string> */
    private static function commandeComposer(?string $composer): array
    {
        $candidat = $composer ?? (getenv('KGED_COMPOSER') ?: null);
        if ($candidat === null || $candidat === '') {
            $ou = [];
            $code = 0;
            exec('command -v composer 2>/dev/null', $ou, $code);
            if ($code === 0 && isset($ou[0]) && $ou[0] !== '') {
                $candidat = trim($ou[0]);
            } elseif (is_file('/opt/kged/composer.phar')) {
                $candidat = '/opt/kged/composer.phar';
            } else {
                throw new ErreurMiseAJour(
                    'publication : Composer introuvable (installez composer ou passez --composer=<chemin>)',
                    'publication',
                );
            }
        }
        if (!is_file($candidat)) {
            throw new ErreurMiseAJour('publication : Composer introuvable — ' . $candidat, 'publication');
        }

        return str_ends_with(strtolower($candidat), '.phar')
            ? [PHP_BINARY, $candidat]
            : [$candidat];
    }

    private static function restaurerEnv(string $cle, string|false $avant): void
    {
        if ($avant === false) {
            putenv($cle);
            return;
        }
        putenv($cle . '=' . $avant);
    }

    /** @return list<string> */
    private static function migrationsIncluses(string $travail): array
    {
        $fichiers = glob($travail . '/migrations/M[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]*.php') ?: [];
        sort($fichiers, SORT_STRING);

        return array_map(static fn (string $fichier): string => basename($fichier), $fichiers);
    }

    private static function ecrireAtomique(string $fichier, string $contenu): void
    {
        $temporaire = $fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporaire, $contenu, LOCK_EX) === false) {
            @unlink($temporaire);
            throw new ErreurMiseAJour('publication : écriture du catalogue impossible', 'publication');
        }
        @chmod($temporaire, 0644);
        if (!rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new ErreurMiseAJour('publication : remplacement du catalogue impossible', 'publication');
        }
    }

    /** Supprime uniquement le dossier de travail temporaire créé par la publication. */
    public static function supprimerDossier(string $dossier): void
    {
        $racine = realpath($dossier);
        if ($racine === false || !is_dir($racine)) {
            return;
        }
        if (!str_starts_with($racine, rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR)) {
            return;
        }
        $elements = scandir($racine);
        if ($elements === false) {
            return;
        }
        foreach ($elements as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $racine . '/' . $element;
            if (is_dir($chemin) && !is_link($chemin)) {
                self::supprimerDossier($chemin);
                continue;
            }
            @unlink($chemin);
        }
        @rmdir($racine);
    }
}
