<?php

declare(strict_types=1);

/**
 * Reclasse les documents existants d'une instance avec les règles v3 (type, émetteur, date, titre,
 * rangement). DRY-RUN PAR DÉFAUT : rien n'est écrit sans `--appliquer`.
 *
 *   php tools/classement/reclasser.php                 # liste les changements, n'écrit rien
 *   php tools/classement/reclasser.php --appliquer     # écrit les métadonnées et déplace le rangement
 *   php tools/classement/reclasser.php --json          # sortie machine
 *   php tools/classement/reclasser.php --auteur=OPO    # auteur inscrit dans le journal
 *
 * Aucun document n'est exclu ni supprimé : un document dont le classement a été validé par un humain
 * est conservé tel quel et compté (« choix humain conservé »). Une erreur sur une pièce est nommée et
 * n'interrompt pas les autres. Le texte vient du `.meta.json` ; à défaut, il est relu du PDF par
 * `pdftotext -layout`, le même lecteur que l'ingestion.
 */

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Config;
use Ged\Ingestion\Ocr\TexteNatifPdf;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

$options = ['appliquer' => false, 'json' => false, 'auteur' => 'reclassement'];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--appliquer') {
        $options['appliquer'] = true;
    } elseif ($argument === '--json') {
        $options['json'] = true;
    } elseif (str_starts_with($argument, '--auteur=')) {
        $options['auteur'] = substr($argument, 9);
    } elseif ($argument === '--aide' || $argument === '-h') {
        fwrite(STDOUT, "Usage : php tools/classement/reclasser.php [--appliquer] [--json] [--auteur=NOM]\n");
        exit(0);
    } else {
        fwrite(STDERR, "Option inconnue : $argument\n");
        exit(2);
    }
}

$config = new Config($racine);
$pdo = Base::pdo($config);
$depot = new DepotFichiers($config);
$classeur = new ClasseurGed($config, $pdo);
$lecteur = new TexteNatifPdf();

$compte = ['documents' => 0, 'changes' => 0, 'appliques' => 0, 'inchanges' => 0, 'conserves_humain' => 0, 'erreurs' => 0];
$lignes = [];

foreach ($depot->lister() as $ligne) {
    $compte['documents']++;
    $id = (int) $ligne['id'];
    $chemin = (string) $ligne['chemin_relatif'];
    $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);
    $meta = is_array($meta) ? $meta : [];

    if (($meta['classement']['source'] ?? '') === 'humain') {
        $compte['conserves_humain']++;
        $lignes[] = ['id' => $id, 'chemin' => $chemin, 'etat' => 'conserve_humain',
            'raison' => 'classement validé par un humain : conservé tel quel'];
        continue;
    }

    $texte = (string) ($meta['texte'] ?? '');
    if (trim($texte) === '') {
        $absolu = $depot->cheminAbsolu($chemin);
        $lecture = is_file($absolu) ? $lecteur->lireFichier($absolu) : null;
        $texte = $lecture !== null ? implode("\f", $lecture) : '';
    }
    if (trim($texte) === '') {
        $compte['erreurs']++;
        $lignes[] = ['id' => $id, 'chemin' => $chemin, 'etat' => 'erreur',
            'raison' => 'texte absent : ni .meta.json ni pdftotext ne lisent la pièce'];
        continue;
    }

    try {
        $proposition = $classeur->proposer($texte, [], basename($chemin));
    } catch (Throwable $e) {
        $compte['erreurs']++;
        $lignes[] = ['id' => $id, 'chemin' => $chemin, 'etat' => 'erreur',
            'raison' => 'classement : ' . $e->getMessage()];
        continue;
    }

    $nouvelles = [
        'titre' => $proposition['titre'] ?? (string) ($meta['titre'] ?? basename($chemin)),
        'type' => $proposition['type'] ?? null,
        'emetteur' => $proposition['emetteur'] ?? null,
        'date' => $proposition['date'] ?? null,
        'montant' => $proposition['montant'] ?? null,
        'etiquettes' => $proposition['etiquettes'] ?? [],
        'raison' => $proposition['raison'] ?? null,
        'classement' => ['source' => $proposition['source'] ?? null, 'confiance' => $proposition['confiance'] ?? null,
            'preuve' => $proposition['preuve'] ?? null],
        'statut' => !empty($proposition['valide']) ? 'valide' : 'a_controler',
    ];

    $changements = [];
    foreach (['titre', 'type', 'emetteur', 'date', 'statut'] as $cle) {
        $avant = $meta[$cle] ?? null;
        $apres = $nouvelles[$cle] ?? null;
        if (memeValeur($avant, $apres)) {
            continue;
        }
        $changements[$cle] = ['avant' => $avant, 'apres' => $apres];
    }
    if ($changements === []) {
        $compte['inchanges']++;
        $lignes[] = ['id' => $id, 'chemin' => $chemin, 'etat' => 'inchange', 'changements' => []];
        continue;
    }

    $compte['changes']++;
    $nouveauChemin = cheminPrevu($nouvelles, $chemin);
    $resultat = ['id' => $id, 'chemin' => $chemin, 'chemin_prevu' => $nouveauChemin, 'etat' => 'a_appliquer',
        'changements' => $changements, 'raison' => $proposition['raison'] ?? null];

    if ($options['appliquer']) {
        try {
            $depot->mettreAJour($id, $nouvelles, (string) $options['auteur'], null, true);
            $compte['appliques']++;
            $fiche = $depot->fiche($id);
            $resultat['etat'] = 'applique';
            $resultat['chemin'] = is_array($fiche) ? (string) $fiche['chemin_relatif'] : $chemin;
        } catch (Throwable $e) {
            $compte['erreurs']++;
            $resultat['etat'] = 'erreur';
            $resultat['raison'] = 'écriture : ' . $e->getMessage();
        }
    }
    $lignes[] = $resultat;
}

if ($options['json']) {
    echo json_encode(['mode' => $options['appliquer'] ? 'appliquer' : 'dry-run', 'compte' => $compte,
        'documents' => $lignes], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    printf("%s — %d documents, %d à reclasser, %d appliqués, %d inchangés, %d choix humains conservés, %d erreurs\n",
        $options['appliquer'] ? 'APPLIQUÉ' : 'DRY-RUN (aucune écriture ; --appliquer pour écrire)',
        $compte['documents'], $compte['changes'], $compte['appliques'], $compte['inchanges'],
        $compte['conserves_humain'], $compte['erreurs']);
    foreach ($lignes as $l) {
        if ($l['etat'] === 'inchange') {
            continue;
        }
        $detail = [];
        foreach (($l['changements'] ?? []) as $cle => $v) {
            $detail[] = $cle . ' : ' . lisible($v['avant']) . ' → ' . lisible($v['apres']);
        }
        $chemin = $l['chemin'] ?? '';
        if (($l['chemin_prevu'] ?? $chemin) !== $chemin) {
            $chemin .= ' → ' . $l['chemin_prevu'];
        }
        printf("  [%s] #%d %s%s%s\n", $l['etat'], $l['id'], $chemin,
            $detail !== [] ? ' — ' . implode(' ; ', $detail) : '',
            isset($l['raison']) && $l['raison'] !== '' ? ' [' . $l['raison'] . ']' : '');
    }
}

exit($compte['erreurs'] === 0 ? 0 : 1);

function memeValeur(mixed $a, mixed $b): bool
{
    if ($a === null && ($b === null || $b === '')) {
        return true;
    }
    if (is_array($a) && is_array($b)) {
        return $a == $b;
    }

    return (string) $a === (string) $b;
}

function lisible(mixed $valeur): string
{
    if ($valeur === null || $valeur === '') {
        return '∅';
    }
    if (is_bool($valeur)) {
        return $valeur ? 'oui' : 'non';
    }
    if (is_array($valeur)) {
        return json_encode($valeur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }

    return (string) $valeur;
}

/** @param array<string, mixed> $meta */
function cheminPrevu(array $meta, string $cheminActuel): string
{
    $annee = isset($meta['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $meta['date']) === 1
        ? substr((string) $meta['date'], 0, 4) : 'Sans_date';
    $type = isset($meta['type']) && $meta['type'] !== '' ? Fichiers::assainirSegment((string) $meta['type']) : 'A classer';
    $emetteur = isset($meta['emetteur']) && $meta['emetteur'] !== ''
        ? Fichiers::assainirSegment((string) $meta['emetteur']) : 'Emetteur_a_identifier';

    return $annee . '/' . $type . '/' . $emetteur . '/' . basename($cheminActuel);
}
