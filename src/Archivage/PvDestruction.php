<?php

declare(strict_types=1);

namespace Ged\Archivage;

/**
 * Procès-verbal de destruction : un PDF autonome, lisible sans l'application, qui porte la liste des
 * pièces, leurs empreintes SHA-256, la date, l'auteur et le motif. Généré sans dépendance externe
 * (hébergement mutualisé) : une police Type1 standard et des pages A4, comme un document du fonds.
 *
 * Le PDF ne contient AUCUN contenu documentaire : seulement les empreintes, la liste et l'acte.
 */
final class PvDestruction
{
    private const LARGEUR = 105;
    private const HAUT = 795.0;
    private const BAS = 70.0;

    /**
     * @param array<string, mixed> $pv
     */
    public static function rendre(array $pv): string
    {
        $lignes = self::lignes($pv);
        $pages = self::paginer($lignes);
        $objets = [];

        // 1 catalogue, 2 pages, 3 police, 4 police grasse, puis (page, contenu) par page.
        $enfants = [];
        foreach (array_keys($pages) as $index) {
            $enfants[] = (5 + 2 * $index) . ' 0 R';
        }
        $objets[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objets[2] = '<< /Type /Pages /Kids [' . implode(' ', $enfants) . '] /Count ' . count($pages) . ' >>';
        $objets[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objets[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        foreach ($pages as $index => $page) {
            $numeroPage = 5 + 2 * $index;
            $numeroContenu = $numeroPage + 1;
            $objets[$numeroPage] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842]'
                . ' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $numeroContenu . ' 0 R >>';
            $contenu = self::contenu($page, $index + 1, count($pages));
            $objets[$numeroContenu] = '<< /Length ' . strlen($contenu) . ">>\nstream\n" . $contenu . "endstream";
        }

        return self::assembler($objets);
    }

    /**
     * @param array<string, mixed> $pv
     * @return list<array{texte:string, taille:int, gras:bool}>
     */
    private static function lignes(array $pv): array
    {
        $documents = is_array($pv['documents'] ?? null) ? array_values($pv['documents']) : [];
        $lignes = [
            ['texte' => 'PROCES-VERBAL DE DESTRUCTION', 'taille' => 16, 'gras' => true],
            ['texte' => 'Procès-verbal de destruction de documents archivés', 'taille' => 10, 'gras' => false],
            ['texte' => 'Identifiant : ' . (string) ($pv['id'] ?? '—'), 'taille' => 9, 'gras' => false],
            ['texte' => 'Date : ' . self::date((string) ($pv['date'] ?? '')), 'taille' => 9, 'gras' => false],
            ['texte' => 'Auteur : ' . (string) ($pv['auteur'] ?? '—'), 'taille' => 9, 'gras' => false],
            ['texte' => 'Motif : ' . (string) ($pv['motif'] ?? '—'), 'taille' => 9, 'gras' => false],
            ['texte' => 'Pièces détruites : ' . count($documents), 'taille' => 9, 'gras' => false],
            ['texte' => 'Empreinte du procès-verbal (SHA-256) : ' . (string) ($pv['empreinte_pv'] ?? '—'), 'taille' => 8, 'gras' => false],
            ['texte' => ' ', 'taille' => 9, 'gras' => false],
        ];

        foreach ($documents as $position => $document) {
            $document = is_array($document) ? $document : [];
            $lignes[] = [
                'texte' => ($position + 1) . '. ' . (string) ($document['numero_archive'] ?? '')
                    . ' — ' . (string) ($document['titre'] ?? ''),
                'taille' => 10, 'gras' => true,
            ];
            $lignes[] = [
                'texte' => 'Type : ' . (string) ($document['type'] ?? '—')
                    . ' · Fin de conservation : ' . self::dateCourte((string) ($document['echeance'] ?? ''))
                    . ' · Taille : ' . self::taille((int) ($document['taille'] ?? 0)),
                'taille' => 9, 'gras' => false,
            ];
            $lignes[] = [
                'texte' => 'Emplacement d’origine : ' . (string) ($document['chemin_relatif'] ?? '—'),
                'taille' => 8, 'gras' => false,
            ];
            $lignes[] = [
                'texte' => 'Empreinte SHA-256 : ' . (string) ($document['empreinte'] ?? '—'),
                'taille' => 8, 'gras' => false,
            ];
            $lignes[] = ['texte' => ' ', 'taille' => 9, 'gras' => false];
        }

        $lignes[] = [
            'texte' => 'Les fichiers ont été retirés du fonds à la date de cet acte. La ligne d’index est conservée, '
                . 'marquée détruite, et garde l’empreinte ci-dessus : aucune ligne de donnée n’est supprimée.',
            'taille' => 8, 'gras' => false,
        ];

        return $lignes;
    }

    /**
     * Coupe les textes trop longs pour la largeur A4 et répartit les lignes en pages.
     *
     * @param list<array{texte:string, taille:int, gras:bool}> $lignes
     * @return list<list<array{texte:string, taille:int, gras:bool, y:float}>>
     */
    private static function paginer(array $lignes): array
    {
        $pages = [];
        $page = [];
        $y = self::HAUT;
        foreach ($lignes as $ligne) {
            foreach (self::envelopper($ligne['texte']) as $morceau) {
                $hauteur = $ligne['taille'] + 5.0;
                if ($y - $hauteur < self::BAS) {
                    $pages[] = $page;
                    $page = [];
                    $y = self::HAUT;
                }
                $page[] = ['texte' => $morceau, 'taille' => $ligne['taille'], 'gras' => $ligne['gras'], 'y' => $y];
                $y -= $hauteur;
            }
        }
        if ($page !== []) {
            $pages[] = $page;
        }

        return $pages === [] ? [[]] : $pages;
    }

    /**
     * @param list<array{texte:string, taille:int, gras:bool, y:float}> $page
     */
    private static function contenu(array $page, int $numero, int $total): string
    {
        $contenu = '';
        foreach ($page as $ligne) {
            $police = $ligne['gras'] ? '/F2' : '/F1';
            $contenu .= 'BT ' . $police . ' ' . $ligne['taille'] . ' Tf 1 0 0 1 40 '
                . self::nombre($ligne['y']) . ' Tm (' . self::echapper($ligne['texte']) . ") Tj ET\n";
        }
        $contenu .= 'BT /F1 8 Tf 1 0 0 1 40 35 Tm (Page ' . $numero . ' / ' . $total . ") Tj ET\n";

        return $contenu;
    }

    /** @param array<int, string> $objets */
    private static function assembler(array $objets): string
    {
        ksort($objets);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objets as $numero => $objet) {
            $offsets[$numero] = strlen($pdf);
            $pdf .= $numero . " 0 obj\n" . $objet . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $total = count($objets) + 1;
        $pdf .= 'xref' . "\n0 " . $total . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer' . "\n<< /Size " . $total . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";

        return $pdf;
    }

    /** @return list<string> */
    private static function envelopper(string $texte): array
    {
        $texte = trim((string) preg_replace('/\s+/u', ' ', $texte));
        if ($texte === '') {
            return [''];
        }
        $lignes = [];
        $courante = '';
        foreach (explode(' ', $texte) as $mot) {
            if ($courante !== '' && mb_strlen($courante . ' ' . $mot) > self::LARGEUR) {
                $lignes[] = $courante;
                $courante = $mot;
            } else {
                $courante = $courante === '' ? $mot : $courante . ' ' . $mot;
            }
        }
        if ($courante !== '') {
            $lignes[] = $courante;
        }

        return $lignes;
    }

    private static function echapper(string $texte): string
    {
        $converti = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $texte);
        if ($converti === false) {
            $converti = (string) preg_replace('/[^\x20-\x7E]/', '?', $texte);
        }

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $converti);
    }

    private static function nombre(float $valeur): string
    {
        return rtrim(rtrim(number_format($valeur, 2, '.', ''), '0'), '.');
    }

    private static function date(string $iso): string
    {
        if (trim($iso) === '') {
            return '—';
        }
        try {
            return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('d.m.Y H:i');
        } catch (\Throwable) {
            return $iso;
        }
    }

    private static function dateCourte(string $iso): string
    {
        if (trim($iso) === '') {
            return '—';
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', substr($iso, 0, 10));

        return $date instanceof \DateTimeImmutable ? $date->format('d.m.Y') : $iso;
    }

    private static function taille(int $octets): string
    {
        if ($octets < 1024) {
            return $octets . ' o';
        }
        if ($octets < 1048576) {
            return round($octets / 1024, 1) . ' Ko';
        }

        return round($octets / 1048576, 1) . ' Mo';
    }
}
