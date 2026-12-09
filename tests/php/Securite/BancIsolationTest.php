<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use PHPUnit\Framework\TestCase;

/** Oracle V2-13v Q2 : les bancs avec PDO ne peuvent viser que gedv2_test. */
final class BancIsolationTest extends TestCase
{
    public function testChaqueBancPdoImposeEtVerifieLaBaseDeTest(): void
    {
        $dossier = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'banc';
        // Bancs de LECTURE du fonds réel : ils mesurent l'instance (corpus + vérité hors dépôt) et ne
        // peuvent pas viser gedv2_test sans mesurer le vide. Contrepartie exigée plus bas : aucune
        // écriture SQL, aucune écriture de fichier dans le fonds.
        $lectureSeule = ['evaluer-kged.php'];
        $bancsPdo = array_values(array_diff(self::inventaireScriptsPdo($dossier), $lectureSeule));
        foreach ($lectureSeule as $nom) {
            self::assertFileExists($dossier . DIRECTORY_SEPARATOR . $nom);
            $source = (string) file_get_contents($dossier . DIRECTORY_SEPARATOR . $nom);
            self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|TRUNCATE|REPLACE)\s/i', $source,
                $nom . ' lit seulement : aucune écriture SQL');
            // La seule écriture permise est le rapport JSON demandé par `--json` (hors fonds).
        }
        foreach ($bancsPdo as $nom) {
            $source = (string) file_get_contents($dossier . DIRECTORY_SEPARATOR . $nom);

            self::assertMatchesRegularExpression("/(DB_NAME=gedv2_test|'DB_NAME'\\s*=>\\s*'gedv2_test')/", $source,
                $nom . ' impose gedv2_test');
            self::assertMatchesRegularExpression("/DB_NAME[^\\n]+!==?\\s*'gedv2_test'/", $source,
                $nom . ' refuse une autre base avant PDO');
        }
        // Inventaire exact et trié. Ni glob() ni l'ordre du système de fichiers ne décident :
        // scandir() + tri explicite donnent le même résultat sous Linux et sous Windows (ordre NTFS).
        self::assertSame(['charge.php', 'contrat.php', 'jouer-banc-paperless.php', 'mesurer-classement.php',
            'mesurer-corpus.php', 'mesurer-sim-corpus.php', 'rejouer-ingestion.php', 'sonde-securite.php'], $bancsPdo,
            'inventaire exact des scripts de banc qui ouvrent PDO (trouvés : ' . implode(', ', $bancsPdo) . ')');
    }

    /** @return list<string> scripts .php du dossier qui appellent Base::pdo(, triés, dossiers exclus */
    private static function inventaireScriptsPdo(string $dossier): array
    {
        $entrees = scandir($dossier);
        if ($entrees === false) {
            self::fail('dossier des bancs illisible : ' . $dossier);
        }
        $noms = [];
        foreach ($entrees as $nom) {
            if ($nom === '.' || $nom === '..' || !str_ends_with($nom, '.php')) {
                continue;
            }
            $chemin = $dossier . DIRECTORY_SEPARATOR . $nom;
            if (!is_file($chemin)) {
                continue;
            }
            if (!str_contains((string) file_get_contents($chemin), 'Base::pdo(')) {
                continue;
            }
            $noms[] = $nom;
        }
        sort($noms, SORT_STRING);

        return $noms;
    }

    public function testInventaireDesBancsEstTrieEtFiltre(): void
    {
        $dossier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gedv2-bancs-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dossier, 0700), 'dossier de fixture créé : ' . $dossier);
        $fichiers = [
            // Ordre de création inverse de l'ordre alphabétique : l'inventaire doit sortir trié.
            'z-sans-pdo.php' => "<?php\n// ne touche pas la base\n",
            'b-banc.php' => "<?php\n\$pdo = Base::pdo(\$config);\n",
            'a-banc.php' => "<?php\n\$pdo = Base::pdo(\$config);\n",
            'notes.txt' => 'pas un script',
        ];
        try {
            foreach ($fichiers as $nom => $contenu) {
                self::assertSame(strlen($contenu), file_put_contents($dossier . DIRECTORY_SEPARATOR . $nom, $contenu));
            }

            self::assertSame(['a-banc.php', 'b-banc.php'], self::inventaireScriptsPdo($dossier));
        } finally {
            foreach (array_keys($fichiers) as $nom) {
                @unlink($dossier . DIRECTORY_SEPARATOR . $nom);
            }
            @rmdir($dossier);
        }
    }

    public function testLeCompteReelDeLaSondeEstMarqueEtNettoye(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'tools'
            . DIRECTORY_SEPARATOR . 'banc' . DIRECTORY_SEPARATOR . 'sonde-securite.php');

        self::assertStringContainsString('sonde-utilisateur-', $source);
        self::assertMatchesRegularExpression('/DELETE FROM comptes WHERE id = \\?/', $source);
    }
}
