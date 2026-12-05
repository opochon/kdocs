<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Ingestion\Imports;
use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du bilan d'import : après un glisser-déposer, on sait combien de pièces sont reçues,
 * classées, à vérifier ou en doublon ; chaque ligne mène à la pièce ou à l'original ; le bilan reste
 * consultable dans « Mes imports ». Aucun fichier ni décision n'est effacé.
 */
final class ImportsTest extends TestCase
{
    use SupportCorpus;

    private Imports $imports;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        \Ged\Migrations\M261205000100IngestionImports::installer($this->pdo);
        $this->imports = new Imports($this->config, $this->pdo);
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testLeBilanCompteRecusClassesAVerifierDoublonsEtErreurs(): void
    {
        $classe = $this->piece('Classée', 'valide');
        $aVerifier = $this->piece('À vérifier', 'a_controler');
        $original = $this->piece('Original du doublon', 'valide');

        $import = $this->imports->creer('testeur', 'Documents › 2026');
        $this->imports->resultat($import, ['nom' => 'classee.pdf', 'statut' => 'recu', 'document' => $classe, 'dossier' => '2026/Facture']);
        $this->imports->resultat($import, ['nom' => 'a-verifier.pdf', 'statut' => 'recu', 'document' => $aVerifier, 'dossier' => '2026/À classer']);
        $this->imports->resultat($import, [
            'nom' => 'doublon.pdf', 'statut' => 'doublon', 'empreinte' => str_repeat('a', 64),
            'document' => $original, 'dossier' => '2026/Facture',
        ]);
        $this->imports->resultat($import, ['nom' => 'illisible.heic', 'statut' => 'erreur', 'erreur' => 'format non lisible']);

        $bilan = $this->imports->bilan($import);

        self::assertSame(4, $bilan['recus']);
        self::assertSame(1, $bilan['classes']);
        self::assertSame(1, $bilan['a_verifier']);
        self::assertSame(1, $bilan['doublons']);
        self::assertSame(1, $bilan['erreurs']);
        self::assertCount(4, $bilan['lignes']);
        self::assertSame('doublon', $bilan['lignes'][2]['genre']);
        self::assertSame($original, $bilan['lignes'][2]['document']['id'], 'le doublon mène à l’original');
        self::assertSame('2026 › Facture', $bilan['lignes'][0]['dossier_lisible']);
    }

    public function testUnDoublonIgnoreDisparaitDuBilanSansEffacerSaTrace(): void
    {
        $original = $this->piece('Original', 'valide');
        $import = $this->imports->creer('testeur', 'Documents');
        $this->imports->resultat($import, ['nom' => 'doublon.pdf', 'statut' => 'doublon', 'document' => $original]);

        $this->imports->ignorer($import, 0);
        $bilan = $this->imports->bilan($import);

        self::assertSame(0, $bilan['doublons'], 'un doublon ignoré ne reste pas « à traiter »');
        self::assertSame(1, $bilan['ignores']);
        self::assertSame('ignore', $bilan['lignes'][0]['decision'], 'la décision reste tracée');
    }

    /**
     * ORACLE (maquette BilanImport) : une pièce « à vérifier » porte sa CAUSE sous son nom — l'écran ne
     * se contente pas du statut. La cause se lit dans la pièce : émetteur non reconnu, date absente,
     * type incertain ; une proposition complète reste « à confirmer ».
     */
    public function testUnePieceAVerifierNommeLaCause(): void
    {
        $sansEmetteur = (new DepotFichiers($this->config))->deposer(
            $this->pieceADeposer('sans-emetteur.pdf', "%PDF-1.4\n% sans émetteur\n%%EOF\n"),
            ['titre' => 'Sans émetteur', 'type' => 'Facture', 'date' => '2026-04-27', 'statut' => 'a_controler'],
        );
        $sansDate = (new DepotFichiers($this->config))->deposer(
            $this->pieceADeposer('sans-date.pdf', "%PDF-1.4\n% sans date\n%%EOF\n"),
            ['titre' => 'Sans date', 'type' => 'Relevé', 'emetteur' => 'Banque Fictive', 'statut' => 'a_controler'],
        );
        $complet = $this->piece('Complet', 'a_controler');

        $import = $this->imports->creer('testeur', 'Documents › 2026');
        $this->imports->resultat($import, ['nom' => 'sans-emetteur.pdf', 'statut' => 'recu', 'document' => $sansEmetteur]);
        $this->imports->resultat($import, ['nom' => 'sans-date.pdf', 'statut' => 'recu', 'document' => $sansDate]);
        $this->imports->resultat($import, ['nom' => 'complet.pdf', 'statut' => 'recu', 'document' => $complet]);

        $bilan = $this->imports->bilan($import);

        self::assertSame(3, $bilan['a_verifier']);
        self::assertSame('émetteur non reconnu', $bilan['lignes'][0]['detail']);
        self::assertSame('date absente sur la pièce', $bilan['lignes'][1]['detail']);
        self::assertSame('proposition à confirmer', $bilan['lignes'][2]['detail']);
    }

    public function testLesBilansRecentsSontConsultablesDansMesImports(): void
    {
        $import = $this->imports->creer('testeur', 'Documents › 2026');
        $this->imports->resultat($import, ['nom' => 'piece.pdf', 'statut' => 'erreur', 'erreur' => 'test']);

        $recents = $this->imports->lister(10);

        self::assertNotEmpty($recents);
        self::assertSame($import, $recents[0]['id']);
        self::assertSame('Documents › 2026', $recents[0]['contexte']);
        self::assertSame(1, $recents[0]['recus']);
    }

    public function testImporterQuandMemeCreeUnSecondDocumentEtGardeLOriginal(): void
    {
        $original = $this->piece('Original conservé', 'valide');
        $tenu = $this->pieceADeposer('doublon-garde.pdf', "%PDF-1.4\n% même contenu gardé\n%%EOF\n");
        $import = $this->imports->creer('testeur', 'Documents');
        $this->imports->resultat($import, [
            'nom' => 'doublon-garde.pdf', 'statut' => 'doublon', 'tenu' => $tenu,
            'document' => ['id' => $original, 'titre' => 'Original conservé'],
        ]);

        $second = $this->imports->importerQuandMeme($import, 0, 'testeur');

        self::assertNotNull($second);
        self::assertNotSame($original, $second, '« Importer quand même » crée un second document');
        $bilan = $this->imports->bilan($import);
        self::assertSame('importe', $bilan['lignes'][0]['decision']);
        self::assertSame($second, $bilan['lignes'][0]['document']['id']);
        self::assertSame(0, $bilan['doublons'], 'la ligne n’est plus un doublon en attente');
    }

    public function testImporterQuandMemeSansFichierGardeNommeLeGeste(): void
    {
        $original = $this->piece('Original', 'valide');
        $import = $this->imports->creer('testeur', 'Documents');
        $this->imports->resultat($import, [
            'nom' => 'doublon.pdf', 'statut' => 'doublon',
            'document' => ['id' => $original, 'titre' => 'Original'],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('n’est plus disponible');
        $this->imports->importerQuandMeme($import, 0, 'testeur');
    }

    private function piece(string $titre, string $statut): int
    {
        $source = $this->pieceADeposer('piece-' . bin2hex(random_bytes(3)) . '.pdf', "%PDF-1.4\n% pièce de bilan synthétique\n%%EOF\n");

        return (new DepotFichiers($this->config))->deposer($source, [
            'titre' => $titre, 'type' => 'Facture', 'emetteur' => 'Émetteur Fictif SA',
            'date' => '2026-04-27', 'statut' => $statut,
        ]);
    }
}
