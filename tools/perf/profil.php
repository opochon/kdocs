<?php

declare(strict_types=1);

/**
 * Journal de temps par étape du lot v4-perf-2 (mode MESURE seulement, lecture seule).
 *
 *   php tools/perf/profil.php [--fonds=var/perf/documents]
 *
 * Rejoue le coût de `/workflows` étape par étape sur la base de TEST peuplée de 130 documents
 * (`php tools/perf/peupler.php --documents=130`) et affiche, pour chaque étape, le temps mesuré.
 * C'est le journal qui a établi les causes du lot :
 *
 *   - `getTableSchema(…, true)` relisait colonnes et index des trois tables à chaque affichage
 *     (~360 ms mesurés) ; `Schema::tablesPresentes` lit `information_schema` (< 1 ms) ;
 *   - `Fonds::toutes()` faisait un `SELECT` PAR pièce quand le `.meta.json` n'a pas d'identifiant
 *     (41 requêtes pour 40 pièces) ; la résolution est désormais un lot `IN (...)` ;
 *   - la liste `/workflows` ne scanne plus le fonds du tout (aucun document affiché).
 *
 * Aucune écriture, aucun chronomètre dans le code de production : ce script vit hors du chemin des
 * requêtes. Base `gedv2_test` uniquement, fonds synthétique sous `var/` uniquement.
 */

use Ged\Base;
use Ged\Config;
use Ged\Socle\BaseYii;
use Ged\Workflows\Circuits;
use Ged\Workflows\Ecran;
use Ged\Workflows\Fonds;
use Ged\Workflows\Gabarits;
use Ged\Workflows\Journal;
use Ged\Workflows\Regles;
use Ged\Workflows\Schema;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

$fonds = 'var/perf/documents';
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--fonds=(.+)$/', $argument, $m) === 1) {
        $fonds = $m[1];
    } else {
        fwrite(STDERR, "usage : php tools/perf/profil.php [--fonds=var/perf/documents]\n");
        exit(2);
    }
}

// Base de test imposée, quel que soit le .env local ; le fonds de mesure vit sous var/.
$fondsAbsolu = preg_match('#^[A-Za-z]:|^/#', $fonds) === 1 ? $fonds : $racine . '/' . $fonds;
putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');
putenv('STORAGE_ROOT=' . $fondsAbsolu);

/** Mesure une étape et rend son résultat, en imprimant une ligne du journal. */
$etape = static function (string $nom, callable $action): mixed {
    $debut = microtime(true);
    $resultat = $action();
    $ms = (microtime(true) - $debut) * 1000;
    printf("%-52s %8.1f ms  %s\n", $nom, $ms, is_scalar($resultat) ? (string) $resultat : '');

    return $resultat;
};

$config = new Config($racine);
$pdo = $etape('Base::pdo (connexion partagée)', static fn (): PDO => Base::pdo($config));

$etape('Schema::tablesPresentes (information_schema)', static fn (): string => Schema::tablesPresentes($pdo) ? 'ok' : 'absent');

// Référence : l'ANCIEN chemin, qui relisait colonnes et index des trois tables à chaque appel.
$db = BaseYii::connexionPourPdo($pdo);
$etape('référence : getTableSchema(..., true) x3', static function () use ($db): string {
    $presentes = true;
    foreach (['workflow_definitions', 'workflow_instances', 'workflow_journal'] as $table) {
        $presentes = $presentes && $db->getSchema()->getTableSchema($table, true) !== null;
    }

    return $presentes ? 'ok' : 'absent';
});

$etape('Regles::toutes', static fn (): int => count((new Regles($pdo))->toutes()));
$etape('Circuits::toutes', static fn (): int => count((new Circuits($pdo))->toutes()));
$etape('Journal::recents(25)', static fn (): int => count((new Journal($pdo))->recents(25)));
$etape('Gabarits::catalogue', static fn (): int => count(Gabarits::catalogue($pdo)));
$etape('Fonds::toutes (lot d’identifiants)', static fn (): int => count(Fonds::depuis($config, $pdo)->toutes()));
$etape('Ecran::donnees (page /workflows)', static fn (): int => count((new Ecran($config, $pdo))->donnees([])));
