<?php

declare(strict_types=1);

// Processus concurrent de la suite « Casse » : joue UN geste de la GED sur la base de TEST, après une
// barrière (fichier « go ») pour que plusieurs processus partent ensemble. Sortie : une ligne JSON.
//   agir.php <barrière> deposer <fichier> <titre>
//   agir.php <barrière> valider <id> <type> <émetteur>
//   agir.php <barrière> version <id> <fichier>
// Garde : jamais une autre base que gedv2_test.

require dirname(__DIR__, 4) . '/vendor/autoload.php';

if (getenv('DB_NAME') !== 'gedv2_test') {
    fwrite(STDERR, "refus : ce processus ne travaille que sur gedv2_test\n");
    exit(3);
}
[, $barriere, $geste] = $argv;
$config = new \Ged\Config(dirname(__DIR__, 4));
$depot = new \Ged\Socle\DepotFichiers($config);

$attente = microtime(true) + 20;
while (!is_file($barriere) && microtime(true) < $attente) {
    usleep(2000);
}

try {
    $retour = match ($geste) {
        'deposer' => ['id' => $depot->deposer($argv[3], ['titre' => $argv[4], 'type' => 'facture', 'date' => '2026-01-05'])],
        'valider' => (static function () use ($depot, $argv): array {
            $depot->mettreAJour((int) $argv[3], ['statut' => 'valide', 'type' => $argv[4], 'emetteur' => $argv[5]], 'valideur-' . $argv[4]);
            return ['ok' => true];
        })(),
        'version' => ['numero' => $depot->remplacerContenu((int) $argv[3], $argv[4], 'auteur-version')],
        default => throw new \InvalidArgumentException("geste inconnu : $geste"),
    };
    echo json_encode(['ok' => true] + $retour), "\n";
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'code' => $e->getCode(), 'message' => explode("\n", $e->getMessage(), 2)[0]]), "\n";
}
