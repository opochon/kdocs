<?php

declare(strict_types=1);

/**
 * Porte du classement : mesure l'état réel d'une instance et sort en erreur tant qu'un seul
 * critère est rouge. C'est le contrôle du chantier « classement » (docs/PLAN-CLASSEMENT.md).
 *
 *   GED_ENV=C:/ged-local/instance.env php tools/classement/objectif.php
 *   php tools/classement/objectif.php --verite=verite.json --json
 *
 * Options :
 *   --verite=FICHIER  vérité de référence (JSON) : { "<chemin_relatif>": { "type": …, "emetteur": …,
 *                     "date": "AAAA-MM-JJ" } }. Sans elle, l'exactitude n'est PAS mesurée : elle
 *                     compte comme rouge nommé, jamais comme un vert.
 *   --json            imprime aussi le rapport machine.
 *
 * Codes de sortie : 0 tout est vert ; 1 au moins un critère échoue ou n'est pas mesurable ;
 * 2 option inconnue, base ou fonds illisible.
 *
 * Lecture seule : aucun document, aucun fichier du fonds n'est modifié.
 */

use Ged\Base;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Socle\Nomenclature;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

$options = ['verite' => null, 'json' => false];
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--verite=')) {
        $options['verite'] = substr($argument, 9);
    } elseif ($argument === '--json') {
        $options['json'] = true;
    } elseif ($argument === '--aide' || $argument === '-h') {
        fwrite(STDOUT, "Usage : php tools/classement/objectif.php [--verite=FICHIER] [--json]\n");
        exit(0);
    } else {
        fwrite(STDERR, "Option inconnue : $argument\n");
        exit(2);
    }
}

/** @var list<array{id:string, libelle:string, valeur:string, seuil:string, etat:string}> $controles */
$controles = [];

/**
 * @param 'vert'|'rouge'|'non_mesure' $etat
 */
$ajouter = static function (string $id, string $libelle, string $valeur, string $seuil, string $etat) use (&$controles): void {
    $controles[] = ['id' => $id, 'libelle' => $libelle, 'valeur' => $valeur, 'seuil' => $seuil, 'etat' => $etat];
};

try {
    $config = new Config($racine);
    $pdo = Base::pdo($config);
    $base = $config->get('DB_NAME', 'gedv2');
} catch (Throwable $e) {
    fwrite(STDERR, "objectif : base illisible — " . $e->getMessage() . "\n");
    exit(2);
}

try {
    $total = (int) $pdo->query(
        'SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL'
    )->fetchColumn();

    // 1. Garde B des seuils : aucun document validé sans date ni émetteur.
    $sansMetadonnees = (int) $pdo->query(
        "SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL AND statut = 'valide'
         AND (emetteur IS NULL OR emetteur = '' OR date_document IS NULL)"
    )->fetchColumn();
    $ajouter('B', 'validés sans date ou sans émetteur', (string) $sansMetadonnees, '0',
        $sansMetadonnees === 0 ? 'vert' : 'rouge');

    // 2. Part des pièces qui portent un émetteur (le défaut constaté : 17 %).
    $avecEmetteur = (int) $pdo->query(
        "SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL AND emetteur IS NOT NULL AND emetteur <> ''"
    )->fetchColumn();
    $partEmetteur = $total > 0 ? $avecEmetteur / $total : 0.0;
    $ajouter('E1', 'pièces avec un émetteur', sprintf('%d / %d (%.0f %%)', $avecEmetteur, $total, 100 * $partEmetteur),
        '≥ 90 %', $partEmetteur >= 0.90 ? 'vert' : 'rouge');

    // 3. Aucun émetteur qui soit une phrase (pied de page, consigne, formule de politesse).
    $phrases = 0;
    /** @var list<string> $exemples */
    $exemples = [];
    $lignes = $pdo->query(
        "SELECT emetteur FROM documents WHERE supprime_le IS NULL AND emetteur IS NOT NULL AND emetteur <> ''"
    );
    foreach ($lignes === false ? [] : $lignes->fetchAll(PDO::FETCH_COLUMN) as $emetteur) {
        if (!Regles::emetteurCredible((string) $emetteur)) {
            $phrases++;
            if (count($exemples) < 3) {
                $exemples[] = mb_substr(trim((string) $emetteur), 0, 40);
            }
        }
    }
    $ajouter('E2', 'émetteurs qui sont une phrase', $phrases . ($exemples !== [] ? ' — ex. ' . implode(' | ', $exemples) : ''),
        '0', $phrases === 0 ? 'vert' : 'rouge');

    // 4. Titres utilisables : jamais un numéro de fichier ni un nom brut.
    $titresMauvais = 0;
    $lignes = $pdo->query("SELECT titre, nom FROM documents WHERE supprime_le IS NULL");
    foreach ($lignes === false ? [] : $lignes->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
        if (!Regles::titreExistantUtilisable((string) ($ligne['titre'] ?? ''), (string) ($ligne['nom'] ?? ''))) {
            $titresMauvais++;
        }
    }
    $ajouter('T', 'titres non utilisables (numéro, nom brut)', (string) $titresMauvais, '0',
        $titresMauvais === 0 ? 'vert' : 'rouge');

    // 5. Devise : un montant sans devise ne doit jamais s'afficher « CHF » (colonne « Montant CHF »).
    $colonnes = $pdo->query('SHOW COLUMNS FROM documents LIKE \'devise\'');
    $aDevise = $colonnes !== false && $colonnes->fetch() !== false;
    $couverture = '';
    $invalides = 0;
    if ($aDevise) {
        $avecMontant = (int) $pdo->query(
            'SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL AND montant IS NOT NULL'
        )->fetchColumn();
        $avecDevise = (int) $pdo->query(
            "SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL AND montant IS NOT NULL
             AND devise IS NOT NULL AND devise <> ''"
        )->fetchColumn();
        $invalides = (int) $pdo->query(
            "SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL AND devise IS NOT NULL AND devise <> ''
             AND devise NOT IN ('CHF','EUR','USD','GBP')"
        )->fetchColumn();
        $couverture = sprintf('%d / %d montants ont une devise lue (%.0f %%)',
            $avecDevise, $avecMontant, $avecMontant > 0 ? 100 * $avecDevise / $avecMontant : 100.0);
    }
    $ajouter('M', 'devise portée par le document',
        $aDevise ? ($invalides === 0 ? 'colonne présente, 0 code invalide' : $invalides . ' code(s) invalide(s)') : 'colonne absente',
        'présente, 0 code invalide', $aDevise && $invalides === 0 ? 'vert' : 'rouge');
    if ($aDevise) {
        // Mesure publiée, pas un seuil : une devise inconnue laisse le nombre nu, sans inventer « CHF ».
        $ajouter('M2', 'couverture de la devise (information)', $couverture, '—', 'vert');
    }

    // 6. Nomenclature : les types que les règles savent lire existent sur l'instance.
    $types = (new Nomenclature($config))->types();
    $manquants = [];
    foreach (Nomenclature::TYPES_DEFAUT as $type) {
        if (!Regles::typeDansNomenclature($type, $types)) {
            $manquants[] = $type;
        }
    }
    $ajouter('N', 'types livrés absents de la nomenclature',
        $manquants === [] ? 'aucun' : implode(', ', $manquants), 'aucun',
        $manquants === [] ? 'vert' : 'rouge');

    // 7. Exactitude : seulement si une vérité de référence est fournie.
    $verite = null;
    if (is_string($options['verite']) && $options['verite'] !== '' && is_file($options['verite'])) {
        $verite = json_decode((string) file_get_contents((string) $options['verite']), true);
    }
    if (!is_array($verite)) {
        $ajouter('X', 'exactitude type / émetteur / date', 'non mesurée (aucune vérité fournie)', '≥ 95 / 90 / 95 %', 'non_mesure');
    } else {
        // E1b : la couverture RÉELLE. La vérité déclare certaines pièces sans émetteur (analyses
        // internes, conventions entre particuliers) : les compter comme des manques fausse le taux.
        $attendus = 0;
        $pourvus = 0;
        foreach ($verite as $attendu) {
            if (!is_array($attendu) || trim((string) ($attendu['emetteur'] ?? '')) === '') {
                continue;
            }
            $attendus++;
        }
        if ($attendus > 0) {
            $lignes = $pdo->query('SELECT chemin_relatif, emetteur FROM documents WHERE supprime_le IS NULL');
            foreach ($lignes === false ? [] : $lignes->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
                $attendu = $verite[(string) ($ligne['chemin_relatif'] ?? '')] ?? null;
                if (!is_array($attendu) || trim((string) ($attendu['emetteur'] ?? '')) === '') {
                    continue;
                }
                if (trim((string) ($ligne['emetteur'] ?? '')) !== '') {
                    $pourvus++;
                }
            }
            $part = $pourvus / $attendus;
            $ajouter('E1b', 'pièces dont la vérité attend un émetteur', sprintf('%d / %d (%.0f %%)', $pourvus, $attendus, 100 * $part),
                '≥ 90 %', $part >= 0.90 ? 'vert' : 'rouge');
        }

        $justes = ['type' => 0, 'emetteur' => 0, 'date' => 0];
        $vus = 0;
        $lignes = $pdo->query(
            "SELECT chemin_relatif, type, emetteur, date_document FROM documents WHERE supprime_le IS NULL"
        );
        foreach ($lignes === false ? [] : $lignes->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $chemin = (string) ($ligne['chemin_relatif'] ?? '');
            $attendu = $verite[$chemin] ?? null;
            if (!is_array($attendu)) {
                continue;
            }
            $vus++;
            if (Regles::memeType((string) ($ligne['type'] ?? ''), (string) ($attendu['type'] ?? ''))) {
                $justes['type']++;
            }
            if (Regles::normaliser((string) ($ligne['emetteur'] ?? '')) === Regles::normaliser((string) ($attendu['emetteur'] ?? ''))) {
                $justes['emetteur']++;
            }
            if ((string) ($ligne['date_document'] ?? '') === (string) ($attendu['date'] ?? '')) {
                $justes['date']++;
            }
        }
        if ($vus === 0) {
            $ajouter('X', 'exactitude type / émetteur / date', 'non mesurée (vérité sans pièce correspondante)', '≥ 95 / 90 / 95 %', 'non_mesure');
        } else {
            $taux = static fn (int $n): float => $n / $vus;
            $vert = $taux($justes['type']) >= 0.95 && $taux($justes['emetteur']) >= 0.90 && $taux($justes['date']) >= 0.95;
            $ajouter('X', 'exactitude type / émetteur / date',
                sprintf('%.0f %% / %.0f %% / %.0f %% sur %d pièces',
                    100 * $taux($justes['type']), 100 * $taux($justes['emetteur']), 100 * $taux($justes['date']), $vus),
                '≥ 95 / 90 / 95 %', $vert ? 'vert' : 'rouge');
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, "objectif : mesure impossible — " . $e->getMessage() . "\n");
    exit(2);
}

$rouges = array_values(array_filter($controles, static fn (array $c): bool => $c['etat'] !== 'vert'));

fwrite(STDOUT, sprintf("Porte du classement — base %s, %d pièces\n\n", $base, $total));
foreach ($controles as $controle) {
    $marque = match ($controle['etat']) {
        'vert' => '[vert]      ',
        'rouge' => '[ROUGE]     ',
        default => '[non mesuré]',
    };
    fwrite(STDOUT, sprintf("%s %-42s %-45s (seuil : %s)\n",
        $marque, $controle['libelle'], $controle['valeur'], $controle['seuil']));
}
fwrite(STDOUT, "\n");

if ($options['json']) {
    fwrite(STDOUT, (string) json_encode(['base' => $base, 'pieces' => $total, 'controles' => $controles], JSON_UNESCAPED_UNICODE) . "\n");
}

if ($rouges === []) {
    fwrite(STDOUT, "Résultat : VERT\n");
    exit(0);
}

$causes = array_map(static fn (array $c): string => $c['id'], $rouges);
fwrite(STDOUT, sprintf("Résultat : ROUGE — %d cause(s) : %s\n", count($rouges), implode(', ', $causes)));
exit(1);
