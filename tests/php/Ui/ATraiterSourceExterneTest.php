<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Sources\Schema as SchemaSources;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\ATraiter;
use PHPUnit\Framework\TestCase;

/**
 * Ouvrir /a-traiter sur une installation qui déclare une source de serveur de fichiers (source_id > 1)
 * ne doit pas marquer ses pièces absentes : leur chemin relatif se résout dans la racine de LEUR source,
 * jamais sous STORAGE_ROOT. Un montage perdu n'est pas une preuve de disparition et ne date rien.
 *
 * Base gedv2_test uniquement, répertoires éphémères, données synthétiques.
 */
final class ATraiterSourceExterneTest extends TestCase
{
    use SupportArchivage;

    /** @var list<int> */
    private array $sourcesPosees = [];

    /** @var list<int> */
    private array $docsPoses = [];

    protected function setUp(): void
    {
        $this->setUpArchivage();
        SchemaSources::installer($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
        foreach ($this->docsPoses as $id) {
            $this->pdo->exec('DELETE FROM document_versions WHERE document_id = ' . $id);
            $this->pdo->exec('DELETE FROM documents WHERE id = ' . $id);
        }
        foreach ($this->sourcesPosees as $id) {
            $this->pdo->exec('DELETE FROM sources_dossiers WHERE id = ' . $id);
        }
        $this->docsPoses = [];
        $this->sourcesPosees = [];
    }

    public function testUnePieceDuneSourceExterneResteVivanteEtUnMontagePerduNeDateRien(): void
    {
        $nom = 'Source externe ' . bin2hex(random_bytes(3));
        $externe = $this->bac . '/entreprise';
        $relatif = '2026/Facture/Acme/facture-externe.pdf';
        mkdir(dirname($externe . '/' . $relatif), 0775, true);
        file_put_contents($externe . '/' . $relatif, "%PDF-1.4\ncontenu synthétique\n");

        $this->pdo->prepare('INSERT INTO sources_dossiers (nom, chemin, lecture_seule, groupes, est_defaut, ordre)'
            . ' VALUES (?, ?, 0, NULL, 0, 100)')->execute([$nom, $externe]);
        $sourceId = (int) $this->pdo->lastInsertId();
        $this->sourcesPosees[] = $sourceId;

        $this->pdo->prepare('INSERT INTO documents (source_id, chemin_relatif, nom, titre, type, emetteur,'
            . ' date_document, montant, devise, statut, empreinte, taille, mime, meta)'
            . " VALUES (?, ?, 'facture-externe.pdf', 'Facture externe', 'Facture', 'Acme SA',"
            . " '2026-05-01', 120.00, 'CHF', 'a_controler', ?, ?, 'application/pdf', '{}')")
            ->execute([$sourceId, $relatif, hash_file('sha256', $externe . '/' . $relatif),
                (int) filesize($externe . '/' . $relatif)]);
        $docId = (int) $this->pdo->lastInsertId();
        $this->docsPoses[] = $docId;

        $bilan = (new ATraiter($this->config, $this->pdo))->etat();
        self::assertContains($docId, $bilan['fichiers'], 'la pièce de la source externe est vivante et visible');
        self::assertNull($this->absentDepuis($docId), 'ouvrir /a-traiter ne date pas absente une pièce présente');

        // Montage perdu : la source existe toujours en base mais son dossier n'est plus là.
        rename($externe, $externe . '.indisponible');
        $bilanHorsLigne = (new ATraiter($this->config, $this->pdo))->etat();
        self::assertNotContains($docId, $bilanHorsLigne['fichiers'], 'source hors ligne : pièce non affichée');
        self::assertNull($this->absentDepuis($docId),
            'un montage perdu n’est pas une preuve de disparition : absent_depuis reste vide');
    }

    private function absentDepuis(int $documentId): ?string
    {
        $valeur = $this->pdo->query('SELECT absent_depuis FROM documents WHERE id = ' . $documentId)->fetchColumn();

        return $valeur === null || $valeur === false || $valeur === '' ? null : (string) $valeur;
    }
}
