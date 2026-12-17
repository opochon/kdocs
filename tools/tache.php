<?php

declare(strict_types=1);

/**
 * Tâches de fond, courtes et reprenables (planificateur Windows, cron d'hébergement mutualisé).
 *
 *   php tools/tache.php ingestion [--budget=20] [--tours=1] [--limite=200]
 *   php tools/tache.php ocr [--budget=20]          (amélioration OCR différée, page par page)
 *   php tools/tache.php indexation [--limite=200]
 *   php tools/tache.php pdfa [--lot=25] [--tours=1]      (copies d'archivage PDF/A-2b du fonds, reprenable)
 *   php tools/tache.php texte [--lot=50] [--simuler]     (texte des .docx/.xlsx/.pptx/.odt/.ods déjà rangés)
 *   php tools/tache.php apercus [--lot=20]               (PDF d'aperçu des documents bureautiques, cache idempotent)
 *   php tools/tache.php veille [--base=<nom>]            (un relevé du dépôt fichier, planifié toutes les 5 min)
 *   php tools/tache.php veille --etat                    (commande de contrôle : état de la veille)
 *   php tools/tache.php veille --poser|--retirer         (pose ou retire la tâche système)
 *   php tools/tache.php miniatures [--lot=20]          (vignettes absentes demandées par l'écran Documents)
 *   php tools/tache.php courriels [--limite=5]         (file d'envoi des partages, tranche bornée ; lot v5-smtp-partage)
 *
 * `--env=<fichier>` (toutes les tâches) désigne la configuration de l'instance : même effet que la
 * variable GED_ENV, lue AVANT toute construction de `Config`. C'est ce que porte la tâche planifiée
 * Windows posée par l'installation (`--env="C:\…\instance.env"`), qui n'a ni shell ni environnement.
 *
 * Un seul exécutant à la fois (verrou fichier non bloquant : un second appel sort aussitôt).
 * La veille ne lit PAS la base : elle tourne avant le verrou et l'ouverture PDO, sur le seul dossier.
 * Sortie : une ligne JSON par tour (reçus, doublons, découpés, rangés, erreurs, alertes) ; l'indexation
 * plein texte tourne ICI, hors requête web, par lots courts et reprenables.
 */

use Ged\Base;
use Ged\Config;
use Ged\Ingestion\Fabrique;
use Ged\Ingestion\Schema;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = [];
$tache = '';
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(\w+)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif (str_starts_with($arg, '--')) {
        $options[substr($arg, 2)] = '1';
    } else {
        $tache = $arg;
    }
}
if (!in_array($tache, ['ingestion', 'ocr', 'expertise', 'apprentissage', 'indexation', 'pdfa', 'texte', 'apercus', 'veille', 'etat-veille', 'miniatures', 'sources-distantes', 'courriels'], true)) {
    fwrite(STDERR, "Usage : php tools/tache.php ingestion|ocr|expertise|apprentissage|indexation|pdfa|texte|apercus|veille|etat-veille|miniatures|sources-distantes|courriels"
        . " [--budget=20] [--tours=1] [--limite=200] [--lot=25] [--simuler] [--base=<nom>] [--env=<fichier>] [--etat] [--poser] [--retirer]\n");
    exit(64);
}
$budget = max(1, (int) ($options['budget'] ?? 20));
$tours = max(1, (int) ($options['tours'] ?? 1));

// La configuration de l'instance peut venir de la ligne de commande (`--env=<fichier>`) : la tâche
// planifiée Windows n'a pas de shell pour poser `GED_ENV`. Lue AVANT `new Config`, comme `--base`.
if (isset($options['env'])) {
    try {
        Config::declarerInstance((string) $options['env']);
    } catch (\RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(78);
    }
}

// La base visée par la veille se décide AVANT de lire la configuration : `--base` doit peser sur le
// `DB_NAME` que `new Config` résoudra (GED_ENV et .env sont lus à ce moment-là).
if (($tache === 'veille' || $tache === 'etat-veille') && isset($options['base'])) {
    $base = (string) $options['base'];
    \Ged\Socle\BasesAutorisees::exiger($base, 'la veille');
    putenv('DB_NAME=' . $base);
}

// UN SEUL EXÉCUTANT À LA FOIS, VEILLE COMPRISE : le verrou est pris AVANT tout travail. Il était pris
// APRÈS le relevé de la veille, si bien que deux passages concurrents (cron + geste de l'écran)
// pouvaient écrire deux fois le manifeste ; le second sort maintenant « déjà en cours ».
$config = new Config(dirname(__DIR__));
$travail = Fabrique::zoneTravail($config);
if (!is_dir($travail) && !mkdir($travail, 0775, true) && !is_dir($travail)) {
    fwrite(STDERR, 'travail : dossier impossible — ' . $travail . "\n");
    exit(1);
}
$verrou = fopen($travail . '/tache.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX | LOCK_NB)) {
    echo json_encode(['tache' => $tache, 'etat' => 'deja_en_cours']), "\n";
    exit(0);
}

// GARDE DE MONTAGE : une source déclarée en lecture seule doit être montée `ro` (lue dans
// /proc/mounts). Si elle est montée en écriture, ou si la table des montages est illisible, la
// tâche refuse de démarrer et le dit ; l'écran de santé affiche le même écart. Une base injoignable
// ne bloque pas la veille (elle n'a pas besoin de la base pour relever le dossier) : la garde est
// alors sans objet, et les portes des classes (Indexation, Pilote) restent armées.
$refuserSiMontageEcriture = static function () use ($config, $tache): void {
    try {
        $pdoGarde = \Ged\Base::pdo($config);
    } catch (\Throwable) {
        return;
    }
    $garde = new \Ged\Sources\GardeMontage($config, $pdoGarde);
    $refus = $garde->refus();
    if ($refus === null) {
        return;
    }
    fwrite(STDERR, $tache . ' : ' . $refus . "\n");
    echo json_encode([
        'tache' => $tache,
        'etat' => 'refusee',
        'erreur' => $refus,
        'sources' => $garde->ecarts(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(1);
};

// La veille du dépôt fichier ne touche pas la base : elle passe AVANT l'ouverture PDO, mais sous le
// verrou (voir ci-dessus).
if ($tache === 'veille' || $tache === 'etat-veille') {
    try {
        $planification = \Ged\DepotFileserver\Planification::depuisConfig($config);
        if ($tache === 'etat-veille' || isset($options['etat'])) {
            $resume = \Ged\DepotFileserver\EtatVeille::depuisConfig($config)->resume();
            // Le planificateur conserve le code de sortie : une tâche posée qui échoue à chaque
            // passage est SIGNALÉE ici, avec sa cause, au lieu de laisser croire que la veille tourne.
            $resume['planification']['derniere_execution'] = $planification->derniereExecution();
            echo json_encode($resume, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
            exit(0);
        }
        if (isset($options['retirer'])) {
            $retrait = $planification->retirer();
            echo json_encode(['tache' => 'veille', 'action' => 'retirer'] + $retrait, JSON_UNESCAPED_UNICODE), "\n";
            exit($retrait['ok'] ? 0 : 1);
        }
        if (isset($options['poser'])) {
            $pose = $planification->poser();
            echo json_encode(['tache' => 'veille', 'action' => 'poser'] + $pose, JSON_UNESCAPED_UNICODE), "\n";
            exit($pose['ok'] ? 0 : 1);
        }
        $refuserSiMontageEcriture();
        $stats = \Ged\DepotFileserver\Veille::depuisConfig($config)->passer(
            static function (int $vus, int $total): void {
                if ($total > 0 && ($vus === $total || $vus % 100 === 0)) {
                    fwrite(STDERR, sprintf("relevé : %d/%d fichiers\n", $vus, $total));
                }
            },
        );
        // PONT vers l'index : sans lui, un fichier supprimé restait listé et une modification hors GED
        // n'apparaissait pas dans l'onglet Versions (constats 3 et 4 de la recette). Une base muette ne
        // fait jamais échouer la veille : le relevé disque est déjà écrit.
        $index = null;
        try {
            $index = \Ged\DepotFileserver\Reconciliation::depuisConfig($config)->appliquer();
        } catch (Throwable $e) {
            error_log('[GEDv2 veille] index non réconcilié : ' . $e->getMessage());
            $index = ['erreur' => 'index non réconcilié : ' . $e->getMessage()];
        }
        // Chaque source montée a sa propre veille, son propre dépôt séparé et son état HORS du
        // partage : la veille globale ne doit jamais écrire dans un dossier source.
        $bilanSources = [];
        try {
            $pdoVeille = \Ged\Base::pdo($config);
            foreach ((new \Ged\Sources\Sources($config, $pdoVeille))->tous() as $source) {
                $sid = (int) $source['id'];
                if ($sid <= 1) {
                    continue;
                }
                $ligne = ['source' => $sid, 'nom' => (string) $source['nom']];
                if (!$source['disponible']) {
                    $ligne['etat'] = 'indisponible';
                    $bilanSources[] = $ligne;
                    continue;
                }
                try {
                    $veilleSource = \Ged\DepotFileserver\Veille::depuisConfig(
                        $config,
                        $sid,
                        \Ged\DepotFileserver\Veille::etatSource($config, $sid),
                        false,
                        $source,
                    );
                    $ligne['veille'] = $veilleSource->passer(null);
                    $ligne['index'] = \Ged\DepotFileserver\Reconciliation::depuisConfig($config, $sid)->appliquer();
                    $ligne['indexation'] = (new \Ged\Sources\Indexation($config, $pdoVeille))
                        ->passer($sid, 5, max(50, (int) ($options['limite'] ?? 200)));
                    $ligne['etat'] = 'ok';
                } catch (Throwable $e) {
                    $ligne['etat'] = 'erreur';
                    $ligne['cause'] = $e->getMessage();
                    fwrite(STDERR, 'veille source ' . $sid . ' : ' . $e->getMessage() . "\n");
                }
                $bilanSources[] = $ligne;
            }
        } catch (Throwable $e) {
            $bilanSources[] = ['source' => 0, 'etat' => 'erreur', 'cause' => $e->getMessage()];
        }
        echo json_encode(['tache' => 'veille', 'index' => $index, 'sources' => $bilanSources] + $stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, 'veille : ' . $e->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

$config = new Config(dirname(__DIR__));
$pdo = Base::pdo($config);
$refuserSiMontageEcriture();
Schema::installer($pdo);

// Lot v5-smtp-partage : file d'envoi des partages par courriel. Tranche courte et bornée, sans
// démon : l'écran n'ouvre jamais de connexion SMTP, ce job le fait et enregistre le statut.
// `--limite` borne le nombre de courriels traités par passage (le suivant reprend le reste).
if ($tache === 'courriels') {
    try {
        $bilan = (new \Ged\EspacePartage\PartageCourriel($config))->traiterFile(max(1, (int) ($options['limite'] ?? 5)));
        echo json_encode(['tache' => 'courriels'] + $bilan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, 'courriels : ' . $e->getMessage() . "\n");
        flock($verrou, LOCK_UN);
        fclose($verrou);
        exit(1);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Sources distantes : une tranche courte par source connectée, jeton persistant, reprise après
// coupure. Aucun test n'appelle ce chemin : la production utilise le transport cURL réel.
if ($tache === 'sources-distantes') {
    try {
        \Ged\SourcesDistantes\Schema::installer($pdo);
        $sources = new \Ged\SourcesDistantes\Sources($config, $pdo, \Ged\SourcesDistantes\Secrets::depuisConfig($config));
        $bilan = [];
        foreach ($sources->lister() as $ligne) {
            if ((string) $ligne['etat'] === 'deconnectee') {
                continue;
            }
            $jeton = $sources->jeton((int) $ligne['id']);
            if ($jeton === null) {
                $bilan[] = ['source' => (int) $ligne['id'], 'etat' => 'non_connectee'];
                continue;
            }
            try {
                $adaptateur = \Ged\SourcesDistantes\Fabrique::creer($config, (string) $ligne['type'],
                    (string) $ligne['drive_id'], (string) $ligne['racine_id'], $jeton);
                $indexeur = new \Ged\SourcesDistantes\Indexeur($config, $pdo, $sources, $adaptateur, (int) $ligne['id']);
                $derniere = $sources->derniereTache((int) $ligne['id']);
                $tacheId = $derniere !== null && (string) $derniere['etat'] === 'en_cours'
                    ? (int) $derniere['id'] : $indexeur->demarrer();
                $pages = max(1, (int) ($options['lot'] ?? $config->get('SOURCES_PAGES_TACHE', '1')));
                $resultat = $indexeur->avancer($tacheId, $pages);
                $bilan[] = ['source' => (int) $ligne['id'], 'tache' => $tacheId] + $resultat;
            } catch (\Throwable $e) {
                $sources->marquerErreur((int) $ligne['id'], $e->getMessage());
                $bilan[] = ['source' => (int) $ligne['id'], 'etat' => 'erreur', 'cause' => $e->getMessage()];
            }
        }
        echo json_encode(['tache' => 'sources-distantes', 'sources' => $bilan],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "
";
    } catch (\Throwable $e) {
        fwrite(STDERR, 'sources-distantes : ' . $e->getMessage() . "
");
        flock($verrou, LOCK_UN);
        fclose($verrou);
        exit(1);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Apprentissage du texte : reconstruit le classifieur depuis les `.meta.json` du fonds. Hors requête.
if ($tache === 'apprentissage') {
    try {
        \Ged\Classement\Schema::installer($pdo);
        $bilanApp = (new \Ged\Classement\Apprentissage($config, $pdo))->reconstruire();
        echo json_encode(['tache' => 'apprentissage'] + $bilanApp, JSON_UNESCAPED_UNICODE), "\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, 'apprentissage : ' . $e->getMessage() . "\n");
        flock($verrou, LOCK_UN);
        fclose($verrou);
        exit(1);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Expertise niveau 2 : jamais dans une requête HTTP, jamais sans budget journalier.
if ($tache === 'expertise') {
    $depotExp = null;
    if (class_exists(\Ged\Socle\DepotFichiers::class)) {
        try {
            $depotExp = new \Ged\Socle\DepotFichiers($config);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'expertise : dépôt indisponible — ' . $e->getMessage() . "\n");
        }
    }
    $clientNuage = \Ged\Classement\Nuage\FabriqueNuage::client($config);
    $expertise = $depotExp !== null && $clientNuage !== null
        ? new \Ged\Classement\Expertise($config, $pdo, $depotExp, $clientNuage) : null;
    $bilanExp = $expertise?->traiter(max(1, (int) ($options['limite'] ?? 10)))
        ?? ['appels' => 0, 'propositions' => 0, 'cout' => 0.0, 'restant' => 0, 'arrete' => 'expertise en nuage désactivée'];
    echo json_encode(['tache' => 'expertise', 'tour' => 1] + $bilanExp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Amélioration OCR différée : un tour borné, une page à la fois, même hors ingestion.
if ($tache === 'ocr') {
    $depotOcr = null;
    if (class_exists(\Ged\Socle\DepotFichiers::class)) {
        try {
            $depotOcr = new \Ged\Socle\DepotFichiers($config);
        } catch (\Throwable $e) {
            echo json_encode(['tache' => 'ocr', 'arrete' => 'dépôt indisponible : ' . $e->getMessage()], JSON_UNESCAPED_UNICODE), "\n";
            flock($verrou, LOCK_UN);
            fclose($verrou);
            exit(0);
        }
    }
    $amelioration = Fabrique::amelioration($config, $pdo, $depotOcr, Fabrique::classeur($config, $pdo));
    $pages = max(1, (int) $config->get('OCR_VISION_PAGES_PAR_TOUR', '4'));
    $bilanOcr = $amelioration?->traiter($pages, max(1, (int) ($options['budget'] ?? $budget)))
        ?? ['pages' => 0, 'documents' => 0, 'restant' => 0, 'arrete' => 'dépôt absent'];
    echo json_encode(['tache' => 'ocr', 'tour' => 1] + $bilanOcr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Copies d'archivage PDF/A-2b du fonds déjà présent (lot ged-pdfa-1) : reprend une tâche en cours, sinon
// en ouvre une, puis avance par tranches bornées. Idempotent : relancer ne refait aucune copie déjà juste.
if ($tache === 'pdfa') {
    try {
        $service = new \Ged\Ingestion\RattrapagePdfA($config);
        $lot = max(1, (int) ($options['lot'] ?? 25));
        $etat = $service->etat();
        if ($etat === null || $etat['etat'] !== 'en_cours') {
            $etat = $service->lancer('tache.php');
            echo json_encode(['tache' => 'pdfa', 'lance' => $etat], JSON_UNESCAPED_UNICODE), "\n";
        }
        for ($i = 1; $i <= $tours && $etat['etat'] === 'en_cours'; $i++) {
            $etat = $service->avancer((int) $etat['id'], $lot);
            echo json_encode(['tache' => 'pdfa', 'tour' => $i] + $etat, JSON_UNESCAPED_UNICODE), "\n";
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, 'pdfa : ' . $e->getMessage() . "\n");
        flock($verrou, LOCK_UN);
        fclose($verrou);
        exit(1);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Rattrapage du texte des fichiers bureautiques déjà rangés sans texte (lot v5-texte-office). Borné et
// idempotent : chaque passage relit au plus `--lot` pièces dont le `.meta.json` n'a jamais été lu, écrit
// le texte par le dépôt (index et journal suivent) et ne supprime rien. `--simuler` compte sans écrire.
if ($tache === 'texte') {
    try {
        $bilanTexte = (new \Ged\Ingestion\RattrapageTexte($config))
            ->executer(max(1, (int) ($options['lot'] ?? 50)), isset($options['simuler']));
        echo json_encode(['tache' => 'texte'] + $bilanTexte, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, 'texte : ' . $e->getMessage() . "\n");
        flock($verrou, LOCK_UN);
        fclose($verrou);
        exit(1);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Aperçus PDF des documents bureautiques déjà rangés (lot v5-texte-office) : LibreOffice sans interface
// fabrique `.apercu/<id>.apercu.pdf` pour les pièces qui n'en ont pas. Idempotent et borné.
if ($tache === 'apercus') {
    try {
        $bilanApercus = (new \Ged\Apercu\RattrapageApercus($config))
            ->executer(max(1, (int) ($options['lot'] ?? 20)), isset($options['simuler']));
        echo json_encode(['tache' => 'apercus'] + $bilanApercus, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, 'apercus : ' . $e->getMessage() . "\n");
        flock($verrou, LOCK_UN);
        fclose($verrou);
        exit(1);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Vignettes demandées par l'écran Documents (lot « une seule bibliothèque ») : la file du fonds est
// vidée par lots courts, HORS requête web. Une pièce sans outil de rendu est retirée avec sa raison.
if ($tache === 'miniatures') {
    try {
        $bilanVignettes = (new \Ged\Explorateur\Miniatures($config))->traiter(max(1, (int) ($options['lot'] ?? 20)));
        echo json_encode(['tache' => 'miniatures'] + $bilanVignettes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, 'miniatures : ' . $e->getMessage() . "\n");
        flock($verrou, LOCK_UN);
        fclose($verrou);
        exit(1);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Indexation plein texte : lot court et reprenable, HORS requête web (jamais dans un écran).
if ($tache === 'indexation') {
    try {
        \Ged\Recherche\Schema::installer($pdo);
        $limite = max(1, (int) ($options['limite'] ?? 200));
        $poses = \Ged\Recherche\IndexPleinTexte::depuis($config, $pdo)->synchroniser($limite);
        // Sources montées : chaque passage court continue l'indexation sur place (empreintes,
        // métadonnées, texte) sans jamais écrire dans le partage.
        $sourcesBilan = [];
        foreach ((new \Ged\Sources\Sources($config, $pdo))->tous() as $source) {
            $sid = (int) $source['id'];
            if ($sid <= 1) {
                continue;
            }
            try {
                $sourcesBilan[] = ['source' => $sid, 'nom' => (string) $source['nom']]
                    + (new \Ged\Sources\Indexation($config, $pdo))->passer($sid, 5, $limite);
            } catch (Throwable $e) {
                $sourcesBilan[] = ['source' => $sid, 'nom' => (string) $source['nom'], 'etat' => 'erreur', 'erreur' => $e->getMessage()];
            }
        }
        echo json_encode(['tache' => 'indexation', 'poses' => $poses, 'limite' => $limite, 'sources' => $sourcesBilan], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, 'indexation : ' . $e->getMessage() . "\n");
        exit(1);
    }
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(0);
}

// Le dépôt est fourni par le secteur Socle ; tant qu'il n'existe pas, les pièces prêtes attendent sans rien perdre.
$depot = null;
$alertes = [];
if (class_exists(\Ged\Socle\DepotFichiers::class)) {
    try {
        $depot = new \Ged\Socle\DepotFichiers($config);
    } catch (\Throwable $e) {
        $alertes[] = 'dépôt indisponible : ' . $e->getMessage();
    }
} else {
    $alertes[] = 'dépôt absent (secteur Socle) : les pièces prêtes attendent';
}

$pilote = Fabrique::pilote($config, $pdo, $depot, Fabrique::classeur($config, $pdo));
for ($i = 1; $i <= $tours; $i++) {
    $bilan = $pilote->tic($budget);
    $bilan['alertes'] = array_merge($alertes, $bilan['alertes']);
    echo json_encode(['tache' => 'ingestion', 'tour' => $i] + $bilan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    // Trace à chaque tour : un passage long mais vivant ne déclenche pas l'alerte « aucun passage ».
    \Ged\Ingestion\Executant::depuisConfig($config)->noter('planificateur', $bilan);
    // Deux tours à vide de suite avant de s'arrêter : le dossier surveillé ne prend un fichier qu'au second relevé
    // (stabilité), un seul tour à vide arrêtait la tâche avant qu'il entre (défaut trouvé par le banc de charge H-6).
    $vides = ($bilan['recus'] + $bilan['decoupes'] + $bilan['ranges'] === 0) ? ($vides ?? 0) + 1 : 0;
    if ($vides >= 2) {
        break;
    }
    if ($vides === 1) {
        sleep(1);   // le relevé suivant doit voir une date de modification inchangée
    }
}
// Trace du passage : l'écran alerte si des documents attendent et que personne n'est passé (Executant).
\Ged\Ingestion\Executant::depuisConfig($config)->noter('planificateur', $bilan);
// Une seule tâche planifiable rend les documents fraîchement rangés recherchables. L'index conserve
// son lot court et reprenable : l'appel suivant complète ce que la limite n'aurait pas couvert.
try {
    \Ged\Recherche\Schema::installer($pdo);
    $limite = max(1, (int) ($options['limite'] ?? 200));
    $poses = \Ged\Recherche\IndexPleinTexte::depuis($config, $pdo)->synchroniser($limite);
    echo json_encode(['tache' => 'ingestion-indexation', 'poses' => $poses, 'limite' => $limite], JSON_UNESCAPED_UNICODE), "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'ingestion / indexation : ' . $e->getMessage() . "\n");
    flock($verrou, LOCK_UN);
    fclose($verrou);
    exit(1);
}
// Un tour d'amélioration OCR après l'ingestion : le document est déjà cherchable, ce tour ne fait
// que remplacer son texte page par page, dans le même budget borné.
try {
    $amelioration = Fabrique::amelioration($config, $pdo, $depot, Fabrique::classeur($config, $pdo));
    $pages = max(1, (int) $config->get('OCR_VISION_PAGES_PAR_TOUR', '4'));
    $bilanOcr = $amelioration?->traiter($pages, max(1, $budget)) ?? ['arrete' => 'dépôt absent'];
    echo json_encode(['tache' => 'ocr', 'tour' => 1] + $bilanOcr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'ocr : ' . $e->getMessage() . "\n");
}
// Apprentissage : une validation humaine a posé une demande ; ce passage de fond la consomme UNE fois.
// Le modèle est reconstruit depuis les `.meta.json` validés, hors requête, sans DELETE.
try {
    \Ged\Classement\Schema::installer($pdo);
    $bilanApprentissage = (new \Ged\Classement\Apprentissage($config, $pdo))->reconstruireSiDemande();
    if ($bilanApprentissage !== null) {
        echo json_encode(['tache' => 'apprentissage', 'declencheur' => 'validations'] + $bilanApprentissage,
            JSON_UNESCAPED_UNICODE), "\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'apprentissage : ' . $e->getMessage() . "\n");
}
// File d'envoi des partages : chaque passage du planificateur en envoie une tranche courte. Un échec
// SMTP est déjà nommé et journalisé par le service ; il ne doit jamais arrêter l'ingestion.
try {
    $bilanCourriels = (new \Ged\EspacePartage\PartageCourriel($config))->traiterFile(5);
    if ($bilanCourriels['traites'] > 0) {
        echo json_encode(['tache' => 'courriels'] + $bilanCourriels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'courriels : ' . $e->getMessage() . "\n");
}
flock($verrou, LOCK_UN);
