<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\DepotSepare;
use Ged\DepotFileserver\EvenementsSources;
use Ged\DepotFileserver\HorlogeFigee;
use Ged\DepotFileserver\QuiDetective;
use Ged\DepotFileserver\Reconciliation;
use Ged\DepotFileserver\Restauration;
use Ged\DepotFileserver\Schema as SchemaDepot;
use Ged\DepotFileserver\Veille;
use Ged\Fiche\Historique;
use Ged\Instantanes\Fusion;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Trace persistante des changements hors GED sur une source montée :
 * - journal de veille : quoi, quand, ancienne empreinte, qui + certitude ;
 * - table `depot_evenements` : même évènement relié au document indexé, sans doublon ;
 * - historique de la fiche : « Modifié hors GED par sandra (probable) — ancienne empreinte … » ;
 * - écran Instantanés : Fusion (« Qui a fait quoi ») et inventaire de restauration.
 */
final class EvenementsSourcesTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $bac;
    private int $sourceId;
    private int $documentId;
    private string $prefixe;
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-evenements-' . bin2hex(random_bytes(5));
        foreach (['source', 'fonds', 'index-sources', 'depot-separe', 'securite/sessions'] as $sous) {
            if (!mkdir($this->bac . '/' . $sous, 0775, true) && !is_dir($this->bac . '/' . $sous)) {
                self::fail('bac de test impossible : ' . $sous);
            }
        }
        $this->prefixe = 'EvenementsTest-' . bin2hex(random_bytes(4));
        foreach ([
            'STORAGE_ROOT' => $this->bac . '/fonds',
            'INDEX_SOURCES_ROOT' => $this->bac . '/index-sources',
            'DEPOT_SEPARE' => $this->bac . '/depot-separe',
            'SECURITE_DOSSIER' => $this->bac . '/securite',
            'EXIGER_VOLUME_SEPARE' => '0',
        ] as $cle => $valeur) {
            $this->envAvant[$cle] = getenv($cle);
            putenv($cle . '=' . $valeur);
        }
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'base de test uniquement');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSources::installer($this->pdo);
        SchemaDepot::installer($this->pdo);
        $sources = new Sources($this->config, $this->pdo);
        $sources->assurerDefaut();
        $this->sourceId = $sources->enregistrer([
            'nom' => $this->prefixe . ' source montée',
            'chemin' => $this->bac . '/source',
            'lecture_seule' => true,
            'ordre' => 100,
        ]);

        $relatif = '01 Fournisseurs/Facture_hors_ged.pdf';
        SupportDepot::ecrire($this->bac . '/source/' . $relatif, 'contenu original');
        $this->pdo->prepare('INSERT INTO documents'
            . ' (chemin_relatif, nom, titre, type, empreinte, taille, mime, meta, statut, source_id)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $relatif, basename($relatif), 'Facture hors GED', 'Facture',
                hash('sha256', 'contenu original'), strlen('contenu original'), 'application/pdf',
                '{"titre":"Facture hors GED"}', 'valide', $this->sourceId,
            ]);
        $this->documentId = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        try {
            $this->pdo->prepare('DELETE FROM depot_evenements WHERE source_id = ?')->execute([$this->sourceId]);
            $this->pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([$this->documentId]);
            $this->pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$this->documentId]);
            $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$this->sourceId]);
        } catch (\Throwable) {
            // Nettoyage best-effort de la base de test.
        }
        foreach ($this->envAvant as $cle => $avant) {
            $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
        }
        SupportDepot::supprimer($this->bac);
    }

    public function testUneModificationEtUneSuppressionHorsGedSontJournaliseesPuisPersisteesEtVisibles(): void
    {
        $relatif = '01 Fournisseurs/Facture_hors_ged.pdf';
        $fichier = $this->bac . '/source/' . $relatif;
        $hashOriginal = hash('sha256', 'contenu original');
        $hashModifie = hash('sha256', 'contenu modifié hors GED');
        $detective = new QuiDetective($this->config, static fn (string $absolu): string => 'WAELTISA\Stephane');

        // 1. Création constatée hors GED : propriétaire du fichier, certain.
        $this->veille($detective, '2026-12-17T09:00:00+01:00')->passer();
        $journal = $this->veille($detective, '2026-12-17T09:00:00+01:00')->journal();
        self::assertSame('nouveau', $journal[0]['type'] ?? null);
        self::assertSame('stephane', $journal[0]['qui'] ?? null);
        self::assertSame('certain', $journal[0]['qui_certitude'] ?? null);
        self::assertSame('proprietaire_ntfs', $journal[0]['qui_source'] ?? null);
        Reconciliation::depuisConfig($this->config, $this->sourceId)->appliquer();

        // 2. Modification externe avec un verrou Office ~$ qui nomme sandra (probable).
        file_put_contents($fichier, 'contenu modifié hors GED');
        SupportDepot::ecrire($this->bac . '/source/01 Fournisseurs/~$Facture_hors_ged.pdf',
            'C:\Users\Sandra\AppData\Roaming\Microsoft\Word\Facture_hors_ged.pdf');
        $this->veille($detective, '2026-12-17T09:10:00+01:00')->passer();
        $journal = $this->veille($detective, '2026-12-17T09:10:00+01:00')->journal();
        $modification = $journal[0];
        self::assertSame('modifie', $modification['type'] ?? null);
        self::assertSame($hashModifie, $modification['empreinte'] ?? null);
        self::assertSame($hashOriginal, $modification['ancienne_empreinte'] ?? null, 'l’ancienne empreinte est au journal');
        self::assertSame('sandra', $modification['qui'] ?? null);
        self::assertSame('probable', $modification['qui_certitude'] ?? null);
        self::assertSame('verrou_office', $modification['qui_source'] ?? null);
        Reconciliation::depuisConfig($this->config, $this->sourceId)->appliquer();

        // 3. Suppression externe : le journal garde l'ancienne empreinte, la base marque absent.
        @unlink($this->bac . '/source/01 Fournisseurs/~$Facture_hors_ged.pdf');
        unlink($fichier);
        $this->veille($detective, '2026-12-17T09:20:00+01:00')->passer();
        $journal = $this->veille($detective, '2026-12-17T09:20:00+01:00')->journal();
        $suppression = $journal[0];
        self::assertSame('supprime', $suppression['type'] ?? null);
        self::assertSame($hashModifie, $suppression['ancienne_empreinte'] ?? null,
            'une suppression journalise l’empreinte d’avant le geste');
        Reconciliation::depuisConfig($this->config, $this->sourceId)->appliquer();

        // Rejeu idempotent : aucune ligne en double.
        Reconciliation::depuisConfig($this->config, $this->sourceId)->appliquer();
        $persistes = (new EvenementsSources($this->config, $this->pdo))->pourSource($this->sourceId);
        self::assertCount(3, $persistes, 'création, modification et suppression : une ligne chacun, aucun doublon');
        $parType = [];
        foreach ($persistes as $ligne) {
            $parType[(string) $ligne['type']] = $ligne;
        }
        self::assertSame($this->documentId, (int) ($parType['modifie']['document_id'] ?? 0));
        self::assertSame($this->documentId, (int) ($parType['supprime']['document_id'] ?? 0));
        self::assertSame($hashOriginal, (string) ($parType['modifie']['ancienne_empreinte'] ?? ''));
        self::assertSame($hashModifie, (string) ($parType['supprime']['ancienne_empreinte'] ?? ''));
        self::assertSame('sandra', (string) ($parType['modifie']['qui'] ?? ''));
        self::assertSame('probable', (string) ($parType['modifie']['qui_certitude'] ?? ''));
        self::assertSame('stephane', (string) ($parType['nouveau']['qui'] ?? ''));
        self::assertSame('certain', (string) ($parType['nouveau']['qui_certitude'] ?? ''));
        $absent = $this->pdo->prepare('SELECT absent_depuis FROM documents WHERE id = ?');
        $absent->execute([$this->documentId]);
        self::assertNotNull($absent->fetchColumn(), 'le document supprimé est daté absent, jamais effacé');

        // Historique de la fiche : les deux gestes externes y sont lisibles avec leur provenance.
        $historique = (new Historique($this->config))->pour($this->documentId, $this->pdo);
        $phrases = implode(' | ', array_column($historique, 'quoi'));
        self::assertStringContainsString('Modifié hors GED par sandra (probable)', $phrases);
        self::assertStringContainsString('Supprimé hors GED', $phrases);
        self::assertStringContainsString(substr($hashOriginal, 0, 12), $phrases);
        self::assertStringContainsString(substr($hashModifie, 0, 12), $phrases);
        self::assertContains('externe', array_column($historique, 'nature'));

        // Instantanés — onglet « Qui a fait quoi » : les évènements persistés sont fusionnés.
        $fusion = new Fusion(
            $this->config,
            null,
            null,
            null,
            new EvenementsSources($this->config, $this->pdo),
        );
        $evenements = $fusion->evenements(['texte' => 'Facture_hors_ged'], 100);
        $actions = array_column($evenements, 'action');
        self::assertContains('Modifié', $actions);
        self::assertContains('Supprimé', $actions);
        $modifFusion = null;
        foreach ($evenements as $evenement) {
            if (($evenement['action'] ?? '') === 'Modifié') {
                $modifFusion = $evenement;
            }
        }
        self::assertIsArray($modifFusion);
        self::assertSame('sandra (probable)', $modifFusion['qui'] ?? null);
        self::assertSame($hashOriginal, (string) ($modifFusion['ancienne_empreinte'] ?? ''));

        // Instantanés — onglet « Revenir à un instant » : provenance et ancienne empreinte.
        $inventaire = Restauration::depuisConfig($this->config, $this->sourceId)->inventaire($relatif);
        self::assertSame('', (string) ($inventaire['erreur'] ?? ''));
        $modifieInventaire = null;
        $supprimeInventaire = null;
        foreach ($inventaire['entrees'] as $entree) {
            if (($entree['type_evenement'] ?? '') === 'modifie') {
                $modifieInventaire = $entree;
            }
            if (($entree['type_evenement'] ?? '') === 'supprime') {
                $supprimeInventaire = $entree;
            }
        }
        self::assertIsArray($modifieInventaire);
        self::assertSame('sandra', (string) ($modifieInventaire['qui'] ?? ''));
        self::assertSame('probable', (string) ($modifieInventaire['qui_certitude'] ?? ''));
        self::assertSame($hashOriginal, (string) ($modifieInventaire['ancienne_empreinte'] ?? ''));
        self::assertIsArray($supprimeInventaire);
        self::assertSame($hashModifie, (string) ($supprimeInventaire['ancienne_empreinte'] ?? ''));
    }

    private function veille(QuiDetective $detective, string $instant): Veille
    {
        return new Veille(
            $this->bac . '/source',
            new DepotSepare(Veille::depotSepareSource($this->config, $this->sourceId)),
            new HorlogeFigee($instant),
            false,
            Veille::etatSource($this->config, $this->sourceId),
            false,
            $detective,
        );
    }
}
