<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Regles;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Emetteurs;
use Ged\Ui\ATraiter;
use PHPUnit\Framework\TestCase;

/**
 * Un émetteur = UN canon, utilisé pour le classement, l'affichage et le nom de dossier.
 * Forme sociale (SA/AG/GmbH/Ltd), accents, casse et ponctuation ne créent jamais de variante ni
 * de second dossier ; la virgule d'« Anthropic Ireland, Limited » reste lisible.
 */
final class CanonEmetteurTest extends TestCase
{
    use SupportClassement;

    /** @var list<int> */
    private array $documentsCrees = [];

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    protected function tearDown(): void
    {
        foreach ($this->documentsCrees as $documentId) {
            foreach (['document_versions', 'document_deplacements'] as $table) {
                try {
                    $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE document_id = ?')->execute([$documentId]);
                } catch (\Throwable) {
                    // Table absente selon le schéma installé par le test : rien à nettoyer.
                }
            }
            try {
                $this->pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$documentId]);
            } catch (\Throwable) {
                // Nettoyage best-effort du bac de test.
            }
        }
        $this->tearDownClassement();
    }

    /** @param array<string, mixed> $meta */
    private function deposer(DepotFichiers $depot, string $source, array $meta): int
    {
        $id = $depot->deposer($source, $meta);
        $this->documentsCrees[] = $id;

        return $id;
    }

    public function testLaFormeDAffichageEstStableQuelleQueSoitLaCasseOuLaPonctuation(): void
    {
        self::assertSame('Fiducial Winbiz SA', Regles::nomEmetteurCanonique('FIDUCIAL WINBIZ SA'));
        self::assertSame('Starlink Internet Services Limited',
            Regles::nomEmetteurCanonique('STARLINK INTERNET SERVICES LIMITED'));
        self::assertSame('Anthropic Ireland, Limited',
            Regles::nomEmetteurCanonique('Anthropic Ireland, Limited'));
        self::assertSame('Anthropic Ireland, Limited',
            Regles::nomEmetteurCanonique('ANTHROPIC IRELAND, LIMITED'));
        self::assertSame('Brico Dépôt SA', Regles::nomEmetteurCanonique('Brico Dépôt S.A.'));
        self::assertSame('synaforce Schweiz AG', Regles::nomEmetteurCanonique('synaforce Schweiz AG'),
            'une casse déjà naturelle reste intacte');
    }

    public function testLeNomDeDossierDeriveNeChangePasAvecLaCasse(): void
    {
        $suffixe = bin2hex(random_bytes(4));
        $depot = new DepotFichiers($this->config);
        $source = sys_get_temp_dir() . '/gedv2-canon-' . $suffixe . '.pdf';
        file_put_contents($source, '%PDF-1.4 facture synthétique');
        $id = $this->deposer($depot, $source, [
            'titre' => 'Facture canon ' . $suffixe, 'type' => 'Facture', 'emetteur' => 'FIDUCIAL WINBIZ SA',
            'date' => '2026-12-01', 'statut' => 'a_controler',
            'classement' => ['source' => 'ia', 'confiance' => 0.9, 'preuve' => 'lecture OCR'],
        ]);
        $fiche = $depot->fiche($id);
        self::assertNotNull($fiche);
        self::assertStringStartsWith('2026/Facture/Fiducial Winbiz SA/', (string) $fiche['chemin_relatif'],
            'le dossier dérivé utilise le canon lisible, pas la casse OCR');
    }

    public function testLeRegistreNeCreeQuUnCanonMalgreFormeSocialeAccentsEtPonctuation(): void
    {
        $emetteurs = new Emetteurs($this->config);
        $emetteurs->memoriser('Reichle & De-Massari AG');
        $emetteurs->assurer('Reichle & De-Massari SA', 'Reichle & De-Massari SA');
        $emetteurs->memoriser('Anthropic Ireland, Limited');
        $emetteurs->assurer('Anthropic Ireland Limited', 'Anthropic Ireland Limited');
        $emetteurs->assurer('Brico Depot SA', 'Brico Depot SA');
        $emetteurs->assurer('Brico Dépôt SA', 'Brico Dépôt SA', 'humain');

        $tous = $emetteurs->lister(false);
        self::assertCount(3, $tous, 'AG/SA, virgule et accents ne créent pas de doublons');
        self::assertSame('Reichle & De-Massari AG', $emetteurs->resoudre('Reichle & De-Massari SA'));
        self::assertSame('Reichle & De-Massari AG', $emetteurs->resoudre('reichle & de massari'));
        self::assertSame('Anthropic Ireland, Limited', $emetteurs->resoudre('Anthropic Ireland Limited'));
        self::assertSame('Brico Dépôt SA', $emetteurs->resoudre('Brico Depot SA'));
        self::assertSame('Brico Dépôt SA', $emetteurs->resoudre('BRICO DEPOT SAS'));
    }

    public function testLaValidationSansCorrectionRetientLeCanonEtNeCreeAucuneRegle(): void
    {
        $suffixe = bin2hex(random_bytes(4));
        $depot = new DepotFichiers($this->config);
        $source = sys_get_temp_dir() . '/gedv2-canon-val-' . $suffixe . '.pdf';
        file_put_contents($source, '%PDF-1.4 facture synthétique');
        $titre = 'Facture PS-WINBIZ-' . $suffixe;
        $id = $this->deposer($depot, $source, [
            'titre' => $titre, 'type' => 'Facture', 'emetteur' => 'FIDUCIAL WINBIZ SA',
            'date' => '2026-12-01', 'statut' => 'a_controler',
            'classement' => ['source' => 'regle', 'confiance' => 0.5, 'preuve' => 'lecture texte'],
        ]);
        $avant = $depot->fiche($id);
        self::assertNotNull($avant);

        (new ATraiter($this->config, $this->pdo, $depot))->valider($id, [
            'titre' => $titre, 'type' => 'Facture', 'emetteur' => 'FIDUCIAL WINBIZ SA',
            'date' => '2026-12-01', 'dossier' => '2026/Facture/Fiducial Winbiz SA',
        ], 'test-canon');

        $apres = $depot->fiche($id);
        self::assertNotNull($apres);
        $meta = is_string($apres['meta'] ?? null) ? (json_decode((string) $apres['meta'], true) ?: []) : (array) ($apres['meta'] ?? []);
        self::assertSame('Fiducial Winbiz SA', $meta['emetteur'] ?? null);
        self::assertStringStartsWith('2026/Facture/Fiducial Winbiz SA/', (string) $apres['chemin_relatif']);
        self::assertSame('Fiducial Winbiz SA', (new Emetteurs($this->config))->resoudre('FIDUCIAL WINBIZ SA'));
        self::assertSame([], (new \Ged\Classement\Correspondances($this->config))->regles(),
            'une validation sans correction ne fabrique aucune règle');
    }

    public function testUneCorrectionHumaineMetAJourLeCanonEtLeDossierDeLaPiece(): void
    {
        $suffixe = bin2hex(random_bytes(4));
        $emetteurs = new Emetteurs($this->config);
        $emetteurs->memoriser('Brico Depot SA');
        $depot = new DepotFichiers($this->config);
        $source = sys_get_temp_dir() . '/gedv2-canon-corr-' . $suffixe . '.pdf';
        file_put_contents($source, '%PDF-1.4 facture synthétique');
        $titre = 'Facture PS-BRICO-' . $suffixe;
        $id = $this->deposer($depot, $source, [
            'titre' => $titre, 'type' => 'Facture', 'emetteur' => 'Brico Depot SA',
            'date' => '2026-01-25', 'statut' => 'a_controler',
            'classement' => ['source' => 'regle', 'confiance' => 0.5, 'preuve' => 'lecture texte'],
        ]);

        (new ATraiter($this->config, $this->pdo, $depot))->valider($id, [
            'titre' => $titre, 'type' => 'Facture', 'emetteur' => 'Brico Dépôt SA',
            'date' => '2026-01-25', 'dossier' => '01 Fournisseurs/Brico Dépôt',
        ], 'test-canon');

        $apres = $depot->fiche($id);
        self::assertNotNull($apres);
        self::assertStringStartsWith('01 Fournisseurs/Brico Dépôt/', (string) $apres['chemin_relatif']);
        self::assertSame('Brico Dépôt SA', $apres['emetteur']);
        self::assertSame('Brico Dépôt SA', $emetteurs->resoudre('Brico Depot SA'));
        self::assertCount(1, array_filter($emetteurs->lister(false), static fn (array $e): bool =>
            $e['nom'] === 'Brico Dépôt SA'), 'la correction remplace le canon existant au lieu d’en créer un second');
    }
}
