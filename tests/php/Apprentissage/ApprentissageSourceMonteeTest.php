<?php

declare(strict_types=1);

namespace Ged\Tests\Apprentissage;

use Ged\Classement\ApprentissageRegles\DepotRegles;
use Ged\Classement\ApprentissageRegles\RegleApprise;
use Ged\Classement\ApprentissageRegles\Service;
use Ged\Classement\Correspondances;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use Ged\Workflows\Ecran as EcranWorkflows;
use Ged\Workflows\Schema as SchemaWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * Apprentissage depuis une source documentaire MONTÉE (partage PME en lecture seule) :
 * les pièces n'ont pas de `.meta.json` ; l'analyse lit l'index et le texte déjà extraits,
 * déduit la règle fournisseur → dossier/{année}, et la règle apparaît dans l'éditeur visuel.
 */
final class ApprentissageSourceMonteeTest extends TestCase
{
    use SupportApprentissage;

    private string $partage = '';
    private ?int $sourceId = null;

    protected function setUp(): void
    {
        $this->setUpApprentissage();
        SchemaSources::installer($this->pdo);
        SchemaRecherche::installer($this->pdo);
        SchemaWorkflows::installer($this->pdo);
        $this->partage = sys_get_temp_dir() . '/gedv2-appr-source-' . bin2hex(random_bytes(4));
        mkdir($this->partage . '/01 Fournisseurs/Hornbach/2024', 0775, true);
        mkdir($this->partage . '/01 Fournisseurs/Hornbach/2025', 0775, true);
        mkdir($this->partage . '/02 Clients/Alpina/2025', 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->sourceId !== null) {
            try {
                $this->pdo->prepare('DELETE t FROM recherche_textes t JOIN documents d ON d.id = t.document_id WHERE d.source_id = ?')
                    ->execute([$this->sourceId]);
                $this->pdo->prepare('DELETE FROM documents WHERE source_id = ?')->execute([$this->sourceId]);
                $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$this->sourceId]);
            } catch (\Throwable) {
                // nettoyage best-effort du bac de test
            }
            $this->sourceId = null;
        }
        $this->supprimerPartage($this->partage);
        $this->tearDownApprentissage();
    }

    public function testLApprentissageLitLesFacturesDUneSourceMonteeSansMetaJson(): void
    {
        $this->sourceId = (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => 'Partage PME test ' . bin2hex(random_bytes(3)),
            'chemin' => $this->partage,
            'lecture_seule' => true,
        ]);
        $this->semerPiece('01 Fournisseurs/Hornbach/2024/facture-2024-01.pdf', '2024-08-12', 'F-2024-0001');
        $this->semerPiece('01 Fournisseurs/Hornbach/2024/facture-2024-02.pdf', '2024-09-21', 'F-2024-0002');
        $this->semerPiece('01 Fournisseurs/Hornbach/2025/facture-2025-01.pdf', '2025-01-15', 'F-2025-0001');
        $this->semerPiece('02 Clients/Alpina/2025/note.pdf', '2025-02-01', 'N-2025-0001', true);

        $service = new Service($this->config, $this->pdo);
        $resultat = $service->analyser('', 'testeur', $this->sourceId);

        self::assertGreaterThanOrEqual(3, (int) $resultat['analyse']['pieces'],
            'les factures de la source montée sont lues depuis l’index et le texte, sans .meta.json');
        $regles = (new DepotRegles($this->config))->regles();
        $regle = null;
        foreach ($regles as $candidate) {
            if (str_contains(RegleApprise::condition($candidate, 'emetteur'), 'Hornbach')
                && RegleApprise::actionDossier($candidate) === '01 Fournisseurs/Hornbach/{année}') {
                $regle = $candidate;
                break;
            }
        }
        self::assertNotNull($regle, 'la règle Hornbach → 01 Fournisseurs/Hornbach/{année} est déduite');
        self::assertGreaterThanOrEqual(3, (int) $regle['confirmations']);
        self::assertNotSame('', RegleApprise::condition($regle, 'emetteur'));

        $valide = $service->valider((string) $regle['id'], 'testeur');
        self::assertSame('validee', $valide['regle']['etat']);
        $correspondances = (new Correspondances($this->config))->regles();
        $trouvee = array_filter($correspondances, static fn (array $c): bool =>
            ($c['champ'] ?? '') === 'dossier' && ($c['valeur'] ?? '') === '01 Fournisseurs/Hornbach/{année}');
        self::assertNotEmpty($trouvee, 'la règle validée devient une correspondance réelle');

        $editeur = (new EcranWorkflows($this->config, $this->pdo))->editeur(0, []);
        self::assertArrayHasKey('regles_apprises', $editeur);
        self::assertNotEmpty($editeur['regles_apprises'], 'les règles apprises sont exposées dans l’éditeur visuel');
        $ids = array_column($editeur['regles_apprises'], 'id');
        self::assertContains((string) $regle['id'], $ids);
    }

    private function semerPiece(string $relatif, string $date, string $numero, bool $client = false): void
    {
        $absolu = $this->partage . '/' . $relatif;
        file_put_contents($absolu, "%PDF-1.4\n% facture synthétique\n%%EOF\n");
        $contenu = $client
            ? "Alpina SA\nRue du Test 1, 1700 Fribourg\nFACTURE N° $numero\nDate : 01.02.2025\nTotal TTC : CHF 90.00\n"
            : "Hornbach AG\nHornbachstrasse 12, 4600 Olten\nFACTURE N° $numero\nDate : $date\nTotal TTC : CHF 120.00\n";
        $this->pdo->prepare('INSERT INTO documents (source_id, chemin_relatif, nom, titre, type, statut, empreinte, taille, mime, meta, cree_le, maj_le)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())')->execute([
            $this->sourceId, $relatif, basename($relatif), pathinfo($relatif, PATHINFO_FILENAME), null,
            'a_controler', hash('sha256', $relatif), strlen($contenu), 'application/pdf',
            json_encode(['titre' => pathinfo($relatif, PATHINFO_FILENAME)]),
        ]);
        $documentId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO recherche_textes (cle, chemin, document_id, titre, type, emetteur, date_document, montant, contenu, signature)'
            . ' VALUES (?, ?, ?, ?, NULL, NULL, NULL, NULL, ?, ?)')->execute([
            hash('sha256', $relatif), $relatif, $documentId, pathinfo($relatif, PATHINFO_FILENAME),
            $contenu, hash('sha256', $contenu),
        ]);
    }

    private function supprimerPartage(string $chemin): void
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
