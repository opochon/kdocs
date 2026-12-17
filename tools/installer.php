<?php

declare(strict_types=1);

/**
 * Installateur de GEDv2 : pose un schéma neuf, refuse une base peuplée sans --remplacer (et fait alors
 * un dump AVANT de remplacer).
 *
 *   php tools/installer.php [base] --admin=<adresse de courriel> [--motdepasse=<...>] [--remplacer] [--tache-planifiee]
 *   php tools/installer.php [base] --migrer
 *   php tools/installer.php [base] --admin=… --ad-domaine=exemple.lan --ad-compte=svc-ged@exemple.lan \
 *       [--ad-secret-fichier=…] [--ad-serveur=ldaps://…] [--ad-base-dn=DC=…]
 *       [--ad-tls=ldaps|starttls] [--ad-certificat=0|1] [--ad-droits-max=0|1]
 *       [--ad-correspondance=GG-GED-Comptabilite=Comptabilité]
 *       Le mot de passe est lu sur l'entrée standard ou via --ad-secret-fichier, jamais en argument.
 *
 * Sans `--ad`, AUCUN annuaire n'est activé : l'installation est « blanche » et les droits restent
 * entièrement gérés par la GED. Même sans AD, l'appartenance éventuelle du serveur à un domaine est
 * détectée et affichée (information, jamais une obligation).
 *
 * --migrer n'écrase RIEN : il applique les migrations en attente (yiisoft/db-migration : paquet rbac puis
 * `migrations/`) et affiche le nombre de tables. Pour une mise à niveau complète (migrations, droits rbac
 * et vérification d'équivalence), utiliser tools/mettre-a-niveau.php.
 *
 * --tache-planifiee pose l'exécutant de l'ingestion (Windows : tâche \GED\<base>-ingestion toutes les
 * 2 minutes ; ailleurs : affiche la ligne cron). Sans elle, la commande à planifier est affichée.
 *
 * --sans-pose réserve la pose complète (indexation sur place des sources, veille, premier instantané,
 * première sauvegarde vérifiée) à un appel ultérieur de tools/poser-pose.php — c'est ce que fait
 * l'installateur Ubuntu après avoir déclaré les partages sources montés. Sinon, une installation
 * réelle (hors environnement de test) lance la pose automatiquement, sans geste manuel.
 *
 * La VEILLE du dépôt fichier est posée dans tous les cas (même sans --tache-planifiee) : manifeste
 * d'empreintes, premier relevé avec progression, puis tâche \GED\<base>-veille (Windows) ou ligne
 * crontab toutes les 5 minutes (Linux), idempotente. En environnement de test (APP_ENV=test ou base
 * gedv2_test), seul le manifeste est bâti : aucune tâche système, aucun versionnement du corpus.
 *
 * L'identifiant admin DOIT être une adresse de courriel : l'écran de connexion exige un champ
 * `type=email`, et un identifiant sans courriel ne pourrait jamais se connecter. La validation
 * précède toute action sur la base (un refus ne modifie rien).
 *
 * Le schéma d'une base neuve est posé par les MÊMES migrations que la mise à niveau
 * (Ged\Socle\ApplicateurMigrations : migrations rbac officielles puis `migrations/`), une seule source de
 * vérité. La base ne peut être que gedv2 (dév), gedv2_test (tests/harness) ou une base d'instance
 * kged_<nom> (Ged\Socle\BasesAutorisees) : jamais une autre, jamais une base voisine.
 */

$racine = dirname(__DIR__);

// Minimum ANNONCÉ par le produit (composer.json, docs/INSTALL.md) : la même valeur est vérifiée
// AVANT de charger l'application. Un message nommé vaut mieux qu'une erreur de syntaxe au fond
// d'une pile d'appels quand l'hébergement a encore PHP 8.3.
if (PHP_VERSION_ID < 80400) {
    fwrite(STDERR, sprintf(
        'installation : PHP %s est trop ancien — K-GED exige PHP 8.4 ou plus récent.%s'
        . 'Cette version de PHP ne peut pas exécuter l’application ; mettez PHP à niveau puis relancez.%s',
        PHP_VERSION,
        PHP_EOL,
        PHP_EOL,
    ));
    exit(1);
}

require $racine . '/vendor/autoload.php';

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration as ConfigurationAnnuaire;
use Ged\Annuaire\DetecteurAd;
use Ged\Annuaire\DetecteurDomaine;
use Ged\Annuaire\DroitsPartages;
use Ged\Base;
use Ged\Config;
use Ged\Ingestion\EditeurPdf;
use Ged\Socle\Nomenclature;

$TABLES_ATTENDUES = [
    // 41 tables : 25 de l’ancien schéma + securite_totp + les trois files du moteur à niveaux +
    // ui_dispositions + ingestion_imports (bilan d’import persistant du lot v5-traiter-import) +
    // les six tables des sources distantes (M261205000100SourcesDistantes) + les deux tables des
    // recherches personnelles (M261215000100RecherchesUtilisateur) + sources_dossiers (dossiers
    // sources locaux, M261215000200SourcesDossiers) + depot_evenements (journal persistant des
    // évènements hors GED sur source montée, M261217000100DepotEvenements).
    'classement_choix', 'classement_expertise', 'classement_modele', 'comptes', 'depot_evenements',
    'document_collaboration',
    'document_deplacements', 'document_versions', 'documents', 'ingestion_imports', 'ingestion_messages',
    'ingestion_ocr_amelioration', 'ingestion_travaux', 'installation', 'jonctions_jetons', 'migration',
    'recherche_textes', 'recherches_enregistrees', 'recherches_recentes', 'securite_dossiers',
    'securite_dossiers_droits', 'securite_groupes', 'securite_groupes_comptes', 'securite_permissions',
    'securite_roles', 'securite_roles_permissions', 'securite_totp', 'sources_cache', 'sources_distantes',
    'sources_dossiers', 'sources_elements', 'sources_journal', 'sources_taches', 'sources_textes',
    'ui_dispositions', 'workflow_definitions', 'workflow_instances', 'workflow_journal',
    'yii_rbac_assignment', 'yii_rbac_item', 'yii_rbac_item_child',
];

$base = null;
$admin = null;
$motdepasse = null;
$remplacer = false;
$tachePlanifiee = false;
$migrer = false;
$sansPose = false;
$poserPose = false;
// Étape Active Directory : FACULTATIVE et désactivée par défaut. Aucune installation ne dépend de
// l'AD si `--ad` n'est pas donné.
$ad = false;
$adDomaine = '';
$adServeur = '';
$adBaseDn = '';
$adCompte = '';
$adSecret = '';
$adSecretFichier = '';
$adTls = 'ldaps';
$adCertificat = true;
$adDroitsMax = false;
$adCorrespondances = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--remplacer') {
        $remplacer = true;
    } elseif (str_starts_with($arg, '--admin=')) {
        $admin = substr($arg, 8);
    } elseif (str_starts_with($arg, '--motdepasse=')) {
        $motdepasse = substr($arg, 13);
    } elseif ($arg === '--tache-planifiee') {
        $tachePlanifiee = true;
    } elseif ($arg === '--sans-pose') {
        $sansPose = true;
    } elseif ($arg === '--poser-pose') {
        $poserPose = true;
    } elseif ($arg === '--migrer') {
        $migrer = true;
    } elseif ($arg === '--ad') {
        $ad = true;
    } elseif (str_starts_with($arg, '--ad-domaine=')) {
        $adDomaine = substr($arg, 13);
        $ad = true;
    } elseif (str_starts_with($arg, '--ad-serveur=')) {
        $adServeur = substr($arg, 13);
        $ad = true;
    } elseif (str_starts_with($arg, '--ad-base-dn=')) {
        $adBaseDn = substr($arg, 13);
        $ad = true;
    } elseif (str_starts_with($arg, '--ad-compte=')) {
        $adCompte = substr($arg, 12);
        $ad = true;
    } elseif (str_starts_with($arg, '--ad-secret-fichier=')) {
        $adSecretFichier = substr($arg, 21);
        $ad = true;
    } elseif ($arg === '--ad-secret' || str_starts_with($arg, '--ad-secret=')) {
        fwrite(STDERR, "installation : le mot de passe Active Directory ne doit jamais être passé en argument ; utilisez l’entrée standard ou --ad-secret-fichier.\n");
        exit(1);
    } elseif (str_starts_with($arg, '--ad-tls=')) {
        $adTls = substr($arg, 9);
    } elseif (str_starts_with($arg, '--ad-certificat=')) {
        $adCertificat = substr($arg, 16) !== '0';
    } elseif (str_starts_with($arg, '--ad-droits-max=')) {
        $adDroitsMax = substr($arg, 16) !== '0';
    } elseif (str_starts_with($arg, '--ad-correspondance=')) {
        $paire = explode('=', substr($arg, 20), 2);
        if (count($paire) === 2 && trim($paire[0]) !== '' && trim($paire[1]) !== '') {
            $adCorrespondances[] = ['ad' => trim($paire[0]), 'ged' => trim($paire[1])];
        }
    } elseif (!str_starts_with($arg, '--')) {
        $base = $arg;
    }
}

try {
    if ($admin !== null && trim($admin) !== '') {
        $admin = trim($admin);
        if (filter_var($admin, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("identifiant admin « $admin » invalide : une adresse de courriel est exigée"
                . ' (l’écran de connexion demande un courriel, un autre identifiant ne pourrait jamais se connecter)');
        }
    }
    if ($base !== null) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $base)) {
            throw new InvalidArgumentException("nom de base invalide : $base");
        }
        putenv("DB_NAME=$base");   // Config lit l'environnement d'abord
    }
    $config = new Config($racine);
    $nomBase = $config->get('DB_NAME', 'gedv2');
    \Ged\Socle\BasesAutorisees::exiger($nomBase, 'l’installateur');
    if ($migrer) {
        Base::assurerBase($config);
        $compteurs = \Ged\Socle\ApplicateurMigrations::mettreAJour(\Ged\Socle\BaseYii::connexion($config));
        $tables = Base::pdo($config)->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        echo "Migration idempotente de « $nomBase » : {$compteurs['appliquees']} appliquée(s), {$compteurs['adoptees']} adoptée(s), "
            . count($tables) . " tables.\n";
        echo "Pour une mise à niveau complète (migrations puis droits rbac et vérification) : tools/mettre-a-niveau.php\n";
        exit(0);
    }
    $editionPdf = EditeurPdf::depuisConfig($config)->diagnostic();
    if (!$editionPdf['disponible']) {
        throw new RuntimeException(EditeurPdf::MOTEUR_ABSENT . ' (vérifiez PyMuPDF dans CMD4_PYTHON)');
    }

    // Y a-t-il déjà quelque chose ? (connexion serveur, sans base : elle peut ne pas exister)
    $serveur = \Ged\Socle\BaseYii::pdoServeur($config);
    $tables = $serveur->query("SELECT table_name FROM information_schema.tables WHERE table_schema = "
        . $serveur->quote($nomBase))->fetchAll(PDO::FETCH_COLUMN);

    if ($tables !== []) {
        if (!$remplacer) {
            throw new RuntimeException("la base $nomBase est peuplée (" . count($tables) . ' tables) :'
                . ' ajouter --remplacer pour la remplacer (un dump sera fait d’abord)');
        }
        $dump = sauvegarder($serveur, $nomBase, $tables, $racine);
        echo "Dump d’avant remplacement : $dump\n";
        // Les tables rbac portent une clé étrangère (item_child -> item) : couper les contrôles le
        // temps du remplacement évite un refus selon l'ordre alphabétique des tables.
        $serveur->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $t) {
                $serveur->exec("DROP TABLE `$nomBase`.`$t`");
            }
        } finally {
            $serveur->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    Base::assurerBase($config);
    // Le schéma d'une base neuve vient des MÊMES migrations que la mise à niveau : une seule source de
    // vérité (migrations/ + migrations rbac officielles). Aucun `Schema::installer` n'est appelé ici.
    \Ged\Socle\ApplicateurMigrations::mettreAJour(\Ged\Socle\BaseYii::connexion($config));
    $pdo = Base::pdo($config);
    // Numéro de build de l'en-tête (lot v3-accueil) : calculé À L'INSTALLATION, écrit une fois dans
    // var/build.txt. Une requête HTTP ne le recalcule jamais (repli git seulement si le fichier manque).
    // C'est un acte de DÉPLOIEMENT : en environnement de test (APP_ENV=test), on n'écrit rien — sinon
    // un test qui lance l'installateur réécrit var/build.txt du DÉPÔT et fait échouer les oracles
    // d'en-tête (constaté le 09.12 : pollution entre fichiers de test).
    if (getenv('APP_ENV') !== 'test') {
        try {
            \Ged\Ui\Build::enregistrer($racine, \Ged\Ui\Produit::depuisRacine($racine)->version,
                \Ged\Ui\Build::horodatageDeploiement($racine));
            echo 'Build : ' . \Ged\Ui\Build::depuisRacine($racine)->libelle() . "\n";
        } catch (Throwable $e) {
            fwrite(STDERR, 'build non écrit (repli au rendu) : ' . $e->getMessage() . "\n");
        }
    }
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    // Une ancienne recette peut conserver la table abandonnée V2-13 `securite_audit` : elle n'est
    // ni lue ni supprimée (zéro suppression), mais n'est plus comptée dans les 41 tables du schéma.
    $tablesSansReliquat = array_values(array_filter($tables, static fn (string $table): bool => $table !== 'securite_audit'));
    if (count($TABLES_ATTENDUES) !== 41 || $tablesSansReliquat !== $TABLES_ATTENDUES || count($tablesSansReliquat) > 41) {
        throw new RuntimeException('schéma posé inattendu : ' . implode(', ', $tables)
            . ' ; attendu : ' . implode(', ', $TABLES_ATTENDUES));
    }

    // Nomenclature d'une installation neuve : les sept types ratifiés sont posés dans le fonds
    // (`.ged/nomenclature.json`). La base de TEST en est dispensée : sa lecture rend déjà le jeu par
    // défaut sans écrire, et le corpus de tests reste en lecture seule.
    if ($nomBase !== 'gedv2_test') {
        (new Nomenclature($config))->assurer();
    }

    // La veille du serveur de fichiers tourne TOUTE SEULE après installation : manifeste
    // d'empreintes, premier relevé complet avec progression, puis tâche système toutes les cinq
    // minutes (schtasks Windows ou crontab Linux), idempotente et désinstallable. Un échec est
    // nommé mais ne défait pas l'installation : l'écran Dépôt fichier le montre et le rejoue.
    try {
        $installationDepot = \Ged\DepotFileserver\Installation::depuisConfig($config);
        $progression = static function (int $vus, int $total): void {
            if ($total > 0 && ($vus === $total || $vus % 50 === 0)) {
                echo sprintf("\rPremier relevé du dépôt : %d/%d fichiers", $vus, $total);
            }
        };
        $bilanVeille = $installationDepot->poser($progression);
        if ($bilanVeille['manifeste'] || $bilanVeille['releve'] !== null) {
            echo "\n";
        }
        if ($bilanVeille['releve'] !== null) {
            echo sprintf(
                "Premier relevé : %d fichier(s) vu(s), %d garanti(s), %d version(s), %d écart(s), %d ms.\n",
                (int) $bilanVeille['releve']['fichiers'],
                (int) $bilanVeille['releve']['garantis'],
                (int) $bilanVeille['releve']['versions'],
                (int) $bilanVeille['releve']['evenements'],
                (int) $bilanVeille['releve']['duree_ms'],
            );
        } elseif ($bilanVeille['manifeste']) {
            echo "Manifeste d'empreintes initialisé (environnement de test : pas de relevé complet).\n";
        }
        $planification = $bilanVeille['planification'];
        echo $planification['ok']
            ? 'Veille du dépôt fichier : ' . $planification['message'] . ".\n"
            : "Veille du dépôt fichier NON planifiée : " . $planification['message'] . "\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "Veille du dépôt fichier non posée : " . $e->getMessage() . "\n");
    }

    $compte = null;
    if ($admin !== null && $admin !== '') {
        $motdepasse ??= substr(bin2hex(random_bytes(8)), 0, 14);   // affiché une fois, jamais stocké en clair
        $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$admin, password_hash($motdepasse, PASSWORD_DEFAULT), 'admin']);
        $compte = $admin;
    }

    foreach ([['version_schema', '1'], ['installe_le', date('c')], ['base', $nomBase], ['admin', (string) $compte]] as [$cle, $valeur]) {
        $pdo->prepare('INSERT INTO installation (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)')
            ->execute([$cle, $valeur]);
    }

    // Les droits RBAC sont posés AVEC l'installation : sans cette migration, un compte admin neuf
    // reçoit un 403 sur les écrans protégés alors que /sante est vert. La migration est idempotente
    // et vérifiée ; une divergence est nommée et fait échouer l'installation.
    $migrationDroits = new \Ged\Securite\MigrationDroits($config);
    $droits = $migrationDroits->migrer('installation');
    $rapport = $migrationDroits->verifier();
    if ($rapport['divergences'] !== []) {
        throw new RuntimeException('installation : ' . count($rapport['divergences']) . ' divergence(s) de droits');
    }
    echo 'Droits : ' . $droits['roles'] . ' rôle(s), ' . $droits['permissions'] . ' permission(s), '
        . $droits['liens'] . ' lien(s), ' . $droits['affectations'] . " affectation(s)\n";

    // ------------------------------------------------------------------ étape Active Directory (R7)
    // L'information d'appartenance au domaine est TOUJOURS affichée ; elle n'active jamais l'AD.
    $domaine = (new DetecteurDomaine())->detecter();
    echo 'Domaine : ' . $domaine['message'] . "\n";
    if ($ad) {
        if ($adSecretFichier !== '') {
            if (!is_file($adSecretFichier) || !is_readable($adSecretFichier)) {
                throw new RuntimeException('Active Directory : fichier du mot de passe illisible.');
            }
            $adSecret = rtrim((string) file_get_contents($adSecretFichier), "\r\n");
        } elseif ($adSecret === '') {
            if (defined('STDIN')) {
                if (function_exists('stream_isatty') && @stream_isatty(STDIN)) {
                    fwrite(STDERR, 'Mot de passe du compte de service Active Directory : ');
                }
                $ligne = fgets(STDIN);
                if ($ligne !== false) {
                    $adSecret = rtrim($ligne, "\r\n");
                }
            }
        }
        $controleurs = [];
        $port = 0;
        if (trim($adDomaine) !== '' && (trim($adServeur) === '' || trim($adBaseDn) === '')) {
            $detection = (new DetecteurAd())->detecter($adDomaine, trim($adCompte) ?: null,
                $adSecret !== '' ? $adSecret : null, $adCertificat);
            if (!$detection['ok']) {
                throw new RuntimeException('Active Directory : ' . $detection['message']);
            }
            $adDomaine = (string) $detection['domaine'];
            $adServeur = trim($adServeur) !== '' ? $adServeur : (string) $detection['serveur'];
            $adBaseDn = trim($adBaseDn) !== '' ? $adBaseDn : (string) $detection['base_dn'];
            $adTls = (string) $detection['tls'] !== '' ? (string) $detection['tls'] : $adTls;
            $controleurs = is_array($detection['controleurs'] ?? null) ? $detection['controleurs'] : [];
            $port = (int) $detection['port'];
        }
        if (trim($adServeur) === '' || trim($adBaseDn) === '' || trim($adCompte) === '' || $adSecret === '') {
            throw new RuntimeException('Active Directory : domaine détecté ou serveur, base DN, compte de service et mot de passe sont exigés pour activer l’annuaire.');
        }
        $configurationAnnuaire = new ConfigurationAnnuaire($config);
        $resultat = (new Annuaire($configurationAnnuaire))->testerConnexion([
            'serveur' => $adServeur, 'base_dn' => $adBaseDn, 'compte_service' => $adCompte,
            'secret' => $adSecret, 'tls' => $adTls, 'verifier_certificat' => $adCertificat,
            'domaine' => $adDomaine, 'controleurs' => $controleurs, 'port' => $port,
        ]);
        if (!$resultat['ok']) {
            throw new RuntimeException('Active Directory : ' . $resultat['message']);
        }
        $droitsPartages = (new DroitsPartages($config))->controler($adDroitsMax);
        if ($adDroitsMax && !$droitsPartages['droits_max']) {
            throw new RuntimeException('Active Directory : ' . $droitsPartages['message']);
        }
        $configurationAnnuaire->enregistrer([
            'actif' => true, 'domaine' => $adDomaine, 'controleurs' => $controleurs,
            'serveur' => $adServeur, 'port' => $port, 'base_dn' => $adBaseDn,
            'compte_service' => $adCompte, 'secret' => $adSecret, 'tls' => $adTls,
            'verifier_certificat' => $adCertificat, 'droits_max' => $adDroitsMax,
            'correspondances' => $adCorrespondances,
        ]);
        echo 'Active Directory : activé sur ' . $adServeur . ' (' . $adTls . ")\n";
        echo 'Test de connexion : ' . $resultat['message'] . "\n";
        echo "Synchronisation d'essai — utilisateurs vus : " . (implode(', ', $resultat['utilisateurs']) ?: 'aucun') . "\n";
        echo "Synchronisation d'essai — groupes vus : " . (implode(', ', $resultat['groupes']) ?: 'aucun') . "\n";
        if ($adCorrespondances !== []) {
            echo 'Correspondances de groupes : ' . implode(', ', array_map(
                static fn (array $p): string => $p['ad'] . ' → ' . $p['ged'], $adCorrespondances)) . "\n";
        }
        echo 'Droits du compte de service : ' . $droitsPartages['message'] . "\n";
    } else {
        echo "Active Directory : NON activé — aucun annuaire, les droits sont gérés uniquement dans la GED.\n";
        echo 'Droits du compte de service : ' . (new DroitsPartages($config))->controler(false)['message'] . "\n";
    }

    echo "Installation de « $nomBase » : " . count($tables) . ' tables (' . implode(', ', $tables) . ")\n";
    echo $compte !== null
        ? "Compte admin « $compte », mot de passe : $motdepasse (à noter maintenant, il n’est pas récupérable)\n"
        : "Aucun compte posé (--admin absent)\n";

    // POSE COMPLÈTE AUTOMATIQUE (hors environnement de test, sauf demande explicite) : indexation
    // sur place de chaque source, veille hors GED, premier instantané, test de la destination,
    // première sauvegarde vérifiée et planifications. `--sans-pose` la réserve à l'appel
    // `tools/poser-pose.php` que l'installateur Ubuntu fait après avoir déclaré les partages montés.
    if ($poserPose || (!$sansPose && getenv('APP_ENV') !== 'test' && $nomBase !== 'gedv2_test')) {
        try {
            $bilanPose = \Ged\Installation\Pose::depuisConfig($config, $pdo)->poser(0, 15, static function (string $message): void {
                fwrite(STDERR, '[pose] ' . $message . "\n");
            });
            foreach ($bilanPose['sources'] as $sourcePosee) {
                $index = is_array($sourcePosee['indexation'] ?? null) ? $sourcePosee['indexation'] : [];
                echo sprintf(
                    "Pose source « %s » : %d/%d document(s) indexé(s), %d texte(s)%s\n",
                    (string) $sourcePosee['nom'],
                    (int) ($index['documents'] ?? 0),
                    (int) ($index['fichiers'] ?? 0),
                    (int) ($index['avec_texte'] ?? 0),
                    $sourcePosee['erreur'] !== null ? ' — erreur : ' . (string) $sourcePosee['erreur'] : '',
                );
            }
            echo 'Pose instantané : ' . ((bool) ($bilanPose['instantane']['ok'] ?? false)
                ? 'pris (' . (int) ($bilanPose['instantane']['fichiers'] ?? 0) . ' fichier(s))'
                : 'échec — ' . (string) ($bilanPose['instantane']['message'] ?? '')) . "\n";
            echo 'Pose sauvegarde : ' . ((bool) ($bilanPose['sauvegarde']['ok'] ?? false)
                ? (string) ($bilanPose['sauvegarde']['fichier'] ?? '') . ' → ' . (string) ($bilanPose['sauvegarde']['destination'] ?? '')
                    . ' (manifeste vérifié : ' . ((bool) ($bilanPose['verification']['ok'] ?? false) ? 'oui' : 'NON') . ')'
                : 'échec — ' . (string) ($bilanPose['sauvegarde']['message'] ?? '')) . "\n";
            if (!$bilanPose['ok']) {
                fwrite(STDERR, 'pose incomplète : ' . implode(' ; ', $bilanPose['erreurs']) . "\n");
                exit(1);
            }
        } catch (Throwable $e) {
            fwrite(STDERR, 'pose échouée : ' . $e->getMessage() . "\n");
            exit(1);
        }
    }

    // L'ingestion n'avance que si un exécutant passe (recette rc1 : trois dépôts restés en attente).
    $commande = sprintf('"%s" "%s" ingestion', PHP_BINARY, str_replace('\\', '/', $racine . '/tools/tache.php'));
    if ($tachePlanifiee && PHP_OS_FAMILY === 'Windows') {
        $nomTache = '\\GED\\' . $nomBase . '-ingestion';
        exec(sprintf('schtasks /create /tn %s /tr %s /sc minute /mo 2 /it /f 2>&1',
            escapeshellarg($nomTache), escapeshellarg($commande)), $sortie, $code);
        echo $code === 0
            ? "Tâche planifiée « $nomTache » posée : ingestion toutes les 2 minutes.\n"
            : "Tâche planifiée NON posée ($code) : " . implode(' ', $sortie) . "\n";
    } elseif ($tachePlanifiee) {
        echo "Ligne cron à poser (toutes les 2 minutes) : */2 * * * * $commande\n";
    } else {
        echo "Ingestion : posez un exécutant toutes les 2 minutes ($commande), ou relancez avec --tache-planifiee ;"
            . " sans planificateur (mutualisé), le relais web traite les dépôts au fil des visites.\n";
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'installation : ' . $e->getMessage() . "\n");
    exit(1);
}

/** Dump SQL complet d'une base, en PHP pur : aucun binaire externe, même sortie en mutualisé. */
function sauvegarder(PDO $serveur, string $base, array $tables, string $racine): string
{
    $dossier = $racine . '/var/sauvegardes';
    if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
        throw new RuntimeException("dump : impossible de créer $dossier");
    }
    $fichier = sprintf('%s/%s-%s.sql', $dossier, $base, date('Ymd-His'));
    $sql = "-- Dump $base avant remplacement, " . date('c') . "\nSET NAMES utf8mb4;\n";
    foreach ($tables as $table) {
        $creation = $serveur->query("SHOW CREATE TABLE `$base`.`$table`")->fetch(PDO::FETCH_NUM);
        $sql .= "\nDROP TABLE IF EXISTS `$table`;\n" . $creation[1] . ";\n";
        $lignes = $serveur->query("SELECT * FROM `$base`.`$table`");
        foreach ($lignes as $ligne) {
            $valeurs = array_map(static fn ($v) => $v === null ? 'NULL' : $serveur->quote((string) $v), array_values($ligne));
            $sql .= "INSERT INTO `$table` VALUES (" . implode(', ', $valeurs) . ");\n";
        }
    }
    file_put_contents($fichier, $sql);

    return str_replace('\\', '/', $fichier);
}
