<?php

declare(strict_types=1);

/**
 * BANC N° 0 — classement mesuré sur un corpus RÉEL, hors dépôt.
 *
 *   php tools/banc/mesurer-corpus.php \
 *       --corpus=C:/ged-corpus/fonds \
 *       --verite=C:/ged-corpus/verite.json \
 *       --mode=texte --sortie=C:/ged-corpus/banc-reel.json
 *
 * La vérité est un fichier EXTERNE (jamais versionné) :
 *
 *   {"corpus":"…","documents":[
 *     {"chemin":"2022/Relevé/x.pdf","type":"Relevé","emetteur":"…","date":"2022-01-31"},
 *     {"chemin":"…","ignorer":true}
 *   ]}
 *
 * Chaque pièce est lue par le MÊME classeur que l'ingestion (`Ged\Classement\ClasseurGed`) :
 *  - `--mode=texte`      : texte déjà extrait dans le `.meta.json` (niveau 0 de l'instance) ;
 *  - `--mode=natif`      : extraction `pdftotext` du PDF (niveau 0 sans texte stocké) ;
 *  - `--mode=tesseract`  : `pdftotext` puis Tesseract sur les pages sans texte (repli local) ;
 *  - `--mode=vision`     : `pdftotext` puis moteur de vision configuré (niveau 1), sinon Tesseract.
 *
 * Mesures publiées : exactitude du type, de l'émetteur et de la date ; nombre de pièces validées
 * seules ; erreurs grossières parmi les validées ; pièces validées sans date ou sans émetteur.
 * Aucun nom de document ni nom de client n'est écrit dans le dépôt : le rapport détaillé reste dans
 * le fichier `--sortie` (hors dépôt), le tableau standard ne publie que des agrégats.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Classement\ClientIa;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Habitudes;
use Ged\Classement\Regles;
use Ged\Classement\Schema;
use Ged\Config;
use Ged\Ingestion\Ocr\TexteNatifPdf;
use Ged\Ingestion\Ocr\Tesseract;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;

// Inclus par un test (oracle des fonctions pures), le fichier ne doit que DÉCLARER ses fonctions :
// aucune mesure, aucun accès base, aucun `exit`. Exécuté en ligne de commande, il fait son travail.
if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

// Le banc ne touche JAMAIS la base de développement ni une instance.
putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$racine = dirname(__DIR__, 2);
$options = analyserArgumentsBanc(array_slice($argv, 1), [
    'corpus' => '',
    'verite' => '',
    'mode' => 'texte',
    'sortie' => '',
    'json' => false,
    'limite' => 0,
    'preuve' => false,
]);
if ($options['action'] === 'aide') {
    fwrite(STDOUT, "Usage : php tools/banc/mesurer-corpus.php --corpus=DIR --verite=FICHIER"
        . " [--mode=texte|natif|tesseract|vision] [--preuve] [--sortie=FICHIER] [--limite=N] [--json]\n"
        . "Configuration d'instance : GED_ENV=/chemin/instance.env (IA_URL, IA_MODELE, IA_CLE,\n"
        . "OCR_VISION_URL, OCR_VISION_MODELE, OCR_VISION_CLE). La base reste forcée à gedv2_test.\n"
        . "Niveau 1 : --mode=vision ; sans serveur joignable, repli Tesseract et règles, jamais un faux vert.\n");
    exit(0);
}
if ($options['action'] === 'erreur') {
    fwrite(STDERR, "Option ou valeur inconnue : {$options['inconnu']} (--aide pour l’usage)\n");
    exit(2);
}
if ($options['corpus'] === '' || $options['verite'] === '') {
    fwrite(STDERR, "--corpus et --verite sont obligatoires\n");
    exit(2);
}
if (!in_array($options['mode'], ['texte', 'natif', 'tesseract', 'vision'], true)) {
    fwrite(STDERR, "--mode attendu : texte, natif, tesseract ou vision\n");
    exit(2);
}
if ($options['preuve']) {
    // La preuve structurée est ce qui autorise une validation SEULE ; le drapeau CLI rend la
    // commande de banc reproductible sans dépendre de la syntaxe d'environnement du shell appelant.
    putenv('CLASSEMENT_PREUVE_STRUCTUREE=1');
}
$instance = getenv('GED_ENV');
if (is_string($instance) && $instance !== '') {
    if (!is_file($instance)) {
        fwrite(STDERR, "GED_ENV introuvable : $instance\n");
        exit(2);
    }
    fwrite(STDERR, "Configuration d'instance : $instance\n");
}

$corpus = rtrim((string) $options['corpus'], '/\\');
$verite = json_decode((string) @file_get_contents((string) $options['verite']), true);
if (!is_array($verite) || !is_array($verite['documents'] ?? null)) {
    fwrite(STDERR, "Vérité illisible : {$options['verite']}\n");
    exit(2);
}

$config = new Config($racine);
if ($config->get('DB_NAME') !== 'gedv2_test') {
    throw new RuntimeException('le banc de classement n’écrit que sur gedv2_test');
}
$pdo = Base::pdo($config);
$pdo->exec('DROP TABLE IF EXISTS classement_choix');
$pdo->exec('DROP TABLE IF EXISTS classement_modele');
$pdo->exec('DROP TABLE IF EXISTS classement_expertise');
Schema::installer($pdo);

$client = clientPourModeBanc((string) $options['mode'], $config);
$modele = $client->modele();
$classeur = new ClasseurGed($config, $pdo, $client, new Habitudes($pdo));
$natif = new TexteNatifPdf();
$tesseract = new Tesseract($config, (string) getenv('TESSERACT_BINAIRE') ?: null);
$vision = new VisionCompatibleOpenAi($config);

$documents = [];
$sansTexte = 0;
$limite = max(0, (int) $options['limite']);
foreach ($verite['documents'] as $attendu) {
    if (!is_array($attendu) || !is_string($attendu['chemin'] ?? null) || !empty($attendu['ignorer'])) {
        continue;
    }
    if ($limite > 0 && count($documents) >= $limite) {
        break;
    }
    $chemin = $corpus . '/' . ltrim(str_replace('\\', '/', $attendu['chemin']), '/');
    if (!is_file($chemin)) {
        fwrite(STDERR, "Pièce absente du corpus : {$attendu['chemin']}\n");
        continue;
    }
    $texte = texteDeBanc($chemin, (string) $options['mode'], $natif, $tesseract, $vision);
    if (trim($texte) === '') {
        $sansTexte++;
        $documents[] = ['attendu' => $attendu, 'proposition' => null, 'texte_vide' => true];
        continue;
    }
    $proposition = $classeur->proposer($texte, [], basename($chemin));
    $documents[] = ['attendu' => $attendu, 'proposition' => $proposition, 'texte_vide' => false];
}

$mesure = mesurerBanc($documents, $sansTexte);
$mesure['mode'] = $options['mode'];
$mesure['client'] = $modele;
$mesure['mesure_le'] = gmdate(DATE_ATOM);
$mesure['corpus'] = basename($corpus);
$mesure['porte'] = porteBanc($mesure) ? 'FRANCHIE' : 'NON FRANCHIE';

if ((string) $options['sortie'] !== '') {
    $dossier = dirname((string) $options['sortie']);
    if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
        fwrite(STDERR, "Dossier de sortie impossible : $dossier\n");
        exit(2);
    }
    $json = json_encode($mesure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents((string) $options['sortie'], $json . "\n") === false) {
        fwrite(STDERR, "Écriture impossible : {$options['sortie']}\n");
        exit(2);
    }
}

afficherBanc($mesure);
if ($options['json']) {
    echo json_encode($mesure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}

exit(porteBanc($mesure) ? 0 : 1);

// ------------------------------------------------------------------------------------------------

/**
 * @param list<string> $arguments
 * @param array{corpus:string, verite:string, mode:string, sortie:string, json:bool, limite:int,
 *              preuve:bool} $defauts
 * @return array{corpus:string, verite:string, mode:string, sortie:string, json:bool, limite:int,
 *               preuve:bool, action:'mesurer'|'aide'|'erreur', inconnu:string}
 */
function analyserArgumentsBanc(array $arguments, array $defauts): array
{
    $options = $defauts + ['action' => 'mesurer', 'inconnu' => ''];
    foreach ($arguments as $argument) {
        if ($argument === '--json') {
            $options['json'] = true;
        } elseif ($argument === '--preuve') {
            $options['preuve'] = true;
        } elseif ($argument === '--aide' || $argument === '-h') {
            $options['action'] = 'aide';
        } elseif (str_starts_with($argument, '--corpus=')) {
            $options['corpus'] = substr($argument, 9);
        } elseif (str_starts_with($argument, '--verite=')) {
            $options['verite'] = substr($argument, 9);
        } elseif (str_starts_with($argument, '--mode=')) {
            $options['mode'] = substr($argument, 7);
        } elseif (str_starts_with($argument, '--sortie=')) {
            $options['sortie'] = substr($argument, 9);
        } elseif (str_starts_with($argument, '--limite=')) {
            $options['limite'] = max(0, (int) substr($argument, 9));
        } else {
            $options['action'] = 'erreur';
            $options['inconnu'] = $argument;
            break;
        }
    }

    return $options;
}

function clientPourModeBanc(string $mode, Config $config): ClientIa
{
    if ($mode !== 'vision') {
        return new ClientIaNul();
    }

    $vision = new VisionCompatibleOpenAi($config);
    if ($vision->disponible()) {
        fwrite(STDERR, "Vision niveau 1 active : LightOnOCR\n");
    } else {
        // Le moteur de vision est le niveau 1 ; sans lui, on mesure le repli local.
        fwrite(STDERR, "Vision indisponible : repli Tesseract\n");
    }

    // Le classement niveau 1 est un MODÈLE TEXTE distinct du moteur OCR (Qwen sur 9091). Il reste
    // utilisable même si LightOnOCR manque ; sinon les règles seules mesurent le socle déterministe.
    $ia = ClientCompatibleOpenAi::depuisConfig($config);
    if ($ia->disponible()) {
        fwrite(STDERR, 'Classement IA niveau 1 actif : ' . $ia->modele() . "\n");

        return $ia;
    }
    fwrite(STDERR, "Classement IA niveau 1 indisponible : règles et habitudes seules\n");

    return new ClientIaNul();
}

/** Texte de la pièce selon le niveau demandé, sans jamais inventer un contenu. */
function texteDeBanc(string $chemin, string $mode, TexteNatifPdf $natif, Tesseract $tesseract, VisionCompatibleOpenAi $vision): string
{
    if ($mode === 'texte') {
        $meta = $chemin . '.meta.json';
        if (is_file($meta)) {
            $decode = json_decode((string) @file_get_contents($meta), true);
            if (is_array($decode) && is_string($decode['texte'] ?? null)) {
                return $decode['texte'];
            }
        }

        return '';
    }

    $pages = $natif->lireFichier($chemin) ?? [];
    $texte = implode("\f", $pages);
    if (trim($texte) !== '' && $mode !== 'natif') {
        // Niveau 0 : seules les pages SANS texte passent à l'OCR (jamais une page déjà lisible).
        foreach ($pages as $index => $page) {
            if (trim($page) !== '') {
                continue;
            }
            $ocr = $mode === 'vision' ? $vision->lirePage($chemin, $index + 1) : null;
            if ($ocr === null) {
                $ocr = $tesseract->lirePage($chemin, $index + 1);
            }
            if ($ocr !== null) {
                $pages[$index] = $ocr;
            }
        }

        return implode("\f", $pages);
    }
    if (trim($texte) !== '') {
        return $texte;
    }
    // PDF sans texte natif : OCR des pages, dans l'ordre, jusqu'à la fin.
    $nombre = $tesseract->pages($chemin);
    if ($nombre === null) {
        return '';
    }
    $textes = [];
    for ($page = 1; $page <= $nombre; $page++) {
        $ocr = $mode === 'vision' ? $vision->lirePage($chemin, $page) : null;
        if ($ocr === null) {
            $ocr = $tesseract->lirePage($chemin, $page);
        }
        if ($ocr !== null) {
            $textes[] = $ocr;
        }
    }

    return implode("\f", $textes);
}

/**
 * Mesure une passe : exactitude des champs, validations seules, erreurs grossières.
 *
 * @param list<array{attendu:array<string, mixed>, proposition:?array<string, mixed>, texte_vide:bool}> $documents
 * @return array<string, mixed>
 */
function mesurerBanc(array $documents, int $sansTexte): array
{
    $mes = [
        'documents' => 0,
        'sans_texte' => $sansTexte,
        'type' => ['ok' => 0, 'total' => 0, 'taux' => 0.0],
        'emetteur' => ['ok' => 0, 'total' => 0, 'taux' => 0.0],
        'emetteur_lu' => 0,
        'date' => ['ok' => 0, 'total' => 0, 'taux' => 0.0],
        'date_lue' => 0,
        'valides' => 0,
        'valides_sans_erreur' => 0,
        'taux_classes_seuls_sans_erreur_grossiere' => 0.0,
        'taux_categorie_correcte' => 0.0,
        'valides_sans_date_ou_emetteur' => 0,
        'erreurs_grossieres' => 0,
        'confusion' => [],
        'detail' => [],
    ];

    foreach ($documents as $document) {
        if ($document['texte_vide']) {
            continue;
        }
        $attendu = $document['attendu'];
        $proposition = $document['proposition'];
        if (!is_array($proposition)) {
            continue;
        }
        $mes['documents']++;
        $typeAttendu = isset($attendu['type']) && is_string($attendu['type']) ? $attendu['type'] : null;
        $emetteurAttendu = isset($attendu['emetteur']) && is_string($attendu['emetteur']) ? $attendu['emetteur'] : null;
        $dateAttendue = isset($attendu['date']) && is_string($attendu['date']) ? $attendu['date'] : null;
        $typePropose = is_string($proposition['type'] ?? null) ? (string) $proposition['type'] : null;
        $emetteurPropose = is_string($proposition['emetteur'] ?? null) ? (string) $proposition['emetteur'] : null;
        $dateProposee = is_string($proposition['date'] ?? null) ? (string) $proposition['date'] : null;

        $typeOk = $typeAttendu === null || Regles::memeType($typePropose, $typeAttendu);
        if ($typeAttendu !== null) {
            $mes['type']['total']++;
            $mes['type']['ok'] += (int) $typeOk;
        }
        if ($typeAttendu !== null) {
            $cle = $typeAttendu;
            $mes['confusion'][$cle][$typePropose ?? '(aucun)'] = ($mes['confusion'][$cle][$typePropose ?? '(aucun)'] ?? 0) + 1;
        }
        $emetteurOk = $emetteurAttendu === null || ($emetteurPropose !== null
            && Regles::emetteursCorrespondent($emetteurPropose, $emetteurAttendu));
        if ($emetteurAttendu !== null) {
            $mes['emetteur']['total']++;
            $mes['emetteur']['ok'] += (int) $emetteurOk;
        }
        if ($emetteurPropose !== null && trim($emetteurPropose) !== '') {
            $mes['emetteur_lu']++;
        }
        $dateOk = $dateAttendue === null || $dateProposee === $dateAttendue;
        if ($dateAttendue !== null) {
            $mes['date']['total']++;
            $mes['date']['ok'] += (int) $dateOk;
        }
        if ($dateProposee !== null && trim($dateProposee) !== '') {
            $mes['date_lue']++;
        }

        $valide = (bool) ($proposition['valide'] ?? false);
        if ($valide) {
            $mes['valides']++;
            $grossiere = ($typeAttendu !== null && !$typeOk)
                || ($emetteurAttendu !== null && !$emetteurOk)
                || ($dateAttendue !== null && !$dateOk)
                || $emetteurPropose === null || trim($emetteurPropose) === ''
                || $dateProposee === null || trim($dateProposee) === '';
            if ($grossiere) {
                $mes['erreurs_grossieres']++;
            } else {
                $mes['valides_sans_erreur']++;
            }
            if ($emetteurPropose === null || trim($emetteurPropose) === ''
                || $dateProposee === null || trim($dateProposee) === '') {
                $mes['valides_sans_date_ou_emetteur']++;
            }
        }

        $mes['detail'][] = [
            'chemin' => (string) ($attendu['chemin'] ?? ''),
            'type_attendu' => $typeAttendu,
            'type_propose' => $typePropose,
            'type_ok' => $typeAttendu === null ? null : $typeOk,
            'emetteur_attendu' => $emetteurAttendu,
            'emetteur_propose' => $emetteurPropose,
            'emetteur_ok' => $emetteurAttendu === null ? null : $emetteurOk,
            'date_attendue' => $dateAttendue,
            'date_proposee' => $dateProposee,
            'date_ok' => $dateAttendue === null ? null : $dateOk,
            'valide' => $valide,
            'source' => (string) ($proposition['source'] ?? ''),
            'confiance' => (float) ($proposition['confiance'] ?? 0.0),
            'raison' => $proposition['raison'] ?? null,
        ];
    }

    foreach (['type', 'emetteur', 'date'] as $champ) {
        $mes[$champ]['taux'] = $mes[$champ]['total'] > 0
            ? round($mes[$champ]['ok'] / $mes[$champ]['total'], 4) : 0.0;
    }
    $mes['taux_categorie_correcte'] = $mes['type']['taux'];
    $mes['taux_classes_seuls_sans_erreur_grossiere'] = $mes['documents'] > 0
        ? round($mes['valides_sans_erreur'] / $mes['documents'], 4) : 0.0;

    return $mes;
}

/**
 * Porte du chantier : catégorie ≥ 85 %, ≥ 50 % classés seuls sans erreur grossière, 0 validé sans
 * date ni émetteur. Une mesure vide n'est jamais un vert.
 *
 * @param array<string, mixed> $mesure
 */
function porteBanc(array $mesure): bool
{
    return (int) ($mesure['documents'] ?? 0) > 0
        && (float) ($mesure['taux_categorie_correcte'] ?? 0.0) >= 0.85
        && (float) ($mesure['taux_classes_seuls_sans_erreur_grossiere'] ?? 0.0) >= 0.50
        && (int) ($mesure['valides_sans_date_ou_emetteur'] ?? 0) === 0
        && (int) ($mesure['erreurs_grossieres'] ?? 0) === 0;
}

/** Tableau lisible : agrégats seulement, aucun nom de document. */
function afficherBanc(array $mesure): void
{
    printf("BANC CLASSEMENT RÉEL — mode %s, client %s\n", (string) $mesure['mode'], (string) $mesure['client']);
    printf("  documents mesurés : %d (sans texte : %d)\n", (int) $mesure['documents'], (int) $mesure['sans_texte']);
    printf("  type      : %.1f %% (%d/%d)\n", (float) $mesure['type']['taux'] * 100,
        (int) $mesure['type']['ok'], (int) $mesure['type']['total']);
    printf("  émetteur  : %.1f %% (%d/%d ; %d lu(s))\n", (float) $mesure['emetteur']['taux'] * 100,
        (int) $mesure['emetteur']['ok'], (int) $mesure['emetteur']['total'], (int) $mesure['emetteur_lu']);
    printf("  date      : %.1f %% (%d/%d ; %d lue(s))\n", (float) $mesure['date']['taux'] * 100,
        (int) $mesure['date']['ok'], (int) $mesure['date']['total'], (int) $mesure['date_lue']);
    printf("  validés seuls sans erreur grossière : %d (%.1f %%)\n", (int) $mesure['valides_sans_erreur'],
        (float) $mesure['taux_classes_seuls_sans_erreur_grossiere'] * 100);
    printf("  validés : %d ; erreurs grossières : %d ; validés sans date ou émetteur : %d\n",
        (int) $mesure['valides'], (int) $mesure['erreurs_grossieres'],
        (int) $mesure['valides_sans_date_ou_emetteur']);
    printf("  PORTE : %s\n", (string) $mesure['porte']);
}
