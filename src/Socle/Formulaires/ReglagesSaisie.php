<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Ui\Reglages;
use Ged\Socle\Vues;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;

/**
 * Réglages d'interface : chaque valeur soumise appartient à une liste fermée (langue, thème, mode,
 * tri, section) et la taille de page est bornée. Une section inconnue n'est plus acceptée en
 * silence : le service la repliait sur « général », ce qui masquait un formulaire faux.
 */
final class ReglagesSaisie extends Formulaire
{
    #[In(['reglages-generaux', 'notifications', 'permissions', 'vues'], skipOnEmpty: true)]
    public string $section = '';

    #[In(Reglages::LANGUES, skipOnEmpty: true)]
    public string $langue = '';

    #[In(Reglages::THEMES, skipOnEmpty: true)]
    public string $theme = '';

    #[In(Vues::MODES, skipOnEmpty: true)]
    public string $mode_affichage = '';

    #[In(Vues::TRIS, skipOnEmpty: true)]
    public string $tri = '';

    #[Number(min: 1, max: 1000, skipOnEmpty: true)]
    public ?int $taille_page = null;

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->section = trim((string) ($corps['section'] ?? ''));
        $formulaire->langue = trim((string) ($corps['langue'] ?? ''));
        $formulaire->theme = trim((string) ($corps['theme'] ?? ''));
        $formulaire->mode_affichage = trim((string) ($corps['mode_affichage'] ?? ''));
        $formulaire->tri = trim((string) ($corps['tri'] ?? ''));
        $formulaire->taille_page = isset($corps['taille_page']) && $corps['taille_page'] !== ''
            ? (int) $corps['taille_page'] : null;

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'section' => 'section', 'langue' => 'langue', 'theme' => 'thème',
            'mode_affichage' => 'mode d’affichage', 'tri' => 'tri', 'taille_page' => 'taille de page',
        ];
    }
}
