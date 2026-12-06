<?php

declare(strict_types=1);

/**
 * php tests/oracles/classement/mesurer-copie.php <copie-privee> <sortie.json> [--ia]
 * Copie attendue : copie.json (manifest SHA256), fonds/, documents.json, verite.json,
 * base-source.sql (sauvegarde). Aucun mode d'application. IA figée dans ia/ ; sans --ia,
 * une réponse manquante est une erreur nommée, jamais une réponse inventée depuis la vérité.
 */

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Classement\ClientIa;
use Ged\Classement\InfomaniakClient;
use Ged\Classement\MesureCopie;
use Ged\Classement\Reclassement;
use Ged\Classement\ReponseIa;
use Ged\Config;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/** @return array<mixed> */
function lireJsonCopie(string $chemin): array
{
    $valeur = json_decode((string) file_get_contents($chemin), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($valeur)) {
        throw new RuntimeException('mesure : JSON non structuré ' . basename($chemin));
    }
    return $valeur;
}

/** @param array<mixed> $manifest */
function verifierCopie(string $copie, array $manifest): void
{
    if (!isset($manifest['base_sha256']) || hash_file('sha256', $copie . '/base-source.sql') !== $manifest['base_sha256']) {
        throw new RuntimeException('mesure : sauvegarde SQL modifiée ou empreinte absente');
    }
    foreach ($manifest['fichiers'] as $fichier) {
        $relatif = str_replace('\\', '/', $fichier['chemin']);
        $chemin = realpath($copie . '/fonds/' . $relatif);
        $fonds = str_replace('\\', '/', (string) realpath($copie . '/fonds')) . '/';
        if ($chemin === false || !str_starts_with(str_replace('\\', '/', $chemin), $fonds)
            || hash_file('sha256', $chemin) !== $fichier['sha256']) {
            throw new RuntimeException('mesure : copie modifiée ou chemin hors fonds');
        }
    }
}

/** Tables temporaires de cette connexion : aucune table partagée de gedv2_test n'est modifiée. */
function restaurerMemoireCopie(PDO $pdo, string $copie): void
{
    $sql = (string) file_get_contents($copie . '/base-source.sql');
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'gedv2_test') {
        throw new RuntimeException('mesure : restauration interdite hors gedv2_test');
    }
    foreach (['classement_choix', 'classement_expertise', 'classement_modele'] as $table) {
        if (preg_match('/^CREATE TABLE `' . $table . '` .*?;\r?\n/ms', $sql, $creation) !== 1) {
            throw new RuntimeException('mesure : table de classement absente de la sauvegarde');
        }
        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS `' . $table . '`');
        $pdo->exec(str_replace('CREATE TABLE `' . $table . '`', 'CREATE TEMPORARY TABLE `' . $table . '`', $creation[0]));
        if (preg_match_all('/^INSERT INTO `' . $table . '` .*?;\r?\n/ms', $sql, $insertions)) {
            foreach ($insertions[0] as $insertion) {
                $pdo->exec($insertion);
            }
        }
    }
}

try {
    if ($argc < 3 || $argc > 4 || ($argc === 4 && $argv[3] !== '--ia')) {
        throw new RuntimeException('Usage : mesurer-copie.php <copie-privee> <sortie.json> [--ia]');
    }
    $copie = realpath($argv[1]);
    $racine = str_replace('\\', '/', dirname(__DIR__, 3));
    if ($copie === false || str_starts_with(strtolower(str_replace('\\', '/', $copie)) . '/', strtolower($racine) . '/')
        || !is_file($copie . '/copie.json') || !is_file($copie . '/base-source.sql')) {
        throw new RuntimeException('mesure : copie privée complète hors dépôt requise');
    }
    $sortieParent = realpath(dirname($argv[2]));
    if ($sortieParent === false || strtolower(str_replace('\\', '/', $sortieParent)) !== strtolower(str_replace('\\', '/', $copie))) {
        throw new RuntimeException('mesure : résultat attendu directement dans le dossier privé de copie');
    }
    if (is_link($argv[2]) || pathinfo($argv[2], PATHINFO_EXTENSION) !== 'json'
        || in_array(strtolower(basename($argv[2])), ['copie.json', 'documents.json', 'verite.json'], true)) {
        throw new RuntimeException('mesure : le résultat ne doit pas écraser un fichier de référence');
    }
    $manifest = lireJsonCopie($copie . '/copie.json');
    verifierCopie($copie, $manifest);
    putenv('DB_NAME=gedv2_test');
    putenv('APP_ENV=test');
    putenv('STORAGE_ROOT=' . $copie . '/fonds');
    $config = new Config(dirname(__DIR__, 3));
    $pdo = Base::pdo($config);
    restaurerMemoireCopie($pdo, $copie);
    // La transaction interdit toute écriture du classeur pendant la mesure.
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $local = ClientCompatibleOpenAi::depuisConfig($config);
    $client = $local->disponible() ? $local : new InfomaniakClient($config);
    $avecReseau = $argc === 4;
    $cache = new class ($client, $copie . '/ia', $avecReseau) implements ClientIa {
        private bool $manquante = false;
        public function __construct(private readonly ClientIa $client, private readonly string $dossier, private readonly bool $reseau)
        {
        }

        public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
        {
            $fichier = $this->dossier . '/' . hash('sha256', $texte . json_encode($typesConnus)) . '.json';
            if (is_file($fichier)) {
                $r = json_decode((string) file_get_contents($fichier), true, 512, JSON_THROW_ON_ERROR);
                return $r === null ? null : new ReponseIa(...$r);
            }
            if (!$this->reseau) {
                $this->manquante = true;
                throw new RuntimeException('mesure : réponse IA figée absente');
            }
            $r = $this->client->classer($texte, $nomFichier, $typesConnus);
            if (!is_dir($this->dossier) && !mkdir($this->dossier, 0775, true)) {
                throw new RuntimeException('mesure : création du cache impossible');
            }
            if (file_put_contents($fichier, json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) === false) {
                throw new RuntimeException('mesure : écriture du cache impossible');
            }
            return $r;
        }

        public function disponible(): bool { return true; }
        public function aExpire(): bool { return $this->client->aExpire(); }
        public function modele(): string { return $this->client->modele(); }
        public function verifier(): void
        {
            if ($this->manquante) {
                throw new RuntimeException('mesure : rejeu incomplet, réponse IA figée absente');
            }
        }
    };
    $classeur = new ClasseurGed($config, $pdo, $cache, enregistrerDestinataires: false);
    $pieces = [];
    $chemins = [];
    $documents = lireJsonCopie($copie . '/documents.json');
    $metadonnees = array_filter($manifest['fichiers'], static fn (array $f): bool => str_ends_with($f['chemin'], '.meta.json'));
    if (count($documents) !== count($metadonnees) || count($documents) !== 133) {
        throw new RuntimeException('mesure : les 133 documents de la copie sont requis');
    }
    foreach ($documents as $document) {
        $chemin = str_replace('\\', '/', $document['chemin']);
        $connus = array_map(static fn (array $f): string => str_replace('\\', '/', $f['chemin']), $metadonnees);
        if (!in_array($chemin, $connus, true) || isset($chemins[$chemin])) {
            throw new RuntimeException('mesure : métadonnée absente du manifeste ou dupliquée');
        }
        $chemins[$chemin] = true;
        $meta = lireJsonCopie($copie . '/fonds/' . $chemin);
        $r = $classeur->proposer($meta['texte'] ?? '', [], basename($chemin, '.meta.json'));
        $cache->verifier();
        $r['dossier_derive'] = dirname(Reclassement::cheminPrevu($r, 'piece.pdf'));
        $pieces[] = ['id' => $document['id'], 'proposition' => $r];
        fwrite(STDERR, $document['id'] . ' mesuré' . PHP_EOL);
    }
    $pdo->rollBack();
    verifierCopie($copie, $manifest);
    $mesure = MesureCopie::comparer($pieces, lireJsonCopie($copie . '/verite.json'));
    $mesure['base_sha256'] = hash_file('sha256', $copie . '/base-source.sql');
    $mesure['reference_sha256'] = hash_file('sha256', $copie . '/verite.json');
    if (file_put_contents($argv[2], json_encode($mesure, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
        throw new RuntimeException('mesure : écriture du résultat impossible');
    }
    echo json_encode(array_diff_key($mesure, ['detail' => true]), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    exit($mesure['porte'] ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Mesure impossible : ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
