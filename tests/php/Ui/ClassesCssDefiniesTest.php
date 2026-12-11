<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use PHPUnit\Framework\TestCase;

/**
 * Toute classe du cadre (`kg-…`, `k-…`) écrite dans un gabarit doit exister dans `kg.css`.
 *
 * 11.12 : 29 classes utilitaires n'étaient définies nulle part. Leur effet était perdu en silence ; le plus
 * visible, `kg-relative` absent, plaçait la case « Sélectionner » d'une vignette par rapport à la PAGE, sur
 * le logo. Les parcours e2e ne le voyaient pas : ils cliquent, ils ne regardent pas.
 */
final class ClassesCssDefiniesTest extends TestCase
{
    /** Repères posés pour les scripts (aucun style attendu) et préfixes complétés par Twig. */
    private const SANS_STYLE = ['kg-dot--ronde', 'kg-icone-type', 'k-it'];
    private const PREFIXES_DYNAMIQUES = ['kg-piece-e-'];

    public function testChaqueClasseDuCadreEcriteDansUnGabaritEstDefinieDansKgCss(): void
    {
        $racine = dirname(__DIR__, 3);
        $css = (string) file_get_contents($racine . '/public/assets/css/kg.css');
        preg_match_all('/\.((?:kg|k)-[A-Za-z0-9_-]+)/', $css, $trouvees);
        $definies = array_fill_keys($trouvees[1], true);

        $manquantes = [];
        $iterateur = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($racine . '/templates/maquette'));
        foreach ($iterateur as $fichier) {
            if (!$fichier->isFile() || $fichier->getExtension() !== 'twig') {
                continue;
            }
            $source = (string) file_get_contents($fichier->getPathname());
            preg_match_all('/class="([^"{]*)/', $source, $attributs);
            foreach ($attributs[1] as $liste) {
                foreach (preg_split('/\s+/', trim($liste)) ?: [] as $classe) {
                    if (preg_match('/^(?:kg|k)-[A-Za-z0-9_-]+$/', $classe) !== 1 || isset($definies[$classe])
                        || in_array($classe, self::SANS_STYLE, true)) {
                        continue;
                    }
                    foreach (self::PREFIXES_DYNAMIQUES as $prefixe) {
                        if (str_starts_with($classe, $prefixe)) {
                            continue 2;
                        }
                    }
                    $manquantes[$classe][] = $fichier->getFilename();
                }
            }
        }
        ksort($manquantes);
        $detail = implode("\n", array_map(
            static fn (string $c, array $f): string => $c . ' (' . implode(', ', array_unique($f)) . ')',
            array_keys($manquantes),
            $manquantes,
        ));
        self::assertSame([], array_keys($manquantes), "classes sans définition dans kg.css :\n" . $detail);
    }
}
