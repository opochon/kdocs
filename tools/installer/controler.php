<?php

declare(strict_types=1);

/**
 * Contrôle final d'une installation K-GED (outil de l'installateur Ubuntu, hors requête web).
 *
 *   php tools/installer/controler.php piece
 *       dépose une pièce de test dans le fonds, la relit depuis le disque, puis la met à la
 *       corbeille (aucune suppression : la pièce reste sous `.corbeille/`).
 *
 *   php tools/installer/controler.php sauvegarde <archive.tar.gz>
 *       extrait l'archive dans un dossier temporaire, rejoue le manifeste (tailles + SHA-256) et
 *       vérifie la présence du dump SQL, de la configuration et du fonds.
 *
 *   php tools/installer/controler.php reception <dossier> <nom> [--lecture-seule|--ecriture]
 *       déclare un partage monté comme dossier de RÉCEPTION (reception=true) : les originaux n'y
 *       sont jamais déplacés ni supprimés, la GED en copie une pièce stable pour l'ingestion.
 *       La réception est déclarée en LECTURE SEULE par défaut (lecture_seule=1) ; `--ecriture`
 *       est le choix explicite et journalisé qui permet la lecture/écriture.
 *
 *   php tools/installer/controler.php etat-reception <dossier>
 *       vérifie en lecture seule que ce dossier est bien déclaré dossier de réception actif.
 *
 *   php tools/installer/controler.php source <nom> <dossier> [--lecture-seule|--ecriture]
 *       déclare (ou met à jour, sans doublon) un dossier source documentaire : il sera indexé
 *       sur place et surveillé par la veille, sans rien écrire dans le partage. Déclaré en
 *       lecture seule par défaut ; `--ecriture` est un choix explicite et journalisé.
 *
 *   php tools/installer/controler.php sante-sources
 *       rend la santé par source (indexation, instantané, sauvegarde, destination, prochaine
 *       exécution, alerte), telle que l'écran /sources/sante la lit.
 *
 *   php tools/installer/controler.php tester-sauvegarde
 *       teste la connexion à la destination de sauvegarde configurée (dossier, SMB ou SFTP).
 *
 *   php tools/installer/controler.php verifier-sauvegarde <archive.tar.gz>
 *       télécharge l'archive depuis la destination (SFTP compris), rejoue son manifeste SHA-256
 *       et vérifie dump SQL, configuration et documents ; ne modifie jamais l'instance.
 *
 * La configuration de l'instance vient de `GED_ENV` (ou du `.env` de l'instance). Sortie : une ligne
 * JSON ; code 0 si le contrôle a réussi, 1 avec une cause nommée sinon.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';

use Ged\Config;
use Ged\DepotFileserver\Sources;
use Ged\Sauvegarde\Archive;
use Ged\Sauvegarde\Manifeste;
use Ged\Socle\DepotFichiers;

/**
 * @param array<string, mixed> $donnees
 */
function controle_json(array $donnees): string
{
    return (string) json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

/** @return never */
function controle_echec(string $message): void
{
    fwrite(STDERR, 'contrôle installation : ' . $message . "\n");
    echo controle_json(['ok' => false, 'message' => $message]);
    exit(1);
}

/** Trace le choix explicite d'écriture sur une source distante (audit, jamais de secret). */
function controle_journal_ecriture(Config $config, string $cible, string $nom, string $chemin, string $genre): void
{
    try {
        $journal = new \Ged\Securite\JournalAudit(
            $config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson',
        );
        $journal->ajouter('source_ecriture_explicite', 'installateur', [
            'cible' => $cible,
            'nom' => $nom,
            'chemin' => $chemin,
            'genre' => $genre,
            'mode' => 'rw',
            'choix_explicite' => 'oui',
        ]);
    } catch (\Throwable $e) {
        error_log('contrôle installation : écriture explicite non journalisée : ' . $e->getMessage());
    }
}

/** Supprime uniquement un dossier temporaire d'extraction créé par ce contrôle. */
function controle_supprimer_temporaire(string $dossier): void
{
    if ($dossier === '' || !is_dir($dossier)) {
        return;
    }
    $elements = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($elements as $element) {
        /** @var SplFileInfo $element */
        if ($element->isLink() || $element->isFile()) {
            @unlink($element->getPathname());
        } elseif ($element->isDir()) {
            @rmdir($element->getPathname());
        }
    }
    @rmdir($dossier);
}

try {
    $commande = (string) ($argv[1] ?? '');
    $config = new Config($racine);

    if ($commande === 'piece') {
        $contenu = "Pièce de test de l'installation K-GED — " . date('c') . ' — ' . bin2hex(random_bytes(4)) . "\n";
        $fichier = rtrim(sys_get_temp_dir(), '/\\') . '/kged-piece-test-' . bin2hex(random_bytes(6)) . '.txt';
        if (file_put_contents($fichier, $contenu) !== strlen($contenu)) {
            controle_echec('écriture du fichier de test temporaire impossible');
        }
        $depot = new DepotFichiers($config);
        try {
            $id = $depot->deposer($fichier, [
                'titre' => 'Pièce de test installation ' . date('Ymd-His'),
                'type' => 'Facture',
                'emetteur' => 'Installation K-GED',
                'date' => date('Y-m-d'),
                'statut' => 'a_controler',
                'source' => 'installation',
                'auteur' => 'installation',
            ]);
        } finally {
            @unlink($fichier);
        }

        $fiche = $depot->fiche($id);
        if ($fiche === null) {
            controle_echec('la pièce déposée (' . $id . ') est absente de l’index');
        }
        $cheminRelatif = (string) $fiche['chemin_relatif'];
        $absolu = $depot->cheminAbsolu($cheminRelatif);
        $relu = is_file($absolu) ? file_get_contents($absolu) : false;
        if ($relu !== $contenu) {
            controle_echec('lecture de la pièce ' . $cheminRelatif . ' différente du contenu écrit');
        }
        if (!is_file($absolu . '.meta.json')) {
            controle_echec('métadonnées .meta.json absentes pour ' . $cheminRelatif);
        }

        $depot->miseALaCorbeille($id, 'installation');
        $apres = $depot->fiche($id);
        if ($apres === null || $apres['supprime_le'] === null) {
            controle_echec('mise à la corbeille non enregistrée pour la pièce ' . $id);
        }
        $corbeille = (string) ($apres['chemin_corbeille'] ?? '');
        $absoluCorbeille = $depot->racine() . '/.corbeille/' . ltrim($corbeille, '/');
        if ($corbeille === '' || !is_file($absoluCorbeille)) {
            controle_echec('fichier de la pièce absent de la corbeille');
        }
        $reluCorbeille = file_get_contents($absoluCorbeille);
        if ($reluCorbeille !== $contenu) {
            controle_echec('contenu altéré dans la corbeille');
        }

        echo controle_json([
            'ok' => true,
            'action' => 'piece',
            'id' => $id,
            'chemin' => $cheminRelatif,
            'corbeille' => $corbeille,
            'octets' => strlen($contenu),
        ]);
        exit(0);
    }

    if ($commande === 'sauvegarde') {
        $archive = (string) ($argv[2] ?? '');
        if ($archive === '' || !is_file($archive)) {
            controle_echec('archive de sauvegarde introuvable : ' . $archive);
        }
        $temporaire = rtrim(sys_get_temp_dir(), '/\\') . '/kged-controle-sauvegarde-' . bin2hex(random_bytes(6));
        try {
            Archive::extraire($archive, $temporaire);
            $verification = Manifeste::verifier($temporaire);
            if (!$verification['ok']) {
                controle_echec('manifeste en écart : ' . implode(' ; ', array_slice($verification['ecarts'], 0, 8)));
            }
            $manifeste = $verification['manifeste'];
            if (($manifeste['format'] ?? '') !== Manifeste::FORMAT) {
                controle_echec('format de manifeste inattendu');
            }
            foreach (['base.sql', 'configuration/.env'] as $requis) {
                $chemin = $temporaire . '/' . $requis;
                if (!is_file($chemin) || filesize($chemin) === 0) {
                    controle_echec('fichier requis absent ou vide dans l’archive : ' . $requis);
                }
            }
            if (!is_dir($temporaire . '/documents')) {
                controle_echec('dossier documents absent de l’archive');
            }
            $sql = (string) file_get_contents($temporaire . '/base.sql');
            if (!str_contains($sql, 'CREATE TABLE') || !str_contains($sql, 'INSERT INTO')) {
                controle_echec('dump SQL incomplet dans l’archive');
            }
            $empreinte = hash_file('sha256', $archive);
            echo controle_json([
                'ok' => true,
                'action' => 'sauvegarde',
                'archive' => basename($archive),
                'fichiers' => (int) $verification['fichiers'],
                'documents' => (int) ($manifeste['documents'] ?? 0),
                'base' => (string) ($manifeste['base'] ?? ''),
                'version' => (string) ($manifeste['version'] ?? ''),
                'secrets' => (string) ($manifeste['secrets'] ?? ''),
                'sha256' => is_string($empreinte) ? $empreinte : '',
            ]);
            exit(0);
        } finally {
            controle_supprimer_temporaire($temporaire);
        }
    }

    if ($commande === 'source') {
        $nom = trim((string) ($argv[2] ?? ''));
        $dossier = rtrim(str_replace('\\', '/', trim((string) ($argv[3] ?? ''))), '/');
        $ecriture = in_array('--ecriture', $argv, true) || in_array('ecriture', $argv, true);
        $lectureSeule = !$ecriture;
        if ($nom === '' || $dossier === '' || !is_dir($dossier)) {
            controle_echec('source : nom et dossier monté requis (dossier introuvable : ' . $dossier . ')');
        }
        $sources = new \Ged\Sources\Sources($config);
        $sources->assurerDefaut();
        $id = null;
        foreach ($sources->tous() as $existante) {
            if (mb_strtolower($existante['nom']) === mb_strtolower($nom)) {
                $id = (int) $existante['id'];
                break;
            }
        }
        $enregistre = $sources->enregistrer([
            'nom' => $nom,
            'chemin' => $dossier,
            'lecture_seule' => $lectureSeule,
            'ordre' => 100,
        ], $id);
        $source = $sources->parId($enregistre);
        if ($source === null) {
            controle_echec('source non relue après enregistrement : ' . $nom);
        }
        if (!$lectureSeule) {
            controle_journal_ecriture($config, 'source:' . $enregistre, $nom, $dossier, 'source');
        }
        echo controle_json(['ok' => true, 'action' => 'source', 'source' => $source]);
        exit(0);
    }

    if ($commande === 'sante-sources') {
        $sante = new \Ged\Sources\Sante($config);
        echo controle_json(['ok' => true, 'action' => 'sante-sources'] + $sante->donnees());
        exit(0);
    }

    if ($commande === 'tester-sauvegarde') {
        $resultat = (new \Ged\Sauvegarde\Destination($config))->tester();
        if (!$resultat['ok']) {
            controle_echec($resultat['message']);
        }
        echo controle_json(['ok' => true, 'action' => 'tester-sauvegarde', 'message' => $resultat['message']]);
        exit(0);
    }

    if ($commande === 'verifier-sauvegarde') {
        $nom = basename(str_replace('\\', '/', trim((string) ($argv[2] ?? ''))));
        if ($nom === '' || preg_match('/^[A-Za-z0-9_.-]+\.tar\.gz$/', $nom) !== 1) {
            controle_echec('verifier-sauvegarde : nom d’archive requis');
        }
        $archive = \Ged\Sauvegarde\Destination::resoudreArchive($config, $nom);
        $temporaire = rtrim(sys_get_temp_dir(), '/\\') . '/kged-controle-sauvegarde-' . bin2hex(random_bytes(6));
        try {
            Archive::extraire($archive, $temporaire);
            $verification = Manifeste::verifier($temporaire);
            if (!$verification['ok']) {
                controle_echec('manifeste en écart : ' . implode(' ; ', array_slice($verification['ecarts'], 0, 8)));
            }
            $manifeste = $verification['manifeste'];
            if (($manifeste['format'] ?? '') !== Manifeste::FORMAT) {
                controle_echec('format de manifeste inattendu');
            }
            foreach (['base.sql', 'configuration/.env'] as $requis) {
                $chemin = $temporaire . '/' . $requis;
                if (!is_file($chemin) || filesize($chemin) === 0) {
                    controle_echec('fichier requis absent ou vide dans l’archive : ' . $requis);
                }
            }
            if (!is_dir($temporaire . '/documents')) {
                controle_echec('dossier documents absent de l’archive');
            }
            $sql = (string) file_get_contents($temporaire . '/base.sql');
            if (!str_contains($sql, 'CREATE TABLE') || !str_contains($sql, 'INSERT INTO')) {
                controle_echec('dump SQL incomplet dans l’archive');
            }
            $empreinte = hash_file('sha256', $archive);
            echo controle_json([
                'ok' => true,
                'action' => 'verifier-sauvegarde',
                'archive' => $nom,
                'destination' => (new \Ged\Sauvegarde\Destination($config))->libelle(),
                'fichiers' => (int) $verification['fichiers'],
                'documents' => (int) ($manifeste['documents'] ?? 0),
                'base' => (string) ($manifeste['base'] ?? ''),
                'version' => (string) ($manifeste['version'] ?? ''),
                'secrets' => (string) ($manifeste['secrets'] ?? ''),
                'sha256' => is_string($empreinte) ? $empreinte : '',
            ]);
            exit(0);
        } finally {
            controle_supprimer_temporaire($temporaire);
        }
    }

    if ($commande === 'reception') {
        $dossier = rtrim(str_replace('\\', '/', (string) ($argv[2] ?? '')), '/');
        $nom = trim((string) ($argv[3] ?? 'Partage SMB (réception)'));
        $ecriture = in_array('--ecriture', $argv, true) || in_array('ecriture', $argv, true);
        $lectureSeule = !$ecriture;
        if ($dossier === '' || !is_dir($dossier)) {
            controle_echec('dossier de réception introuvable : ' . $dossier);
        }
        $sources = new Sources($config);
        $liste = $sources->enregistrer([
            'id' => 'smb-reception',
            'nom' => $nom !== '' ? $nom : 'Partage SMB (réception)',
            'chemin' => $dossier,
            'destination' => 'a_traiter',
            'doublons' => 'signaler',
            'ocr' => true,
            'separer' => false,
            'reception' => true,
            'lecture_seule' => $lectureSeule,
            'actif' => true,
        ]);
        $source = null;
        foreach ($liste as $candidat) {
            if (($candidat['id'] ?? '') === 'smb-reception') {
                $source = $candidat;
                break;
            }
        }
        if ($source === null) {
            controle_echec('dossier de réception non relu après enregistrement : ' . $dossier);
        }
        if (!$lectureSeule) {
            controle_journal_ecriture($config, 'reception:smb-reception', $nom, $dossier, 'reception');
        }
        echo controle_json(['ok' => true, 'action' => 'reception', 'source' => $source]);
        exit(0);
    }

    if ($commande === 'etat-reception') {
        $dossier = rtrim(str_replace('\\', '/', (string) ($argv[2] ?? '')), '/');
        if ($dossier === '') {
            controle_echec('dossier de réception non précisé');
        }
        $trouve = null;
        foreach ((new Sources($config))->lister() as $source) {
            if (trim(str_replace('\\', '/', (string) ($source['chemin'] ?? ''))) === $dossier
                && (bool) ($source['reception'] ?? false)
                && (bool) ($source['actif'] ?? true)) {
                $trouve = $source;
                break;
            }
        }
        if ($trouve === null) {
            controle_echec('dossier de réception non déclaré ou inactif : ' . $dossier);
        }
        echo controle_json(['ok' => true, 'action' => 'etat-reception', 'source' => $trouve]);
        exit(0);
    }

    controle_echec('commande attendue : piece | sauvegarde <archive.tar.gz> | verifier-sauvegarde <archive.tar.gz> | tester-sauvegarde | source <nom> <dossier> [--lecture-seule|--ecriture] | sante-sources | reception <dossier> <nom> [--lecture-seule|--ecriture] | etat-reception <dossier>');
} catch (Throwable $e) {
    controle_echec($e->getMessage());
}
