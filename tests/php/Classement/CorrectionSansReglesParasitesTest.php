<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Correspondance;
use Ged\Classement\Correspondances;
use Ged\Classement\Corrections;
use Ged\Classement\ReglesCorrection;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Emetteurs;
use Ged\Socle\Registre;
use Ged\Ui\ATraiter;
use PHPUnit\Framework\TestCase;

/**
 * Apprentissage sans règles parasites : une correction humaine = AU PLUS une règle par émetteur,
 * fusionnée avec la règle existante. Aucune règle collée à un numéro de facture, aucune règle
 * « retirer une étiquette » née d'un formulaire qui ne gère pas les étiquettes.
 */
final class CorrectionSansReglesParasitesTest extends TestCase
{
    use SupportClassement;

    /** @var list<int> */
    private array $documentsCrees = [];

    protected function setUp(): void
    {
        $this->setUpClassement();
        $dossier = rtrim($this->config->chemin('STORAGE_ROOT', 'storage/documents'), '/') . '/.ged';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        @unlink($dossier . '/correspondances.json');
        Registre::oublier();
    }

    protected function tearDown(): void
    {
        foreach ($this->documentsCrees as $documentId) {
            foreach (['document_versions', 'document_deplacements'] as $table) {
                try {
                    $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE document_id = ?')->execute([$documentId]);
                } catch (\Throwable) {
                    // Table absente : rien à nettoyer.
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

    public function testUneCorrectionDeDossierFusionneLaRegleAppriseExistante(): void
    {
        $correspondances = new Correspondances($this->config);
        $existante = $correspondances->ajouter([
            'champ' => 'dossier',
            'algorithme' => Correspondance::LITTERAL,
            'motif' => '',
            'valeur' => '01 Fournisseurs/Meier',
            'emetteur' => 'Meier GmbH',
            'insensible' => true,
        ], 'apprentissage');
        $id = (string) $existante['id'];

        $regles = (new Corrections($this->config))->retenir(
            "Meier GmbH\nFACTURE N° W-S19\nDate : 25.01.2026\nTotal TTC CHF 620.00\n",
            'Meier GmbH',
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Meier', 'etiquettes' => []],
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Meier/2026', 'etiquettes' => []],
            null,
            'catherine@waeltisa.lan',
            'Meier GmbH',
        );

        self::assertCount(1, $regles, 'une correction = une seule règle, pas un doublon');
        self::assertSame($id, $regles[0]['id'], 'la règle existante est mise à jour en place');
        self::assertSame('01 Fournisseurs/Meier/2026', $regles[0]['valeur']);
        self::assertSame('', $regles[0]['motif'], 'aucun motif collé au numéro de facture W-S19');
        $relues = $correspondances->regles();
        self::assertCount(1, $relues, 'le fichier ne contient toujours qu’une règle pour Meier');
    }

    public function testUneSecondeCorrectionDuMemeEmetteurNeCreePasDeNouvelleRegle(): void
    {
        $corrections = new Corrections($this->config);
        $corrections->retenir(
            "Brico Depot SA\nFacture N° W-S23\nTotal TTC CHF 620.00\n",
            'Brico Depot SA',
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Brico Depot', 'etiquettes' => []],
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Brico Dépôt', 'etiquettes' => []],
            null,
            'catherine@waeltisa.lan',
            'Brico Depot SA',
        );
        self::assertCount(1, (new Correspondances($this->config))->regles());

        $corrections->retenir(
            "Brico Depot SA\nFacture N° W-S25\nTotal TTC CHF 900.00\n",
            'Brico Dépôt SA',
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Brico Dépôt', 'etiquettes' => []],
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Brico Dépôt/2026', 'etiquettes' => []],
            null,
            'catherine@waeltisa.lan',
            'Brico Depot SA',
        );

        $relues = (new Correspondances($this->config))->regles();
        self::assertCount(1, $relues, 'la seconde correction fusionne avec la première');
        self::assertSame('01 Fournisseurs/Brico Dépôt/2026', $relues[0]['valeur']);
    }

    public function testUneCorrectionDEmetteurEtDeDossierNeProduitQuUneReglePourLEmetteur(): void
    {
        $regles = (new Corrections($this->config))->retenir(
            "Brico Depot SA\nFacture N° W-S23\nTotal TTC CHF 620.00\n",
            'Brico Dépôt SA',
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Brico Depot', 'etiquettes' => []],
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Brico Dépôt', 'etiquettes' => []],
            null,
            'catherine@waeltisa.lan',
            'Brico Depot SA',
        );

        self::assertCount(1, $regles, 'émetteur + dossier corrigés : une règle générale, pas deux');
        self::assertSame('dossier', $regles[0]['champ']);
        self::assertSame('', $regles[0]['motif']);
        self::assertSame('Brico Dépôt SA', $regles[0]['emetteur']);
        self::assertSame('01 Fournisseurs/Brico Dépôt', $regles[0]['valeur']);
    }

    public function testAucunMotifNeColleUnNumeroDeFacture(): void
    {
        self::assertSame('', ReglesCorrection::motifSuggere(
            "Meier GmbH\nFACTURE N° W-S19\nDate : 25.01.2026\nTotal TTC CHF 620.00\n",
            'Meier GmbH',
            '01 Fournisseurs/Meier/2026',
        ), 'ni le numéro de facture ni la date ne deviennent un motif');
        self::assertSame('tribunal', mb_strtolower(ReglesCorrection::motifSuggere(
            "Tartampion SA\nService du contentieux\nConcerne : recours devant le tribunal\n",
            'Tartampion SA',
            'Tribunal',
        ), 'UTF-8'), 'un mot de la valeur corrigée réellement lu reste un motif valable');
    }

    public function testUneValidationSansEtiquettesNeCreeAucuneRegleDeRetrait(): void
    {
        $suffixe = bin2hex(random_bytes(4));
        $emetteurs = new Emetteurs($this->config);
        $emetteurs->memoriser('Brico Depot SA');
        (new Correspondances($this->config))->ajouter([
            'champ' => 'dossier',
            'algorithme' => Correspondance::LITTERAL,
            'motif' => '',
            'valeur' => '01 Fournisseurs/Brico Depot',
            'emetteur' => 'Brico Depot SA',
            'insensible' => true,
        ], 'apprentissage');

        $depot = new DepotFichiers($this->config);
        $source = sys_get_temp_dir() . '/gedv2-sans-parasite-' . $suffixe . '.pdf';
        file_put_contents($source, '%PDF-1.4 facture synthétique');
        $titre = 'Facture W-S23-' . $suffixe;
        $id = $depot->deposer($source, [
            'titre' => $titre, 'type' => 'Facture', 'emetteur' => 'Brico Depot SA',
            'date' => '2026-01-25', 'statut' => 'a_controler',
            'etiquettes' => ['Achat', 'Brico Depot SA', 'Filtre'],
            'dossier' => '01 Fournisseurs/Brico Depot',
            'texte' => "Brico Depot SA\nFacture N° W-S23\nTotal TTC CHF 620.00\n",
            'classement' => ['source' => 'regle', 'confiance' => 0.5, 'preuve' => 'règle apprise'],
        ]);
        $this->documentsCrees[] = $id;

        (new ATraiter($this->config, $this->pdo, $depot))->valider($id, [
            'titre' => $titre, 'type' => 'Facture', 'emetteur' => 'Brico Dépôt SA',
            'date' => '2026-01-25', 'dossier' => '01 Fournisseurs/Brico Dépôt',
            'retenir_regle' => '1', 'portee' => 'emetteur', 'regle_motif' => '',
        ], 'catherine@waeltisa.lan');

        $relues = (new Correspondances($this->config))->regles();
        self::assertCount(1, $relues, 'la règle apprise est fusionnée, aucune règle parasite');
        self::assertSame('dossier', $relues[0]['champ']);
        self::assertSame('01 Fournisseurs/Brico Dépôt', $relues[0]['valeur']);
        self::assertSame('Brico Dépôt SA', $relues[0]['emetteur']);
        self::assertSame('', $relues[0]['motif']);
        self::assertSame([], array_values(array_filter($relues,
            static fn (array $r): bool => $r['champ'] === 'etiquettes')), 'aucun retrait d’étiquette inventé');

        $apres = $depot->fiche($id);
        self::assertNotNull($apres);
        $meta = is_string($apres['meta'] ?? null) ? (json_decode((string) $apres['meta'], true) ?: []) : (array) ($apres['meta'] ?? []);
        self::assertSame(['Achat', 'Brico Depot SA', 'Filtre'], $meta['etiquettes'] ?? null,
            'une validation sans champ étiquettes conserve les étiquettes existantes');
    }
}
