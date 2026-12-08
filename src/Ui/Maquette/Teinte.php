<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

/**
 * Les couleurs des données (palette de documents, états) sont fournies en héxa par les
 * fournisseurs ; l'interface ne les écrit jamais en style : elle les traduit en classes
 * de jetons de `kg.css`. Un héxa inconnu retombe sur le texte courant, jamais sur une
 * couleur figée.
 */
final class Teinte
{
    /** @var array<string, string> Héxa (minuscule) → nom de jeton kg. */
    private const JETONS = [
        '#0f6cbd' => 'accent',
        '#115ea3' => 'accent-hover',
        '#1a3d8f' => 'accent-deep',
        '#ebf3fc' => 'accent-soft',
        '#c7e0f4' => 'accent-soft-2',
        '#0e700e' => 'success',
        '#f1faf1' => 'success-soft',
        '#e7f4e4' => 'success-soft-2',
        '#9fd89f' => 'border-success',
        '#b10e1c' => 'danger',
        '#c4314b' => 'danger-2',
        '#fdf3f4' => 'danger-soft',
        '#fde7e9' => 'danger-soft-2',
        '#f1bbbc' => 'border-error',
        '#e0a800' => 'warn',
        '#835b00' => 'warn-text',
        '#bc4b09' => 'warn-text-2',
        '#fff4ce' => 'warn-soft',
        '#fffbea' => 'warn-soft-2',
        '#fff9f5' => 'warn-soft-2',
        '#ffc83d' => 'folder',
        '#f2d27a' => 'folder-2',
        '#038387' => 'teal',
        '#8764b8' => 'purple',
        '#ca5010' => 'orange',
        '#242424' => 'text',
        '#424242' => 'text-2',
        '#616161' => 'text-2',
        '#707070' => 'text-3',
        '#8a8886' => 'text-2',
        '#ffffff' => 'surface',
        '#fff' => 'surface',
        '#f5f5f5' => 'surface-3',
        '#fafafa' => 'surface-2',
    ];

    /** Classe d'encre (couleur du texte). */
    public static function encre(?string $hex): string
    {
        return 'kg-c-var-kg-' . self::jeton($hex);
    }

    /** Classe de fond. */
    public static function fond(?string $hex): string
    {
        return 'kg-bg-var-kg-' . self::jeton($hex);
    }

    /** Classe de bordure. */
    public static function bord(?string $hex): string
    {
        return 'kg-border-c-var-kg-' . self::jeton($hex);
    }

    private static function jeton(?string $hex): string
    {
        $hex = strtolower(trim((string) $hex));

        return self::JETONS[$hex] ?? 'text';
    }
}
