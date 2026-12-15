<?php

declare(strict_types=1);

namespace Ged\Annuaire;

/**
 * Résolveur DNS du système (resolv.conf / DNS de la machine) via l'extension standard PHP.
 */
final class ResolveurDnsSysteme implements ResolveurDns
{
    public function srv(string $nom): array
    {
        $nom = rtrim(trim($nom), '.');
        if ($nom === '' || !function_exists('dns_get_record')) {
            return [];
        }
        $enregistrements = @dns_get_record($nom, DNS_SRV);
        if (!is_array($enregistrements)) {
            return [];
        }
        $cibles = [];
        foreach ($enregistrements as $enregistrement) {
            if (($enregistrement['type'] ?? '') !== 'SRV') {
                continue;
            }
            $cible = rtrim(strtolower(trim((string) ($enregistrement['target'] ?? ''))), '.');
            if ($cible === '') {
                continue;
            }
            $cibles[] = [
                'cible' => $cible,
                'port' => max(1, (int) ($enregistrement['port'] ?? 389)),
                'priorite' => max(0, (int) ($enregistrement['pri'] ?? 0)),
                'poids' => max(0, (int) ($enregistrement['weight'] ?? 0)),
            ];
        }
        usort($cibles, static fn (array $a, array $b): int =>
            [$a['priorite'], -$a['poids'], $a['cible']] <=> [$b['priorite'], -$b['poids'], $b['cible']]);
        $uniques = [];
        foreach ($cibles as $cible) {
            $uniques[$cible['cible']] ??= $cible;
        }

        return array_values($uniques);
    }
}
