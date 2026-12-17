<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use Ged\Base;
use Ged\Config;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\TestCase;

/**
 * Lecture seule des partages SMB par l'installateur Ubuntu :
 * - les dossiers sources (`--source`) sont montés `ro` PAR DÉFAUT, `--source-ecriture` étant le
 *   choix explicite et journalisé qui demande `rw` ;
 * - le partage de réception est monté `ro` PAR DÉFAUT (sans option), `--reception-ecriture` étant
 *   le choix explicite et journalisé qui demande `rw` ;
 * - le mode réel est relu dans /proc/mounts et journalisé ; un écart avec le mode demandé échoue ;
 * - les déclarations GED reçoivent `--lecture-seule` par défaut, `--ecriture` sur choix explicite.
 *
 * Tests statiques, shell et contrôleur réel sur `gedv2_test` : aucun paquet installé, aucun réseau,
 * aucun conteneur.
 */
final class InstallateurUbuntuLectureSeuleTest extends TestCase
{
    /** @var list<int> */
    private array $sourcesCreees = [];

    private function racine(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testLAideDocumenteLesOptionsDeLectureSeuleEtLeScriptResteValide(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $sortie = [];
        $code = 0;
        exec('bash ' . escapeshellarg($script) . ' --help 2>&1', $sortie, $code);
        $texte = implode("\n", $sortie);
        self::assertSame(0, $code, '--help doit répondre sans erreur');
        self::assertStringContainsString('--source-ecriture', $texte, 'option --source-ecriture absente de l’aide');
        self::assertStringContainsString('--reception-ecriture', $texte, 'option --reception-ecriture absente de l’aide');
        self::assertStringContainsString('lecture seule `ro` par défaut', $texte, 'l’aide doit annoncer ro par défaut');
        self::assertStringContainsString('--reception-ecriture', $texte, 'l’aide doit annoncer l’écriture explicite de la réception');

        $sortie = [];
        $code = 0;
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $sortie, $code);
        self::assertSame(0, $code, 'syntaxe Bash invalide : ' . implode("\n", $sortie));
    }

    public function testLesSourcesSontMonteesRoParDefautEtRwSeulementSurOptionExplicite(): void
    {
        $source = (string) file_get_contents($this->racine() . '/tools/installer/installer-ubuntu.sh');

        self::assertStringContainsString('SOURCE_ECRITURE=0', $source);
        self::assertStringContainsString('--source-ecriture) SOURCE_ECRITURE=1 ;;', $source);
        self::assertMatchesRegularExpression(
            '/local mode_attendu="ro" options mode_reel\s*\n\s*if \[ "\$SOURCE_ECRITURE" -eq 1 \]; then\s*\n\s*mode_attendu="rw"/s',
            $source,
            'les sources documentaires doivent être montées ro par défaut, rw seulement avec --source-ecriture',
        );
        self::assertMatchesRegularExpression(
            '/if \[ "\$mode_attendu" = "ro" \]; then\s*\n\s*options="ro,\$options"/s',
            $source,
            'l’entrée fstab des sources doit porter ro quand le mode demandé est ro',
        );
        self::assertMatchesRegularExpression(
            '/if \[ "\$SOURCE_ECRITURE" -eq 0 \]; then\s*\n\s*args_source\+=\(--lecture-seule\)/s',
            $source,
            'la source montée ro doit être déclarée lecture_seule=1 dans la GED',
        );
        self::assertStringContainsString('exiger_mode_montage "$point" "$mode_attendu" "dossier source CIFS $nom"', $source);
        self::assertStringContainsString('--source-ecriture exige au moins un --source nom=//serveur/partage', $source);
    }

    public function testLaReceptionEstMonteeRoParDefautEtRwSeulementSurOptionExplicite(): void
    {
        $source = (string) file_get_contents($this->racine() . '/tools/installer/installer-ubuntu.sh');

        self::assertStringContainsString('RECEPTION_ECRITURE=0', $source);
        self::assertStringContainsString('--reception-ecriture) RECEPTION_ECRITURE=1 ;;', $source);
        self::assertMatchesRegularExpression(
            '/mode_attendu="rw"\s*\n\s*if \[ "\$SMB_RECEPTION" -eq 1 \] && \[ "\$RECEPTION_ECRITURE" -eq 0 \]; then\s*\n\s*mode_attendu="ro"/s',
            $source,
            'le partage de réception doit être monté ro par défaut, rw seulement avec --reception-ecriture',
        );
        self::assertMatchesRegularExpression(
            '/if \[ "\$RECEPTION_ECRITURE" -eq 0 \]; then\s*\n\s*args_reception\+=\(--lecture-seule\)/s',
            $source,
            'le dossier de réception monté ro doit être déclaré lecture_seule=1',
        );
        self::assertMatchesRegularExpression(
            '/else\s*\n\s*args_reception\+=\(--ecriture\)/s',
            $source,
            'le choix explicite --reception-ecriture doit déclarer lecture/écriture',
        );
        self::assertStringContainsString('exiger_mode_montage "$SMB_POINT" "$mode_attendu" "partage SMB $SMB_PARTAGE"', $source);
        self::assertStringContainsString('--reception-ecriture exige --smb-reception et --smb-partage', $source);
        self::assertStringContainsString('CHOIX EXPLICITE : --reception-ecriture', $source);
        self::assertStringContainsString('CHOIX EXPLICITE : --source-ecriture', $source);
    }

    public function testLeJournalEtLeControleRelisentLeModeReelDansProcMounts(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $source = (string) file_get_contents($script);

        self::assertStringContainsString('mode de montage réel lu dans /proc/mounts', $source);
        self::assertStringContainsString("awk -v p=\"\$point_proc\" '\$2 == p { print \$4; exit }'", $source);
        self::assertStringContainsString('fichier="${2:-/proc/mounts}"', $source,
            'le lecteur de /proc/mounts doit rester paramétrable pour être éprouvé');

        // Éprouve la vraie fonction extraite du script sur un /proc/mounts synthétique.
        $debut = strpos($source, 'mode_montage_reel() {');
        self::assertIsInt($debut, 'la fonction mode_montage_reel doit exister');
        $fin = strpos($source, "\n}", $debut);
        self::assertIsInt($fin, 'la fonction mode_montage_reel doit être fermée');
        $fonction = substr($source, $debut, $fin - $debut + 2);

        $bac = sys_get_temp_dir() . '/gedv2-install-ro-' . bin2hex(random_bytes(4));
        mkdir($bac, 0775, true);
        $mounts = $bac . '/mounts';
        file_put_contents($mounts, implode("\n", [
            '/dev/sda2 / ext4 rw,relatime 0 0',
            '//samba/entreprise /srv/kged/sources/entreprise cifs ro,relatime,vers=3.0 0 0',
            '//samba/scan /srv/kged/depot-surveille cifs rw,relatime,vers=3.0 0 0',
            '',
        ]));
        $epreuve = $bac . '/epreuve.sh';
        file_put_contents($epreuve, "#!/usr/bin/env bash\nset -Eeuo pipefail\n" . $fonction
            . "\nprintf 'ro=%s\\n' \"\$(mode_montage_reel /srv/kged/sources/entreprise '$mounts')\""
            . "\nprintf 'rw=%s\\n' \"\$(mode_montage_reel /srv/kged/depot-surveille '$mounts')\""
            . "\nprintf 'absent=%s\\n' \"\$(mode_montage_reel /srv/kged/absent '$mounts')\"\n");
        try {
            $sortie = [];
            $code = 0;
            exec('bash ' . escapeshellarg($epreuve) . ' 2>&1', $sortie, $code);
            self::assertSame(0, $code, implode("\n", $sortie));
            self::assertSame(['ro=ro', 'rw=rw', 'absent=absent'], $sortie);
        } finally {
            @unlink($mounts);
            @unlink($epreuve);
            @rmdir($bac);
        }
    }

    public function testLeControleurDeclareLaReceptionRoParDefautEtEcritureSurChoixExplicite(): void
    {
        $tmp = sys_get_temp_dir() . '/gedv2-reception-ro-' . bin2hex(random_bytes(4));
        $fonds = $tmp . '/fonds';
        $scan = $tmp . '/scan';
        mkdir($fonds, 0775, true);
        mkdir($scan, 0775, true);
        $env = $this->envInstance($tmp, $fonds);

        try {
            [$code, $sortie] = $this->lancerControleur($env, ['reception', $scan, 'Scan SMB ro']);
            self::assertSame(0, $code, $sortie);
            $json = json_decode(trim($sortie), true);
            self::assertIsArray($json);
            self::assertTrue((bool) ($json['source']['lecture_seule'] ?? false),
                'sans option, la réception est déclarée lecture_seule=1');

            [$code, $sortie] = $this->lancerControleur($env, ['reception', $scan, 'Scan SMB ro', '--ecriture']);
            self::assertSame(0, $code, $sortie);
            $json = json_decode(trim($sortie), true);
            self::assertIsArray($json);
            self::assertFalse((bool) ($json['source']['lecture_seule'] ?? true),
                '--ecriture est le choix explicite qui déclare lecture/écriture');
            $audit = $tmp . '/securite/audit.ndjson';
            self::assertFileExists($audit);
            self::assertStringContainsString('source_ecriture_explicite', (string) file_get_contents($audit));
        } finally {
            self::supprimer($tmp);
        }
    }

    public function testLeControleurDeclareLesSourcesCifsRoParDefautEtEcritureSurChoixExplicite(): void
    {
        $tmp = sys_get_temp_dir() . '/gedv2-source-cifs-ro-' . bin2hex(random_bytes(4));
        $fonds = $tmp . '/fonds';
        $dossier = $tmp . '/source';
        mkdir($fonds, 0775, true);
        mkdir($dossier, 0775, true);
        $env = $this->envInstance($tmp, $fonds);

        // Prépare la table des sources dans gedv2_test (le contrôleur est un vrai processus CLI).
        $config = new Config($this->racine());
        self::assertSame('gedv2_test', $config->get('DB_NAME'));
        Base::assurerBase($config);
        $pdo = Base::pdo($config);
        SchemaSocle::installer($pdo);
        SchemaSources::installer($pdo);
        $sources = new Sources($config, $pdo);
        $sources->assurerDefaut();

        $nomRo = 'InstallRoTest-' . bin2hex(random_bytes(4));
        $nomRw = 'InstallRwTest-' . bin2hex(random_bytes(4));
        foreach ([$nomRo, $nomRw] as $nom) {
            $stmt = $pdo->prepare('SELECT id FROM sources_dossiers WHERE nom = ?');
            $stmt->execute([$nom]);
            $id = $stmt->fetchColumn();
            if ($id !== false && $id !== null) {
                $this->sourcesCreees[] = (int) $id;
            }
        }

        try {
            [$code, $sortie] = $this->lancerControleur($env, ['source', $nomRo, $dossier]);
            self::assertSame(0, $code, $sortie);
            $json = json_decode(trim($sortie), true);
            self::assertIsArray($json);
            self::assertTrue((bool) ($json['source']['lecture_seule'] ?? false),
                'une source CIFS déclarée par le contrôleur est en lecture seule par défaut');
            $this->sourcesCreees[] = (int) ($json['source']['id'] ?? 0);

            [$code, $sortie] = $this->lancerControleur($env, ['source', $nomRw, $dossier, '--ecriture']);
            self::assertSame(0, $code, $sortie);
            $json = json_decode(trim($sortie), true);
            self::assertIsArray($json);
            self::assertFalse((bool) ($json['source']['lecture_seule'] ?? true),
                '--ecriture est le choix explicite qui permet la lecture/écriture');
            $this->sourcesCreees[] = (int) ($json['source']['id'] ?? 0);
            self::assertStringContainsString('source_ecriture_explicite',
                (string) file_get_contents($tmp . '/securite/audit.ndjson'));
        } finally {
            try {
                foreach (array_filter($this->sourcesCreees) as $id) {
                    $pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$id]);
                }
            } catch (\Throwable) {
                // Nettoyage best-effort.
            }
            self::supprimer($tmp);
        }
    }

    private function envInstance(string $tmp, string $fonds): string
    {
        $env = $tmp . '/instance.env';
        file_put_contents($env, implode("\n", [
            'APP_ENV=test',
            'DB_NAME=gedv2_test',
            'STORAGE_ROOT=' . $fonds,
            'INGESTION_TRAVAIL=' . $tmp . '/travail',
            'SECURITE_DOSSIER=' . $tmp . '/securite',
            'SECURITE_JOURNAL_ROTATION=0',
            '',
        ]));

        return $env;
    }

    /**
     * @param list<string> $arguments
     * @return array{0:int, 1:string}
     */
    private function lancerControleur(string $env, array $arguments): array
    {
        $commande = array_merge([PHP_BINARY, $this->racine() . '/tools/installer/controler.php'], $arguments);
        $processus = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux, $this->racine(), [
            'GED_ENV' => $env,
            'PATH' => getenv('PATH') ?: '',
        ]);
        self::assertIsResource($processus);
        self::assertIsResource($tuyaux[1]);
        self::assertIsResource($tuyaux[2]);
        $sortie = (string) stream_get_contents($tuyaux[1]);
        stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);

        return [proc_close($processus), $sortie];
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }
}
