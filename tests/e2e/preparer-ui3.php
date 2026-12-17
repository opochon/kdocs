<?php
declare(strict_types=1);

/**
 * Amorce du lot ui3 : fonds synthétique isolé dans var/oracles/ui3/documents.
 * Base gedv2_test uniquement, aucun nom réel. Sert les sept constats d'interface du 17.12.
 */

$racine = dirname(__DIR__, 2);
require $racine . '/vendor/autoload.php';
require $racine . '/tests/oracles/e2e/EtatBase.php';

use Ged\Base;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Recherche\IndexPleinTexte;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\Droits;
use Ged\Securite\RbacSchema;
use Ged\Socle\BaseYii;
use Ged\Socle\DepotFichiers;

putenv('DB_NAME=gedv2_test');
putenv('APP_ENV=test');

$verrou = fopen(sys_get_temp_dir() . '/gedv2_test.lock', 'c');
if ($verrou === false || !flock($verrou, LOCK_EX)) {
    fwrite(STDERR, "préparation ui3 : verrou gedv2_test indisponible\n");
    exit(1);
}

try {
    $config = new Config($racine);
    if ($config->get('DB_NAME', 'gedv2_test') !== 'gedv2_test') {
        throw new RuntimeException('préparation ui3 : seule gedv2_test est admise');
    }
    $fonds = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'var/oracles/ui3/documents')), '/');
    if (!str_ends_with($fonds, 'var/oracles/ui3/documents')) {
        throw new RuntimeException('préparation ui3 refusée hors de var/oracles/ui3/documents');
    }
    effacerDossier($fonds);
    mkdir($fonds, 0775, true);

    Base::assurerBase($config);
    $pdo = Base::pdo($config);
    foreach (['Socle', 'Securite', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows', 'Archivage', 'Ui', 'SourcesDistantes'] as $secteur) {
        ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
    }
    SchemaRecherche::assurerIndexPleinTexte($pdo);
    RbacSchema::installer(BaseYii::connexion($config));
    remettreEtatFondsE2e($pdo);

    $compte = 'ui3@gedv2.test';
    $mot = 'MotDePasse-UI3!';
    $pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE empreinte = VALUES(empreinte), role = VALUES(role)')
        ->execute([$compte, password_hash($mot, PASSWORD_DEFAULT), 'administrateur']);
    $idCompte = (int) $pdo->query('SELECT id FROM comptes WHERE identifiant = ' . $pdo->quote($compte))->fetchColumn();
    affecterRoleE2e(new Droits($config, $pdo), 'administrateur', $idCompte);

    $temp = sys_get_temp_dir() . '/gedv2-ui3-' . bin2hex(random_bytes(4));
    mkdir($temp, 0775, true);
    $depot = new DepotFichiers($config);

    $deposer = static function (string $nom, string $contenu, array $meta) use ($depot, $temp, $pdo): int {
        $fichier = $temp . '/' . $nom;
        file_put_contents($fichier, $contenu);
        $id = $depot->deposer($fichier, $meta + ['texte' => $contenu, 'source' => 'ecran']);
        // Le dossier fait foi : l'identifiant est dans le .meta.json comme après ingestion réelle.
        $depot->mettreAJour($id, ['id' => $id], 'preparation-ui3');
        return $id;
    };

    // Arbre à 3 niveaux : 2022 (7 documents) > Facture (5) > Waelti (3) / Garage Fictif (1) ; Émetteur à identifier (2).
    $n = 0;
    $poser = static function (string $dossier, int $nombre) use ($deposer, &$n): void {
        for ($k = 0; $k < $nombre; $k++) {
            $n++;
            $deposer('piece-' . $n . '.txt', 'Pièce synthétique ' . $n, [
                'titre' => 'Pièce arbre ' . $n, 'type' => 'Facture', 'emetteur' => 'Émetteur Fictif SA',
                'date' => '2022-03-1' . ($n % 9), 'statut' => 'valide', 'dossier' => $dossier,
            ]);
        }
    };
    $poser('2022/Facture/Waelti', 3);
    $poser('2022/Facture/Garage Fictif', 1);
    $poser('2022/Facture', 1);
    $poser('2022/Emetteur_a_identifier', 2);

    // Relevé tabulaire dont le texte contient le MOT « Pelle » parmi des colonnes de chiffres ; un courrier
    // qui ne contient que « appelle » ne doit pas sortir.
    $bruit = "01.10 1'234.50 02.10 560.00 03.10 88.15 04.10 12.00 05.10 9'000.00 06.10 45.20 ";
    $releve = $deposer('releve-pelle.txt', $bruit . 'Paiement Garage de la Pelle SA ' . $bruit . $bruit, [
        'titre' => 'Relevé de compte Client Fictif', 'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA',
        'date' => '2026-10-03', 'statut' => 'valide', 'dossier' => '2026/Releve',
    ]);
    $deposer('courrier-appelle.txt', 'Le conseiller vous appelle demain pour confirmer le rendez-vous.', [
        'titre' => 'Courrier de la banque', 'type' => 'Courrier', 'emetteur' => 'Banque Fictive SA',
        'date' => '2026-10-04', 'statut' => 'valide', 'dossier' => '2026/Courrier',
    ]);

    // L'index plein texte est construit hors requête, comme le planificateur.
    IndexPleinTexte::depuis($config, $pdo)->synchroniser(null);

    echo json_encode([
        'compte' => $compte,
        'mot' => $mot,
        'releve' => $releve,
    ], JSON_UNESCAPED_UNICODE), PHP_EOL;
} finally {
    flock($verrou, LOCK_UN);
    fclose($verrou);
}

function effacerDossier(string $dossier): void
{
    if (!is_dir($dossier)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $element) {
        $element->isDir() ? rmdir($element->getPathname()) : unlink($element->getPathname());
    }
    rmdir($dossier);
}
