<?php

declare(strict_types=1);

namespace Ged\Tests\Apprentissage;

use Ged\Classement\ApprentissageRegles\AssistantIa;
use Ged\Classement\ApprentissageRegles\Service;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du connecteur IA FACULTATIF de l'apprentissage : format OpenAI-compatible, aucun appel
 * quand la configuration manque, et usage limité au nommage des groupes que l'analyse statistique
 * ne tranche pas (aucune règle inventée, aucune confirmation modifiée).
 */
final class AssistantIaApprentissageTest extends TestCase
{
    use SupportApprentissage;

    protected function setUp(): void
    {
        $this->setUpApprentissage();
        putenv('IA_URL');
        putenv('IA_MODELE');
        putenv('IA_CLE');
        putenv('IA_DELAI');
    }

    protected function tearDown(): void
    {
        putenv('IA_URL');
        putenv('IA_MODELE');
        putenv('IA_CLE');
        putenv('IA_DELAI');
        $this->tearDownApprentissage();
    }

    public function testSansConfigurationAucunAppelIAEtAnalyseStatistiqueSeule(): void
    {
        $this->corpusAmbigu();
        $appels = 0;
        $ia = AssistantIa::depuisConfig($this->config,
            function () use (&$appels): array {
                $appels++;

                return ['code' => 200, 'corps' => '', 'expire' => false];
            });
        $service = new Service($this->config, null, null, $ia);

        $resultat = $service->analyser('', 'testeur');

        self::assertFalse($ia->disponible());
        self::assertSame(0, $appels, 'aucun appel réseau sans URL et modèle configurés');
        self::assertFalse($resultat['ia']['configuree']);
        self::assertFalse($resultat['ia']['utilisee']);
        self::assertNotEmpty($resultat['groupements'], 'le groupe ambigu reste visible sans IA');
        self::assertSame('statistique', $resultat['groupements'][0]['source']);
        self::assertSame('', $resultat['groupements'][0]['libelle']);
    }

    public function testIAConfigureeEstAppeleePourNommerLeGroupeNonTrancheSansInventerDeRegle(): void
    {
        putenv('IA_URL=http://127.0.0.1:9998/v1');
        putenv('IA_MODELE=modele-apprentissage-fictif');
        putenv('IA_CLE=cle-fictive');
        $this->corpusAmbigu();
        $appels = 0;
        $corpsEnvoyes = [];
        $transport = function (string $url, array $entetes, string $corps, int $delai) use (&$appels, &$corpsEnvoyes): array {
            $appels++;
            $corpsEnvoyes[] = ['url' => $url, 'entetes' => $entetes, 'corps' => $corps, 'delai' => $delai];
            $contenu = (string) json_encode([
                'groupes' => [
                    ['cle' => 'emetteur:ambigu', 'libelle' => 'Factures fournisseur Ambigu'],
                    ['cle' => 'inconnue', 'libelle' => 'Ne doit pas être retenue'],
                ],
            ], JSON_UNESCAPED_UNICODE);
            $reponse = (string) json_encode(['choices' => [['message' => ['content' => $contenu]]]]);

            return ['code' => 200, 'corps' => $reponse, 'expire' => false];
        };
        $ia = AssistantIa::depuisConfig($this->config, $transport);
        $service = new Service($this->config, null, null, $ia);

        $resultat = $service->analyser('', 'testeur');

        self::assertTrue($ia->disponible());
        self::assertSame(1, $appels, 'un seul appel borne pour tous les groupes non tranchés');
        self::assertSame('http://127.0.0.1:9998/v1/chat/completions', $corpsEnvoyes[0]['url']);
        self::assertContains('Authorization: Bearer cle-fictive', $corpsEnvoyes[0]['entetes']);
        self::assertStringContainsString('emetteur:ambigu', $corpsEnvoyes[0]['corps']);
        self::assertStringContainsString('modele-apprentissage-fictif', $corpsEnvoyes[0]['corps']);
        self::assertTrue($resultat['ia']['utilisee']);
        self::assertSame([], $resultat['analyse']['regles'], 'l’IA ne crée aucune règle');
        $groupe = null;
        foreach ($resultat['groupements'] as $candidat) {
            if (($candidat['cle'] ?? '') === 'emetteur:ambigu') {
                $groupe = $candidat;
            }
        }
        self::assertNotNull($groupe);
        self::assertSame('Factures fournisseur Ambigu', $groupe['libelle']);
        self::assertSame('ia', $groupe['source']);
    }

    public function testAucunAppelIAQuandLAnalyseStatistiqueAToutTranche(): void
    {
        putenv('IA_URL=http://127.0.0.1:9998/v1');
        putenv('IA_MODELE=modele-apprentissage-fictif');
        $this->ecrirePiece('Impots/avis-alpha-1.pdf', [
            'type' => 'Avis d’impôt', 'emetteur' => 'Alpha', 'date' => '2024-03-01', 'texte' => 'Avis Alpha 1',
        ]);
        $this->ecrirePiece('Impots/avis-alpha-2.pdf', [
            'type' => 'Avis d’impôt', 'emetteur' => 'Alpha', 'date' => '2025-03-01', 'texte' => 'Avis Alpha 2',
        ]);
        $this->ecrirePiece('Impots/avis-beta-1.pdf', [
            'type' => 'Avis d’impôt', 'emetteur' => 'Beta', 'date' => '2024-04-01', 'texte' => 'Avis Beta 1',
        ]);
        $this->ecrirePiece('Impots/avis-beta-2.pdf', [
            'type' => 'Avis d’impôt', 'emetteur' => 'Beta', 'date' => '2025-04-01', 'texte' => 'Avis Beta 2',
        ]);
        $appels = 0;
        $ia = AssistantIa::depuisConfig($this->config,
            function () use (&$appels): array {
                $appels++;

                return ['code' => 200, 'corps' => '', 'expire' => false];
            });
        $service = new Service($this->config, null, null, $ia);

        $resultat = $service->analyser('', 'testeur');

        self::assertSame(0, $appels, 'aucun groupe ambigu : l’IA n’est pas appelée');
        self::assertFalse($resultat['ia']['utilisee']);
        self::assertSame([], $resultat['analyse']['groupements']);
        self::assertNotEmpty($resultat['analyse']['regles']);
    }

    public function testUneReponseIllisibleNEmpechePasLAnalyse(): void
    {
        putenv('IA_URL=http://127.0.0.1:9998/v1');
        putenv('IA_MODELE=modele-apprentissage-fictif');
        $this->corpusAmbigu();
        $ia = AssistantIa::depuisConfig($this->config,
            static fn (): array => ['code' => 200, 'corps' => (string) json_encode([
                'choices' => [['message' => ['content' => 'pas du JSON']]],
            ]), 'expire' => false]);
        $service = new Service($this->config, null, null, $ia);

        $resultat = $service->analyser('', 'testeur');

        self::assertNotEmpty($resultat['groupements']);
        self::assertSame('', $resultat['groupements'][0]['libelle'], 'une réponse illisible ne devine rien');
    }
}
