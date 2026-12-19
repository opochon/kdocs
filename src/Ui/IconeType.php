<?php

declare(strict_types=1);

namespace Ged\Ui;

/**
 * Icône de type d'un document, déduite de l'extension de son nom de fichier.
 *
 * Mêmes couleurs et mêmes sigles que `iconeFichier()` de `public/assets/js/documents/documents.js`
 * (écran Documents) : une pièce a la même icône partout. Le genre (pdf, image, word, excel, autre)
 * sert au libellé accessible et aux tests ; le gabarit `partiels/icone-type.twig` dessine le SVG.
 */
final class IconeType
{
    /** extension => [genre, couleur, sigle] */
    private const TABLE = [
        'pdf' => ['pdf', '#c4314b', 'PDF'],
        'doc' => ['word', '#185abd', 'W'], 'docx' => ['word', '#185abd', 'W'],
        'odt' => ['word', '#185abd', 'W'], 'rtf' => ['word', '#185abd', 'W'],
        'xls' => ['excel', '#107c41', 'X'], 'xlsx' => ['excel', '#107c41', 'X'],
        'ods' => ['excel', '#107c41', 'X'], 'csv' => ['excel', '#107c41', 'X'],
        'png' => ['image', '#8764b8', 'IMG'], 'jpg' => ['image', '#8764b8', 'IMG'],
        'jpeg' => ['image', '#8764b8', 'IMG'], 'gif' => ['image', '#8764b8', 'IMG'],
        'tif' => ['image', '#8764b8', 'IMG'], 'tiff' => ['image', '#8764b8', 'IMG'],
        'ppt' => ['autre', '#c43e1c', 'P'], 'pptx' => ['autre', '#c43e1c', 'P'],
        'eml' => ['autre', '#0f6cbd', '@'], 'txt' => ['autre', '#605e5c', 'TXT'], 'md' => ['autre', '#605e5c', 'TXT'],
    ];

    private const LIBELLES = ['pdf' => 'PDF', 'word' => 'Word', 'excel' => 'Excel', 'image' => 'Image', 'autre' => 'Autre'];

    /** @return array{genre:string, libelle:string, couleur:string, sigle:string, taille_sigle:string} */
    public static function depuisNom(string $nom): array
    {
        $extension = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
        [$genre, $couleur, $sigle] = self::TABLE[$extension]
            ?? ['autre', '#605e5c', $extension === '' ? '?' : strtoupper(substr($extension, 0, 3))];

        return [
            'genre' => $genre,
            'libelle' => self::LIBELLES[$genre],
            'couleur' => $couleur,
            'sigle' => $sigle,
            'taille_sigle' => strlen($sigle) > 2 ? '6.5' : '9',
        ];
    }
}
