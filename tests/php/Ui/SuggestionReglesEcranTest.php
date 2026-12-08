<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Corrections;
use Ged\Classement\Habitudes;
use Ged\Classement\ReglesClassement;
use Ged\Kernel;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Etiquettes;
use Ged\Socle\Nomenclature;
use Ged\Socle\Registre;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\ATraiter;
use Ged\Ui\Vue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracles d'écran du lot v5-suggestion-regles : le bloc « Suggéré » montre la catégorie, le dossier
 * et les étiquettes avec leur raison ; le dialogue « Retenir comme règle ? » est pré-rempli ; l'écran
 * Métadonnées › Règles de classement liste les règles avec auteur, date et pièces touchées.
 * Données fictives uniquement.
 */
#[Group('lent')]
final class SuggestionReglesEcranTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $dossier = rtrim($this->config->chemin('STORAGE_ROOT', 'storage/documents'), '/') . '/.ged';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        @unlink($dossier . '/correspondances.json');
        Registre::oublier();
        (new Nomenclature($this->config))->assurer();
        try {
            (new Nomenclature($this->config))->ajouter('Tribunal');
        } catch (\RuntimeException) {
            // déjà présent
        }
        try {
            (new Etiquettes($this->config))->ajouter('Urgent');
        } catch (\RuntimeException) {
            // déjà présent
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    private const TEXTE = "Tartampion SA\nService du contentieux\n"
        . "Concerne : recours devant le tribunal\nDate : 12.03.2026\n";

    private function deposerPiece(): int
    {
        $src = sys_get_temp_dir() . '/gedv2-ecran-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($src, self::TEXTE);
        $id = (new DepotFichiers($this->config))->deposer($src, [
            'titre' => 'Recours Tartampion', 'type' => 'Fournisseur', 'emetteur' => 'Tartampion SA',
            'date' => '2026-03-12', 'statut' => 'a_controler', 'texte' => self::TEXTE, 'etiquettes' => ['Urgent'],
            'classement' => ['source' => 'regle', 'confiance' => 0.5, 'preuve' => 'contenu : « fournisseur »',
                'suggestions' => [
                    ['champ' => 'type', 'libelle' => 'Catégorie', 'valeur' => 'Fournisseur', 'source' => 'regle',
                        'raison' => 'contenu : « fournisseur »'],
                    ['champ' => 'dossier', 'libelle' => 'Dossier', 'valeur' => '2026/Fournisseur/Tartampion_SA',
                        'source' => 'habitude', 'raison' => 'habitude : 4 pièces de Tartampion SA rangées ainsi'],
                    ['champ' => 'etiquettes', 'libelle' => 'Étiquettes', 'valeur' => 'Urgent', 'valeurs' => ['Urgent'],
                        'source' => 'ia', 'raison' => 'IA : étiquettes proposées', 'raisons' => ['Urgent' => 'IA : étiquettes proposées']],
                ]],
        ]);
        @unlink($src);

        return $id;
    }

    private function rendreATraiter(int $id): string
    {
        $donnees = (new ATraiter($this->config, $this->pdo))->donnees(['doc' => $id], 'jeton-csrf');

        return (new Vue(dirname(__DIR__, 3) . '/templates'))->html('ecrans/a-traiter.twig',
            $donnees + ['ecran' => 'a-traiter', 'csp_nonce' => 'nonce-test']);
    }

    public function testLeBlocSuggereMontreChaqueValeurAvecSaRaison(): void
    {
        $id = $this->deposerPiece();
        $html = $this->rendreATraiter($id);

        self::assertStringContainsString('data-testid="bloc-suggere"', $html);
        self::assertStringContainsString('data-testid="suggestion-type"', $html);
        self::assertStringContainsString('data-testid="suggestion-dossier"', $html);
        self::assertStringContainsString('data-testid="suggestion-etiquettes"', $html);
        self::assertMatchesRegularExpression('/data-testid="raison-type"[^>]*>[^<]*contenu : « fournisseur »/u', $html);
        self::assertMatchesRegularExpression('/data-testid="raison-dossier"[^>]*>[^<]*habitude : 4 pièces/u', $html);
        self::assertMatchesRegularExpression('/data-testid="raison-etiquettes"[^>]*>[^<]*IA : étiquettes/u', $html);
    }

    public function testLeDialogueDeRegleEstPreRempliEtCocheParDefaut(): void
    {
        $id = $this->deposerPiece();
        $html = $this->rendreATraiter($id);

        self::assertStringContainsString('data-testid="dialogue-regle"', $html);
        self::assertMatchesRegularExpression('/<input[^>]*checked[^>]*data-testid="regle-retenir"/u', $html);
        self::assertMatchesRegularExpression('/<input[^>]*value="Tartampion SA"[^>]*data-testid="regle-condition-emetteur"/u', $html);
        self::assertMatchesRegularExpression('/<input[^>]*value="[^"]*tribunal[^"]*"[^>]*data-testid="regle-motif"/iu', $html);
        self::assertStringContainsString('data-testid="champ-dossier"', $html);
        self::assertStringContainsString('data-testid="champ-etiquettes"', $html);
        self::assertStringContainsString('data-testid="etiquettes-connues"', $html);
    }

    public function testLAnnuaireDesEtiquettesAlimenteLAutocompletion(): void
    {
        $id = $this->deposerPiece();
        $donnees = (new ATraiter($this->config, $this->pdo))->donnees(['doc' => $id], 'jeton-csrf');

        self::assertContains('Urgent', $donnees['etiquettes_connues']);
    }

    public function testLEcranDesReglesDeClassementListeEtCompte(): void
    {
        (new Corrections($this->config))->retenir(self::TEXTE, 'Tartampion SA',
            ['type' => 'Fournisseur', 'dossier' => '2026/Fournisseur/Tartampion_SA', 'etiquettes' => ['Urgent']],
            ['type' => 'Tribunal', 'dossier' => '2026/Tribunal/Tartampion_SA', 'etiquettes' => ['Urgent']],
            null, 'OPO');
        $donnees = (new \Ged\Socle\EcranMetadonnees($this->config))->donnees(['onglet' => 'regles-classement'], 'jeton-csrf');
        $html = (new Vue(dirname(__DIR__, 3) . '/templates'))->html('ecrans/metadonnees.twig',
            $donnees + ['ecran' => 'metadonnees', 'csp_nonce' => 'nonce-test']);

        self::assertSame('regles-classement', $donnees['onglet']);
        self::assertStringContainsString('data-testid="onglet-regles-classement"', $html);
        self::assertStringContainsString('data-testid="regles-classement"', $html);
        self::assertStringContainsString('data-testid="regles-classement-liste"', $html);
        self::assertCount(2, $donnees['reglesClassement']);
        $condition = $donnees['reglesClassement'][0]['condition'];
        self::assertStringContainsString('émetteur = Tartampion SA', $condition);
        self::assertStringContainsString('tribunal', mb_strtolower($condition, 'UTF-8'));
        self::assertSame('OPO', $donnees['reglesClassement'][0]['auteur']);
        self::assertMatchesRegularExpression('/data-testid="regle-classement-pieces-[^"]+"/u', $html);
    }

    public function testDesactiverUneRegleEstDateEtNeLaSupprimePas(): void
    {
        $regles = (new Corrections($this->config))->retenir(self::TEXTE, 'Tartampion SA',
            ['type' => 'Fournisseur', 'dossier' => '', 'etiquettes' => []],
            ['type' => 'Tribunal', 'dossier' => '', 'etiquettes' => []], null, 'OPO');
        $id = (string) $regles[0]['id'];
        $admin = new ReglesClassement($this->config, $this->pdo);
        self::assertTrue($admin->desactiver($id, 'OPO'));
        $lignes = $admin->lister();
        $ligne = array_values(array_filter($lignes, static fn (array $l): bool => $l['id'] === $id))[0];
        self::assertFalse($ligne['actif']);
        self::assertNotNull($ligne['desactive_le']);
        self::assertCount(1, $lignes, 'la règle reste dans la liste, désactivée');
    }

    public function testLeTestABlancDuneRegleRendUnCompteSansModifierLaPiece(): void
    {
        $idPiece = $this->deposerPiece();
        $regles = (new Corrections($this->config))->retenir(self::TEXTE, 'Tartampion SA',
            ['type' => 'Fournisseur', 'dossier' => '', 'etiquettes' => []],
            ['type' => 'Tribunal', 'dossier' => '', 'etiquettes' => []], null, 'OPO');
        $essai = (new ReglesClassement($this->config, $this->pdo))->tester((string) $regles[0]['id']);
        self::assertSame(1, $essai['pieces']);
        $fiche = (new DepotFichiers($this->config))->fiche($idPiece);
        self::assertSame('Fournisseur', (string) ($fiche['type'] ?? ''));
    }

    public function testUneCorrectionValideeAvecRetenirRegleCreeLaRegleEtReproposeLesPieces(): void
    {
        $idPiece = $this->deposerPiece();
        $atraiter = new ATraiter($this->config, $this->pdo);
        $atraiter->valider($idPiece, [
            'type' => 'Tribunal', 'emetteur' => 'Tartampion SA', 'date' => '2026-03-12',
            'titre' => 'Recours Tartampion', 'etiquettes' => 'Urgent',
            'dossier' => '2026/Tribunal/Tartampion_SA',
            'retenir_regle' => '1', 'regle_motif' => 'tribunal',
        ], 'OPO');

        $regles = (new ReglesClassement($this->config, $this->pdo))->lister();
        self::assertCount(2, $regles, 'le type et le dossier corrigés donnent deux règles');
        $type = array_values(array_filter($regles, static fn (array $r): bool => $r['champ'] === 'type'))[0];
        self::assertSame('Tribunal', $type['valeur']);
        self::assertSame('OPO', $type['auteur']);
        $fiche = (new DepotFichiers($this->config))->fiche($idPiece);
        self::assertSame('valide', (string) ($fiche['statut'] ?? ''), 'la pièce corrigée est validée');
    }

    public function testLaRouteDesReglesDesactiveEtTesteSansSupprimer(): void
    {
        $regles = (new Corrections($this->config))->retenir(self::TEXTE, 'Tartampion SA',
            ['type' => 'Fournisseur', 'dossier' => '', 'etiquettes' => []],
            ['type' => 'Tribunal', 'dossier' => '', 'etiquettes' => []], null, 'OPO');
        $id = (string) $regles[0]['id'];
        $app = Kernel::creer(dirname(__DIR__, 3));

        $desactivation = $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/metadonnees/regle-classement')
            ->withParsedBody(['id' => $id, 'action' => 'desactiver']));
        self::assertSame(303, $desactivation->getStatusCode());
        $ligne = array_values(array_filter((new ReglesClassement($this->config, $this->pdo))->lister(),
            static fn (array $r): bool => $r['id'] === $id))[0];
        self::assertFalse($ligne['actif'], 'la route désactive, elle ne supprime pas');

        $essai = $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/metadonnees/regle-classement')
            ->withParsedBody(['id' => $id, 'action' => 'tester']));
        self::assertSame(303, $essai->getStatusCode());
        self::assertStringContainsString('touchees=', (string) $essai->getHeaderLine('Location'));
    }

    public function testRetirerUneEtiquettePuisRetenirCreeUneRegleDeRetraitPourLesSuivantes(): void
    {
        // La pièce est déposée avec l'étiquette suggérée « Urgent ». L'utilisateur la retire d'un
        // clic : le champ `etiquettes` revient vide et « Retenir comme règle » reste coché.
        $idPiece = $this->deposerPiece();
        (new ATraiter($this->config, $this->pdo))->valider($idPiece, [
            'type' => 'Fournisseur', 'emetteur' => 'Tartampion SA', 'date' => '2026-03-12',
            'titre' => 'Recours Tartampion', 'etiquettes' => '',
            'retenir_regle' => '1', 'regle_motif' => 'tribunal',
        ], 'OPO');

        $regles = (new ReglesClassement($this->config, $this->pdo))->lister();
        $retrait = array_values(array_filter($regles, static fn (array $r): bool => $r['champ'] === 'etiquettes'));
        self::assertCount(1, $retrait, 'le retrait d’une étiquette crée une règle de retrait explicite');
        self::assertSame('retirer', $retrait[0]['action']);
        self::assertSame('Urgent', $retrait[0]['valeur']);
        self::assertSame('Tartampion SA', $retrait[0]['emetteur']);
        self::assertSame('OPO', $retrait[0]['auteur']);

        // Même avec une habitude « Urgent » formée, la règle explicite de retrait gagne pour la suite.
        $habitudes = new Habitudes($this->pdo);
        foreach (['p1', 'p2', 'p3'] as $ref) {
            $habitudes->retenirChoix('Tartampion SA', Habitudes::CHAMP_ETIQUETTES, 'Urgent', $ref);
        }
        $suivante = (new ClasseurGed($this->config, $this->pdo, new ClientIaNul()))
            ->proposer(self::TEXTE, [], 'piece-suivante.pdf');
        self::assertNotContains('Urgent', $suivante['etiquettes'],
            'la règle de retrait retire l’étiquette des pièces suivantes');
    }
}
