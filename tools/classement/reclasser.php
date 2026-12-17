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
 *
 * Règles de conservation (lot v3-classement-2) : un titre lisible et un émetteur crédible déjà posés
 * ne sont jamais remplacés par un repli générique ou par rien ; un type absent de la nomenclature est
 * PROPOSÉ au rapport (`types_a_ajouter`) et n'est jamais rabattu vers « Autre ».
 */

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Classement\ClientIaNul;
use Ged\Classement\ClientIaTemoin;
use Ged\Classement\Reclassement;
use Ged\Classement\InfomaniakClient;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Ingestion\Ocr\TexteNatifPdf;
use Ged\Ingestion\TexteBureautique;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Nomenclature;

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

$options = ['appliquer' => false, 'json' => false, 'auteur' => 'reclassement', 'ia' => false, 'a_controler' => false];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--appliquer') {
        $options['appliquer'] = true;
    } elseif ($argument === '--json') {
        $options['json'] = true;
    } elseif ($argument === '--ia') {
        $options['ia'] = true;
    } elseif ($argument === '--a-controler') {
        // Seulement les pièces encore « à contrôler » (boîte À traiter) : ce qui est déjà validé,
        // par un humain ou automatiquement, n'est ni relu ni déplacé.
        $options['a_controler'] = true;
    } elseif (str_starts_with($argument, '--auteur=')) {
        $options['auteur'] = substr($argument, 9);
    } elseif ($argument === '--aide' || $argument === '-h') {
        fwrite(STDOUT, "Usage : php tools/classement/reclasser.php [--appliquer] [--json] [--ia] [--a-controler] [--auteur=NOM]\n");
        exit(0);
    } else {
        fwrite(STDERR, "Option inconnue : $argument\n");
        exit(2);
    }
}

$config = new Config($racine);
$pdo = Base::pdo($config);
$depot = new DepotFichiers($config);
// Lecture seule tant que --appliquer n'est pas donné : le classeur ne doit écrire AUCUNE mémoire
// d'apprentissage (registre des destinataires), même pendant la phase de proposition.
// SANS `--ia`, le reclassement rejoue les RÈGLES seules : aucune requête réseau, donc déterministe,
// rapide et rejouable. `--ia` demande le moteur local pour un rejeu de contrôle.
// Avec `--ia`, un témoin note si l'IA a répondu : une raison « IA indisponible » stockée n'est
// remplacée que dans ce cas.
$temoin = null;
if ($options['ia']) {
    $local = ClientCompatibleOpenAi::depuisConfig($config);
    $temoin = new ClientIaTemoin($local->disponible() ? $local : new InfomaniakClient($config));
}
$classeur = new ClasseurGed($config, $pdo,
    ia: $options['ia'] ? $temoin : new ClientIaNul(),
    enregistrerDestinataires: $options['appliquer'],
    forcerIa: $options['ia']);
$lecteur = new TexteNatifPdf();
// Lecture seule : la nomenclature existante fait foi, on ne pose aucun type ici. Les manquants sont
// seulement PROPOSÉS au rapport ; l'administrateur les pose par « Poser les types ».
$typesNomenclature = (new Nomenclature($config))->types();

$compte = ['documents' => 0, 'changes' => 0, 'appliques' => 0, 'inchanges' => 0, 'conserves_humain' => 0,
    'erreurs' => 0, 'titres_conserves' => 0, 'emetteurs_conserves' => 0, 'emetteurs_par_lot' => 0,
    'emetteur_a_identifier' => 0, 'deplaces' => 0, 'fichiers_avant' => 0, 'fichiers_apres' => 0,
    'empreintes_identiques' => null, 'restants_avec_emetteur' => null];
$lignes = [];

/** @var list<array{id:int, chemin:string, meta:array<string, mixed>, texte:string, lot:string,
 *                 proposition:array<string, mixed>, ia_a_repondu:bool}> $pieces */
$pieces = [];
$lots = [];

// PREMIÈRE PASSE : lire la pièce et obtenir la proposition. On garde tout en mémoire pour résoudre
// ensuite l'émetteur au niveau du fichier source (lot), sans relire ni réécrire le fonds.
foreach (($options['a_controler'] ? $depot->listerParStatut('a_controler', 100_000) : $depot->lister()) as $ligne) {
    $compte['documents']++;
    $id = (int) $ligne['id'];
    $chemin = (string) $ligne['chemin_relatif'];
    $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);
    $meta = is_array($meta) ? $meta : [];

    if (($meta['classement']['source'] ?? '') === 'humain') {
        $compte['conserves_humain']++;
        // Le document n'est pas touché : son chemin actuel fait foi dans la mesure.
        if (Reclassement::sousEmetteurAIdentifier($chemin)) {
            $compte['emetteur_a_identifier']++;
        }
        $lignes[] = ['id' => $id, 'chemin' => $chemin, 'etat' => 'conserve_humain',
            'raison' => 'classement validé par un humain : conservé tel quel'];
        continue;
    }

    $texte = (string) ($meta['texte'] ?? '');
    if (trim($texte) === '') {
        $absolu = $depot->cheminAbsolu($chemin);
        // Un .docx/.xlsx/.odt se lit par le MÊME lecteur que l'ingestion. Sans cela, le reclassement
        // les déclarait « texte absent » et les laissait à leur ancien chemin (constat 14:20).
        $extension = strtolower(pathinfo($chemin, PATHINFO_EXTENSION));
        if (in_array($extension, TexteBureautique::EXTENSIONS, true)) {
            $texte = is_file($absolu) ? (string) (new TexteBureautique())->extraire($absolu) : '';
        } else {
            $lecture = is_file($absolu) ? $lecteur->lireFichier($absolu) : null;
            $texte = $lecture !== null ? implode("\f", $lecture) : '';
        }
    }
    if (trim($texte) === '') {
        $compte['erreurs']++;
        if (Reclassement::sousEmetteurAIdentifier($chemin)) {
            $compte['emetteur_a_identifier']++;
        }
        $lignes[] = ['id' => $id, 'chemin' => $chemin, 'etat' => 'erreur',
            'raison' => 'texte absent : ni .meta.json ni pdftotext ne lisent la pièce'];
        continue;
    }

    try {
        $temoin?->oublier();
        $proposition = $classeur->proposer($texte, [], basename($chemin));
    } catch (Throwable $e) {
        $compte['erreurs']++;
        $lignes[] = ['id' => $id, 'chemin' => $chemin, 'etat' => 'erreur',
            'raison' => 'classement : ' . $e->getMessage()];
        continue;
    }

    $lot = isset($meta['origine']['lot']) ? (string) $meta['origine']['lot'] : '';
    $pieces[] = ['id' => $id, 'chemin' => $chemin, 'meta' => $meta, 'texte' => $texte,
        'lot' => $lot, 'proposition' => $proposition, 'ia_a_repondu' => $temoin?->aRepondu() ?? false];
    if ($lot !== '') {
        $lots[$lot][] = count($pieces) - 1;
    }
}

// Émetteur du lot : une pièce centrale d'un jugement ou d'un scan multipage n'a pas d'en-tête ; la
// première page du MÊME fichier source le porte. Le nom ne sert que si aucune pièce du lot n'a
// d'émetteur propre ; il ne remplace jamais un émetteur crédible déjà posé.
$emetteursLot = [];
foreach ($lots as $lot => $indexes) {
    $candidats = [];
    $textes = [];
    foreach ($indexes as $index) {
        $piece = $pieces[$index];
        $textes[] = $piece['texte'];
        $existant = trim((string) ($piece['meta']['emetteur'] ?? ''));
        if ($existant !== '' && Regles::emetteurCredible($existant)) {
            $candidats[] = $existant;
        }
        $propose = $piece['proposition']['emetteur'] ?? null;
        if (is_string($propose) && trim($propose) !== '') {
            $candidats[] = $propose;
        }
    }
    $emetteur = Reclassement::emetteurDeLot($candidats);
    // Un courriel ne donne souvent que son domaine : la forme affichée peut vivre sur une autre
    // page du même lot (« MODELE MERLIN » dans le corps du message).
    $emetteur ??= Regles::emetteurCourrielDuLot($textes);
    if ($emetteur !== null) {
        $emetteursLot[$lot] = $emetteur;
    }
}

// DEUXIÈME PASSE : appliquer les règles de conservation et préparer les changements.
// ORACLE d'application : le reclassement DÉPLACE des documents mais ne doit en perdre aucun. On
// relève les empreintes de tous les fichiers du fonds AVANT d'écrire (hors `.meta.json`, dont le
// contenu change légitimement) et on compare APRÈS.
$manifesteAvant = null;
if ($options['appliquer']) {
    $manifesteAvant = manifesteFonds($depot->racine());
    $compte['fichiers_avant'] = array_sum($manifesteAvant);
}
$typesLus = [];
foreach ($pieces as $piece) {
    $id = $piece['id'];
    $chemin = $piece['chemin'];
    $meta = $piece['meta'];
    $proposition = $piece['proposition'];
    $nomFichier = basename($chemin);

    $titreExistant = trim((string) ($meta['titre'] ?? ''));
    $titre = Reclassement::titreRetenu($titreExistant, $proposition['titre'] ?? null, $nomFichier);
    if ($titreExistant !== '' && Regles::titreExistantUtilisable($titreExistant, $nomFichier)
        && !Regles::titreGenerique($titreExistant) && $titre === $titreExistant) {
        $compte['titres_conserves']++;
    }

    $emetteurExistant = trim((string) ($meta['emetteur'] ?? ''));
    $emetteur = Reclassement::emetteurRetenu($emetteurExistant, $proposition['emetteur'] ?? null);
    if ($emetteurExistant !== '' && Regles::emetteurCredible($emetteurExistant)) {
        $compte['emetteurs_conserves']++;
    }
    $raison = $proposition['raison'] ?? null;
    if ($emetteur === null && isset($emetteursLot[$piece['lot']])) {
        $emetteur = $emetteursLot[$piece['lot']];
        $compte['emetteurs_par_lot']++;
        if ($raison === null || $raison === '') {
            $raison = 'émetteur repris d’une autre pièce du même fichier source';
        }
    }

    $type = $proposition['type'] ?? null;
    // Un grand livre est un état comptable interne : le mot « facture » de ses colonnes ne le type
    // pas, et la société qui le tient n'est pas un émetteur externe. Le nom de fichier et le titre
    // comptent aussi (une extraction peut commencer par son tableau).
    $etatInterne = Regles::estGrandLivre($piece['texte']) || Regles::estGrandLivre($nomFichier)
        || Regles::estGrandLivre((string) ($meta['titre'] ?? ''));
    if ($etatInterne) {
        $type = 'Autre';
        $emetteur = null;
        $raison = 'état comptable interne (grand livre) : aucun émetteur externe';
    }
    if (is_string($type) && trim($type) !== '') {
        $typesLus[] = $type;
    }

    // Une date existante crédible n'est jamais effacée par une passe muette ; et AUCUNE pièce n'est
    // valide sans date crédible, même si l'ancien statut ou la proposition le prétendait. Un
    // reclassement ne rétrograde pas une pièce déjà validée dont la date reste crédible ; un état
    // interne (grand livre) ne reste jamais validé.
    $dateExistante = isset($meta['date']) && is_string($meta['date']) ? trim($meta['date']) : null;
    $date = Reclassement::dateRetenue($dateExistante, $proposition['date'] ?? null);
    $statut = Reclassement::statutRetenu(
        (string) ($meta['statut'] ?? ''),
        !empty($proposition['valide']),
        $date,
        $dateExistante,
        $etatInterne,
    );

    $nouvelles = [
        'titre' => $titre,
        'type' => $type,
        'emetteur' => $emetteur,
        'date' => $date,
        'montant' => Reclassement::montantRetenu(
            isset($meta['montant']) && is_numeric($meta['montant']) ? (float) $meta['montant'] : null,
            isset($proposition['montant']) && is_numeric($proposition['montant']) ? (float) $proposition['montant'] : null,
        ),
        'devise' => $proposition['devise'] ?? null,
        'etiquettes' => $proposition['etiquettes'] ?? [],
        'raison' => $raison,
        'classement' => ['source' => $proposition['source'] ?? null, 'confiance' => $proposition['confiance'] ?? null,
            'preuve' => $proposition['preuve'] ?? null],
        'statut' => $statut,
    ];

    // La mesure porte sur TOUTES les pièces, pas seulement sur celles qui changent : une pièce déjà
    // bien typée mais sans émetteur reste sous `Emetteur_a_identifier`. La passe précédente ne
    // comptait que les pièces modifiées et sous-estimait le taux.
    $nouveauChemin = Reclassement::cheminPrevu($nouvelles, $chemin);
    if (Reclassement::sousEmetteurAIdentifier($nouveauChemin)) {
        $compte['emetteur_a_identifier']++;
    }

    // Avec `--ia` : une raison « IA indisponible » périmée (l'IA vient de répondre) est remplacée.
    $raisonStockee = isset($meta['raison']) && is_string($meta['raison']) ? $meta['raison'] : null;
    $raisonRetenue = Reclassement::raisonRetenue($raisonStockee, $raison, $piece['ia_a_repondu']);
    $raisonRemplacee = $raisonRetenue !== $raisonStockee;
    if ($raisonRemplacee || Reclassement::raisonIaPerimee($raisonStockee)) {
        // Remplacée si l'IA a répondu ; sinon la raison stockée reste telle quelle, même si
        // d'autres champs changent et que la proposition en porte une autre.
        $nouvelles['raison'] = $raisonRetenue;
    }

    $changements = [];
    foreach (['titre', 'type', 'emetteur', 'date', 'montant', 'devise', 'statut'] as $cle) {
        $avant = $meta[$cle] ?? null;
        $apres = $nouvelles[$cle] ?? null;
        if (memeValeur($avant, $apres)) {
            continue;
        }
        $changements[$cle] = ['avant' => $avant, 'apres' => $apres];
    }
    if ($raisonRemplacee) {
        $changements['raison'] = ['avant' => $raisonStockee, 'apres' => $raisonRetenue];
    }
    // Le RANGEMENT lui-même : les noms lisibles (espaces au lieu de soulignés) changent le chemin
    // sans changer une métadonnée. Une pièce mal rangée se replace donc aussi.
    if ($nouveauChemin !== $chemin) {
        $changements['chemin'] = ['avant' => $chemin, 'apres' => $nouveauChemin];
    }
    if ($changements === []) {
        $compte['inchanges']++;
        $lignes[] = ['id' => $id, 'chemin' => $chemin, 'chemin_prevu' => $nouveauChemin,
            'etat' => 'inchange', 'changements' => []];
        continue;
    }

    $compte['changes']++;
    $resultat = ['id' => $id, 'chemin' => $chemin, 'chemin_prevu' => $nouveauChemin, 'etat' => 'a_appliquer',
        'changements' => $changements, 'raison' => $raison];

    if ($options['appliquer']) {
        try {
            $depot->mettreAJour($id, $nouvelles, (string) $options['auteur'], null, true);
            $compte['appliques']++;
            $fiche = $depot->fiche($id);
            $resultat['etat'] = 'applique';
            $resultat['chemin'] = is_array($fiche) ? (string) $fiche['chemin_relatif'] : $chemin;
            if ($resultat['chemin'] !== $chemin) {
                $compte['deplaces']++;
            }
        } catch (Throwable $e) {
            $compte['erreurs']++;
            $resultat['etat'] = 'erreur';
            $resultat['raison'] = 'écriture : ' . $e->getMessage();
        }
    }
    $lignes[] = $resultat;
}

$typesAAjouter = Reclassement::typesAAjouter($typesLus, $typesNomenclature);

// ORACLE APRÈS APPLICATION : mêmes fichiers, mêmes empreintes ; aucune pièce dont l'émetteur est
// connu ne reste sous le dossier neutre.
if ($manifesteAvant !== null) {
    $manifesteApres = manifesteFonds($depot->racine());
    $compte['fichiers_apres'] = array_sum($manifesteApres);
    $compte['empreintes_identiques'] = $manifesteApres === $manifesteAvant;
    $restants = 0;
    foreach ($depot->lister() as $ligne) {
        if (!Reclassement::sousEmetteurAIdentifier((string) ($ligne['chemin_relatif'] ?? ''))) {
            continue;
        }
        $metaLigne = json_decode((string) ($ligne['meta'] ?? '{}'), true);
        $emetteurLigne = is_array($metaLigne) ? trim((string) ($metaLigne['emetteur'] ?? '')) : '';
        if ($emetteurLigne !== '' && Regles::emetteurPeutNommerDossier($emetteurLigne)) {
            $restants++;
        }
    }
    $compte['restants_avec_emetteur'] = $restants;
}

if ($options['json']) {
    echo json_encode(['mode' => $options['appliquer'] ? 'appliquer' : 'dry-run', 'compte' => $compte,
        'types_a_ajouter' => $typesAAjouter, 'documents' => $lignes],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    printf("%s — %d documents, %d à reclasser, %d appliqués, %d inchangés, %d choix humains conservés, %d erreurs\n",
        $options['appliquer'] ? 'APPLIQUÉ' : 'DRY-RUN (aucune écriture ; --appliquer pour écrire)',
        $compte['documents'], $compte['changes'], $compte['appliques'], $compte['inchanges'],
        $compte['conserves_humain'], $compte['erreurs']);
    printf("  titres lisibles conservés : %d ; émetteurs crédibles conservés : %d ; émetteurs repris du lot : %d ; "
        . "chemins encore sous Emetteur_a_identifier : %d\n",
        $compte['titres_conserves'], $compte['emetteurs_conserves'], $compte['emetteurs_par_lot'],
        $compte['emetteur_a_identifier']);
    if ($compte['restants_avec_emetteur'] !== null) {
        printf("  déplacements effectués : %d ; oracle fichiers : %d avant / %d après ; empreintes identiques : %s ; "
            . "pièces à émetteur connu encore sous Emetteur_a_identifier : %d\n",
            $compte['deplaces'], $compte['fichiers_avant'], $compte['fichiers_apres'],
            $compte['empreintes_identiques'] ? 'oui' : 'NON',
            $compte['restants_avec_emetteur']);
    }
    printf("  types à ajouter à la nomenclature : %s\n", $typesAAjouter === [] ? 'aucun' : implode(', ', $typesAAjouter));
    foreach ($lignes as $l) {
        if ($l['etat'] === 'inchange') {
            continue;
        }
        $detail = [];
        foreach (($l['changements'] ?? []) as $cle => $v) {
            $detail[] = $cle . ' : ' . lisible($v['avant']) . ' → ' . lisible($v['apres']);
        }
        $chemin = $l['chemin'];
        if (($l['chemin_prevu'] ?? $chemin) !== $chemin) {
            $chemin .= ' → ' . $l['chemin_prevu'];
        }
        printf("  [%s] #%d %s%s%s\n", $l['etat'], $l['id'], $chemin,
            $detail !== [] ? ' — ' . implode(' ; ', $detail) : '',
            isset($l['raison']) && $l['raison'] !== '' ? ' [' . $l['raison'] . ']' : '');
    }
}

exit($compte['erreurs'] === 0
    && ($compte['empreintes_identiques'] ?? true) !== false
    && ($compte['restants_avec_emetteur'] ?? 0) === 0 ? 0 : 1);

/**
 * Relevé du fonds : empreinte SHA-256 => nombre de fichiers. Les `.meta.json` changent
 * légitimement pendant un reclassement ; les DOCUMENTS et leurs archives de versions, non.
 *
 * @return array<string, int>
 */
function manifesteFonds(string $racine): array
{
    $manifeste = [];
    if (!is_dir($racine)) {
        return $manifeste;
    }
    $parcours = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($parcours as $fichier) {
        $nom = $fichier instanceof SplFileInfo ? $fichier->getFilename() : '';
        // Les fichiers techniques du fonds (`.meta.json`, verrous `.verrou-meta`, `.part`) changent
        // légitimement ; l'oracle porte sur les DOCUMENTS et leurs archives de versions.
        if (!$fichier instanceof SplFileInfo || !$fichier->isFile()
            || str_starts_with($nom, '.') || str_ends_with($nom, '.meta.json') || str_ends_with($nom, '.part')) {
            continue;
        }
        $empreinte = hash_file('sha256', $fichier->getPathname());
        if ($empreinte === false) {
            continue;
        }
        $manifeste[$empreinte] = ($manifeste[$empreinte] ?? 0) + 1;
    }
    ksort($manifeste);

    return $manifeste;
}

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
