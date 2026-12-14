<?php

declare(strict_types=1);

namespace Ged\Tests\Apprentissage;

use Ged\Base;
use Ged\Classement\Schema as SchemaClassement;
use Ged\Config;
use Ged\Socle\Registre;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use Throwable;

/**
 * Socle des oracles de l'apprentissage du classement : base `gedv2_test` uniquement, fonds
 * documentaire éphémère (STORAGE_ROOT temporaire) et corpus SYNTHÉTIQUE (aucune donnée réelle).
 */
trait SupportApprentissage
{
    private Config $config;
    private PDO $pdo;
    private string $storageTest = '';
    private ?string $storageAvant = null;

    protected function setUpApprentissage(): void
    {
        $avant = getenv('STORAGE_ROOT');
        $this->storageAvant = $avant === false ? null : (string) $avant;
        $this->storageTest = sys_get_temp_dir() . '/gedv2-appr-' . bin2hex(random_bytes(4));
        mkdir($this->storageTest, 0775, true);
        putenv('STORAGE_ROOT=' . $this->storageTest);
        Registre::oublier();

        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'les tests ne touchent que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        $this->pdo->exec('DROP TABLE IF EXISTS documents, document_versions, document_deplacements');
        SchemaSocle::installer($this->pdo);
        $this->pdo->exec('DROP TABLE IF EXISTS classement_choix, classement_modele, classement_expertise');
        SchemaClassement::installer($this->pdo);
        Registre::oublier();
    }

    protected function tearDown(): void
    {
        $this->tearDownApprentissage();
    }

    protected function tearDownApprentissage(): void
    {
        foreach (['classement_modele', 'classement_choix', 'classement_expertise'] as $table) {
            try {
                $this->pdo->exec('DELETE FROM ' . $table);
            } catch (Throwable) {
                // table absente : rien à nettoyer
            }
        }
        $this->storageAvant === null ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        Registre::oublier();
        $this->supprimerDossier($this->storageTest);
    }

    /** Écrit une pièce synthétique (fichier + `.meta.json` à côté) dans le fonds temporaire. */
    protected function ecrirePiece(string $relatif, array $meta): void
    {
        $absolu = $this->storageTest . '/' . ltrim(str_replace('\\', '/', $relatif), '/');
        $dossier = dirname($absolu);
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        file_put_contents($absolu, "%PDF-1.4\n% pièce synthétique\n%%EOF\n");
        file_put_contents($absolu . '.meta.json', (string) json_encode(
            $meta,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * Corpus synthétique inspiré des dossiers bricolés d'une PME :
     * - Fournisseurs/Hornbach/{année} : factures Hornbach, avec une facture Bramac intruse et une
     *   facture Hornbach égarée dans « 01 » ;
     * - 09 : contrats Hornbach ;
     * - Fournisseurs/Delta/{année} : factures Delta uniquement.
     */
    protected function corpusWaelti(): void
    {
        $this->ecrirePiece('Fournisseurs/Hornbach/2024/facture-h1.pdf', [
            'titre' => 'Facture H1', 'type' => 'Facture', 'emetteur' => 'Hornbach', 'date' => '2024-03-12',
            'texte' => "Hornbach AG\nFACTURE N° H1\nDate : 12.03.2024\nTotal TTC CHF 120.00\n",
        ]);
        $this->ecrirePiece('Fournisseurs/Hornbach/2024/facture-h2.pdf', [
            'titre' => 'Facture H2', 'type' => 'Facture', 'emetteur' => 'Hornbach', 'date' => '2024-04-02',
            'texte' => "Hornbach AG\nFACTURE N° H2\nDate : 02.04.2024\nTotal TTC CHF 240.00\n",
        ]);
        $this->ecrirePiece('Fournisseurs/Hornbach/2025/facture-h3.pdf', [
            'titre' => 'Facture H3', 'type' => 'Facture', 'emetteur' => 'Hornbach', 'date' => '2025-01-15',
            'texte' => "Hornbach AG\nFACTURE N° H3\nDate : 15.01.2025\nTotal TTC CHF 360.00\n",
        ]);
        $this->ecrirePiece('Fournisseurs/Hornbach/2024/facture-bramac-intruse.pdf', [
            'titre' => 'Facture intruse', 'type' => 'Facture', 'emetteur' => 'Bramac', 'date' => '2024-07-01',
            'texte' => "Bramac SA\nFACTURE N° B9\nDate : 01.07.2024\nTotal TTC CHF 90.00\n",
        ]);
        $this->ecrirePiece('01/facture-egaree.pdf', [
            'titre' => 'Facture égarée', 'type' => 'Facture', 'emetteur' => 'Hornbach', 'date' => '2024-06-01',
            'texte' => "Hornbach AG\nFACTURE N° H8\nDate : 01.06.2024\nTotal TTC CHF 80.00\n",
        ]);
        $this->ecrirePiece('09/contrat-h1.pdf', [
            'titre' => 'Contrat H1', 'type' => 'Contrat', 'emetteur' => 'Hornbach', 'date' => '2024-06-01',
            'texte' => "Hornbach AG\nCONTRAT DE FOURNITURE\nDate : 01.06.2024\n",
        ]);
        $this->ecrirePiece('09/contrat-h2.pdf', [
            'titre' => 'Contrat H2', 'type' => 'Contrat', 'emetteur' => 'Hornbach', 'date' => '2025-02-01',
            'texte' => "Hornbach AG\nCONTRAT DE FOURNITURE\nDate : 01.02.2025\n",
        ]);
        $this->ecrirePiece('Fournisseurs/Delta/2024/facture-d1.pdf', [
            'titre' => 'Facture D1', 'type' => 'Facture', 'emetteur' => 'Delta', 'date' => '2024-02-01',
            'texte' => "Delta SA\nFACTURE N° D1\nDate : 01.02.2024\nTotal TTC CHF 55.00\n",
        ]);
        $this->ecrirePiece('Fournisseurs/Delta/2025/facture-d2.pdf', [
            'titre' => 'Facture D2', 'type' => 'Facture', 'emetteur' => 'Delta', 'date' => '2025-02-01',
            'texte' => "Delta SA\nFACTURE N° D2\nDate : 01.02.2025\nTotal TTC CHF 65.00\n",
        ]);
    }

    /** Groupe volontairement ambigu : un émetteur, une pièce dans « 01 » et une dans « 04 ». */
    protected function corpusAmbigu(): void
    {
        $this->ecrirePiece('01/ambigu-1.pdf', [
            'titre' => 'Pièce ambiguë 1', 'type' => 'Facture', 'emetteur' => 'Ambigu', 'date' => '2024-01-10',
            'texte' => "Ambigu SA\nFACTURE N° A1\nDate : 10.01.2024\n",
        ]);
        $this->ecrirePiece('04/ambigu-2.pdf', [
            'titre' => 'Pièce ambiguë 2', 'type' => 'Facture', 'emetteur' => 'Ambigu', 'date' => '2024-02-10',
            'texte' => "Ambigu SA\nFACTURE N° A2\nDate : 10.02.2024\n",
        ]);
    }

    private function supprimerDossier(string $chemin): void
    {
        if ($chemin === '' || !is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $fichier) {
            $fichier->isDir() ? @rmdir($fichier->getPathname()) : @unlink($fichier->getPathname());
        }
        @rmdir($chemin);
    }
}
