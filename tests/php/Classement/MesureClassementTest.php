<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use PHPUnit\Framework\TestCase;

/**
 * Oracle de l'outil de recette `tools/mesure-classement.php` : sur un fonds synthétique déjà rangé,
 * il rend le taux d'auto-classement, les validés sans émetteur/date, les dossiers issus d'une phrase
 * et les documents par fichier d'origine. Aucune donnée réelle.
 */
final class MesureClassementTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-mesure-' . bin2hex(random_bytes(4));
        mkdir($this->dossier, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->supprimer($this->dossier);
    }

    public function testUnFondsPropreRendZeroViolationEtLesDocumentsParOrigine(): void
    {
        $this->meta('2026/Facture/Papeterie_Fictive_SA/facture.pdf', [
            'titre' => 'Facture F-1', 'type' => 'Facture', 'emetteur' => 'Papeterie Fictive SA',
            'date' => '2026-01-05', 'statut' => 'valide', 'classement' => ['source' => 'ia'],
            'origine' => ['lot' => 42],
        ]);
        $this->meta('2026/Relevé/Banque_Fictive_SA/releve.pdf', [
            'titre' => 'Relevé', 'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA',
            'date' => '2025-01-17', 'statut' => 'valide', 'classement' => ['source' => 'humain'],
        ]);

        [$code, $sortie] = $this->mesurer();
        $mesure = json_decode($sortie, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $code, $sortie);
        self::assertSame('meta', $mesure['mode']);
        self::assertSame(2, $mesure['documents']);
        self::assertSame(0, $mesure['valides_sans_emetteur']);
        self::assertSame(0, $mesure['valides_sans_date']);
        self::assertSame(0, $mesure['dossiers_depuis_phrase']);
        self::assertSame(0.5, $mesure['taux_auto_classement'], 'seul le tri automatique compte');
        self::assertSame(['42' => 1, 'releve' => 1], $mesure['documents_par_fichier_origine']);
    }

    public function testUnDossierIssuDUnePhraseEstCompteEtRendLaMesureRouge(): void
    {
        $this->meta('2026/Decision/Contactez_notre_service_client_via_le_formulaire/doc.pdf', [
            'titre' => 'Pièce', 'type' => 'Décision', 'emetteur' => 'Contactez notre service client via le formulaire',
            'date' => '2026-01-05', 'statut' => 'valide', 'classement' => ['source' => 'regle'],
        ]);

        [$code, $sortie] = $this->mesurer();
        $mesure = json_decode($sortie, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $code, 'une phrase en dossier rend la mesure rouge');
        self::assertSame(1, $mesure['dossiers_depuis_phrase']);
    }

    /** @param array<string, mixed> $meta */
    private function meta(string $relatif, array $meta): void
    {
        $fichier = $this->dossier . '/' . $relatif . '.meta.json';
        if (!is_dir(dirname($fichier))) {
            mkdir(dirname($fichier), 0775, true);
        }
        file_put_contents($fichier, json_encode($meta, JSON_THROW_ON_ERROR));
    }

    /** @return array{0:int, 1:string} */
    private function mesurer(): array
    {
        $processus = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/tools/mesure-classement.php', $this->dossier, '--json'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux);
        self::assertIsResource($processus);
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreur = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);

        return [proc_close($processus), $sortie !== '' ? $sortie : $erreur];
    }

    private function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterateur as $fichier) {
            $fichier->isDir() ? rmdir($fichier->getPathname()) : unlink($fichier->getPathname());
        }
        rmdir($dossier);
    }
}
