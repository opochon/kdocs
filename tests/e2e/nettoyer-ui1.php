<?php
declare(strict_types=1);

/** Retire uniquement le fonds synthétique et le compte du lot dc-ui1 (base gedv2_test). */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Base;
use Ged\Config;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "nettoyage ui1 : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('nettoyage ui1 : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'var/oracles/ui1/documents')), '/');
    Base::assurerBase($config);
    $pdo = Base::pdo($config);

    $titres = [
        'Version UI1', 'Relevé de compte Client Fictif', 'Contrat entretien chaudière',
        'Contrat maintenance fictif', 'Courrier administratif fictif', 'Facture 2026-118',
    ];
    $marques = implode(',', array_fill(0, count($titres), '?'));
    $requete = $pdo->prepare("SELECT id FROM documents WHERE titre IN ($marques) OR titre LIKE ?");
    $requete->execute([...$titres, 'Document défilement %']);
    $ids = array_map('intval', $requete->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $places = implode(',', array_fill(0, count($ids), '?'));
        foreach (['document_versions', 'document_deplacements', 'document_collaboration', 'recherche_textes'] as $table) {
            try {
                $colonne = $table === 'recherche_textes' ? 'document_id' : 'document_id';
                $pdo->prepare("DELETE FROM `$table` WHERE $colonne IN ($places)")->execute($ids);
            } catch (PDOException) {
                // La table dérivée n'existe pas dans cet état de base : rien à retirer.
            }
        }
        $pdo->prepare("DELETE FROM documents WHERE id IN ($places)")->execute($ids);
    }

    $idCompte = (int) $pdo->query("SELECT id FROM comptes WHERE identifiant = 'ui1@gedv2.test'")->fetchColumn();
    if ($idCompte > 0) {
        try {
            $pdo->prepare('DELETE FROM yii_rbac_assignment WHERE user_id = ?')->execute([(string) $idCompte]);
        } catch (PDOException) {
            // RBAC absent : rien à retirer.
        }
        $pdo->prepare("DELETE FROM comptes WHERE identifiant = 'ui1@gedv2.test'")->execute();
    }

    $dossierOracle = $racine . '/var/oracles/ui1';
    if (is_dir($dossierOracle)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossierOracle, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $element) {
            $element->isDir() ? rmdir($element->getPathname()) : unlink($element->getPathname());
        }
        rmdir($dossierOracle);
    }
    echo "nettoyé : " . count($ids) . " document(s)\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'nettoyage ui1 : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}
