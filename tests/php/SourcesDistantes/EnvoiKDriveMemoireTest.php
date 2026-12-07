<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\SourcesDistantes\Adaptateurs\AdaptateurKDrive;
use Ged\SourcesDistantes\Http\ClientApi;
use Ged\SourcesDistantes\Http\TransportFactice;
use Ged\SourcesDistantes\JetonOAuth;
use Ged\SourcesDistantes\LimiteurDebit;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot v5-phpunit-memoire : l'envoi kDrive ne doit charger NI le fichier NI la base
 * libmagic en mémoire. La mesure de nuit du 07.12 s'arrêtait à `AdaptateurKDrive.php:180`
 * (`mime_content_type`) : 6 Mo demandés d'un coup sur une arène déjà saturée par la suite.
 * Le type MIME est donc déduit de l'extension, et le corps multipart reste un flux temporaire.
 */
final class EnvoiKDriveMemoireTest extends TestCase
{
    public function testPublierUnGrosFichierNeChargeNiLibmagicNiLeFichierEnMemoire(): void
    {
        $transport = (new TransportFactice())
            ->programmerJson('/files?', ['data' => [], 'pagination' => ['has_more' => false]])
            ->programmerJson('/upload', ['data' => ['id' => '9', 'name' => 'gros.bin']])
            ->programmerJson('/files/9', ['data' => ['id' => 9, 'share_link' => 'https://kdrive/9']]);
        $adapter = new AdaptateurKDrive($this->client($transport), '42');

        $fichier = (string) tempnam(sys_get_temp_dir(), 'gedv2-kdrive-memoire-');
        $poignee = fopen($fichier, 'wb');
        self::assertIsResource($poignee);
        for ($bloc = 0; $bloc < 512; ++$bloc) {
            fwrite($poignee, str_repeat('A', 32768));   // 16 Mo au total
        }
        fclose($poignee);

        try {
            gc_collect_cycles();
            gc_mem_caches();
            $avant = memory_get_usage(true);
            $picAvant = memory_get_peak_usage(true);
            $resultat = $adapter->publier('5', 'gros.bin', $fichier, false);
            $apres = memory_get_usage(true);
            $picApres = memory_get_peak_usage(true);
        } finally {
            @unlink($fichier);
        }

        self::assertSame('9', $resultat['id']);
        self::assertCount(1, $transport->televersements);
        self::assertLessThan(4 * 1024 * 1024, $picApres - $picAvant,
            'publier ne doit pas charger la base libmagic (6 Mo) ni le fichier : le corps reste en flux');
        self::assertLessThan(4 * 1024 * 1024, $apres - $avant,
            'aucune allocation durable ne reste après la publication');
    }

    private function client(TransportFactice $transport): ClientApi
    {
        return new ClientApi('kDrive', 'https://api.infomaniak.com/2', $transport,
            new LimiteurDebit(1, static fn (float $s): null => null, static fn (): float => 0.0),
            static fn (): JetonOAuth => new JetonOAuth('jeton-test'));
    }
}
