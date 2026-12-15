<?php

declare(strict_types=1);

namespace Ged\Tests\Installation;

use PHPUnit\Framework\TestCase;

/**
 * Dossier de RÉCEPTION SMB : l'installateur doit pouvoir monter un partage « scan » sans le poser
 * comme INGESTION_DOSSIER (qui déplace les fichiers dans la zone de travail). En mode réception, la
 * source est déclarée dans .ged/depot-sources.json (reception=true) et les originaux restent dans le
 * partage ; la GED en copie une pièce stable pour l'ingestion.
 */
final class InstallateurUbuntuReceptionTest extends TestCase
{
    private function racine(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testLAideDocumenteLeDossierDeReceptionEtLeScriptResteValide(): void
    {
        $script = $this->racine() . '/tools/installer/installer-ubuntu.sh';
        $sortie = [];
        $code = 0;
        exec('bash ' . escapeshellarg($script) . ' --help 2>&1', $sortie, $code);
        $texte = implode("\n", $sortie);
        self::assertSame(0, $code, '--help doit répondre sans erreur');
        self::assertStringContainsString('--smb-reception', $texte, 'option --smb-reception absente de l’aide');
        self::assertStringContainsString('originaux restent', $texte, 'l’aide doit expliquer la conservation des originaux');

        $sortie = [];
        $code = 0;
        exec('bash -n ' . escapeshellarg($script) . ' 2>&1', $sortie, $code);
        self::assertSame(0, $code, 'syntaxe Bash invalide : ' . implode("\n", $sortie));
    }

    public function testLeModeReceptionNePosePasIngestionDossierEtDeclareLaSource(): void
    {
        $source = (string) file_get_contents($this->racine() . '/tools/installer/installer-ubuntu.sh');
        self::assertStringContainsString('--smb-reception) SMB_RECEPTION=1 ;;', $source);
        self::assertMatchesRegularExpression(
            '/if \[ "\$SMB_RECEPTION" -eq 1 \]; then\s*\n\s*#.*\n\s*retirer\[INGESTION_DOSSIER\]=1/s',
            $source,
            'en mode réception, INGESTION_DOSSIER doit être retiré au lieu d’être posé',
        );
        self::assertMatchesRegularExpression(
            '/if \[ -n "\$\{retirer\[\$cle\]\+x\}" \]; then\s*\n\s*continue/s',
            $source,
            'une clé retirée ne doit pas être recopiée dans instance.env',
        );
        self::assertStringContainsString('controler.php" reception', $source);
        self::assertStringContainsString('etat-reception "$SMB_POINT"', $source);
    }

    public function testLeControleurDeclareEtVerifieUnDossierDeReceptionSansDeplacerLesOriginaux(): void
    {
        $tmp = sys_get_temp_dir() . '/gedv2-reception-' . bin2hex(random_bytes(4));
        $fonds = $tmp . '/fonds';
        $scan = $tmp . '/scan';
        mkdir($fonds, 0775, true);
        mkdir($scan, 0775, true);
        $original = $scan . '/scan-synthetique.txt';
        file_put_contents($original, 'contenu fictif de réception');
        $env = $tmp . '/instance.env';
        file_put_contents($env, "APP_ENV=test\nDB_NAME=gedv2_test\nSTORAGE_ROOT=$fonds\nINGESTION_TRAVAIL=$tmp/travail\n");

        [$code, $sortie] = $this->lancerControleur($env, ['reception', $scan, 'Scan SMB test']);
        self::assertSame(0, $code, $sortie);
        $json = json_decode(trim($sortie), true);
        self::assertIsArray($json);
        self::assertTrue($json['ok'] ?? false);
        self::assertTrue($json['source']['reception'] ?? false);
        self::assertSame($scan, $json['source']['chemin'] ?? null);
        self::assertFileExists($original, 'la déclaration de réception ne touche jamais aux originaux');

        $registre = json_decode((string) file_get_contents($fonds . '/.ged/depot-sources.json'), true);
        self::assertIsArray($registre);
        self::assertTrue((bool) ($registre['sources'][0]['reception'] ?? false));
        self::assertSame($scan, $registre['sources'][0]['chemin'] ?? null);

        [$code, $sortie] = $this->lancerControleur($env, ['etat-reception', $scan]);
        self::assertSame(0, $code, $sortie);
        self::assertFileExists($original);

        [$code] = $this->lancerControleur($env, ['etat-reception', $tmp . '/absent']);
        self::assertSame(1, $code, 'un dossier non déclaré doit être refusé nommément');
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
        $sortie = (string) stream_get_contents($tuyaux[1]);
        stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);

        return [proc_close($processus), $sortie];
    }
}
