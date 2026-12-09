<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientIaNul;
use Ged\Classement\ClasseurGed;
use Ged\Classement\Correspondance;
use Ged\Classement\Correspondances;
use Ged\Classement\Corrections;
use Ged\Classement\Habitudes;
use Ged\Classement\ReglesClassement;
use Ged\Classement\Reproposition;
use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Registre;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot v5-suggestion-regles : une correction HUMAINE devient une règle explicite
 * (condition émetteur + mot, résultat corrigé), elle prime sur l'habitude et l'IA, elle
 * s'applique aux pièces suivantes et ré-propose — sans ranger — les pièces encore dans
 * « À traiter ». Une étiquette retirée reste retirée. Données fictives uniquement.
 */
#[Group('lent')]
final class SuggestionReglesTest extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
        // Les pièces déposées par un test ne doivent pas fuir vers le suivant.
        $this->pdo->exec('DROP TABLE IF EXISTS document_deplacements, document_versions, documents');
        SchemaSocle::installer($this->pdo);
        // Le type corrigé du scénario fait partie de la nomenclature du fonds de test (aucune
        // modification de la nomenclature d'Olivier : c'est le fonds de test qui le déclare).
        try {
            (new \Ged\Socle\Nomenclature($this->config))->ajouter('Tribunal');
        } catch (\RuntimeException) {
            // déjà présent
        }
        $this->viderCorrespondances();
    }

    private function viderCorrespondances(): void
    {
        $dossier = rtrim($this->config->chemin('STORAGE_ROOT', 'storage/documents'), '/') . '/.ged';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        @unlink($dossier . '/correspondances.json');
        Registre::oublier();
    }

    private const TEXTE_TRIBUNAL = "Tartampion SA\nService du contentieux\n"
        . "Concerne : recours devant le tribunal\nDécision du 12.03.2026\n";

    private const TEXTE_SANS_TRIBUNAL = "Tartampion SA\nService du contentieux\n"
        . "Facture n° 2026-77\nDate : 15.04.2026\nTotal TTC CHF 120.00\n";

    /**
     * @param list<string> $etiquettes
     * @return array{type:string, dossier:string, etiquettes:list<string>}
     */
    private function avant(string $type = 'Fournisseur', array $etiquettes = ['Urgent']): array
    {
        return ['type' => $type, 'dossier' => '2026/Fournisseur/Tartampion_SA', 'etiquettes' => $etiquettes];
    }

    /**
     * @param list<string> $etiquettes
     * @return array{type:string, dossier:string, etiquettes:list<string>}
     */
    private function apres(string $type = 'Tribunal', array $etiquettes = ['Urgent']): array
    {
        return ['type' => $type, 'dossier' => '2026/Tribunal/Tartampion_SA', 'etiquettes' => $etiquettes];
    }

    public function testUneCorrectionCreeUneRegleAvecSaConditionEtSonMotif(): void
    {
        $regles = (new Corrections($this->config))->retenir(
            self::TEXTE_TRIBUNAL,
            'Tartampion SA',
            $this->avant(),
            $this->apres(),
            null,
            'OPO',
        );

        self::assertCount(2, $regles, 'le type ET le dossier corrigés donnent deux règles');
        $type = $regles[0];
        self::assertSame('type', $type['champ']);
        self::assertSame('Tartampion SA', $type['emetteur']);
        self::assertSame('tribunal', mb_strtolower($type['motif'], 'UTF-8'));
        self::assertSame('Tribunal', $type['valeur']);
        self::assertSame('OPO', $type['auteur']);
        self::assertNotSame('', $type['cree_le']);
        self::assertSame([], $type['desactive_le'] === null ? [] : [$type['desactive_le']]);
        self::assertTrue($type['actif']);

        $relues = (new Correspondances($this->config))->regles();
        self::assertCount(2, $relues);
        self::assertSame('tribunal', mb_strtolower($relues[0]['motif'], 'UTF-8'));
        self::assertSame('Tartampion SA', $relues[0]['emetteur']);
    }

    public function testLaDateDUneRegleEstAfficheeEnHeureSuisse(): void
    {
        (new Correspondances($this->config))->ajouter([
            'champ' => 'type',
            'algorithme' => Correspondance::LITTERAL,
            'motif' => 'tribunal',
            'valeur' => 'Tribunal',
            'emetteur' => 'Tartampion SA',
            'cree_le' => '2026-01-15T23:30:00+00:00',
        ], 'OPO');

        $lignes = (new ReglesClassement($this->config, $this->pdo))->lister();

        self::assertSame('16.01.2026 00:30', $lignes[0]['cree_le_affiche'],
            'la date est stockée en UTC et affichée en heure suisse');
    }

    public function testLaPieceSuivanteDeLÉmetteurEtDuMotSuitLaRegle(): void
    {
        (new Corrections($this->config))->retenir(
            self::TEXTE_TRIBUNAL,
            'Tartampion SA',
            $this->avant(),
            $this->apres(),
            null,
            'OPO',
        );

        $r = (new ClasseurGed($this->config, $this->pdo, new ClientIaNul()))->proposer(self::TEXTE_TRIBUNAL, [], 'piece-2.pdf');

        self::assertSame('Tartampion SA', \Ged\Classement\Regles::lireEmetteur(self::TEXTE_TRIBUNAL, '', [], []));
        self::assertNotNull((new Correspondances($this->config))->pourChamp(self::TEXTE_TRIBUNAL, 'type', 'Tartampion SA'));
        self::assertSame('Tribunal', $r['type']);
        self::assertSame('correspondance', $r['source']);
        self::assertStringContainsString('règle', (string) $r['preuve']);
        self::assertStringContainsString('tribunal', mb_strtolower((string) $r['preuve'], 'UTF-8'));
        $suggestions = $r['suggestions'];
        $type = array_values(array_filter($suggestions, static fn (array $s): bool => $s['champ'] === 'type'))[0];
        self::assertStringContainsString('règle', $type['raison']);
        self::assertStringContainsString('tribunal', mb_strtolower($type['raison'], 'UTF-8'));
    }

    public function testUnePieceSansLeMotNeSuitPasLaRegle(): void
    {
        (new Corrections($this->config))->retenir(
            self::TEXTE_TRIBUNAL,
            'Tartampion SA',
            $this->avant(),
            $this->apres(),
            null,
            'OPO',
        );

        $r = (new ClasseurGed($this->config, $this->pdo, new ClientIaNul()))->proposer(self::TEXTE_SANS_TRIBUNAL, [], 'piece-3.pdf');

        self::assertNotSame('Tribunal', $r['type'], 'sans le mot « tribunal », la règle ne touche pas la pièce');
        self::assertNotSame('correspondance', $r['source']);
    }

    public function testUneRegleExplicitePrimeSurUneHabitude(): void
    {
        $habitudes = new Habitudes($this->pdo);
        foreach (['p1', 'p2', 'p3'] as $ref) {
            $habitudes->retenirChoix('Tartampion SA', Habitudes::CHAMP_TYPE, 'Fournisseur', $ref);
        }
        self::assertNotNull($habitudes->habitude('Tartampion SA', Habitudes::CHAMP_TYPE), 'pré-requis : habitude formée');

        (new Corrections($this->config))->retenir(
            self::TEXTE_TRIBUNAL,
            'Tartampion SA',
            $this->avant(),
            $this->apres(),
            null,
            'OPO',
        );

        $r = (new ClasseurGed($this->config, $this->pdo, new ClientIaNul()))->proposer(self::TEXTE_TRIBUNAL, [], 'piece-4.pdf');

        self::assertSame('Tribunal', $r['type'], 'la règle explicite de l’utilisateur gagne sur l’habitude');
        self::assertSame('correspondance', $r['source']);
    }

    public function testRetirerUneEtiquetteSuggereeDevientUneRegleDeRetrait(): void
    {
        $regles = (new Corrections($this->config))->retenir(
            self::TEXTE_TRIBUNAL,
            'Tartampion SA',
            ['type' => 'Tribunal', 'dossier' => '2026/Tribunal/Tartampion_SA', 'etiquettes' => ['Urgent', 'Tribunal']],
            ['type' => 'Tribunal', 'dossier' => '2026/Tribunal/Tartampion_SA', 'etiquettes' => ['Tribunal']],
            null,
            'OPO',
        );

        self::assertCount(1, $regles);
        self::assertSame('etiquettes', $regles[0]['champ']);
        self::assertSame('retirer', $regles[0]['action']);
        self::assertSame('Urgent', $regles[0]['valeur']);

        $habitudes = new Habitudes($this->pdo);
        foreach (['p1', 'p2', 'p3'] as $ref) {
            $habitudes->retenirChoix('Tartampion SA', Habitudes::CHAMP_ETIQUETTES, 'Urgent', $ref);
        }

        $r = (new ClasseurGed($this->config, $this->pdo, new ClientIaNul()))->proposer(self::TEXTE_TRIBUNAL, [], 'piece-5.pdf');

        self::assertNotContains('Urgent', $r['etiquettes'], 'la règle de retrait gagne sur l’habitude');
    }

    public function testUneRegleDesactiveeNeSAppliquePlusEtResteTracee(): void
    {
        $regles = (new Corrections($this->config))->retenir(
            self::TEXTE_TRIBUNAL,
            'Tartampion SA',
            $this->avant(),
            $this->apres(),
            null,
            'OPO',
        );
        $id = (string) $regles[0]['id'];
        $correspondances = new Correspondances($this->config);
        self::assertTrue($correspondances->desactiver($id, 'OPO'));
        $relue = array_values(array_filter($correspondances->regles(), static fn (array $r): bool => $r['id'] === $id))[0];
        self::assertFalse($relue['actif']);
        self::assertNotSame('', (string) $relue['desactive_le'], 'la désactivation est datée');

        $r = (new ClasseurGed($this->config, $this->pdo, new ClientIaNul()))->proposer(self::TEXTE_TRIBUNAL, [], 'piece-6.pdf');
        self::assertNotSame('correspondance', $r['source']);
    }

    public function testLesPiecesEncoreATraiterSontReproposeesSansEtreRangees(): void
    {
        $depot = new DepotFichiers($this->config);
        $src = sys_get_temp_dir() . '/gedv2-regle-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($src, self::TEXTE_TRIBUNAL);
        $id = $depot->deposer($src, [
            'titre' => 'Pièce à reproposer', 'type' => 'Fournisseur', 'emetteur' => 'Tartampion SA',
            'date' => '2026-03-12', 'statut' => 'a_controler', 'texte' => self::TEXTE_TRIBUNAL,
            'classement' => ['source' => 'regle', 'confiance' => 0.5, 'preuve' => 'suggestion initiale'],
        ]);
        @unlink($src);
        $avant = $depot->fiche($id);
        self::assertNotNull($avant);
        $cheminAvant = (string) $avant['chemin_relatif'];
        self::assertSame('a_controler', (string) ($depot->fiche($id)['statut'] ?? ''));

        (new Corrections($this->config))->retenir(
            self::TEXTE_TRIBUNAL,
            'Tartampion SA',
            $this->avant(),
            $this->apres(),
            null,
            'OPO',
        );
        $touchees = (new Reproposition($this->config, $this->pdo))->appliquerAuxAControler('OPO');

        self::assertSame(1, $touchees);
        $apres = $depot->fiche($id);
        self::assertNotNull($apres);
        $metaApres = is_string($apres['meta'] ?? null) ? (json_decode((string) $apres['meta'], true) ?: []) : (array) ($apres['meta'] ?? []);
        self::assertSame('Tribunal', (string) ($metaApres['type'] ?? ''), 'la proposition du dossier est corrigée');
        self::assertSame('correspondance', (string) ($metaApres['classement']['source'] ?? ''));
        self::assertSame('a_controler', (string) ($apres['statut'] ?? ''), 'ré-proposer ne range jamais');
        self::assertSame($cheminAvant, (string) ($apres['chemin_relatif'] ?? ''), 'aucun déplacement de fichier');

        $admin = new ReglesClassement($this->config, $this->pdo);
        $lignes = $admin->lister();
        self::assertNotEmpty($lignes);
        self::assertGreaterThanOrEqual(1, array_sum(array_map(static fn (array $l): int => (int) $l['pieces_touchees'], $lignes)));
    }

    public function testLeTestABlancCompteLesPiecesSansLesModifier(): void
    {
        $depot = new DepotFichiers($this->config);
        $src = sys_get_temp_dir() . '/gedv2-regle-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($src, self::TEXTE_TRIBUNAL);
        $id = $depot->deposer($src, [
            'titre' => 'Pièce essai', 'type' => 'Fournisseur', 'emetteur' => 'Tartampion SA',
            'statut' => 'a_controler', 'texte' => self::TEXTE_TRIBUNAL,
        ]);
        @unlink($src);
        $regles = (new Corrections($this->config))->retenir(
            self::TEXTE_TRIBUNAL,
            'Tartampion SA',
            $this->avant(),
            $this->apres(),
            null,
            'OPO',
        );

        $essai = (new ReglesClassement($this->config, $this->pdo))->tester((string) $regles[0]['id']);

        self::assertSame(1, $essai['pieces']);
        self::assertSame('Fournisseur', (string) ($depot->fiche($id)['type'] ?? ''), 'l’essai à blanc ne modifie rien');
    }
}
