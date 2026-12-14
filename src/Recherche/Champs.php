<?php

declare(strict_types=1);

namespace Ged\Recherche;

/**
 * Recherche par CHAMP dans la saisie : `emetteur:`, `type:`, `annee:`, `etiquette:`.
 *
 * Les champs explicites sont retirés du texte cherché et deviennent de vrais filtres (même
 * périmètre que la liste et le total). Sans ce découpage, « emetteur:brico » cherchait le mot
 * « emetteur » ET le mot « brico » dans le texte, et rendait zéro résultat.
 */
final readonly class Champs
{
    public function __construct(
        public string $texte = '',
        public ?string $emetteur = null,
        public ?string $type = null,
        public ?string $annee = null,
        public ?string $etiquette = null,
    ) {
    }

    public static function depuis(string $saisie): self
    {
        $texte = $saisie;
        $champs = ['emetteur' => null, 'type' => null, 'annee' => null, 'etiquette' => null];
        $motif = '/(?<!\S)(emetteur|émetteur|type|annee|année|etiquette|étiquette)\s*:\s*("[^"]*"|\S+)/iu';
        if (preg_match_all($motif, $saisie, $trouvees, PREG_SET_ORDER) > 0) {
            foreach ($trouvees as $trouvee) {
                $nom = self::normaliserNom((string) $trouvee[1]);
                $valeur = trim((string) $trouvee[2], " \t\n\r\0\x0B\"");
                if ($valeur === '') {
                    continue;
                }
                $champs[$nom] = $valeur;
                $texte = str_replace((string) $trouvee[0], ' ', $texte);
            }
        }

        $annee = $champs['annee'];
        if ($annee !== null && preg_match('/^(19|20)\d{2}$/', $annee) !== 1) {
            $annee = null;
        }
        // Une ANNÉE nue (« facture 2026 ») est une contrainte de date, pas un mot du texte : sans
        // cela, elle exigeait que « 2026 » figure DANS la pièce et écartait les factures datées 2026.
        // L'année doit être un MOT ENTIER : « 2026 » dans la référence « CM-2026-04 » ou la date
        // « 05.02.2026 » reste du texte cherché (sinon la référence était amputée et introuvable).
        $isolee = '(?<![\p{L}\p{N}\-\/._])((?:19|20)\d{2})(?![\p{L}\p{N}\-\/._])';
        if ($annee === null && preg_match('/' . $isolee . '/u', $texte, $trouvee) === 1) {
            $annee = $trouvee[1];
            $texte = trim((string) preg_replace('/' . $isolee . '/u', ' ', $texte, 1));
        }

        return new self(
            trim((string) preg_replace('/\s+/u', ' ', $texte)),
            $champs['emetteur'],
            $champs['type'],
            $annee,
            $champs['etiquette'],
        );
    }

    public function aQuelqueChose(): bool
    {
        return $this->emetteur !== null || $this->type !== null
            || $this->annee !== null || $this->etiquette !== null;
    }

    private static function normaliserNom(string $nom): string
    {
        $nom = mb_strtolower($nom, 'UTF-8');

        return match ($nom) {
            'émetteur' => 'emetteur',
            'année' => 'annee',
            'étiquette' => 'etiquette',
            default => $nom,
        };
    }
}
