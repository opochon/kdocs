<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Nuage\AnthropicClient;
use Ged\Classement\Nuage\FabriqueNuage;
use Ged\Classement\Nuage\OpenAiClient;
use Ged\Classement\Nuage\Transport;
use Ged\Config;
use PHPUnit\Framework\TestCase;

/**
 * Point 4 : deux fournisseurs de niveau 2 au choix (Claude Messages API, ChatGPT Chat Completions),
 * aucun réseau réel dans les tests, coût estimé journalisé avec l'appel.
 */
final class ClientNuageTest extends TestCase
{
    public function testClaudeLitUneReponseMessagesEtEstimeLeCout(): void
    {
        $this->configNiveau2('anthropic');
        putenv('IA_NUAGE_COUT_ENTREE=3');
        putenv('IA_NUAGE_COUT_SORTIE=15');
        $transport = new TransportNuageFige('anthropic', [
            'document_type_name' => 'Facture', 'correspondent_name' => 'Atelier Fictif SA',
            'title' => 'Facture experte', 'document_date' => '2026-04-05', 'amount' => 42.0,
            'new_tags' => [], 'confidence' => 0.9,
        ], ['input_tokens' => 1000, 'output_tokens' => 500]);
        $client = new AnthropicClient(new Config(dirname(__DIR__, 3)), $transport);

        self::assertSame('Claude', $client->nom());
        self::assertTrue($client->disponible());
        $reponse = $client->classer('FACTURE 42', ['Facture', 'Contrat']);

        self::assertNotNull($reponse);
        self::assertSame('Facture', $reponse->type);
        self::assertSame(42.0, $reponse->montant);
        self::assertEqualsWithDelta(0.0105, $client->coutDernierAppel(), 0.00001);
        self::assertNotEmpty($transport->appels);
        self::assertContains('x-api-key: cle-fictive', $transport->appels[0]['entetes']);
        self::assertStringContainsString('anthropic-version', implode("\n", $transport->appels[0]['entetes']));
        self::assertSame('modele-nuage-fictif', json_decode($transport->appels[0]['corps'], true)['model']);
    }

    public function testChatGptLitUneReponseChatCompletions(): void
    {
        $this->configNiveau2('openai');
        $transport = new TransportNuageFige('openai', [
            'document_type_name' => 'Contrat', 'correspondent_name' => 'Etude Fictive',
            'title' => 'Contrat', 'document_date' => '2026-04-06', 'amount' => null,
            'new_tags' => ['contrat'], 'confidence' => 0.8,
        ], ['prompt_tokens' => 10, 'completion_tokens' => 20]);
        $client = new OpenAiClient(new Config(dirname(__DIR__, 3)), $transport);

        $reponse = $client->classer('CONTRAT de prestation', ['Facture', 'Contrat']);

        self::assertNotNull($reponse);
        self::assertSame('ChatGPT', $client->nom());
        self::assertSame('Contrat', $reponse->type);
        self::assertContains('Authorization: Bearer cle-fictive', $transport->appels[0]['entetes']);
        self::assertStringContainsString('chat/completions', $transport->appels[0]['url']);
    }

    public function testUneReponseIllisibleRendNullSansLever(): void
    {
        $this->configNiveau2('anthropic');
        $client = new AnthropicClient(new Config(dirname(__DIR__, 3)), new TransportNuageFige('anthropic', null, []));

        self::assertNull($client->classer('du texte', ['Facture']));
    }

    public function testLeNiveau2EstCoupeParDefaut(): void
    {
        putenv('IA_NUAGE=0');
        self::assertNull(FabriqueNuage::client(new Config(dirname(__DIR__, 3))));

        putenv('IA_NUAGE=1');
        putenv('IA_NUAGE_FOURNISSEUR=anthropic');
        self::assertInstanceOf(AnthropicClient::class, FabriqueNuage::client(new Config(dirname(__DIR__, 3))));

        putenv('IA_NUAGE_FOURNISSEUR=openai');
        self::assertInstanceOf(OpenAiClient::class, FabriqueNuage::client(new Config(dirname(__DIR__, 3))));
    }

    private function configNiveau2(string $fournisseur): void
    {
        putenv('IA_NUAGE=1');
        putenv('IA_NUAGE_FOURNISSEUR=' . $fournisseur);
        putenv('IA_NUAGE_URL=' . ($fournisseur === 'openai'
            ? 'https://nuage.invalid/v1/chat/completions'
            : 'https://nuage.invalid/v1/messages'));
        putenv('IA_NUAGE_MODELE=modele-nuage-fictif');
        putenv('IA_NUAGE_CLE=cle-fictive');
        putenv('IA_NUAGE_DELAI=60');
        putenv('IA_NUAGE_COUT_APPEL=0');
    }

    protected function tearDown(): void
    {
        foreach (['IA_NUAGE', 'IA_NUAGE_FOURNISSEUR', 'IA_NUAGE_URL', 'IA_NUAGE_MODELE', 'IA_NUAGE_CLE',
            'IA_NUAGE_DELAI', 'IA_NUAGE_COUT_ENTREE', 'IA_NUAGE_COUT_SORTIE', 'IA_NUAGE_COUT_APPEL'] as $cle) {
            putenv($cle);
        }
    }
}

/** Transport de niveau 2 simulé : rend une réponse au format du fournisseur demandé. */
final class TransportNuageFige implements Transport
{
    /** @var list<array{url:string, entetes:list<string>, corps:string, delai:int}> */
    public array $appels = [];

    /**
     * @param array<string, mixed>|null $proposition
     * @param array<string, int>        $usage
     */
    public function __construct(
        private readonly string $fournisseur,
        private readonly ?array $proposition,
        private readonly array $usage,
    ) {
    }

    public function appeler(string $methode, string $url, array $entetes, string $corps, int $delai): array
    {
        $this->appels[] = compact('url', 'entetes', 'corps', 'delai');
        $contenu = $this->proposition === null ? 'pas du JSON' : (string) json_encode($this->proposition, JSON_UNESCAPED_UNICODE);
        $reponse = $this->fournisseur === 'anthropic'
            ? ['content' => [['type' => 'text', 'text' => $contenu]], 'usage' => $this->usage]
            : ['choices' => [['message' => ['content' => $contenu]]], 'usage' => $this->usage];

        return ['code' => 200, 'corps' => (string) json_encode($reponse), 'expire' => false];
    }
}
