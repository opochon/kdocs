<?php

declare(strict_types=1);

namespace Ged\Classement;

use InvalidArgumentException;

/** Compare des propositions à une référence extérieure, sans apprendre ni écrire dans le fonds. */
final class MesureCopie
{
    /**
     * Les inconnus restent au dénominateur : une absence de vérité ne devient jamais un succès.
     * @param list<array<string, mixed>> $pieces
     * @param array<string, array<string, mixed>> $verite
     * @return array<string, mixed>
     */
    public static function comparer(array $pieces, array $verite): array
    {
        $mesure = ['documents' => count($pieces), 'classes_seuls_justes' => 0,
            'erreurs_grossieres' => 0, 'inconnus_valides' => 0, 'valides_incomplets' => 0,
            'taux' => 0.0, 'porte' => false, 'detail' => []];
        $ids = [];
        foreach ($pieces as $piece) {
            $id = (string) ($piece['id'] ?? '');
            if ($id === '' || isset($ids[$id]) || !is_array($piece['proposition'] ?? null)) {
                throw new InvalidArgumentException('mesure : identifiant absent/dupliqué ou proposition absente');
            }
            $ids[$id] = true;
            $proposition = $piece['proposition'];
            $reference = $verite[$id] ?? [];
            $detail = self::comparerPiece($proposition, $reference);
            $valide = ($proposition['valide'] ?? false) === true;
            $incomplet = !is_string($proposition['emetteur'] ?? null) || trim($proposition['emetteur']) === ''
                || !self::dateValide($proposition['date'] ?? null);
            $mesure['valides_incomplets'] += (int) ($valide && $incomplet);
            $mesure['inconnus_valides'] += (int) ($valide && $detail['inconnus'] !== []);
            $mesure['erreurs_grossieres'] += (int) ($valide && $detail['grossiere']);
            $juste = $valide && !$incomplet && !$detail['grossiere'] && $detail['inconnus'] === [];
            $mesure['classes_seuls_justes'] += (int) $juste;
            $mesure['detail'][] = ['id' => $id, 'proposition' => $proposition,
                'reference' => $reference, 'juste' => $juste] + $detail;
        }
        $mesure['taux'] = $mesure['documents'] > 0
            ? $mesure['classes_seuls_justes'] / $mesure['documents'] : 0.0;
        $mesure['porte'] = $mesure['taux'] >= 0.5 && $mesure['erreurs_grossieres'] === 0
            && $mesure['inconnus_valides'] === 0 && $mesure['valides_incomplets'] === 0;

        return $mesure;
    }

    /**
     * @param array<string, mixed> $proposition
     * @param array<string, mixed> $reference
     * @return array{ecarts:list<string>, inconnus:list<string>, grossiere:bool}
     */
    private static function comparerPiece(array $proposition, array $reference): array
    {
        $ecarts = [];
        $inconnus = [];
        $grossiere = false;
        $source = is_string($reference['source'] ?? null) && trim($reference['source']) !== '';
        foreach (['type', 'emetteur', 'date'] as $champ) {
            $attendu = $source ? ($reference[$champ] ?? null) : null;
            if (!is_string($attendu) || trim($attendu) === '' || ($champ === 'date' && !self::dateValide($attendu))) {
                $inconnus[] = $champ;
                continue;
            }
            $propose = is_string($proposition[$champ] ?? null) ? $proposition[$champ] : null;
            $ok = match ($champ) {
                'type' => Regles::memeType($propose, $attendu),
                'emetteur' => $propose !== null
                    && Regles::normaliser(Regles::canonicaliserEmetteur($propose))
                        === Regles::normaliser(Regles::canonicaliserEmetteur($attendu)),
                default => $propose === $attendu,
            };
            if (!$ok) {
                $ecarts[] = $champ;
                $grossiere = $grossiere || $champ !== 'date' || $propose === null
                    || substr($propose, 0, 4) !== substr($attendu, 0, 4);
            }
        }

        return ['ecarts' => $ecarts, 'inconnus' => $inconnus, 'grossiere' => $grossiere];
    }

    private static function dateValide(mixed $date): bool
    {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
