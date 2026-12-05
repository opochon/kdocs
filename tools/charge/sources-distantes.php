<?php

declare(strict_types=1);

/**
 * Banc d'échelle des sources distantes (lot v5) : 200 000 éléments par défaut, faux serveur, aucun
 * réseau. Mesure la mémoire pic, le débit (éléments/min), la reprise après coupure et l'espace
 * disque par élément. N'écrit que dans `gedv2_test` et dans un dossier temporaire vidé à la fin.
 *
 *   php tools/charge/sources-distantes.php [--elements=200000] [--page=1000] [--pages=100]
 *   php tools/charge/sources-distantes.php --elements=2000 --vignettes=1
 *
 * Aucun fichier utilisateur n'est touché : les tables `sources_*` sont celles du secteur, le dossier
 * de travail est supprimé en fin de course. Le script peut être rejoué : il repart d'un état vide.
 */

use Ged\Base;
use Ged\Config;
use Ged\Contrats\SourceDistante;
use Ged\SourcesDistantes\DroitsDistants;
use Ged\SourcesDistantes\ElementDistant;
use Ged\SourcesDistantes\FluxContenu;
use Ged\SourcesDistantes\Indexeur;
use Ged\SourcesDistantes\JetonOAuth;
use Ged\SourcesDistantes\PageDelta;
use Ged\SourcesDistantes\PageDistante;
use Ged\SourcesDistantes\Schema;
use Ged\SourcesDistantes\Secrets;
use Ged\SourcesDistantes\Sources;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(\w+)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif (str_starts_with($arg, '--')) {
        $options[substr($arg, 2)] = '1';
    }
}
$total = max(1, (int) ($options['elements'] ?? 200000));
$taillePage = max(1, min(5000, (int) ($options['page'] ?? 1000)));
$pagesParTranche = max(1, (int) ($options['pages'] ?? 100));
$vignettes = (string) ($options['vignettes'] ?? '0') === '1';
$texte = (string) ($options['texte'] ?? '1') === '1';
$contenu = (string) ($options['contenu'] ?? '1') === '1';
$base = (string) ($options['base'] ?? 'gedv2_test');
\Ged\Socle\BasesAutorisees::exiger($base, 'le banc sources distantes');

$racine = dirname(__DIR__, 2);
$travail = sys_get_temp_dir() . '/gedv2-charge-sources-' . bin2hex(random_bytes(6));
@mkdir($travail . '/documents', 0775, true);
putenv('DB_NAME=' . $base);
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=' . $travail . '/documents');
putenv('SOURCES_CACHE_DOSSIER=' . $travail . '/cache');
putenv('SOURCES_VERROU_DOSSIER=' . $travail . '/verrous');
putenv('SOURCES_CLASSEMENT_AUTO=0');
putenv('SOURCES_VIGNETTES=' . ($vignettes ? '1' : '0'));
putenv('SOURCES_CONTENU=' . ($contenu ? '1' : '0'));
putenv('SOURCES_TEXTE=' . ($texte ? '1' : '0'));
putenv('SOURCES_TEXTE_MAX_KO=1');
putenv('SOURCES_CONTENU_MAX_MO=10');
putenv('GED_SECRETS_CLE=' . base64_encode(random_bytes(32)));

/** Faux serveur : pages calculées à la demande, contenu de quelques octets, aucun disque. */
final class SourceCharge implements SourceDistante
{
    public function __construct(private readonly int $total, private readonly int $taillePage)
    {
    }

    public function type(): string { return 'onedrive'; }
    public function libelle(): string { return 'Banc Graph (double)'; }

    public function lister(string $dossierId = '', ?string $jeton = null, int $taille = 200): PageDistante
    {
        return new PageDistante([]);
    }

    public function delta(?string $jeton = null): PageDelta
    {
        $offset = $jeton !== null && str_starts_with($jeton, 'p:') ? (int) substr($jeton, 2) : 0;
        $fin = min($this->total, $offset + $this->taillePage);
        $elements = [];
        for ($i = $offset; $i < $fin; ++$i) {
            $id = 'e' . str_pad((string) $i, 7, '0', STR_PAD_LEFT);
            $elements[] = new ElementDistant('onedrive', $id, 'Document ' . $id . '.txt', 'text/plain',
                48, '', null, 'Charge/' . $id . '.txt', '2026-12-01T00:00:00Z', 'https://exemple.test/' . $id);
        }
        $suivant = $fin < $this->total ? 'p:' . $fin : 'final';

        return new PageDelta($elements, $suivant, $fin >= $this->total);
    }

    public function contenu(string $elementId): FluxContenu
    {
        $flux = fopen('php://temp/maxmemory:1048576', 'w+b');
        fwrite($flux, 'Facture de maintenance ' . $elementId . ' 1200 CHF');
        rewind($flux);

        return new FluxContenu($flux, 'text/plain', 48);
    }

    public function lien(string $elementId): string { return 'https://exemple.test/' . $elementId; }
    public function droits(string $elementId): DroitsDistants { return DroitsDistants::lisibles(); }
    public function jetonInitial(): ?string { return null; }
}

$verrou = null;
if ($base === 'gedv2_test') {
    $verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
    if ($verrou === false || !flock($verrou, LOCK_EX)) {
        fwrite(STDERR, "verrou de la base de test indisponible\n");
        exit(1);
    }
}

$debut = microtime(true);
try {
    $config = new Config($racine);
    $pdo = Base::pdo($config);
    Schema::installer($pdo);
    foreach ([
        'TRUNCATE TABLE sources_textes', 'TRUNCATE TABLE sources_elements', 'TRUNCATE TABLE sources_journal',
        'TRUNCATE TABLE sources_taches', 'TRUNCATE TABLE sources_cache', 'TRUNCATE TABLE sources_distantes',
    ] as $remiseAZero) {
        $pdo->exec($remiseAZero);
    }
    $secrets = new Secrets(random_bytes(32));
    $sources = new Sources($config, $pdo, $secrets);
    $sourceId = $sources->creer('onedrive', 'Banc 200k', 'charge-' . bin2hex(random_bytes(3)), '', '',
        new JetonOAuth('jeton-banc'));
    $adaptateur = new SourceCharge($total, $taillePage);
    $indexeur = new Indexeur($config, $pdo, $sources, $adaptateur, $sourceId, null, null, null);

    $tache = $indexeur->demarrer();
    $debutTranche1 = microtime(true);
    $bilan1 = $indexeur->avancer($tache, $pagesParTranche);
    $duree1 = microtime(true) - $debutTranche1;
    $debutTranche2 = microtime(true);
    $bilan2 = $indexeur->avancer($tache, (int) ceil($total / $taillePage));
    $duree2 = microtime(true) - $debutTranche2;
    $duree = microtime(true) - $debut;

    $compte = (int) $pdo->query('SELECT COUNT(*) FROM sources_elements WHERE absent_le IS NULL')->fetchColumn();
    $textes = (int) $pdo->query('SELECT COUNT(*) FROM sources_textes')->fetchColumn();
    $db = (int) $pdo->query("SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables"
        . " WHERE table_schema = DATABASE() AND table_name LIKE 'sources\\_%'")->fetchColumn();
    $disque = 0;
    if (is_dir($travail)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($travail, FilesystemIterator::SKIP_DOTS)) as $f) {
            $disque += (int) $f->getSize();
        }
    }
    $resultat = [
        'elements_demandes' => $total,
        'elements_indexes' => $compte,
        'textes_indexes' => $textes,
        'taille_page' => $taillePage,
        'vignettes' => $vignettes,
        'texte_indexe' => $texte,
        'contenu_lu' => $contenu,
        'duree_s' => round($duree, 2),
        'duree_tranche1_s' => round($duree1, 2),
        'duree_tranche2_s' => round($duree2, 2),
        'elements_par_minute' => $duree > 0 ? (int) round($compte / $duree * 60) : 0,
        'memoire_pic_octets' => memory_get_peak_usage(true),
        'db_octets' => $db,
        'disque_temporaire_octets' => $disque,
        'octets_par_element' => $compte > 0 ? round(($db + $disque) / $compte, 2) : 0,
        'reprise' => [
            'tranche1_etat' => $bilan1['etat'],
            'tranche1_traite' => $bilan1['traite'],
            'tranche2_etat' => $bilan2['etat'],
            'tranche2_traite' => $bilan2['traite'],
            'jeton_final' => $sources->jetonDelta($sourceId),
        ],
        'quota_cache_octets' => (new \Ged\SourcesDistantes\CacheVignettes($config, $pdo))->quotaOctets(),
        'cache_octets' => (new \Ged\SourcesDistantes\CacheVignettes($config, $pdo))->occupation(),
        'fichiers_temporaires_restants' => count(glob(sys_get_temp_dir() . '/gedv2-source-extraction-*') ?: []),
    ];
    $dossierPreuves = $racine . '/recette/preuves/sources-distantes';
    if (!is_dir($dossierPreuves)) {
        mkdir($dossierPreuves, 0775, true);
    }
    $json = (string) json_encode($resultat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    file_put_contents($dossierPreuves . '/charge.json', $json);
    file_put_contents($dossierPreuves . '/charge-' . $total . '.json', $json);
    echo (string) json_encode($resultat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'banc sources-distantes : ' . $e->getMessage() . "\n");
    $code = 1;
} finally {
    // Le dossier de travail ne contient que des artefacts de banc : il est vidé intégralement.
    if (is_dir($travail)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($travail, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($travail);
    }
    if (is_resource($verrou)) {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

exit($code ?? 0);
