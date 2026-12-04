<?php

declare(strict_types=1);

/**
 * Génère les PDF du banc d'évaluation `tests/corpus/classement-eval/` depuis `attendu.json`.
 *
 *   php tools/classement/generer-corpus.php
 *
 * Aucune donnée réelle : les textes viennent du corpus synthétique. Le PDF est un fichier texte
 * simple (Helvetica, WinAnsi), lisible par `pdftotext -layout` comme les pièces de production.
 * Le générateur est déterministe : relancer la commande réécrit les mêmes octets.
 */

$racine = dirname(__DIR__, 2);
$corpus = $racine . '/tests/corpus/classement-eval';
$attendu = json_decode((string) file_get_contents($corpus . '/attendu.json'), true, 512, JSON_THROW_ON_ERROR);

$sortie = $corpus . '/pdf';
if (!is_dir($sortie)) {
    mkdir($sortie, 0775, true);
}

$ecrire = static function (string $fichier, string $contenu): void {
    if (file_put_contents($fichier, $contenu) === false) {
        throw new RuntimeException('écriture impossible : ' . $fichier);
    }
};

foreach ($attendu['pieces'] as $piece) {
    $nom = (string) $piece['fichier'];
    if (pathinfo($nom, PATHINFO_EXTENSION) !== 'pdf' || str_contains($nom, '/') || str_contains($nom, '..')) {
        throw new RuntimeException('nom de fichier invalide : ' . $nom);
    }
    $lignes = preg_split('/\R/', (string) $piece['texte']) ?: [];
    $ecrire($sortie . '/' . $nom, PdfSimple::rendre($lignes));
}

printf("%d PDF écrits dans %s\n", count($attendu['pieces']), $sortie);

/**
 * Écrivain PDF minimal : une page A4 par tranche de 52 lignes, texte Helvetica 10 pt.
 * Volontairement sans dépendance : le banc doit tourner sur un poste nu.
 */
final class PdfSimple
{
    private const LIGNES_PAR_PAGE = 52;
    private const HAUT = 800;
    private const INTERLIGNE = 14;
    private const GAUCHE = 50;

    /** @param list<string> $lignes */
    public static function rendre(array $lignes): string
    {
        $pages = array_chunk($lignes, self::LIGNES_PAR_PAGE);
        if ($pages === []) {
            $pages = [['']];
        }

        $objets = [];
        $objets[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objets[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

        $kids = [];
        foreach ($pages as $index => $page) {
            $pageObj = 4 + $index * 2;
            $contentObj = $pageObj + 1;
            $kids[] = $pageObj . ' 0 R';
            $objets[$pageObj] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                . '/Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentObj . ' 0 R >>';
            $flux = self::flux($page);
            $objets[$contentObj] = '<< /Length ' . strlen($flux) . " >>\nstream\n" . $flux . "\nendstream";
        }
        $objets[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
        ksort($objets);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objets as $numero => $contenu) {
            $offsets[$numero] = strlen($pdf);
            $pdf .= $numero . " 0 obj\n" . $contenu . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $total = max(array_keys($objets)) + 1;
        $pdf .= "xref\n0 $total\n0000000000 65535 f \n";
        for ($i = 1; $i < $total; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size $total /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";

        return $pdf;
    }

    /** @param list<string> $lignes */
    private static function flux(array $lignes): string
    {
        $flux = "BT\n/F1 10 Tf\n" . self::INTERLIGNE . " TL\n" . self::GAUCHE . ' ' . self::HAUT . " Td\n";
        foreach ($lignes as $ligne) {
            $flux .= '(' . self::chaine($ligne) . ") Tj T*\n";
        }

        return $flux . "ET\n";
    }

    /** Chaîne littérale PDF en Windows-1252 : les octets non ASCII sont échappés en octal. */
    private static function chaine(string $texte): string
    {
        $latin = mb_convert_encoding($texte, 'Windows-1252', 'UTF-8');
        $resultat = '';
        foreach (str_split($latin) as $octet) {
            $code = ord($octet);
            if ($octet === '\\' || $octet === '(' || $octet === ')') {
                $resultat .= '\\' . $octet;
            } elseif ($code >= 32 && $code <= 126) {
                $resultat .= $octet;
            } elseif ($code === 10 || $code === 13) {
                $resultat .= ' ';
            } else {
                $resultat .= sprintf('\\%03o', $code);
            }
        }

        return $resultat;
    }
}
