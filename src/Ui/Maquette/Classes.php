<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

/**
 * Traduit une ancienne déclaration CSS (celle des valeurs de mesure ou d'un fournisseur
 * oublié) en classes utilitaires de `kg.css`. C'est le pendant PHP de
 * `tools/ui/regenerer-utilitaires.mjs` : mêmes abréviations, mêmes jetons, donc les
 * classes produites existent déjà dans la feuille. Une liste de classes est rendue
 * telle quelle.
 */
final class Classes
{
    /** @var array<string, string> */
    private const COULEURS = [
        '#fff' => 'var(--kg-surface)', '#ffffff' => 'var(--kg-surface)',
        '#fafafa' => 'var(--kg-surface-2)', '#f5f5f5' => 'var(--kg-surface-3)',
        '#f0f0f0' => 'var(--kg-surface-4)', '#eee' => 'var(--kg-surface-5)',
        '#f2f2f2' => 'var(--kg-surface-6)', '#fdfdfd' => 'var(--kg-surface-7)',
        '#ebebeb' => 'var(--kg-surface-active)', '#242424' => 'var(--kg-text)',
        '#222' => 'var(--kg-text-strong)', '#616161' => 'var(--kg-text-2)',
        '#707070' => 'var(--kg-text-3)', '#555' => 'var(--kg-text-4)',
        '#999' => 'var(--kg-text-muted)', '#bdbdbd' => 'var(--kg-text-disabled)',
        '#e0e0e0' => 'var(--kg-border)', '#d1d1d1' => 'var(--kg-border-strong)',
        '#0f6cbd' => 'var(--kg-accent)', '#115ea3' => 'var(--kg-accent-hover)',
        '#1a3d8f' => 'var(--kg-accent-deep)', '#ebf3fc' => 'var(--kg-accent-soft)',
        '#c7e0f4' => 'var(--kg-accent-soft-2)', '#0e700e' => 'var(--kg-success)',
        '#f1faf1' => 'var(--kg-success-soft)', '#e7f4e4' => 'var(--kg-success-soft-2)',
        '#9fd89f' => 'var(--kg-border-success)', '#b10e1c' => 'var(--kg-danger)',
        '#c4314b' => 'var(--kg-danger-2)', '#fdf3f4' => 'var(--kg-danger-soft)',
        '#fde7e9' => 'var(--kg-danger-soft-2)', '#f1bbbc' => 'var(--kg-border-error)',
        '#e0a800' => 'var(--kg-warn)', '#835b00' => 'var(--kg-warn-text)',
        '#bc4b09' => 'var(--kg-warn-text-2)', '#fff4ce' => 'var(--kg-warn-soft)',
        '#fffbea' => 'var(--kg-warn-soft-2)', '#fff9f5' => 'var(--kg-warn-soft-2)', '#ffc83d' => 'var(--kg-folder)',
        '#f2d27a' => 'var(--kg-folder-2)', '#038387' => 'var(--kg-teal)',
        '#8764b8' => 'var(--kg-purple)', '#ca5010' => 'var(--kg-orange)',
        '#424242' => 'var(--kg-text-2)', '#8a8886' => 'var(--kg-text-2)',
        '#000' => 'var(--kg-text-strong)', '#ddd' => 'var(--kg-border)',
        '#efeee9' => 'var(--kg-surface-5)', '#3a3a3a' => 'var(--kg-text)',
    ];

    /** @var array<string, string> */
    private const RGBA = [
        'rgba(255,255,255,.16)' => 'var(--kg-header-button)',
        'rgba(255,255,255,.24)' => 'var(--kg-header-button-hover)',
        'rgba(0,0,0,.12)' => 'var(--kg-shadow-pop)',
        'rgba(0,0,0,.16)' => 'var(--kg-shadow-menu)',
        'rgba(0,0,0,.18)' => 'var(--kg-shadow)',
        'rgba(0,0,0,.2)' => 'var(--kg-shadow)',
        'rgba(0,0,0,.25)' => 'var(--kg-shadow)',
        'rgba(0,0,0,.35)' => 'var(--kg-overlay)',
    ];

    /** @var array<string, string> */
    private const ABREVIATIONS = [
        'display' => 'd', 'flex' => 'flex', 'flex-direction' => 'dir', 'flex-wrap' => 'wrap',
        'flex-grow' => 'grow', 'flex-shrink' => 'shrink', 'flex-basis' => 'basis',
        'align-items' => 'items', 'align-self' => 'self', 'justify-content' => 'justify',
        'gap' => 'gap', 'row-gap' => 'gap-y', 'column-gap' => 'gap-x',
        'padding' => 'p', 'padding-top' => 'pt', 'padding-right' => 'pr', 'padding-bottom' => 'pb',
        'padding-left' => 'pl', 'margin' => 'm', 'margin-top' => 'mt', 'margin-right' => 'mr',
        'margin-bottom' => 'mb', 'margin-left' => 'ml', 'font-size' => 'fs', 'font-weight' => 'fw',
        'font-family' => 'font', 'font' => 'font', 'line-height' => 'lh', 'text-align' => 'text',
        'text-decoration' => 'deco', 'text-overflow' => 'ellipsis', 'white-space' => 'ws',
        'color' => 'c', 'background' => 'bg', 'background-color' => 'bg', 'border' => 'border',
        'border-top' => 'border-t', 'border-right' => 'border-r', 'border-bottom' => 'border-b',
        'border-left' => 'border-l', 'border-color' => 'border-c', 'border-radius' => 'r',
        'border-bottom-color' => 'border-bc', 'border-top-color' => 'border-tc',
        'border-left-color' => 'border-lc', 'border-right-color' => 'border-rc', 'width' => 'w',
        'min-width' => 'minw', 'max-width' => 'maxw', 'height' => 'h', 'min-height' => 'minh',
        'max-height' => 'maxh', 'overflow' => 'overflow', 'overflow-x' => 'overflow-x',
        'overflow-y' => 'overflow-y', 'position' => 'pos', 'top' => 'top', 'right' => 'right',
        'bottom' => 'bottom', 'left' => 'left', 'box-sizing' => 'box', 'box-shadow' => 'shadow',
        'opacity' => 'op', 'z-index' => 'z', 'grid-template-columns' => 'cols',
        'grid-template-rows' => 'rows', 'grid-column' => 'col', 'grid-row' => 'row',
        'place-items' => 'place', 'aspect-ratio' => 'ratio', 'transform' => 'tf',
        'object-fit' => 'fit', 'list-style' => 'list', 'cursor' => 'cursor',
        'border-collapse' => 'collapse', 'table-layout' => 'table', 'vertical-align' => 'va',
        'float' => 'float',
    ];

    public static function depuisStyle(?string $style): string
    {
        $style = trim((string) $style);
        if ($style === '') {
            return '';
        }
        if (!str_contains($style, ':') && !str_contains($style, ';')) {
            return $style;
        }
        $classes = [];
        foreach (explode(';', $style) as $morceau) {
            $morceau = trim($morceau);
            $position = strpos($morceau, ':');
            if ($position === false || $position === 0) {
                continue;
            }
            $propriete = trim(substr($morceau, 0, $position));
            $declaration = self::jetoniser($morceau);
            $classe = 'kg-' . (self::ABREVIATIONS[$propriete] ?? self::slug($propriete))
                . '-' . self::slug(substr($declaration, (int) strpos($declaration, ':') + 1));
            $classes[$classe] = true;
        }

        return implode(' ', array_keys($classes));
    }

    private static function jetoniser(string $declaration): string
    {
        $declaration = str_replace('!important', '', $declaration);
        foreach (self::RGBA as $couleur => $jeton) {
            $declaration = str_replace($couleur, $jeton, $declaration);
        }

        return (string) preg_replace_callback(
            '/#[0-9a-fA-F]{3,8}\b/',
            static fn (array $trouve): string => self::COULEURS[strtolower($trouve[0])] ?? $trouve[0],
            $declaration,
        );
    }

    private static function slug(string $valeur): string
    {
        $valeur = strtolower(trim($valeur));
        $valeur = str_replace(['%', ' '], ['p', '-'], $valeur);
        $valeur = (string) preg_replace('/[^a-z0-9._-]+/', '-', $valeur);
        $valeur = (string) preg_replace('/-+/', '-', $valeur);
        $valeur = trim($valeur, '-');
        $valeur = substr($valeur, 0, 48);

        return $valeur !== '' ? $valeur : 'x';
    }
}
