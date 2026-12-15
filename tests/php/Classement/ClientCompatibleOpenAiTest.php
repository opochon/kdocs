<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Config;
use PHPUnit\Framework\TestCase;

/**
 * Point 3 : un seul client générique compatible OpenAI. La configuration porte l'adresse, le modèle,
 * la clé et le délai ; aucun nom de modèle n'est écrit dans le code. Le transport est injecté : ces
 * tests ne touchent jamais le réseau.
 */
final class ClientCompatibleOpenAiTest extends TestCase
{
    private string $url = '';

    protected function setUp(): void
    {
        $this->url = 'http://127.0.0.1:8' . random_int(1000, 9999) . '/v1/chat/completions';
        putenv('IA_URL=' . $this->url);
        putenv('IA_MODELE=modele-local-fictif');
        putenv('IA_CLE=cle-fictive');
        putenv('IA_DELAI=33');
    }

    public function testUnServeurLocalCompatibleOpenAiRendUneReponseLue(): void
    {
        $appels = [];
        $client = ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)),
            function (string $url, array $entetes, string $corps, int $delai) use (&$appels): array {
                $appels[] = compact('url', 'entetes', 'corps', 'delai');
                $json = json_encode([
                    'document_type_name' => 'Facture',
                    'correspondent_name' => 'Atelier Fictif SA',
                    'title' => 'Facture 12',
                    'document_date' => '2026-02-03',
                    'amount' => 120.5,
                    'new_tags' => ['test'],
                    'confidence' => 0.93,
                ], JSON_UNESCAPED_UNICODE);

                return ['code' => 200, 'corps' => (string) json_encode(['choices' => [['message' => ['content' => $json]]]]), 'expire' => false];
            });

        self::assertTrue($client->disponible());
        self::assertSame('modele-local-fictif', $client->modele());
        $reponse = $client->classer("FACTURE 12\nTotal 120.50\n", 'facture.pdf', ['Facture', 'Contrat']);

        self::assertNotNull($reponse);
        self::assertSame('Facture', $reponse->type);
        self::assertSame('Atelier Fictif SA', $reponse->emetteur);
        self::assertSame(120.5, $reponse->montant);
        self::assertCount(1, $appels);
        self::assertSame($this->url, $appels[0]['url']);
        self::assertSame(33, $appels[0]['delai']);
        self::assertContains('Authorization: Bearer cle-fictive', $appels[0]['entetes']);
        $requete = json_decode($appels[0]['corps'], true);
        self::assertSame('modele-local-fictif', $requete['model']);
        self::assertGreaterThanOrEqual(2500, $requete['max_tokens'],
            'le raisonnement séparé du modèle doit tenir dans max_tokens avant le JSON final');
    }

    public function testLeContenuUtilePrimeSurLeRaisonnementSepare(): void
    {
        $client = ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)),
            static function (): array {
                $contenu = json_encode([
                    'document_type_name' => 'Facture',
                    'correspondent_name' => 'Atelier Fictif SA',
                    'title' => 'Facture 12',
                    'document_date' => '2026-02-03',
                    'amount' => 120.5,
                    'new_tags' => [],
                    'confidence' => 0.93,
                ], JSON_UNESCAPED_UNICODE);

                return ['code' => 200, 'corps' => (string) json_encode(['choices' => [['message' => [
                    'content' => $contenu,
                    'reasoning_content' => 'Hésitation : {"document_type_name":"Contrat","correspondent_name":"Autre"}',
                ]]]]), 'expire' => false];
            });

        $reponse = $client->classer('FACTURE 12', 'facture.pdf', ['Facture', 'Contrat']);

        self::assertNotNull($reponse);
        self::assertSame('Facture', $reponse->type, 'content prime sur le raisonnement séparé');
        self::assertSame(120.5, $reponse->montant);
    }

    public function testUnContenuVideRetombeSurLeDernierJsonDuRaisonnement(): void
    {
        $client = ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)),
            static function (): array {
                $raisonnement = "Brouillon initial : {\"document_type_name\":\"Contrat\",\"correspondent_name\":\"Brouillon SA\",\"title\":\"brouillon\"}\n"
                    . "Après réflexion, réponse finale :\n```json\n"
                    . (string) json_encode([
                        'document_type_name' => 'Facture',
                        'correspondent_name' => 'Atelier Fictif SA',
                        'title' => 'Avis de prime',
                        'document_date' => '2026-03-03',
                        'amount' => 420.0,
                        'new_tags' => ['Assurance'],
                        'confidence' => 0.9,
                    ], JSON_UNESCAPED_UNICODE)
                    . "\n```\n";

                return ['code' => 200, 'corps' => (string) json_encode(['choices' => [['message' => [
                    'content' => '',
                    'reasoning_content' => $raisonnement,
                ]]]]), 'expire' => false];
            });

        $reponse = $client->classer('AVIS DE PRIME', '109.pdf', ['Facture', 'Police d’assurance']);

        self::assertNotNull($reponse, 'un raisonnement séparé ne doit pas rendre l’IA indisponible');
        self::assertSame('Facture', $reponse->type);
        self::assertSame(420.0, $reponse->montant);
    }

    public function testUneReponseIllisibleNEstPasDevinee(): void
    {
        $client = ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)),
            static fn (): array => ['code' => 200, 'corps' => (string) json_encode(['choices' => [['message' => ['content' => 'pas du JSON']]]]), 'expire' => false]);

        self::assertNull($client->classer('FACTURE 1', 'f.pdf', ['Facture']));
        self::assertFalse($client->aExpire());
    }

    public function testUneErreurHttpSeReplieSansLever(): void
    {
        $client = ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)),
            static fn (): array => ['code' => 503, 'corps' => 'indisponible', 'expire' => false]);

        self::assertNull($client->classer('FACTURE 1', 'f.pdf', ['Facture']));
        self::assertSame(['appels' => 1, 'temps_s' => $client->statistiques()['temps_s']], $client->statistiques());
    }

    public function testUneExpirationEstSignalee(): void
    {
        $client = ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)),
            static fn (): array => ['code' => 0, 'corps' => '', 'expire' => true]);

        self::assertNull($client->classer('FACTURE 1', 'f.pdf', ['Facture']));
        self::assertTrue($client->aExpire());
    }

    public function testSansAdresseNiModeleAucunAppelNEstFait(): void
    {
        putenv('IA_URL');
        putenv('IA_MODELE');
        $appels = 0;
        $client = ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)),
            function () use (&$appels): array {
                $appels++;

                return ['code' => 200, 'corps' => '', 'expire' => false];
            });

        self::assertFalse($client->disponible());
        self::assertSame('', $client->modele(), 'aucun nom de modèle n’est écrit dans le code');
        self::assertNull($client->classer('FACTURE 1', 'f.pdf', ['Facture']));
        self::assertSame(0, $appels);
    }

    public function testLeDelaiParDefautCouvreUnModeleLocalRaisonneur(): void
    {
        self::assertSame(180, ClientCompatibleOpenAi::DELAI_DEFAUT,
            'un modèle local raisonneur dépasse 20 s (~42 s mesurés) : le défaut doit être 180 s');
        $ia = new \Ged\Classement\ConfigurationIa('http://127.0.0.1:8/v1', 'modele-fictif');
        self::assertSame(180, $ia->delai, 'le réglage IA par défaut suit le client');

        putenv('IA_DELAI');
        $appels = [];
        $client = ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)),
            function (string $url, array $entetes, string $corps, int $delai) use (&$appels): array {
                $appels[] = $delai;

                return ['code' => 200, 'corps' => (string) json_encode(['choices' => [['message' => ['content' => '{}']]]]), 'expire' => false];
            });
        $client->classer('FACTURE 1', 'f.pdf', ['Facture']);

        self::assertSame(180, $appels[0] ?? null, 'sans IA_DELAI, le client depuis la configuration utilise 180 s');
    }

    public function testLeRaisonnementSeRegleParChatTemplateKwargs(): void
    {
        $corpsVus = [];
        $transport = function (string $url, array $entetes, string $corps, int $delai) use (&$corpsVus): array {
            $corpsVus[] = json_decode($corps, true, 512, JSON_THROW_ON_ERROR);

            return ['code' => 200, 'corps' => '{"choices":[{"message":{"content":"{}"}}]}', 'expire' => false];
        };

        putenv('IA_RAISONNEMENT=off');
        ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)), $transport)
            ->classer('FACTURE 1', 'f.pdf', ['Facture']);
        putenv('IA_RAISONNEMENT=on');
        ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)), $transport)
            ->classer('FACTURE 1', 'f.pdf', ['Facture']);
        putenv('IA_RAISONNEMENT');
        ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)), $transport)
            ->classer('FACTURE 1', 'f.pdf', ['Facture']);

        self::assertSame(['enable_thinking' => false], $corpsVus[0]['chat_template_kwargs'] ?? null);
        self::assertSame(['enable_thinking' => true], $corpsVus[1]['chat_template_kwargs'] ?? null);
        self::assertArrayNotHasKey('chat_template_kwargs', $corpsVus[2], 'auto laisse le serveur décider');
    }

    public function testLePlafondDeJetonsClassesSeRegleParConfiguration(): void
    {
        $corpsVus = [];
        $transport = function (string $url, array $entetes, string $corps, int $delai) use (&$corpsVus): array {
            $corpsVus[] = json_decode($corps, true, 512, JSON_THROW_ON_ERROR);

            return ['code' => 200, 'corps' => '{"choices":[{"message":{"content":"{}"}}]}', 'expire' => false];
        };

        putenv('IA_MAX_TOKENS=1200');
        ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)), $transport)
            ->classer('FACTURE 1', 'f.pdf', ['Facture']);
        putenv('IA_MAX_TOKENS');
        ClientCompatibleOpenAi::depuisConfig(new Config(dirname(__DIR__, 3)), $transport)
            ->classer('FACTURE 1', 'f.pdf', ['Facture']);

        self::assertSame(1200, $corpsVus[0]['max_tokens'] ?? null);
        self::assertSame(3000, $corpsVus[1]['max_tokens'] ?? null, '3000 reste le défaut raisonneur');
    }

    protected function tearDown(): void
    {
        putenv('IA_URL');
        putenv('IA_MODELE');
        putenv('IA_CLE');
        putenv('IA_DELAI');
        putenv('IA_RAISONNEMENT');
        putenv('IA_MAX_TOKENS');
    }
}
