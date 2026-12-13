<?php

declare(strict_types=1);

namespace Ged\Abonnements;

use Ged\Config;
use Ged\Socle\Registre;

/**
 * DIFFUSEUR : met en file une livraison par abonnement actif qui écoute l'événement. Aucun appel
 * réseau dans la requête de dépôt : la file (`livraisons`) est vidée par `Livreur` (CLI/cron).
 * Ne lève jamais : un abonnement cassé ne casse pas un dépôt.
 */
final class Diffuseur
{
    public const REGISTRE = 'abonnements-livraisons';

    /** @param array<string, mixed> $fiche */
    public static function prevenir(Config $config, string $evenement, int $document, array $fiche = []): void
    {
        if ($document < 1) {
            return;
        }
        try {
            $abonnements = (new Abonnements($config))->actifs($evenement);
            if ($abonnements === []) {
                return;
            }
            $registre = new Registre($config);
            $registre->modifier(self::REGISTRE, static function (array $etat) use ($abonnements, $evenement, $document, $fiche): array {
                $file = is_array($etat['livraisons'] ?? null) ? $etat['livraisons'] : [];
                $id = 1;
                foreach ($file as $livraison) {
                    $id = max($id, (int) ($livraison['id'] ?? 0) + 1);
                }
                $quand = (string) gmdate('c');
                foreach ($abonnements as $abonnement) {
                    $file[] = [
                        'id' => $id++,
                        'abonnement' => (int) ($abonnement['id'] ?? 0),
                        'url' => (string) ($abonnement['url'] ?? ''),
                        'evenement' => $evenement,
                        'document' => $document,
                        'charge' => [
                            'evenement' => $evenement,
                            'document' => $document,
                            'titre' => (string) ($fiche['titre'] ?? ''),
                            'type' => (string) ($fiche['type'] ?? ''),
                            'emetteur' => (string) ($fiche['emetteur'] ?? ''),
                            'date' => (string) ($fiche['date'] ?? ''),
                        ],
                        'etat' => 'attente',
                        'tentatives' => 0,
                        'cree_le' => $quand,
                        'tente_le' => null,
                        'code_http' => null,
                        'duree_ms' => null,
                        'erreur' => '',
                    ];
                }
                // Borne la file : les plus anciennes livraisons livrées/échouées sont oubliées en tête.
                if (count($file) > 5000) {
                    $file = array_slice($file, -5000);
                }
                $etat['livraisons'] = array_values($file);

                return $etat;
            }, ['livraisons' => []]);
        } catch (\Throwable $e) {
            error_log('[GEDv2 abonnements] mise en file impossible : ' . $e->getMessage());
        }
    }
}
