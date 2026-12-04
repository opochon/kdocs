<?php

declare(strict_types=1);

namespace Ged\Tests\Banc;

use Ged\Banc\Metriques;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/tools/banc/lib/BancPaperless.php';

/**
 * Oracle du banc Paperless : les règles de mesure doivent être stables et lisibles avant
 * qu'une seule pièce ne soit envoyée aux deux systèmes. Aucune donnée réelle ici.
 */
final class MetriquesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function doc(array $surcharges = []): array
    {
        return array_merge([
            'fichier' => 'doc-1.pdf',
            'type_attendu' => 'Facture',
            'emetteur_attendu' => 'Waelti SA',
            'date_attendue' => '2026-11-15',
            'titre_attendu' => 'Facture location mini-pelle 3 jours',
            'type_propose' => 'Facture',
            'emetteur_propose' => 'WAELTI SA',
            'date_proposee' => '2026-11-15',
            'titre_propose' => 'FACTURE No 2026-118',
            'valide' => true,
            'duree_s' => 1.0,
        ], $surcharges);
    }

    public function testQuatreChampsJustesSansRetouche(): void
    {
        $c = Metriques::champs(self::doc());

        self::assertSame(['type' => true, 'emetteur' => true, 'date' => true, 'titre' => true], $c['justes']);
        self::assertSame(4, $c['justes_count']);
        self::assertSame(0, $c['a_corriger']);
    }

    public function testUnTypeFauxCouteUneCorrection(): void
    {
        $c = Metriques::champs(self::doc(['type_propose' => 'Contrat']));

        self::assertFalse($c['justes']['type']);
        self::assertSame(3, $c['justes_count']);
        self::assertSame(1, $c['a_corriger']);
    }

    public function testEmetteurOuDateInventesSontFauxQuandLaReferenceEstVide(): void
    {
        $c = Metriques::champs(self::doc([
            'emetteur_attendu' => null,
            'emetteur_propose' => 'Un nom',
            'date_attendue' => null,
            'date_proposee' => '2026-12-04',
        ]));

        self::assertFalse($c['justes']['emetteur']);
        self::assertFalse($c['justes']['date']);
        self::assertSame(2, $c['a_corriger']);
    }

    public function testTitreUtilisableNeConfondPasNomDeFichierEtTitreDePiece(): void
    {
        self::assertFalse(Metriques::titreUtilisable('doc-12', 'doc-12.pdf'));
        self::assertFalse(Metriques::titreUtilisable('Courrier', 'doc-12.pdf'));
        self::assertTrue(Metriques::titreUtilisable('FACTURE No 2026-118', 'doc-1.pdf'));
        self::assertTrue(Metriques::titreUtilisable('Décision de mesures protectrices', 'doc-12.pdf'));
    }

    public function testAgregationEtMoyenneDesCorrections(): void
    {
        $docs = [
            self::doc(),
            self::doc(['fichier' => 'doc-2.pdf', 'type_propose' => 'Contrat', 'duree_s' => 3.0]),
            self::doc(['fichier' => 'doc-3.pdf', 'date_proposee' => null, 'titre_propose' => 'doc-3', 'duree_s' => 2.0]),
        ];

        $a = Metriques::agreger($docs);

        self::assertSame(3, $a['documents']);
        self::assertEqualsWithDelta(1 / 3, $a['taux']['tous'], 0.0001);
        self::assertEqualsWithDelta(1 / 3, $a['taux']['trois_hors_titre'], 0.0001);
        self::assertSame(round(100 / 3, 1), $a['taux_pct']['tous']);
        self::assertSame(2.0, $a['temps_moyen_s']);
        self::assertSame(2.0, $a['temps_median_s']);
        self::assertSame(round(3 / 3, 2), $a['champs_a_corriger_moyen']);
    }

    public function testMatriceDeConfusionClasseLesTypesEtLeVide(): void
    {
        $docs = [
            self::doc(),
            self::doc(['fichier' => 'doc-2.pdf', 'type_attendu' => 'Contrat', 'type_propose' => 'Facture']),
            self::doc(['fichier' => 'doc-3.pdf', 'type_attendu' => 'Contrat', 'type_propose' => null]),
        ];

        $m = Metriques::matriceConfusion($docs);

        self::assertContains('Contrat', $m['colonnes']);
        self::assertContains('Facture', $m['colonnes']);
        self::assertContains('vide', $m['colonnes']);
        self::assertSame(2, $m['lignes']['Contrat']['total']);
        self::assertSame(1, $m['lignes']['Contrat']['valeurs']['Facture']);
        self::assertSame(1, $m['lignes']['Contrat']['valeurs']['vide']);
        self::assertSame(1, $m['lignes']['Facture']['valeurs']['Facture']);
    }

    public function testFamillesErreursNeDisentJamaisLeContenu(): void
    {
        $docs = [
            self::doc(['type_propose' => 'Contrat']),
            self::doc(['fichier' => 'doc-2.pdf', 'emetteur_propose' => null]),
            self::doc(['fichier' => 'doc-3.pdf', 'date_proposee' => '2024-01-01']),
            self::doc(['fichier' => 'doc-4.pdf', 'titre_propose' => 'doc-4']),
        ];

        $f = Metriques::famillesErreurs($docs, 10);
        $libelles = array_column($f, 'famille');

        self::assertContains('type confondu : Facture → Contrat', $libelles);
        self::assertContains('émetteur non lu (vide)', $libelles);
        self::assertContains('date fausse', $libelles);
        self::assertContains('titre = nom de fichier', $libelles);
        foreach ($libelles as $libelle) {
            self::assertStringNotContainsString('Waelti', $libelle);
        }
    }
}
