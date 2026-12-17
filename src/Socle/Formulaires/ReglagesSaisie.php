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
    #[In(['reglages-generaux', 'profil', 'notifications', 'securite', 'absence', 'permissions', 'vues'], skipOnEmpty: true)]
    public string $section = '';

    #[In(Reglages::LANGUES, skipOnEmpty: true)]
    public string $langue = '';

    #[In(Reglages::THEMES, skipOnEmpty: true)]
    public string $theme = '';

    #[In(Vues::MODES, skipOnEmpty: true)]
    public string $mode_affichage = '';

    #[In(Reglages::DENSITES, skipOnEmpty: true)]
    public string $densite = '';

    #[In(Reglages::PAGES_ACCUEIL, skipOnEmpty: true)]
    public string $page_accueil = '';

    #[In(Vues::TRIS, skipOnEmpty: true)]
    public string $tri = '';

    #[Number(min: 1, max: 1000, skipOnEmpty: true)]
    public ?int $taille_page = null;

    #[In(['0', '1'], skipOnEmpty: true)]
    public string $administration_toujours_visible = '';

    public string $nom_affiche = '';
    public string $absence_delegue = '';
    public string $absence_du = '';
    public string $absence_au = '';

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->section = trim((string) ($corps['section'] ?? ''));
        $formulaire->langue = trim((string) ($corps['langue'] ?? ''));
        $formulaire->theme = trim((string) ($corps['theme'] ?? ''));
        $formulaire->mode_affichage = trim((string) ($corps['mode_affichage'] ?? ''));
        $formulaire->densite = trim((string) ($corps['densite'] ?? ''));
        $formulaire->page_accueil = trim((string) ($corps['page_accueil'] ?? ''));
        $formulaire->tri = trim((string) ($corps['tri'] ?? ''));
        $formulaire->nom_affiche = trim((string) ($corps['nom_affiche'] ?? ''));
        $formulaire->absence_delegue = trim((string) ($corps['absence_delegue'] ?? ''));
        $formulaire->absence_du = trim((string) ($corps['absence_du'] ?? ''));
        $formulaire->absence_au = trim((string) ($corps['absence_au'] ?? ''));
        $formulaire->taille_page = isset($corps['taille_page']) && $corps['taille_page'] !== ''
            ? (int) $corps['taille_page'] : null;
        $formulaire->administration_toujours_visible = trim((string) ($corps['administration_toujours_visible'] ?? ''));

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'section' => 'section', 'langue' => 'langue', 'theme' => 'thème',
            'mode_affichage' => 'mode d’affichage', 'densite' => 'densité',
            'page_accueil' => 'page d’accueil', 'tri' => 'tri', 'taille_page' => 'taille de page',
            'administration_toujours_visible' => 'affichage permanent de l’administration',
            'nom_affiche' => 'nom affiché', 'absence_delegue' => 'délégué',
            'absence_du' => 'début d’absence', 'absence_au' => 'fin d’absence',
        ];
    }
}
