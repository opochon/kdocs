<?php

declare(strict_types=1);

/** État exclusif du fonds versionné de l'oracle Recherche. */
$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Config;
use Ged\Recherche\IndexPleinTexte;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Socle\Reconstructeur;
use Ged\Socle\Schema as SchemaSocle;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation recherche : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    $fonds = str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents'));
    if ($config->get('DB_NAME') !== 'gedv2_test' || !str_ends_with($fonds, 'tests/corpus/apercu/documents')) {
        throw new RuntimeException('préparation recherche refusée hors du corpus synthétique de test');
    }
    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    SchemaSocle::installer($pdo);
    SchemaRecherche::installer($pdo);
    // ÉTAT EXCLUSIF : le fonds de ce parcours est le corpus VERSIONNÉ (201…215). Les dépôts des
    // autres parcours (dossier daté, partages de démonstration, conflit de versions) laissaient des
    // centaines de `.meta.json` revendiquant les mêmes identifiants ; la reconstruction les relisait
    // et 190 fichiers restaient « en auto », donc les titres se dupliquaient et `resultat-204`
    // disparaissait (défaut de la porte e2e relevé en reprenant les oracles d'écran).
    foreach (['2026', 'Sans_date', 'Sans date', 'Partages', '.e2e-conflit', '.corbeille', '.depot-fileserver', '.ged'] as $genere) {
        purgerDossier($fonds . '/' . $genere);
    }
    remettreEtatFondsE2e($pdo);
    // Les identifiants 201..213 font partie du contrat visuel historique de ce corpus, jamais d'un reste
    // d'un autre fonds. La reconstruction relit les fichiers; leurs .meta.json remettent ensuite ces ids.
    (new Reconstructeur($config))->reconstruire();
    // Les identifiants du dossier sont reposés d'un coup, par un décalage intermédiaire : MySQL contrôle
    // l'unicité ligne par ligne, et un fichier du fonds peut porter un petit identifiant déjà occupé par
    // la ligne auto-incrémentée d'un autre (démonstration déposée avant ce script : « Duplicata du champ
    // 'N' pour la clef PRIMARY »). Les tables filles suivent par la table de correspondance, sinon les
    // versions pointeraient vers les identifiants temporaires.
    $pdo->exec('CREATE TEMPORARY TABLE corr_ids (ancien INT NOT NULL PRIMARY KEY, nouveau INT NOT NULL)');
    $pdo->exec("INSERT INTO corr_ids (ancien, nouveau) SELECT id, CAST(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.id')) AS UNSIGNED) FROM documents");
    // Décalage calculé AU-DESSUS du plus grand identifiant présent : un décalage fixe (100 000) finit par
    // percuter une ligne laissée par une préparation précédente, et MySQL refuse alors la PRIMARY.
    $decalage = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM documents')->fetchColumn();
    $pdo->exec('UPDATE documents SET id = id + ' . $decalage);
    foreach (['document_versions', 'document_deplacements', 'document_collaboration', 'classement_expertise',
        'ingestion_travaux', 'ingestion_ocr_amelioration', 'workflow_instances', 'workflow_journal'] as $table) {
        try {
            $pdo->exec("UPDATE `$table` f JOIN corr_ids k ON k.ancien = f.document_id SET f.document_id = k.nouveau");
        } catch (PDOException) {
            // Secteur non installé pour ce parcours : rien à reporter.
        }
    }
    // Repose des identifiants historiques, un par un, en sautant ceux que PLUSIEURS fichiers
    // revendiquent : deux .meta.json peuvent porter le même id (reste d'une préparation antérieure) et
    // MySQL refuserait alors la PRIMARY. Ces lignes gardent leur identifiant auto — la préparation ne
    // casse plus le parcours, et le cas est nommé.
    $lignes = $pdo->query("SELECT id, JSON_UNQUOTE(JSON_EXTRACT(meta, '$.id')) AS cible FROM documents")->fetchAll(\PDO::FETCH_ASSOC);
    $compte = array_count_values(array_map(static fn (array $l): string => (string) ($l['cible'] ?? ''), $lignes));
    $reposer = $pdo->prepare('UPDATE documents SET id = ? WHERE id = ?');
    $doublons = 0;
    foreach ($lignes as $ligne) {
        $cible = (string) ($ligne['cible'] ?? '');
        if ($cible === '' || !ctype_digit($cible)) {
            continue;
        }
        if (($compte[$cible] ?? 0) > 1) {
            $doublons++;
            continue;
        }
        $reposer->execute([(int) $cible, (int) $ligne['id']]);
    }
    if ($doublons > 0) {
        fwrite(STDERR, "préparation recherche : {$doublons} identifiant(s) revendiqué(s) par plusieurs fichiers laissé(s) en auto\n");
    }
    $pdo->exec('ALTER TABLE documents AUTO_INCREMENT = 214');
    IndexPleinTexte::depuis($config, $pdo)->synchroniser(null);
} catch (Throwable $e) {
    fwrite(STDERR, 'préparation recherche : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

/** Supprime récursivement un dossier de travail du fonds synthétique (aucune donnée réelle). */
function purgerDossier(string $chemin): void
{
    if (!is_dir($chemin)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($chemin);
}
