<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

/**
 * ICÔNES DE CLASSE/TYPE (dépassement M-Files) : la liste et les tuiles montrent le TYPE réel du
 * fichier (PDF, DOC, XLS, PPT, MAIL, IMG, TXT, ZIP) au lieu d'une icône PDF figée pour tout le monde.
 *
 * Rien n'est deviné : l'icône dépend de l'EXTENSION du fichier réel. Une extension inconnue (ou
 * absente) rend le jeton neutre `DOC` avec la couleur grise — jamais l'icône d'un autre type.
 */
final class Icones
{
    /**
     * Type → [jeton affiché, couleur]. Les couleurs suivent les familles Office et les formats
     * courants ; aucune valeur n'est empruntée à une marque tierce (pas de logo, un jeton lisible).
     *
     * @var array<string, array{0:string, 1:string}>
     */
    private const TYPES = [
        'pdf' => ['PDF', '#c4314b'],
        'doc' => ['DOC', '#2b579a'], 'docx' => ['DOC', '#2b579a'], 'odt' => ['DOC', '#2b579a'],
        'rtf' => ['DOC', '#2b579a'], 'pages' => ['DOC', '#2b579a'],
        'xls' => ['XLS', '#217346'], 'xlsx' => ['XLS', '#217346'], 'ods' => ['XLS', '#217346'],
        'csv' => ['XLS', '#217346'], 'numbers' => ['XLS', '#217346'],
        'ppt' => ['PPT', '#d24726'], 'pptx' => ['PPT', '#d24726'], 'odp' => ['PPT', '#d24726'],
        'key' => ['PPT', '#d24726'],
        'msg' => ['MAIL', '#0f6cbd'], 'eml' => ['MAIL', '#0f6cbd'],
        'png' => ['IMG', '#8764b8'], 'jpg' => ['IMG', '#8764b8'], 'jpeg' => ['IMG', '#8764b8'],
        'gif' => ['IMG', '#8764b8'], 'tif' => ['IMG', '#8764b8'], 'tiff' => ['IMG', '#8764b8'],
        'webp' => ['IMG', '#8764b8'], 'heic' => ['IMG', '#8764b8'],
        'txt' => ['TXT', '#616161'], 'md' => ['TXT', '#616161'], 'log' => ['TXT', '#616161'],
        'zip' => ['ZIP', '#8a8886'], 'rar' => ['ZIP', '#8a8886'], '7z' => ['ZIP', '#8a8886'],
        'tar' => ['ZIP', '#8a8886'], 'gz' => ['ZIP', '#8a8886'],
    ];

    /** Jeton neutre : ni PDF, ni Word — un document dont le type n'est pas reconnu. */
    private const NEUTRE = ['DOC', '#616161'];

    /**
     * @return array{court:string, couleur:string, extension:string}
     */
    public static function pour(string $nomOuExtension): array
    {
        $valeur = trim($nomOuExtension);
        $extension = str_contains($valeur, '.')
            ? strtolower((string) pathinfo($valeur, PATHINFO_EXTENSION))
            : strtolower($valeur);
        [$court, $couleur] = self::TYPES[$extension] ?? self::NEUTRE;

        return ['court' => $court, 'couleur' => $couleur, 'extension' => $extension];
    }
}
