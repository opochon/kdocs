<?php

declare(strict_types=1);

namespace Ged\Ingestion;

/**
 * Contrôle PARTIEL d'une copie PDF/A, en PHP, sans veraPDF (pas de Java sur le poste) :
 *
 *  - en-tête PDF et absence de chiffrement ;
 *  - métadonnées XMP `pdfaid:part = 2` et `pdfaid:conformance = B` (l'identité PDF/A-2b déclarée) ;
 *  - OutputIntent présent, de type GTS_PDFA1 (profil sRGB) ;
 *  - polices : aucune police déclarée sans fichier embarqué (`/FontFile`, `/FontFile2`, `/FontFile3`).
 *
 * Constat du poste (Ghostscript 10.03, 03-12-2026) : les objets du catalogue et l'OutputIntent sont
 * enfermés dans des flux d'objets (`/ObjStm`) compressés en Flate. Le contrôle décomprime donc les flux
 * Flate bornés avant de chercher les marqueurs ; sans cela, une copie correcte était refusée à tort.
 *
 * C'est un contrôle de SURFACE, pas une validation de conformité : il ne suit pas les références PDF
 * (donc ne prouve pas qu'un `/BaseFont` est bien embarqué, seulement qu'un `/FontFile` existe), ni les
 * règles fines du standard (transparence, jeux de caractères, ToUnicode…). **veraPDF reste la
 * validation de recette.**
 */
final class ControlePdfA
{
    public const PORTEE = 'partiel';

    /**
     * @return array{ok:bool, portee:string, points:array<string, bool>, raison:string}
     */
    public static function controler(string $fichier): array
    {
        $points = [
            'xmp_pdfa_part2' => false,
            'xmp_conformance_b' => false,
            'output_intent_srgb' => false,
            'sans_chiffrement' => false,
            'polices_incorporees' => false,
        ];
        $brut = is_file($fichier) ? (string) file_get_contents($fichier) : '';
        if ($brut === '' || !str_starts_with($brut, '%PDF-')) {
            return self::bilan($points, 'la copie n’est pas un fichier PDF lisible');
        }
        $brut = self::avecFluxDecompresses($brut);

        $points['sans_chiffrement'] = preg_match('#/Encrypt\b#', $brut) !== 1
            && preg_match('#/Filter\s*/Standard#', $brut) !== 1;
        $points['xmp_pdfa_part2'] = self::xmp($brut, 'pdfaid:part') === '2';
        $points['xmp_conformance_b'] = strtoupper((string) self::xmp($brut, 'pdfaid:conformance')) === 'B';
        $points['output_intent_srgb'] = str_contains($brut, '/OutputIntent') && str_contains($brut, '/GTS_PDFA1')
            && str_contains($brut, '/DestOutputProfile');
        $points['polices_incorporees'] = self::policesIncorporees($brut);

        return self::bilan($points, '');
    }

    /**
     * XMP : les valeurs sont écrites tantôt avec des guillemets doubles, tantôt avec des apostrophes selon
     * le producteur ; le contrôle lit la valeur, pas un format d'échappement.
     */
    private static function xmp(string $brut, string $propriete): ?string
    {
        if (preg_match('/' . preg_quote($propriete, '/') . '\s*=\s*(["\'])(.*?)\1/', $brut, $m) === 1) {
            return $m[2];
        }

        return null;
    }

    /**
     * Octets bruts PLUS le contenu décompressé des flux Flate, borné : Ghostscript 10.03 écrit le
     * catalogue et l'OutputIntent dans des flux d'objets compressés. Un flux illisible (image, autre
     * filtre) est simplement ignoré ; ce n'est jamais une erreur de contrôle.
     */
    private static function avecFluxDecompresses(string $brut): string
    {
        $morceaux = [$brut];
        $total = 0;
        if (preg_match_all('#stream?
(.*?)endstream#s', $brut, $flux) === false) {
            return $brut;
        }
        foreach ($flux[1] as $contenu) {
            $contenu = rtrim($contenu, "\r\n");
            // Borne AVANT décompression : un flux d'image gonfle à des dizaines de Mo (constaté sur une
            // pièce réelle : 69 Mo en une allocation, mémoire épuisée). Le contrôle cherche des marqueurs
            // dans le catalogue, jamais dans les images : 8 Mo suffisent largement.
            $clair = @gzuncompress($contenu, 8 * 1024 * 1024);
            if ($clair === false) {
                $clair = @gzinflate($contenu, 8 * 1024 * 1024);
            }
            if ($clair === false || $clair === '') {
                continue;
            }
            $morceaux[] = $clair;
            $total += strlen($clair);
            if ($total > 64 * 1024 * 1024) {
                break;  // garde-fou mémoire : une copie PDF/A de recette reste bien en dessous
            }
        }

        return implode("
", $morceaux);
    }

    /**
     * Aucune police déclarée (`/BaseFont`) ne doit rester sans fichier embarqué. Un PDF image seul sans
     * police est conforme (rien à incorporer). Voir la limite « surface » dans le commentaire de classe.
     */
    private static function policesIncorporees(string $brut): bool
    {
        // Un même nom de police apparaît plusieurs fois (objet, flux compressé, doublon de
        // sous-ensemble) : compter les /BaseFont bruts donnait de FAUX NÉGATIFS (copie refusée alors
        // que pdffonts la dit embarquée). On compare donc le nombre de NOMS distincts au nombre de
        // fichiers de police : chaque police citée doit avoir son /FontFile, /FontFile2 ou /FontFile3.
        if (preg_match_all('#/BaseFont\s*/([^\s/\[\]<>()]+)#', $brut, $trouves) === false || $trouves[1] === []) {
            return true;
        }
        $noms = array_values(array_unique($trouves[1]));
        $fichiers = preg_match_all('#/FontFile[23]?\b#', $brut);

        return $fichiers !== false && $fichiers >= count($noms);
    }

    /**
     * @param array<string, bool> $points
     * @return array{ok:bool, portee:string, points:array<string, bool>, raison:string}
     */
    private static function bilan(array $points, string $raison): array
    {
        $manquants = array_keys(array_filter($points, static fn (bool $ok): bool => !$ok));
        if ($raison === '' && $manquants !== []) {
            $raison = 'contrôle partiel en échec : ' . implode(', ', $manquants);
        }

        return ['ok' => $manquants === [] && $raison === '', 'portee' => self::PORTEE, 'points' => $points, 'raison' => $raison];
    }
}
