<?php

declare(strict_types=1);

namespace Ged\Tests\Archivage;

use Ged\Securite\DroitsRoutes;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot v5-destruction : durée de conservation par type, liste « à détruire » qui ne détruit
 * rien, destruction en lot UNIQUEMENT sur confirmation d'un administrateur, gel juridique respecté,
 * fichiers effacés du fonds mais ligne d'index marquée et empreinte gardée, procès-verbal complet et
 * journal d'audit chaîné. Aucun DELETE SQL : le geste marque et journalise (CorbeilleTest le vérifie
 * aussi sur tout `src/`).
 */
final class DestructionTest extends TestCase
{
    use SupportArchivage;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLaListeADetruireProposeSansRienEffacer(): void
    {
        $id = $this->deposer('facture-2010.pdf', [
            'titre' => 'Facture synthétique 2010', 'type' => 'facture', 'date' => '2010-06-30',
        ]);

        $liste = $this->destruction()->aDetruire();

        self::assertCount(1, $liste, 'une pièce échue est proposée');
        self::assertSame($id, $liste[0]['document_id']);
        self::assertSame('2010-06-30', $liste[0]['reference']);
        self::assertSame('2020-06-30', $liste[0]['echeance']);
        self::assertTrue($liste[0]['detruisible']);
        self::assertFileExists($this->absolu($id), 'la proposition ne détruit jamais seule');
        self::assertNull($this->fiche($id)['absent_depuis'], 'la proposition ne marque jamais la ligne');
    }

    public function testUnePieceNonEchueNEstPasProposee(): void
    {
        $id = $this->deposer('facture-recente.pdf', [
            'titre' => 'Facture synthétique récente', 'type' => 'facture', 'date' => '2026-01-15',
        ]);

        self::assertSame([], $this->destruction()->aDetruire(), 'échéance 2036 : rien à détruire');
        self::assertFileExists($this->absolu($id));
    }

    public function testLeGelJuridiqueEstExcluAutomatiquement(): void
    {
        $id = $this->deposer('contrat-gel.pdf', [
            'titre' => 'Contrat synthétique sous gel', 'type' => 'contrat', 'date' => '2010-01-01',
            'gel_juridique' => true,
        ]);

        $liste = $this->destruction()->aDetruire();
        self::assertCount(1, $liste);
        self::assertTrue($liste[0]['gel_juridique'], 'le gel est signalé dans la proposition');
        self::assertFalse($liste[0]['detruisible'], 'une pièce gelée n’est jamais détruisible');

        $resultat = $this->destruction()->detruire([$id], 'Fin de conservation (test)', 'admin-test', true);

        self::assertSame([], $resultat['detruits'], 'aucune pièce gelée n’est détruite');
        self::assertCount(1, $resultat['exclus']);
        self::assertStringContainsString('gel', mb_strtolower((string) $resultat['exclus'][0]['raison']));
        self::assertFileExists($this->absolu($id), 'le fichier gelé reste dans le fonds');
        self::assertNull($this->fiche($id)['absent_depuis'], 'la ligne gelée n’est pas marquée');
    }

    public function testRienSansConfirmationExplicite(): void
    {
        $id = $this->deposer('facture-sans-confirmation.pdf', [
            'titre' => 'Facture sans confirmation', 'type' => 'facture', 'date' => '2010-06-30',
        ]);

        try {
            $this->destruction()->detruire([$id], 'Fin de conservation (test)', 'admin-test', false);
            self::fail('une destruction sans confirmation doit être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('confirmation', $e->getMessage());
        }

        self::assertFileExists($this->absolu($id), 'aucun fichier effacé sans confirmation');
        self::assertNull($this->fiche($id)['absent_depuis'], 'aucune ligne marquée sans confirmation');
    }

    public function testLeMotifEstObligatoire(): void
    {
        $id = $this->deposer('facture-sans-motif.pdf', [
            'titre' => 'Facture sans motif', 'type' => 'facture', 'date' => '2010-06-30',
        ]);

        try {
            $this->destruction()->detruire([$id], '   ', 'admin-test', true);
            self::fail('une destruction sans motif doit être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('motif', $e->getMessage());
        }

        self::assertFileExists($this->absolu($id));
    }

    public function testDestructionEnLotMarqueLesLignesGardeLesEmpreintesEtEcritLePv(): void
    {
        $a = $this->deposer('facture-a-detruire.pdf', [
            'titre' => 'Facture synthétique à détruire', 'type' => 'facture', 'date' => '2010-06-30',
        ]);
        $b = $this->deposer('contrat-a-detruire.pdf', [
            'titre' => 'Contrat synthétique à détruire', 'type' => 'contrat', 'date' => '2010-03-01',
        ]);
        $gel = $this->deposer('recu-gel.pdf', [
            'titre' => 'Reçu synthétique gelé', 'type' => 'recu', 'date' => '2010-01-01', 'gel_juridique' => true,
        ]);

        $ficheA = $this->fiche($a);
        $ficheB = $this->fiche($b);
        $absoluA = $this->absolu($a);
        $absoluB = $this->absolu($b);
        $scellementA = dirname($absoluA) . '/.versions/' . basename($absoluA);
        self::assertDirectoryExists($scellementA, 'le dépôt pose le dossier des versions');

        $motif = 'Fin de conservation (test)';
        $resultat = $this->destruction()->detruire([$a, $b, $gel], $motif, 'admin-test', true);

        self::assertCount(2, $resultat['detruits']);
        self::assertCount(1, $resultat['exclus']);
        self::assertFileDoesNotExist($absoluA, 'le fichier quitte le fonds');
        self::assertFileDoesNotExist($absoluB, 'le fichier quitte le fonds');
        self::assertFileExists($this->absolu($gel), 'la pièce gelée reste');
        self::assertDirectoryDoesNotExist($scellementA, 'les versions suivent la destruction');

        $ligneA = $this->fiche($a);
        self::assertNotNull($ligneA['absent_depuis'], 'la ligne est marquée détruite, jamais supprimée');
        self::assertSame('admin-test', $ligneA['supprime_par']);
        self::assertSame($ficheA['empreinte'], $ligneA['empreinte'], 'l’empreinte est GARDÉE sur la ligne');
        self::assertSame('admin-test', $ligneA['meta']['destruction']['par'] ?? null);
        self::assertSame($motif, $ligneA['meta']['destruction']['motif'] ?? null);
        self::assertSame($ficheA['empreinte'], $ligneA['meta']['destruction']['empreinte'] ?? null);
        self::assertSame($resultat['pv']['id'], $ligneA['meta']['destruction']['pv'] ?? null);

        $ligneB = $this->fiche($b);
        self::assertNotNull($ligneB['absent_depuis']);
        self::assertSame($ficheB['empreinte'], $ligneB['empreinte']);

        $pv = $resultat['pv'];
        self::assertMatchesRegularExpression('/^PV-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', (string) $pv['id']);
        self::assertSame($motif, $pv['motif']);
        self::assertSame('admin-test', $pv['auteur']);
        self::assertCount(2, $pv['documents']);
        self::assertFileExists($this->destruction()->cheminJsonPv((string) $pv['id']));
        self::assertFileExists($this->destruction()->cheminPdf((string) $pv['id']));
        $enregistre = json_decode((string) file_get_contents($this->destruction()->cheminJsonPv((string) $pv['id'])), true);
        self::assertSame([$ficheA['empreinte'], $ficheB['empreinte']], array_column($enregistre['documents'], 'empreinte'));

        $pdf = (string) file_get_contents($this->destruction()->cheminPdf((string) $pv['id']));
        self::assertStringStartsWith('%PDF-1.4', $pdf);
        self::assertStringContainsString('PROCES-VERBAL DE DESTRUCTION', $pdf);
        self::assertStringContainsString($ficheA['empreinte'], $pdf, 'les empreintes sont dans le PV');
        self::assertStringContainsString($ficheB['empreinte'], $pdf);
        self::assertStringContainsString('admin-test', $pdf);
        // Le PDF échappe les parenthèses du motif : on vérifie le motif lui-même, pas sa notation PDF.
        self::assertStringContainsString('Fin de conservation', $pdf);

        $audit = file($this->cheminAudit(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $actions = array_map(static fn (string $l): array => (array) json_decode($l, true), $audit);
        self::assertGreaterThanOrEqual(2, count($actions), 'une entrée chaînée par document détruit');
        self::assertSame('archivage.destruction', $actions[0]['action'] ?? null);
        self::assertNotSame('', (string) ($actions[1]['precedent'] ?? ''), 'le journal d’audit est chaîné');
        self::assertSame(hash('sha256', $audit[0]), $actions[1]['precedent']);

        $journal = (string) file_get_contents($this->racine . '/.archivage/journal.ndjson');
        self::assertStringContainsString('archivage.destruction', $journal);
    }

    public function testUneEcheanceNonAtteinteEstRefuseeParLeService(): void
    {
        $id = $this->deposer('facture-future.pdf', [
            'titre' => 'Facture future', 'type' => 'facture', 'date' => '2026-01-01',
        ]);

        $resultat = $this->destruction()->detruire([$id], 'Tentative prématurée', 'admin-test', true);

        self::assertSame([], $resultat['detruits']);
        self::assertCount(1, $resultat['exclus']);
        self::assertFileExists($this->absolu($id));
    }

    public function testAucunePieceNEstEffaceeSiLeProcesVerbalNePeutPasEtreEcrit(): void
    {
        $id = $this->deposer('facture-sans-pv.pdf', [
            'titre' => 'Facture sans procès-verbal possible', 'type' => 'facture', 'date' => '2010-06-30',
        ]);
        // Le dossier des procès-verbaux est occupé par un fichier : la preuve ne peut pas être écrite.
        // La destruction doit alors être refusée AVANT tout effacement, jamais après.
        mkdir($this->racine . '/.archivage', 0775, true);
        file_put_contents($this->racine . '/.archivage/destructions', 'obstacle synthétique');

        try {
            $this->destruction()->detruire([$id], 'Fin de conservation (test)', 'admin-test', true);
            self::fail('sans procès-verbal possible, la destruction doit être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('procès-verbal', $e->getMessage());
        }

        self::assertFileExists($this->absolu($id), 'aucun fichier effacé sans preuve possible');
        $fiche = $this->fiche($id);
        self::assertNull($fiche['absent_depuis'], 'aucune ligne marquée sans preuve possible');
        self::assertArrayNotHasKey('destruction', $fiche['meta'], 'aucune destruction inscrite sans preuve possible');
    }

    public function testUneAnnexeNonEffaceeRefuseLaDestruction(): void
    {
        $id = $this->deposer('facture-annexe-bloquee.pdf', [
            'titre' => 'Facture annexe bloquée', 'type' => 'facture', 'date' => '2010-06-30',
        ]);
        $absolu = $this->absolu($id);
        $versions = dirname($absolu) . '/.versions/' . basename($absolu);
        self::assertDirectoryExists($versions, 'le dépôt pose le dossier des versions');
        // Une annexe qui existe mais n'est pas un dossier de versions : elle ne peut pas être effacée
        // par le geste prévu. La destruction doit être refusée, pas constatée APRÈS l'effacement du
        // fichier principal (sinon une copie resterait dans le fonds sans ligne).
        $this->supprimerArbre($versions);
        file_put_contents($versions, 'obstacle synthétique');

        try {
            $this->destruction()->detruire([$id], 'Fin de conservation (test)', 'admin-test', true);
            self::fail('une annexe non effaçable doit refuser la destruction');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('annexe', mb_strtolower($e->getMessage()));
        }

        self::assertFileExists($absolu, 'le fichier principal reste dans le fonds');
        self::assertFileExists($versions, 'l’annexe est signalée, pas ignorée');
        $fiche = $this->fiche($id);
        self::assertNull($fiche['absent_depuis'], 'aucune ligne marquée');
        self::assertArrayNotHasKey('destruction', $fiche['meta']);
    }

    public function testDureesParTypeViennentDeLaNomenclatureEtDeLaTableDuFonds(): void
    {
        $durees = $this->destruction()->dureesParType();

        self::assertNotEmpty($durees);
        $facture = array_values(array_filter($durees, static fn (array $d): bool => $d['type'] === 'Facture'));
        self::assertCount(1, $facture);
        self::assertSame(10, $facture[0]['annees']);

        $this->destruction()->enregistrerDurees(['Facture' => 7], 'admin-test');
        $durees = $this->destruction()->dureesParType();
        $facture = array_values(array_filter($durees, static fn (array $d): bool => $d['type'] === 'Facture'));
        self::assertSame(7, $facture[0]['annees'], 'la durée est modifiable par type');
    }

    public function testUneDureeParTypeSAppliqueAussiAuxTypesAccentues(): void
    {
        // La table du fonds peut porter les clés livrées, sans accent (`recu`, `note de credit`) :
        // la lecture doit les appliquer au type réel « Reçu » / « Note de crédit », jamais retomber
        // silencieusement sur la durée par défaut d'un autre type.
        mkdir($this->racineArchivage() . '/.archivage', 0775, true);
        file_put_contents(
            $this->racineArchivage() . '/.archivage/durees.json',
            json_encode(['recu' => 5, 'note de credit' => 3], JSON_UNESCAPED_UNICODE),
        );

        $retention = $this->retention();
        self::assertSame(5, $retention->annees('Reçu'), 'la durée du type accentué est lue');
        self::assertSame(3, $retention->annees('Note de crédit'));
        self::assertSame(5, $retention->annees('RECU'), 'la casse ne change rien');
    }

    public function testUneTableDeDureesNonEcrivableEstRefuseeEtNommee(): void
    {
        // Le fichier des durées est occupé par un dossier : l'écriture ne peut pas aboutir. Le
        // geste doit être REFUSÉ et nommé (étape + cause), jamais annoncé « enregistré » alors que
        // la table du fonds n'a pas changé.
        mkdir($this->racineArchivage() . '/.archivage/durees.json', 0775, true);

        $refusee = null;
        try {
            $this->destruction()->enregistrerDurees(['Facture' => 7], 'admin-test');
        } catch (\RuntimeException $e) {
            $refusee = $e;
        }
        self::assertInstanceOf(\RuntimeException::class, $refusee,
            'une table non écrite ne doit jamais être annoncée comme enregistrée');
        self::assertStringContainsString('durée', mb_strtolower($refusee->getMessage()));
        self::assertStringContainsString('durees.json', $refusee->getMessage());

        self::assertSame(10, $this->retention()->annees('Facture'), 'la table du fonds n’a pas changé');
        self::assertSame([], glob($this->racineArchivage() . '/.archivage/durees.json.tmp-*') ?: [],
            'aucun fichier temporaire ne reste');
    }

    public function testLesGestesDeDestructionSontReservesALAdministration(): void
    {
        self::assertSame('application:administrer', DroitsRoutes::permissionPour('POST', '/archives/destruction'));
        self::assertSame('application:administrer', DroitsRoutes::permissionPour('POST', '/archives/durees'));
        self::assertSame('application:administrer',
            DroitsRoutes::permissionPour('GET', '/archives/destructions/PV-20261206-120000-abcdef/pv.pdf'));
    }

    /**
     * ORACLE du lot securite-fonds : la destruction légale est DÉSACTIVÉE PAR DÉFAUT. Sans réglage
     * explicite (`DESTRUCTION_ACTIVE=1`), le service refuse en nommant la cause et rien n'est effacé —
     * le produit posé chez un client ne peut pas détruire un document faute de choix.
     */
    public function testLaDestructionLegaleEstDesactiveeParDefautEtLeDit(): void
    {
        $id = $this->deposer('facture-desactivee.pdf', [
            'titre' => 'Facture destruction désactivée', 'type' => 'facture', 'date' => '2010-06-30',
        ]);
        $avant = getenv('DESTRUCTION_ACTIVE');
        putenv('DESTRUCTION_ACTIVE=0');
        try {
            self::assertFalse($this->destruction()->active(), 'sans DESTRUCTION_ACTIVE=1, le geste est désarmé');
            $this->destruction()->detruire([$id], 'Fin de conservation (test)', 'admin-test', true);
            self::fail('une destruction désactivée doit être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('DESTRUCTION_ACTIVE=0', $e->getMessage());
            self::assertStringContainsString('destruction légale désactivée', $e->getMessage());
        } finally {
            $avant === false ? putenv('DESTRUCTION_ACTIVE') : putenv('DESTRUCTION_ACTIVE=' . $avant);
        }

        self::assertFileExists($this->absolu($id), 'aucun fichier effacé quand le geste est désarmé');
        self::assertNull($this->fiche($id)['absent_depuis'], 'aucune ligne marquée quand le geste est désarmé');
    }

    private function supprimerArbre(string $chemin): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $fichier) {
            /** @var \SplFileInfo $fichier */
            $fichier->isDir() ? rmdir($fichier->getPathname()) : unlink($fichier->getPathname());
        }
        rmdir($chemin);
    }
}
