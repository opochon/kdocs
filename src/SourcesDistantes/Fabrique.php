<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use Ged\Contrats\SourceDistante;
use Ged\SourcesDistantes\Adaptateurs\AdaptateurGoogle;
use Ged\SourcesDistantes\Adaptateurs\AdaptateurGraph;
use Ged\SourcesDistantes\Adaptateurs\AdaptateurKDrive;
use Ged\SourcesDistantes\Http\ClientApi;
use Ged\SourcesDistantes\Http\Transport;
use Ged\SourcesDistantes\Http\TransportCurl;

/**
 * Fabrique des trois adaptateurs. Le même contrat `SourceDistante` sert OneDrive/SharePoint, Google
 * Drive et kDrive ; un test injecte `TransportFactice`, la production prend `TransportCurl`.
 */
final class Fabrique
{
    public const TYPES = [
        'onedrive' => 'OneDrive / SharePoint',
        'google' => 'Google Drive',
        'kdrive' => 'kDrive (Infomaniak)',
    ];

    public static function creer(
        Config $config,
        string $type,
        string $driveId,
        string $racineId,
        JetonOAuth $jeton,
        ?Transport $transport = null,
        ?LimiteurDebit $limiteur = null,
    ): SourceDistante {
        $type = strtolower(trim($type));
        $transport ??= new TransportCurl(self::libelle($type));
        $limiteur ??= new LimiteurDebit((int) $config->get('SOURCES_TENTATIVES', '5'));
        $jetonCourant = $jeton;
        $base = match ($type) {
            'onedrive' => $config->get('GRAPH_BASE', 'https://graph.microsoft.com/v1.0'),
            'google' => $config->get('GOOGLE_DRIVE_BASE', 'https://www.googleapis.com/drive/v3'),
            'kdrive' => $config->get('KDRIVE_BASE', 'https://api.infomaniak.com/2'),
            default => throw new ErreurSource("source distante inconnue : $type", 400, null, 'Fabrique'),
        };
        $client = new ClientApi(self::libelle($type), rtrim($base, '/'), $transport, $limiteur,
            static fn (): JetonOAuth => $jetonCourant);

        return match ($type) {
            'onedrive' => new AdaptateurGraph($client, $driveId, $racineId),
            'google' => new AdaptateurGoogle($client, $racineId),
            'kdrive' => new AdaptateurKDrive($client, $driveId, $racineId),
        };
    }

    /** @return array{authorize_url:string, token_url:string, client_id:string, client_secret:string,
     *                redirect_uri:string, scope:string, extra:array<string,string>} */
    public static function configurationOAuth(Config $config, string $type): array
    {
        $prefixe = strtoupper($type);
        $defauts = match ($type) {
            'onedrive' => [
                'authorize_url' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
                'token_url' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
                'scope' => 'Files.Read.All Sites.Read.All offline_access openid profile',
            ],
            'google' => [
                'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
                'token_url' => 'https://oauth2.googleapis.com/token',
                'scope' => 'https://www.googleapis.com/auth/drive.readonly',
                'extra' => ['access_type' => 'offline', 'prompt' => 'consent'],
            ],
            'kdrive' => [
                'authorize_url' => $config->get('KDRIVE_OAUTH_AUTHORIZE', 'https://login.infomaniak.com/authorize'),
                'token_url' => $config->get('KDRIVE_OAUTH_TOKEN', 'https://api.infomaniak.com/1/oauth2/token'),
                'scope' => $config->get('KDRIVE_OAUTH_SCOPE', 'drive'),
                'extra' => ['response_type' => 'code'],
            ],
            default => throw new ErreurSource("source distante inconnue : $type", 400, null, 'Fabrique'),
        };

        return [
            'authorize_url' => $defauts['authorize_url'],
            'token_url' => $defauts['token_url'],
            'client_id' => (string) $config->get($prefixe . '_CLIENT_ID', ''),
            'client_secret' => (string) $config->get($prefixe . '_CLIENT_SECRET', ''),
            'redirect_uri' => (string) $config->get($prefixe . '_REDIRECT_URI', $config->get('APP_URL', 'http://127.0.0.1:8870') . '/sources-distantes/oauth'),
            'scope' => $defauts['scope'],
            'extra' => is_array($defauts['extra'] ?? null) ? $defauts['extra'] : [],
        ];
    }

    public static function libelle(string $type): string
    {
        return self::TYPES[$type] ?? $type;
    }
}
