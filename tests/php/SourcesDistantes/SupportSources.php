<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\Base;
use Ged\Config;
use Ged\SourcesDistantes\Schema;
use Ged\SourcesDistantes\Secrets;
use Ged\SourcesDistantes\Sources;
use Ged\SourcesDistantes\PageDistante;
use Ged\SourcesDistantes\PageDelta;
use Ged\SourcesDistantes\FluxContenu;
use Ged\SourcesDistantes\ElementDistant;
use Ged\SourcesDistantes\DroitsDistants;
use Ged\Contrats\SourceDistante;
use PDO;

/**
 * Socle des tests du secteur : base `gedv2_test` uniquement, tables du secteur recréées, fonds et
 * cache dans un dossier temporaire VIDE à la fin. Aucun test ne touche un drive réel.
 */
trait SupportSources
{
    protected Config $config;
    protected PDO $pdo;
    protected Secrets $secrets;
    protected Sources $sources;
    protected string $racine;
    /**
     * Valeurs d'environnement AVANT le banc, `false` quand la variable était absente : elles sont
     * rendues telles quelles au tearDown. Sans cela, le `putenv('X')` de fin désarmait pour tout le
     * processus une variable posée par phpunit.xml (`STORAGE_ROOT`), et la classe suivante retombait
     * sur le `.env` du dépôt : 404 d'Apercu\ModuleTest selon l'ordre des éclats.
     */
    private string|false $gedSecretsCleAvant;
    private string|false $storageRootAvant;
    private string|false $sourcesCacheDossierAvant;
    private string|false $sourcesVerrouDossierAvant;
    private string|false $sourcesOauthDossierAvant;
    private string|false $securiteDossierAvant;
    private string|false $sourcesClassementAutoAvant;

    protected function setUpSources(): void
    {
        $this->gedSecretsCleAvant = getenv('GED_SECRETS_CLE');
        $this->storageRootAvant = getenv('STORAGE_ROOT');
        $this->sourcesCacheDossierAvant = getenv('SOURCES_CACHE_DOSSIER');
        $this->sourcesVerrouDossierAvant = getenv('SOURCES_VERROU_DOSSIER');
        $this->sourcesOauthDossierAvant = getenv('SOURCES_OAUTH_DOSSIER');
        $this->securiteDossierAvant = getenv('SECURITE_DOSSIER');
        $this->sourcesClassementAutoAvant = getenv('SOURCES_CLASSEMENT_AUTO');
        $this->racine = sys_get_temp_dir() . '/gedv2-sources-' . bin2hex(random_bytes(8));
        @mkdir($this->racine . '/documents', 0775, true);
        putenv('STORAGE_ROOT=' . $this->racine . '/documents');
        putenv('SOURCES_CACHE_DOSSIER=' . $this->racine . '/cache');
        putenv('SOURCES_VERROU_DOSSIER=' . $this->racine . '/verrous');
        putenv('SOURCES_OAUTH_DOSSIER=' . $this->racine . '/oauth');
        putenv('SECURITE_DOSSIER=' . $this->racine . '/securite');
        putenv('SOURCES_CLASSEMENT_AUTO=0');
        $this->config = new Config(dirname(__DIR__, 3));
        $this->pdo = Base::pdo($this->config);
        foreach (array_reverse(Schema::TABLES) as $table) {
            $this->pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
        Schema::installer($this->pdo);
        $cle = random_bytes(32);
        putenv('GED_SECRETS_CLE=' . base64_encode($cle));
        $this->secrets = new Secrets($cle);
        $this->sources = new Sources($this->config, $this->pdo, $this->secrets);
    }

    protected function tearDownSources(): void
    {
        $this->restaurerVariable('GED_SECRETS_CLE', $this->gedSecretsCleAvant);
        $this->restaurerVariable('STORAGE_ROOT', $this->storageRootAvant);
        $this->restaurerVariable('SOURCES_CACHE_DOSSIER', $this->sourcesCacheDossierAvant);
        $this->restaurerVariable('SOURCES_VERROU_DOSSIER', $this->sourcesVerrouDossierAvant);
        $this->restaurerVariable('SOURCES_OAUTH_DOSSIER', $this->sourcesOauthDossierAvant);
        $this->restaurerVariable('SECURITE_DOSSIER', $this->securiteDossierAvant);
        $this->restaurerVariable('SOURCES_CLASSEMENT_AUTO', $this->sourcesClassementAutoAvant);
        $this->supprimer($this->racine);
    }

    /** Rend la variable à son état d'avant le banc : valeur exacte, ou désarmée si elle l'était déjà. */
    private function restaurerVariable(string $cle, string|false $avant): void
    {
        $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
    }

    protected function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            if (is_file($chemin)) {
                @unlink($chemin);
            }

            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($chemin);
    }

    protected function creerSource(string $type = 'onedrive', string $drive = 'drive-test', string $compte = ''): int
    {
        return $this->sources->creer($type, 'Source ' . $type, $drive, '', $compte,
            new \Ged\SourcesDistantes\JetonOAuth('jeton-test-' . bin2hex(random_bytes(3))));
    }
}

/** Fake de source : uniquement des pages programmées, aucun réseau, contenu en mémoire. */
final class SourceFactice implements SourceDistante
{
    /** @var list<PageDelta> */
    public array $pages = [];
    /** @var array<string, string> */
    public array $contenus = [];
    public int $appels = 0;

    public function type(): string
    {
        return 'onedrive';
    }

    public function libelle(): string
    {
        return 'Source factice';
    }

    public function lister(string $dossierId = '', ?string $jeton = null, int $taille = 200): PageDistante
    {
        return new PageDistante([]);
    }

    public function delta(?string $jeton = null): PageDelta
    {
        $page = $this->pages[$this->appels] ?? new PageDelta([], null, true);
        ++$this->appels;

        return $page;
    }

    public function contenu(string $elementId): FluxContenu
    {
        $flux = fopen('php://temp/maxmemory:1048576', 'w+b');
        fwrite($flux, $this->contenus[$elementId] ?? '');
        rewind($flux);

        return new FluxContenu($flux, 'text/plain', strlen($this->contenus[$elementId] ?? ''));
    }

    public function lien(string $elementId): string
    {
        return 'https://exemple.test/' . $elementId;
    }

    public function droits(string $elementId): DroitsDistants
    {
        return DroitsDistants::lisibles();
    }

    public function jetonInitial(): ?string
    {
        return null;
    }
}
