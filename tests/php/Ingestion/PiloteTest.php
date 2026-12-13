<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Config;
use Ged\Contrats\Classeur;
use Ged\Contrats\Depot;
use Ged\Ingestion\Decoupeur;
use Ged\Ingestion\Fabrique;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema;
use Ged\Ingestion\SourceDossier;
use Ged\Ingestion\Travaux;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Oracle du secteur Ingestion, chaîne complète avec un moteur et un dépôt simulés (base gedv2_test). */
#[Group('lent')]
final class PiloteTest extends TestCase
{
    private PDO $pdo;
    private string $tmp;
    private DepotSimule $depot;

    protected function setUp(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $config->get('DB_NAME'), 'les tests ne touchent que gedv2_test');
        Base::assurerBase($config);
        $this->pdo = Base::pdo($config);
        $this->pdo->exec('DROP TABLE IF EXISTS ingestion_travaux, ingestion_messages');   // base de TEST uniquement
        Schema::installer($this->pdo);
        \Ged\Classement\Schema::installer($this->pdo);
        $this->tmp = sys_get_temp_dir() . '/gedv2-ing-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/entree', 0775, true);
        $this->depot = new DepotSimule();
    }

    private function pilote(Decoupeur $decoupeur): Pilote
    {
        $source = new SourceDossier($this->tmp . '/entree', $this->tmp . '/travail/recus', $this->tmp . '/etat.json');

        return new Pilote(new Travaux($this->pdo), [$source], $decoupeur, $this->depot, null, $this->tmp . '/travail');
    }

    public function testMemoireDEtatDansUnDossierQuiNExistePasEncore(): void
    {
        // Régression trouvée par le banc F1 : zone de travail neuve → la mémoire n'était jamais écrite → rien n'entrait.
        file_put_contents($this->tmp . '/entree/lot.pdf', '%PDF-1.4 a');
        $source = new SourceDossier($this->tmp . '/entree', $this->tmp . '/neuf/recus', $this->tmp . '/neuf/etat.json');
        self::assertSame([], $source->relever());
        self::assertCount(1, $source->relever(), 'stable au second relevé, donc pris');
    }

    public function testUnFichierEnCoursDEcritureNEstPasPris(): void
    {
        file_put_contents($this->tmp . '/entree/lot.pdf', '%PDF-1.4 a');
        $r = $this->pilote(new DecoupeurSimule(1))->tic(5);
        self::assertSame(0, $r['recus'], 'vu une fois : on attend le relevé suivant');
        self::assertFileExists($this->tmp . '/entree/lot.pdf');
    }

    public function testLotDecoupeEnPiecesPuisRange(): void
    {
        file_put_contents($this->tmp . '/entree/courrier.pdf', '%PDF-1.4 lot');
        $p = $this->pilote(new DecoupeurSimule(2));
        $p->tic(5);                              // premier relevé : stabilité
        $r = $p->tic(5);                         // pris, découpé
        self::assertSame(1, $r['recus']);
        self::assertSame(1, $r['decoupes']);
        self::assertFileDoesNotExist($this->tmp . '/entree/courrier.pdf', 'déplacé dans la zone de travail');
        $r = $p->tic(5);                         // les deux pièces rangées
        self::assertSame(2, $r['ranges']);
        self::assertCount(2, $this->depot->deposes);
        self::assertSame('1-2', $this->depot->deposes[0]['meta']['origine']['pages']);
        self::assertSame(2, $this->depot->deposes[0]['meta']['pages'], 'nombre de pages annoncé par la visionneuse');
        self::assertSame(1, $this->depot->deposes[1]['meta']['pages'], 'la page 3 du lot forme une pièce d’une page');
        self::assertSame('courrier (p. 3)', $this->depot->deposes[1]['meta']['titre']);
        self::assertSame('a_controler', $this->depot->deposes[0]['meta']['statut'], 'sans classeur, rien n’est validé seul');
        // Toutes ses pièces rangées : le lot n'est plus « en cours de lecture » (défaut trouvé par le banc de charge H-6).
        self::assertSame(0, (new Travaux($this->pdo))->bilan()['en_cours']);
    }

    public function testUnePlageVisionQuiSeRecouvreRangeChaquePageUneSeuleFoisDansLaPieceLaMieuxLue(): void
    {
        file_put_contents($this->tmp . '/entree/vision.pdf', '%PDF-1.4 lot');
        $decoupeur = new class implements Decoupeur {
            public function decouper(string $fichier, string $sortie): array
            {
                mkdir($sortie, 0775, true);
                copy($fichier, $sortie . '/a.pdf');
                file_put_contents($sortie . '/b.pdf', '%PDF-1.4 seconde sortie du moteur');
                return [
                    // La vision a rattaché la frontière 86 à A, mais seul le texte de B porte le
                    // marqueur de cette page. C'est le cas réel : les plages, et non deux PDF
                    // identiques, se recouvrent.
                    ['fichier' => $sortie . '/a.pdf', 'pages' => [85, 86], 'texte' => "Page 85\nFacture A", 'analyse' => []],
                    ['fichier' => $sortie . '/b.pdf', 'pages' => [86], 'texte' => "Page 86\nSuite de facture", 'analyse' => []],
                ];
            }
        };
        $p = $this->pilote($decoupeur);
        $p->tic(5);
        $p->tic(5);
        $p->tic(5);

        // Ce Pilote est celui que Fabrique donne à tools/tache.php : la porte couvre donc le chemin
        // de rangement réel, pas uniquement la sortie brute de Cmd4Decoupeur.
        self::assertCount(2, $this->depot->deposes);
        self::assertSame('85', $this->depot->deposes[0]['meta']['origine']['pages']);
        self::assertSame('86', $this->depot->deposes[1]['meta']['origine']['pages']);
    }

    public function testInvariantDeDecoupeRepareUnePageVisionDoubleEtUnePageSauteeEtAvertit(): void
    {
        // Sortie Vision synthétique R2g : 2 est annoncé deux fois et 3 n'est annoncé par personne.
        // La page manquante prolonge la première séquence ; elle ne peut jamais disparaître ni être dupliquée.
        file_put_contents($this->tmp . '/entree/invariant.pdf', "%PDF-1.4\n/Type /Page\n/Type /Page\n/Type /Page\n/Type /Page\n");
        $decoupeur = new class implements Decoupeur {
            public function decouper(string $fichier, string $sortie): array
            {
                mkdir($sortie, 0775, true);
                copy($fichier, $sortie . '/a.pdf');
                file_put_contents($sortie . '/b.pdf', '%PDF-1.4');

                return [
                    ['fichier' => $sortie . '/a.pdf', 'pages' => [1, 2], 'texte' => "Page 1\nPage 2", 'analyse' => []],
                    ['fichier' => $sortie . '/b.pdf', 'pages' => [2, 4], 'texte' => "Page 4", 'analyse' => []],
                ];
            }
        };
        $p = $this->pilote($decoupeur);
        $p->tic(5);
        $r = $p->tic(5);
        $p->tic(5);

        self::assertSame(['1-3', '4'], array_column(array_map(
            static fn (array $depot): array => $depot['meta']['origine'], $this->depot->deposes,
        ), 'pages'));
        self::assertNotEmpty($r['alertes']);
        self::assertStringContainsString('invariant de découpe', implode("\n", $r['alertes']));
    }

    public function testLaFabriqueBrancheLeClasseurEtLaDecoupeInterneSansCmd4(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        // Décision du 02-12 : CMD v4 est un greffon facultatif. Ici il est absent : la découpe interne
        // doit prendre le relais, et le classeur rester branché.
        putenv('CMD4_RACINE=/chemin/inexistant');
        putenv('CMD4_PRODUIT=/chemin/inexistant');
        putenv('CMD4_VISION_ENABLED=1');
        try {
            $pilote = Fabrique::pilote($config, $this->pdo, $this->depot, Fabrique::classeur($config, $this->pdo));
            $decoupeur = (new \ReflectionProperty($pilote, 'decoupeur'))->getValue($pilote);
            self::assertInstanceOf(\Ged\Ingestion\DecoupeurInterne::class, $decoupeur,
                'CMD v4 absent : la découpe interne prend le relais');
            self::assertInstanceOf(ClasseurGed::class, Fabrique::classeur($config, $this->pdo));
        } finally {
            putenv('CMD4_VISION_ENABLED');
            putenv('CMD4_RACINE');
            putenv('CMD4_PRODUIT');
        }
    }

    public function testRangementEcritLesPropositionsDeClassementDansLesMetadonnees(): void
    {
        $source = new class ($this->copie('%PDF-1.4 classement')) implements \Ged\Ingestion\Source {
            private bool $fait = false;

            public function __construct(private readonly string $fichier)
            {
            }

            public function relever(): array
            {
                if ($this->fait) {
                    return [];
                }
                $this->fait = true;

                return [new \Ged\Ingestion\Entree($this->fichier, 'dossier', 'scan.pdf')];
            }
        };
        $decoupeur = new class () implements Decoupeur {
            public function decouper(string $fichier, string $sortie): array
            {
                mkdir($sortie, 0775, true);
                $piece = $sortie . '/piece.pdf';
                copy($fichier, $piece);

                return [['fichier' => $piece, 'pages' => [1],
                    'texte' => "**Papeterie Fictive SA**\nFacture N° F-2026-01\nDate : 05.01.2026",
                    'analyse' => ['origine' => null]]];
            }
        };
        $config = new Config(dirname(__DIR__, 3));
        $pilote = new Pilote(new Travaux($this->pdo), [$source], $decoupeur, $this->depot,
            new ClasseurGed($config, $this->pdo, new ClientIaNul()), $this->tmp . '/travail');
        $pilote->tic(5);
        $pilote->tic(5);

        $meta = $this->depot->deposes[0]['meta'];
        self::assertSame('Facture', $meta['type']);
        self::assertSame('Papeterie Fictive SA', $meta['emetteur']);
        self::assertSame('2026-01-05', $meta['date']);
        self::assertSame('Facture F-2026-01', $meta['titre']);
    }

    public function testDepotReussiDeclencheLeWorkflowDocumentDepose(): void
    {
        // Oracle inter-secteurs : une notification ne dépend pas du vrai fonds, mais prouve que le
        // Pilote appelle bien l'écouteur APRÈS le dépôt et avec l'identifiant rendu par celui-ci.
        $this->pdo->exec('DROP TABLE IF EXISTS workflow_journal, workflow_instances, workflow_definitions');
        \Ged\Workflows\Schema::installer($this->pdo);
        (new \Ged\Workflows\Regles($this->pdo))->creer([
            'nom' => 'Trace le dépôt', 'declencheur' => 'document_depose', 'conditions' => [],
            'actions' => [['type' => 'notifier', 'destinataire' => 'archive', 'message' => 'Reçu {titre}']], 'actif' => true,
        ]);
        $config = new Config(dirname(__DIR__, 3));
        $source = new class ($this->copie('%PDF-1.4 workflow')) implements \Ged\Ingestion\Source {
            private bool $fait = false;

            public function __construct(private readonly string $fichier)
            {
            }

            public function relever(): array
            {
                if ($this->fait) {
                    return [];
                }
                $this->fait = true;

                return [new \Ged\Ingestion\Entree($this->fichier, 'dossier', 'workflow.pdf')];
            }
        };
        $pilote = new Pilote(new Travaux($this->pdo), [$source], new DecoupeurSimule(1), $this->depot,
            null, $this->tmp . '/travail', $config);
        $pilote->tic(5);
        $pilote->tic(5);

        $notifications = (int) $this->pdo->query("SELECT COUNT(*) FROM workflow_journal WHERE genre = 'notification'")->fetchColumn();
        $this->pdo->exec('DROP TABLE IF EXISTS workflow_journal, workflow_instances, workflow_definitions');
        self::assertSame(1, $notifications);
    }

    public function testTacheIngestionSynchroniseAussiLIndexPleinTexte(): void
    {
        $cles = ['INGESTION_DOSSIER', 'INGESTION_TRAVAIL', 'STORAGE_ROOT'];
        $avant = array_combine($cles, array_map('getenv', $cles));
        $bac = $this->tmp . '/tache';
        mkdir($bac . '/entree', 0775, true);
        foreach (['INGESTION_DOSSIER' => $bac . '/entree', 'INGESTION_TRAVAIL' => $bac . '/travail', 'STORAGE_ROOT' => $bac . '/fonds'] as $cle => $valeur) {
            putenv("$cle=$valeur");
        }
        try {
            $config = new Config(dirname(__DIR__, 3));
            \Ged\Socle\Schema::installer($this->pdo);
            $titre = 'Index tache ' . bin2hex(random_bytes(4));
            $source = $bac . '/a-indexer.pdf';
            file_put_contents($source, '%PDF-1.4 index synthétique');
            (new \Ged\Socle\DepotFichiers($config))->deposer($source, [
                'titre' => $titre, 'source' => 'test', 'texte' => 'mot-cle-indexable-synthetique', 'statut' => 'a_controler',
            ]);

            $commande = [PHP_BINARY, dirname(__DIR__, 3) . '/tools/tache.php', 'ingestion', '--budget=1', '--tours=1', '--limite=10'];
            $processus = proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux);
            self::assertIsResource($processus);
            $sortie = stream_get_contents($tuyaux[1]);
            $erreur = stream_get_contents($tuyaux[2]);
            fclose($tuyaux[1]);
            fclose($tuyaux[2]);
            self::assertSame(0, proc_close($processus), $erreur . $sortie);
            self::assertStringContainsString('ingestion-indexation', $sortie);
            $requete = $this->pdo->prepare('SELECT COUNT(*) FROM recherche_textes WHERE titre = ? AND absent_le IS NULL');
            $requete->execute([$titre]);
            self::assertSame(1, (int) $requete->fetchColumn());
        } finally {
            foreach ($avant as $cle => $valeur) {
                $valeur === false ? putenv($cle) : putenv("$cle=$valeur");
            }
        }
    }

    public function testLeMemeFichierNEntreJamaisDeuxFois(): void
    {
        $p = $this->pilote(new DecoupeurSimule(1));
        foreach (['a.pdf', 'b.pdf'] as $nom) {
            file_put_contents($this->tmp . '/entree/' . $nom, '%PDF-1.4 identique');
        }
        $p->tic(5);
        $r = $p->tic(5);
        self::assertSame(1, $r['recus']);
        self::assertSame(1, $r['doublons']);
        self::assertCount(1, glob($this->tmp . '/travail/doublons/*') ?: [], 'le doublon est mis de côté, jamais supprimé');
    }

    public function testUnEchecRepeteDevientUneErreurNommee(): void
    {
        file_put_contents($this->tmp . '/entree/casse.pdf', '%PDF-1.4 casse');
        $p = $this->pilote(new DecoupeurSimule(0, 'moteur hors service'));
        $p->tic(5);
        for ($i = 0; $i < Travaux::MAX_ESSAIS; $i++) {
            $p->tic(5);
        }
        $t = $this->pdo->query("SELECT etat, essais, erreur FROM ingestion_travaux")->fetch();
        self::assertSame('erreur', $t['etat']);
        self::assertSame(Travaux::MAX_ESSAIS, (int) $t['essais']);
        self::assertStringContainsString('moteur hors service', (string) $t['erreur']);
    }

    public function testUnVerrouExpireEstRepris(): void
    {
        file_put_contents($this->tmp . '/entree/lot.pdf', '%PDF-1.4 reprise');
        $p = $this->pilote(new DecoupeurSimule(1));
        $p->tic(5);
        (new Travaux($this->pdo))->recevoir(new \Ged\Ingestion\Entree($this->copie('%PDF-1.4 autre'), 'dossier', 'autre.pdf'));
        $this->pdo->exec("UPDATE ingestion_travaux SET reserve_jusqua = NOW() - INTERVAL 1 MINUTE");   // tâche tuée
        $r = $p->tic(5);
        self::assertSame(1, $r['decoupes'], 'un lot au verrou expiré est repris');
    }

    public function testUnDocumentContinuDeTrentePagesResteUnSeulDocument(): void
    {
        $pdf = $this->tmp . '/entree/jugement.pdf';
        file_put_contents($pdf, "%PDF-1.4\n" . str_repeat("/Type /Page\n", 30));
        $decoupeur = new class implements Decoupeur {
            public function decouper(string $fichier, string $sortie): array
            {
                mkdir($sortie, 0775, true);
                $pieces = [];
                for ($page = 1; $page <= 30; $page++) {
                    $f = $sortie . '/jugement-p' . $page . '.pdf';
                    copy($fichier, $f);
                    $pieces[] = ['fichier' => $f, 'pages' => [$page],
                        'texte' => "TRIBUNAL FICTIF DE MODELEVILLE\nJUGEMENT DU 01.02.2026\nPage $page\nMotifs du jugement.\n",
                        'analyse' => []];
                }

                return $pieces;
            }
        };
        $p = $this->pilote($decoupeur);
        $p->tic(5);
        $r = $p->tic(5);
        self::assertSame(1, $r['decoupes']);
        $p->tic(5);

        self::assertCount(1, $this->depot->deposes, 'un jugement continu ne se scinde pas au gré du moteur');
        self::assertSame('1-30', $this->depot->deposes[0]['meta']['origine']['pages']);
    }

    public function testUnFichierBureautiqueNePasseJamaisParLeMoteurDeDecoupe(): void
    {
        file_put_contents($this->tmp . '/entree/tableau.xlsx', 'contenu bureautique synthétique');
        $decoupeur = new BombDecoupeur();
        $p = $this->pilote($decoupeur);
        $p->tic(5);
        $r = $p->tic(5);
        self::assertSame(0, $r['erreurs'], 'un .xlsx ne fait jamais planter la découpe');
        $p->tic(5);

        self::assertFalse($decoupeur->appele, 'aucun appel au moteur de découpe PDF');
        self::assertCount(1, $this->depot->deposes);
        self::assertStringEndsWith('.xlsx', (string) $this->depot->deposes[0]['fichier']);
        self::assertSame('a_controler', $this->depot->deposes[0]['meta']['statut']);
    }

    /**
     * Constat du 04.12 : un .docx déposé partait avec `texte: ""`. Il est maintenant lu par le lecteur
     * interne, et le texte part dans le `.meta.json` — donc au classement, à la recherche et à l'aperçu.
     */
    public function testUnDocxEstLuEtSonTextePartDansLesMetadonnees(): void
    {
        $source = $this->tmp . '/entree/note.docx';
        OfficeFictif::docx($source,
            '<w:p><w:r><w:t>NOTE DE SERVICE FICTIVE</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>Objet</w:t><w:tab/><w:t>maintenance du parc</w:t></w:r></w:p>'
        );
        $p = $this->pilote(new BombDecoupeur());
        $p->tic(5);
        $p->tic(5);
        $p->tic(5);

        self::assertCount(1, $this->depot->deposes);
        $meta = $this->depot->deposes[0]['meta'];
        self::assertStringContainsString('NOTE DE SERVICE FICTIVE', (string) $meta['texte']);
        self::assertStringContainsString("Objet\tmaintenance du parc", (string) $meta['texte']);
        self::assertSame('ooxml', $meta['texte_lecture']['moteur'] ?? '');
        self::assertGreaterThan(0, (int) ($meta['texte_lecture']['caracteres'] ?? 0));
    }

    /**
     * Point 9 de la checklist : un .xlsx déposé est lu (texte de ses feuilles) puis classé comme un
     * PDF — type, émetteur et date lus dans les cellules, sans passer par le moteur de découpe PDF.
     * Un classeur de facture est le cas réel du fonds (budget, décompte, facture fournisseur).
     */
    public function testUnXlsxDeposeEstLuEtClasseCommeUnPdf(): void
    {
        $source = $this->tmp . '/entree/facture.xlsx';
        OfficeFictif::xlsx(
            $source,
            '<si><t>Papeterie Fictive SA</t></si><si><t>Facture N° F-2026-02</t></si>'
            . '<si><t>Date : 05.01.2026</t></si>',
            '<row r="1"><c r="A1" t="s"><v>0</v></c></row>'
            . '<row r="2"><c r="A2" t="s"><v>1</v></c></row>'
            . '<row r="3"><c r="A3" t="s"><v>2</v></c></row>',
        );
        $config = new Config(dirname(__DIR__, 3));
        $pilote = new Pilote(new Travaux($this->pdo), [
            new SourceDossier($this->tmp . '/entree', $this->tmp . '/travail/recus', $this->tmp . '/etat.json'),
        ], new BombDecoupeur(), $this->depot, new ClasseurGed($config, $this->pdo, new ClientIaNul()), $this->tmp . '/travail');
        $pilote->tic(5);
        $pilote->tic(5);
        $pilote->tic(5);

        self::assertCount(1, $this->depot->deposes, 'un classeur déposé est un document, pas une erreur');
        $meta = $this->depot->deposes[0]['meta'];
        self::assertStringContainsString("Papeterie Fictive SA\nFacture N° F-2026-02\nDate : 05.01.2026", (string) $meta['texte'],
            'le texte des feuilles est lu cellule par cellule');
        self::assertSame('ooxml', $meta['texte_lecture']['moteur'] ?? '');
        self::assertSame('Facture', $meta['type'], 'le type est classé comme pour un PDF');
        self::assertSame('Papeterie Fictive SA', $meta['emetteur'], 'l’émetteur est classé comme pour un PDF');
        self::assertSame('2026-01-05', $meta['date'], 'la date est classée comme pour un PDF');
        self::assertSame('Facture F-2026-02', $meta['titre']);
    }

    public function testUnClasseurQuiValideSansEmetteurNiDateEstRefuseParLePilote(): void
    {
        file_put_contents($this->tmp . '/entree/incomplet.pdf', '%PDF-1.4 incomplet');
        $source = new SourceDossier($this->tmp . '/entree', $this->tmp . '/travail/recus', $this->tmp . '/etat.json');
        $pilote = new Pilote(new Travaux($this->pdo), [$source], new DecoupeurSimule(1), $this->depot,
            new ClasseurIncomplet(), $this->tmp . '/travail');
        $pilote->tic(5);
        $pilote->tic(5);
        $pilote->tic(5);

        self::assertCount(1, $this->depot->deposes);
        $meta = $this->depot->deposes[0]['meta'];
        self::assertSame('a_controler', $meta['statut'], 'jamais validé sans émetteur et date fiables');
        self::assertStringContainsString('émetteur', (string) $meta['raison']);
        self::assertStringContainsString('date', (string) $meta['raison']);
    }

    public function testPlages(): void
    {
        self::assertSame('25-28,30', Travaux::plages([30, 25, 26, 27, 28]));
        self::assertSame('7', Travaux::plages([7]));
    }

    private function copie(string $contenu): string
    {
        $f = $this->tmp . '/' . bin2hex(random_bytes(3)) . '.pdf';
        file_put_contents($f, $contenu);

        return $f;
    }
}

/** Moteur simulé : rend N pièces (copies du lot), ou échoue. */
final class DecoupeurSimule implements Decoupeur
{
    public function __construct(private readonly int $pieces, private readonly ?string $panne = null)
    {
    }

    public function decouper(string $fichier, string $dossierSortie): array
    {
        if ($this->panne !== null) {
            throw new \RuntimeException($this->panne);
        }
        @mkdir($dossierSortie, 0775, true);
        $r = [];
        for ($i = 1; $i <= $this->pieces; $i++) {
            $f = "$dossierSortie/piece$i.pdf";
            file_put_contents($f, file_get_contents($fichier) . " piece $i");
            $r[] = ['fichier' => $f, 'pages' => $i === 1 ? [1, 2] : [3], 'texte' => "texte $i", 'analyse' => ['origine' => null]];
        }

        return $r;
    }
}

final class DepotSimule implements Depot
{
    /** @var list<array{fichier:string, meta:array<string, mixed>}> */
    public array $deposes = [];

    public function deposer(string $cheminFichier, array $metadonnees): int
    {
        $this->deposes[] = ['fichier' => $cheminFichier, 'meta' => $metadonnees];

        return count($this->deposes);
    }

    public function mettreAJour(int $idDocument, array $metadonnees, string $auteur, ?int $compte = null, bool $administrateur = false): void
    {
    }

    public function fiche(int $idDocument): ?array
    {
        return null;
    }

    public function lister(): array
    {
        return [];
    }

    public function cheminAbsolu(string $cheminRelatif): string
    {
        return $cheminRelatif;
    }
}

/** Moteur qui ne doit jamais être appelé pour un fichier bureautique. */
final class BombDecoupeur implements Decoupeur
{
    public bool $appele = false;

    public function decouper(string $fichier, string $dossierSortie): array
    {
        $this->appele = true;

        throw new \RuntimeException('le moteur PDF ne doit pas recevoir un fichier bureautique');
    }
}

/** Classeur défectueux : il prétend valider sans émetteur ni date. Le Pilote doit refuser. */
final class ClasseurIncomplet implements Classeur
{
    public function proposer(string $texte, array $analyse, string $nomFichier): array
    {
        return [
            'titre' => 'Pièce incomplète', 'type' => 'Facture', 'emetteur' => null, 'date' => null,
            'montant' => null, 'etiquettes' => [], 'dossier' => null, 'suggestions' => [],
            'confiance' => 0.99, 'source' => 'ia', 'preuve' => 'ia simulée', 'justifications' => [],
            'valide' => true, 'raison' => null,
        ];
    }
}
