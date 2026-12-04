<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

/**
 * Fabrique de petits fichiers Office 100 % synthétiques pour les oracles du lot v5-texte-office.
 *
 * Aucun binaire n'est versionné : les conteneurs OOXML / ODF sont écrits à la demande dans un dossier
 * temporaire, avec le strict nécessaire pour que `ZipArchive` et l'extracteur les lisent. Les noms et
 * les textes sont fictifs (aucune donnée réelle, aucun nom de client).
 */
final class OfficeFictif
{
    /** @param array<string, string> $entrees */
    public static function zip(string $fichier, array $entrees, bool $mimetypeEnPremier = false): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($fichier, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('archive de test impossible : ' . $fichier);
        }
        if ($mimetypeEnPremier && isset($entrees['mimetype'])) {
            $zip->addFromString('mimetype', $entrees['mimetype']);
            $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
            unset($entrees['mimetype']);
        }
        foreach ($entrees as $nom => $contenu) {
            $zip->addFromString($nom, $contenu);
        }
        $zip->close();
    }

    /**
     * @param string $corps    contenu de `<w:body>` (paragraphes, tableaux…)
     * @param string $prologue déclarations insérées avant la racine (DOCTYPE d'un cas de piège XXE)
     */
    public static function docx(string $fichier, string $corps, string $prologue = ''): void
    {
        self::zip($fichier, [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
                . '</Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . $prologue
                . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
                . $corps . '</w:body></w:document>',
        ]);
    }

    /** @param string $sharedStrings contenu de `<sst>` ; @param string $sheetData contenu de `<sheetData>` */
    public static function xlsx(string $fichier, string $sharedStrings, string $sheetData): void
    {
        self::zip($fichier, [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Charges" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '</Relationships>',
            'xl/sharedStrings.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $sharedStrings . '</sst>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<sheetData>' . $sheetData . '</sheetData></worksheet>',
        ]);
    }

    /**
     * @param array<string, string> $diapositives nom de partie (`slide1.xml`) => contenu de `<p:spTree>`
     * @param list<string>          $ordre       noms des parties dans l'ordre de la présentation
     */
    public static function pptx(string $fichier, array $diapositives, array $ordre): void
    {
        $entrees = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/>'
                . '</Relationships>',
        ];
        $sldIds = '';
        $relations = '';
        foreach ($ordre as $index => $nom) {
            $id = 'rId' . ($index + 2);
            $sldIds .= '<p:sldId id="' . (256 + $index) . '" r:id="' . $id . '"/>';
            $relations .= '<Relationship Id="' . $id . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/' . $nom . '"/>';
        }
        $entrees['ppt/presentation.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<p:sldIdLst>' . $sldIds . '</p:sldIdLst></p:presentation>';
        $entrees['ppt/_rels/presentation.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $relations . '</Relationships>';
        foreach ($diapositives as $nom => $spTree) {
            $entrees['ppt/slides/' . $nom] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" '
                . 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
                . '<p:cSld><p:spTree>' . $spTree . '</p:spTree></p:cSld></p:sld>';
        }
        self::zip($fichier, $entrees);
    }

    /** @param string $corps contenu de `<office:text>` */
    public static function odt(string $fichier, string $corps): void
    {
        self::zip($fichier, [
            'mimetype' => 'application/vnd.oasis.opendocument.text',
            'META-INF/manifest.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0">'
                . '<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.text"/>'
                . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
                . '</manifest:manifest>',
            'content.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
                . 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" '
                . 'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0">'
                . '<office:body><office:text>' . $corps . '</office:text></office:body></office:document-content>',
        ], true);
    }

    /** @param string $lignes contenu de `<table:table>` (lignes et cellules) */
    public static function ods(string $fichier, string $lignes): void
    {
        self::zip($fichier, [
            'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
            'META-INF/manifest.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0">'
                . '<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.spreadsheet"/>'
                . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
                . '</manifest:manifest>',
            'content.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
                . 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" '
                . 'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0">'
                . '<office:body><office:spreadsheet><table:table table:name="Charges">'
                . $lignes . '</table:table></office:spreadsheet></office:body></office:document-content>',
        ], true);
    }
}
