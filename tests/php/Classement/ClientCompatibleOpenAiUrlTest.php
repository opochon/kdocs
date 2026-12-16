<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Classement\ConfigurationIa;
use Ged\Config;
use PHPUnit\Framework\TestCase;

/**
 * HE-060 / niveau 1 : le client « compatible OpenAI » complète le point d'entrée. La configuration
 * porte la BASE (`http://hôte:port/v1`) ; sans ce complément la requête partait sur `/v1`, le service
 * répondait 404 et le classeur croyait l'IA indisponible — c'est ce qui a masqué le llama.cpp de la
 * GMKtec pendant tout le chantier. Aucun réseau : le transport est injecté.
 */
final class ClientCompatibleOpenAiUrlTest extends TestCase
{
    public function testLePointDEntreeChatCompletionsEstCompleteDepuisLaBase(): void
    {
        $vues = [];
        $transport = static function (string $url, array $entetes, string $corps, int $delai) use (&$vues): array {
            $vues[] = $url;

            return ['code' => 200, 'corps' => (string) json_encode([
                'choices' => [['message' => ['content' => '{"type":"Facture","emetteur":"Bricolux","date":"2026-01-05"}']]],
            ])];
        };
        $client = new ClientCompatibleOpenAi(
            new Config(dirname(__DIR__, 3)),
            new ConfigurationIa('http://127.0.0.1:9091/v1', 'qwen3-30b-a3b', 'cle'),
            $transport,
        );

        $reponse = $client->classer('FACTURE N° 1 - Bricolux', 'facture.pdf', ['Facture', 'Contrat']);

        self::assertSame(['http://127.0.0.1:9091/v1/chat/completions'], $vues);
        self::assertNotNull($reponse);
        self::assertSame('Facture', $reponse->type);
    }

    public function testUnPointDEntreeDejaCompletNEstPasDouble(): void
    {
        $vues = [];
        $transport = static function (string $url) use (&$vues): array {
            $vues[] = $url;

            return ['code' => 200, 'corps' => '{"choices":[{"message":{"content":"{\"type\":\"Contrat\"}"}}]}'];
        };
        $client = new ClientCompatibleOpenAi(
            new Config(dirname(__DIR__, 3)),
            new ConfigurationIa('http://127.0.0.1:9091/v1/chat/completions', 'qwen3-30b-a3b'),
            $transport,
        );

        $client->classer('CONTRAT de bail', 'contrat.pdf', ['Facture', 'Contrat']);

        self::assertSame(['http://127.0.0.1:9091/v1/chat/completions'], $vues);
    }

    /**
     * La décision du 08.12.2026 configure `IA_URL=http://hôte:port/v1/chat/completions` : la sonde
     * de disponibilité doit viser `/v1/models`, jamais `/v1/chat/completions/models` (404).
     */
    public function testLaSondeModelesRetireLeCheminChatCompletions(): void
    {
        self::assertSame(
            'http://127.0.0.1:9091/v1/models',
            ClientCompatibleOpenAi::pointEntreeModeles('http://127.0.0.1:9091/v1/chat/completions'),
        );
        self::assertSame(
            'http://127.0.0.1:9091/v1/models',
            ClientCompatibleOpenAi::pointEntreeModeles('http://127.0.0.1:9091/v1/chat/completions/'),
        );
        self::assertSame(
            'http://127.0.0.1:9091/v1/models',
            ClientCompatibleOpenAi::pointEntreeModeles('http://127.0.0.1:9091/v1'),
        );
    }
}
