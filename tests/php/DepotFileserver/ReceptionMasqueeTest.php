<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\DepotSepare;
use Ged\DepotFileserver\HorlogeFigee;
use Ged\DepotFileserver\Manifeste;
use Ged\DepotFileserver\Sources;
use Ged\DepotFileserver\Veille;
use Ged\Explorateur\Arbre;
use Ged\Explorateur\Liste;
use Ged\Ingestion\Decoupeur;
use Ged\Ingestion\Fabrique;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema as SchemaIngestion;
use Ged\Ingestion\SourceReception;
use Ged\Ingestion\Travaux;
use Ged\Recherche\IndexPleinTexte;
use Ged\Recherche\Requete;
use Ged\Recherche\Service as ServiceRecherche;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Indexeur;
use Ged\Tests\Explorateur\SupportExplorateur;
use PHPUnit\Framework\TestCase;

/**
 * Dossier de réception : masqué PARTOUT dans la bibliothèque (liste, arbre, recherche, index,
 * compteurs) mais toujours relevé par le dépôt surveillé ; les pièces arrivent dans « À traiter »
 * sans que l'original ne soit déplacé ni supprimé. Plusieurs dossiers de réception sont possibles.
 */
final class ReceptionMasqueeTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
    }

    protected function tearDown(): void
    {
        Arbre::viderCache($this->config());
        $this->tearDownExplorateur();
    }

    private function declarerReception(string $relatif, string $id = 'scans'): void
    {
        (new Sources($this->config()))->enregistrer([
            'id' => $id,
            'nom' => 'Réception ' . $id,
            'chemin' => $relatif,
            'reception' => true,
            'actif' => true,
        ]);
    }

    public function testLeDossierDeReceptionEstMasquePartoutDansLaBibliotheque(): void
    {
        $p = $this->prefixe();
        $scan = $this->deposer('Scan secret', $p . '/Scans', [
            'type' => 'Facture', 'statut' => 'valide', 'texte' => 'scan secret introuvable',
        ]);
        $visible = $this->deposer('Pièce visible', $p . '/Visible', [
            'type' => 'Contrat', 'statut' => 'valide', 'texte' => 'piece visible publique',
        ]);
        $this->declarerReception($p . '/Scans');

        // 1. Liste Documents : le dossier de réception et son document ont disparu, le reste demeure.
        $liste = (new Liste($this->config(), null, true))->donnees(['dossier' => $p]);
        self::assertSame(1, $liste['total']);
        self::assertSame([$visible], array_column($liste['documents'], 'id'));
        self::assertNotContains($scan, array_column($liste['documents'], 'id'));

        $listeReception = (new Liste($this->config(), null, true))->donnees(['dossier' => $p . '/Scans']);
        self::assertSame(0, $listeReception['total'], 'même en demandant le dossier par son chemin, il reste masqué');

        // 2. Arbre : le nœud Scans n'apparaît jamais.
        $arbre = (new Arbre($this->config(), null, true))->enfants($p);
        self::assertNotContains('Scans', array_column($arbre['enfants'], 'nom'));
        self::assertContains('Visible', array_column($arbre['enfants'], 'nom'));
        $complet = (new Arbre($this->config(), null, true))->complet();
        self::assertStringNotContainsString($p . '/Scans', json_encode($complet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');

        // 3. Recherche : l'index plein texte ne parcourt jamais le dossier de réception (même un
        //    fichier déposé après la désignation n'entre pas dans l'index), et la recherche ne
        //    renvoie ni le document déjà indexé avant la désignation ni son titre.
        file_put_contents($this->fonds() . '/' . $p . '/Scans/nouveau-scan.txt', 'nouveau scan jamais indexé');
        $index = IndexPleinTexte::depuis($this->config(), $this->pdo());
        foreach ($index->aRelire() as $documentFonds) {
            self::assertStringStartsNotWith($p . '/Scans/', $documentFonds->chemin,
                'le dossier de réception n’est jamais relu par l’indexation plein texte');
        }
        $index->synchroniser(null);
        $textes = $this->pdo()->prepare('SELECT COUNT(*) FROM recherche_textes WHERE chemin = ?');
        $textes->execute([$p . '/Scans/nouveau-scan.txt']);
        self::assertSame(0, (int) $textes->fetchColumn(), 'le dossier de réception n’est pas parcouru par l’indexation');

        $moteur = new ServiceRecherche($this->pdo(), null, true, $this->config());
        $resultat = $moteur->rechercher(Requete::depuisParametres(['q' => 'secret']));
        self::assertSame(0, $resultat->total, 'aucun résultat ne vient du dossier de réception');
        $tous = $moteur->rechercher(new Requete(''));
        self::assertSame(1, $tous->total);
        self::assertSame('Pièce visible', $tous->trouvailles[0]->titre);

        // 4. Aperçu, fichier et vignette : la source d'aperçu refuse l'identifiant masqué (404 nommé
        //    en amont), alors que la pièce visible reste servie.
        $apercu = \Ged\Apercu\Source::depuis($this->config());
        self::assertNull($apercu->parId($scan), 'aucune vignette ni aperçu pour le dossier de réception');
        self::assertNotNull($apercu->parId($visible), 'la pièce hors réception reste consultable');

        // 5. Le dossier reste déclaré comme dossier de réception (admin), et rien n'est supprimé.
        self::assertFileExists($this->fonds() . '/' . $p . '/Scans/' . basename((string) $this->pdo()
            ->query('SELECT chemin_relatif FROM documents WHERE id = ' . $scan)->fetchColumn()));
        $sources = (new Sources($this->config()))->lister();
        self::assertTrue((bool) ($sources[0]['reception'] ?? false));
    }

    public function testLIndexeurIgnoreLeDossierDeReceptionAlorsQueLaVeilleLeSurveilleToujours(): void
    {
        $p = $this->prefixe();
        $this->declarerReception($p . '/Scans');
        $scan = $this->fonds() . '/' . $p . '/Scans/nouveau-scan.txt';
        $visible = $this->fonds() . '/' . $p . '/Visible/nouveau-visible.txt';
        @mkdir(dirname($scan), 0775, true);
        @mkdir(dirname($visible), 0775, true);
        file_put_contents($scan, 'scan brut jamais indexé');
        file_put_contents($visible, 'pièce visible à indexer');

        // La veille du dépôt surveillé continue de voir tout le fonds, dossier de réception compris.
        $veille = new Veille($this->fonds(), new DepotSepare($this->bac . '/garantie'), new HorlogeFigee('2026-12-15T10:00:00+01:00'));
        $stats = $veille->passer();
        self::assertSame(2, $stats['nouveaux'], 'les deux fichiers sont surveillés par la veille');
        $manifeste = (new Manifeste($this->fonds()))->lire()['fichiers'];
        self::assertArrayHasKey($p . '/Scans/nouveau-scan.txt', $manifeste);
        self::assertFileExists($scan, 'la veille ne déplace ni ne supprime le fichier reçu');

        // L'indexation des Documents, elle, saute intégralement le dossier de réception.
        $indexeur = new Indexeur($this->config());
        $indexeur->passer();
        $indexeur->passer();
        $ligne = $this->pdo()->prepare('SELECT COUNT(*) FROM documents WHERE chemin_relatif = ?');
        $ligne->execute([$p . '/Scans/nouveau-scan.txt']);
        self::assertSame(0, (int) $ligne->fetchColumn(), 'le dossier de réception n’est jamais parcouru par l’indexeur');
        $ligne->execute([$p . '/Visible/nouveau-visible.txt']);
        self::assertSame(1, (int) $ligne->fetchColumn(), 'le reste du fonds continue d’être indexé');
    }

    public function testPlusieursDossiersDeReceptionSontMasquesEtReleves(): void
    {
        $p = $this->prefixe();
        $this->deposer('Scan A', $p . '/Scans-A', ['statut' => 'valide']);
        $this->deposer('Scan B', $p . '/Scans-B', ['statut' => 'valide']);
        $this->deposer('Visible C', $p . '/Visible-C', ['statut' => 'valide']);
        $this->declarerReception($p . '/Scans-A', 'scans-a');
        $this->declarerReception($p . '/Scans-B', 'scans-b');

        $liste = (new Liste($this->config(), null, true))->donnees(['dossier' => $p]);
        self::assertSame(1, $liste['total']);
        $arbre = (new Arbre($this->config(), null, true))->enfants($p);
        $noms = array_column($arbre['enfants'], 'nom');
        self::assertNotContains('Scans-A', $noms);
        self::assertNotContains('Scans-B', $noms);
        self::assertContains('Visible-C', $noms);

        $sources = (new Sources($this->config()))->lister();
        self::assertCount(2, array_filter($sources, static fn (array $s): bool => (bool) ($s['reception'] ?? false)));
    }

    public function testLaSourceReceptionCopieSansDeplacerEtLePiloteRangeDansATraiter(): void
    {
        $p = $this->prefixe();
        $scanDossier = $this->fonds() . '/' . $p . '/Scans';
        @mkdir($scanDossier, 0775, true);
        $original = $scanDossier . '/scan-' . $this->prefixe() . '.txt';
        file_put_contents($original, 'contenu brut du scanner ' . $this->prefixe());
        $this->declarerReception($p . '/Scans');

        // Fabrique branche bien la source de réception sur le dossier déclaré.
        $sources = Fabrique::sources($this->config(), $this->pdo());
        self::assertNotEmpty(array_filter($sources, static fn ($s): bool => $s instanceof SourceReception));

        SchemaIngestion::installer($this->pdo());
        $zone = $this->bac . '/travail';
        $source = new SourceReception($scanDossier, $zone . '/recus', $zone . '/etat-reception.json');
        $decoupeur = new class implements Decoupeur {
            public function decouper(string $fichier, string $sortie): array
            {
                if (!is_dir($sortie)) {
                    mkdir($sortie, 0775, true);
                }
                $piece = $sortie . '/' . basename($fichier);
                copy($fichier, $piece);

                return [['fichier' => $piece, 'pages' => [1], 'texte' => 'contenu brut', 'analyse' => []]];
            }
        };
        $pilote = new Pilote(new Travaux($this->pdo()), [$source], $decoupeur,
            new DepotFichiers($this->config()), null, $zone, $this->config());
        try {
            $pilote->tic(5);                 // premier relevé : stabilité
            self::assertFileExists($original, 'la source de réception ne déplace jamais l’original');
            $r = $pilote->tic(5);            // reçu puis découpé
            self::assertSame(1, $r['recus']);
            self::assertSame(1, $r['decoupes']);
            $r = $pilote->tic(5);            // rangé dans le fonds
            self::assertSame(1, $r['ranges']);
            self::assertFileExists($original, 'après ingestion, l’original est toujours dans le dossier de réception');
            self::assertSame('contenu brut du scanner ' . $this->prefixe(), (string) file_get_contents($original));

            $ligne = $this->pdo()->prepare('SELECT id, statut, chemin_relatif FROM documents WHERE nom = ? ORDER BY id DESC LIMIT 1');
            $ligne->execute([basename($original)]);
            $document = $ligne->fetch();
            self::assertIsArray($document, 'la pièce reçue est devenue un document');
            self::assertSame('a_controler', $document['statut'], 'elle arrive dans « À traiter »');
            $this->pdo()->prepare('DELETE FROM documents WHERE id = ?')->execute([(int) $document['id']]);
            $this->pdo()->prepare('DELETE FROM ingestion_travaux WHERE nom_origine LIKE ?')
                ->execute(['scan-' . $this->prefixe() . '%']);
        } finally {
            // Nettoyage ciblé du document créé hors préfixe de test.
            try {
                $ids = $this->pdo()->prepare('SELECT id FROM documents WHERE nom = ?');
                $ids->execute([basename($original)]);
                foreach ($ids->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                    $this->pdo()->prepare('DELETE FROM documents WHERE id = ?')->execute([(int) $id]);
                }
                $this->pdo()->prepare('DELETE FROM ingestion_travaux WHERE nom_origine LIKE ?')
                    ->execute(['scan-' . $this->prefixe() . '%']);
            } catch (\Throwable) {
                // rien qui puisse masquer l'assertion d'origine
            }
        }
    }

    public function testUnSousDossierScansDUneSourceDocumentaireEstMasqueAussi(): void
    {
        \Ged\Sources\Schema::installer($this->pdo());
        $sourceDir = $this->bac . '/source-partage-' . bin2hex(random_bytes(3));
        @mkdir($sourceDir . '/Scans', 0775, true);
        $sourceId = (new \Ged\Sources\Sources($this->config(), $this->pdo()))->enregistrer([
            'nom' => 'Partage PME ' . $this->prefixe(),
            'chemin' => $sourceDir,
            'lecture_seule' => true,
        ]);
        $this->declarerReception($sourceDir . '/Scans', 'scans-source');
        try {
            $reception = new \Ged\DepotFileserver\DossiersReception($this->config());
            self::assertContains('Scans', $reception->chemins(),
                'un dossier de réception imbriqué dans une source montée est relatif à la racine de cette source');
            self::assertTrue($reception->estMasque('Scans/scan-001.pdf'));
            self::assertFalse($reception->estMasque('01 Fournisseurs/Hornbach/2026/facture.pdf'));
            // L'onglet Accès ne divulgue ni le chemin ni le titre d'un dossier de réception masqué.
            $acces = new \Ged\Explorateur\Acces($this->config(), null, true, true);
            try {
                $acces->donnees('Scans', null);
                self::fail('un dossier de réception masqué doit répondre 404 sur l’onglet Accès');
            } catch (\Ged\Explorateur\ErreurExplorateur $e) {
                self::assertSame(404, $e->statut);
            }
        } finally {
            $this->pdo()->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$sourceId]);
        }
    }

    public function testUnePieceRecueResteProposeeDansATraiterMemeSiLeClasseurLaValide(): void
    {
        $scanDossier = $this->fonds() . '/' . $this->prefixe() . '/Scans';
        @mkdir($scanDossier, 0775, true);
        $original = $scanDossier . '/proposition-' . $this->prefixe() . '.txt';
        file_put_contents($original, 'facture synthetique proposee');
        $zone = $this->bac . '/travail-proposition';
        $source = new SourceReception($scanDossier, $zone . '/recus', $zone . '/etat.json');
        $decoupeur = new class implements Decoupeur {
            public function decouper(string $fichier, string $sortie): array
            {
                if (!is_dir($sortie)) {
                    mkdir($sortie, 0775, true);
                }
                $piece = $sortie . '/' . basename($fichier);
                copy($fichier, $piece);

                return [['fichier' => $piece, 'pages' => [1], 'texte' => 'facture synthetique proposee', 'analyse' => []]];
            }
        };
        $classeur = new class implements \Ged\Contrats\Classeur {
            public function proposer(string $texte, array $analyse, string $nomFichier): array
            {
                return [
                    'titre' => 'Facture proposée', 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
                    'date' => '2026-03-01', 'montant' => 120.0, 'etiquettes' => [],
                    'dossier' => '01 Fournisseurs/Fournisseur Fictif/2026', 'suggestions' => [],
                    'confiance' => 0.99, 'source' => 'ia', 'preuve' => 'ia simulée',
                    'justifications' => [], 'valide' => true, 'raison' => null,
                ];
            }
        };
        $depot = new DepotFichiers($this->config());
        $pilote = new Pilote(new Travaux($this->pdo()), [$source], $decoupeur, $depot, $classeur, $zone, $this->config());
        $documentId = 0;
        try {
            $pilote->tic(5);
            $pilote->tic(5);
            $pilote->tic(5);
            $travail = $this->pdo()->prepare('SELECT document_id FROM ingestion_travaux WHERE document_id IS NOT NULL ORDER BY id DESC LIMIT 1');
            $travail->execute();
            $documentId = (int) $travail->fetchColumn();
            self::assertGreaterThan(0, $documentId, 'la pièce reçue est déposée dans le fonds');
            $ligne = $this->pdo()->prepare('SELECT id, statut, chemin_relatif, meta FROM documents WHERE id = ?');
            $ligne->execute([$documentId]);
            $document = $ligne->fetch();
            self::assertIsArray($document, 'la pièce reçue est déposée dans le fonds');
            self::assertSame('a_controler', $document['statut'], 'un dossier de réception alimente À traiter');
            $meta = json_decode((string) $document['meta'], true);
            self::assertSame('01 Fournisseurs/Fournisseur Fictif/2026', $meta['dossier'] ?? null,
                'la proposition de dossier reste disponible pour la validation humaine');
        } finally {
            try {
                if ($documentId > 0) {
                    $this->pdo()->prepare('DELETE FROM recherche_textes WHERE document_id = ?')->execute([$documentId]);
                    $this->pdo()->prepare('DELETE FROM documents WHERE id = ?')->execute([$documentId]);
                }
                $this->pdo()->prepare('DELETE FROM ingestion_travaux WHERE nom_origine LIKE ?')
                    ->execute(['proposition-' . $this->prefixe() . '%']);
                $this->pdo()->prepare('DELETE FROM documents WHERE chemin_relatif = ?')
                    ->execute(['01 Fournisseurs/Fournisseur Fictif/2026/Facture proposée.txt']);
            } catch (\Throwable) {
                // nettoyage best-effort du bac de test
            }
        }
    }
}
