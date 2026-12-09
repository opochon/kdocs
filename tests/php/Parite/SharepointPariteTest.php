<?php

declare(strict_types=1);

namespace Ged\Tests\Parite;

use PHPUnit\Framework\TestCase;

/**
 * Oracle de l'INVENTAIRE DE PARITÉ SHAREPOINT (lot parite-sharepoint-1) : ce qui est publié, ce qui
 * est mesuré, ce qui est exclu — et la cohérence entre les trois.
 *
 * Rien n'est « vert » par absence : un élément sans statut, un statut inconnu, une exclusion sans
 * raison écrite, un équivalent GEDv2 qui ne se charge pas ou une preuve qui n'existe pas font échouer
 * cet oracle. La synthèse publiée doit dire EXACTEMENT les mêmes chiffres que la recette.
 */
final class SharepointPariteTest extends TestCase
{
    private const STATUTS = ['couvert', 'couvert-autrement', 'absent', 'exclu'];

    /** @return array{elements:list<array<string,mixed>>} */
    private function inventaire(): array
    {
        $chemin = dirname(__DIR__, 3) . '/docs/parite/inventaire-sharepoint.json';
        self::assertFileExists($chemin, 'inventaire SharePoint absent');
        $decode = json_decode((string) file_get_contents($chemin), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decode);

        return $decode;
    }

    /** @return array{elements:array<string,array<string,mixed>>} */
    private function correspondance(): array
    {
        $chemin = dirname(__DIR__, 3) . '/docs/parite/correspondance-sharepoint.json';
        self::assertFileExists($chemin, 'correspondance SharePoint absente');
        $decode = json_decode((string) file_get_contents($chemin), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decode);

        return $decode;
    }

    public function testLInventaireVientDeLaDocumentationPubliqueEtNEstPasVide(): void
    {
        $inventaire = $this->inventaire();
        $elements = $inventaire['elements'] ?? [];
        self::assertGreaterThanOrEqual(20, count($elements), 'un inventaire trop court ne mesure rien');
        self::assertStringContainsString('learn.microsoft.com', (string) ($inventaire['source'] ?? ''));

        $ids = [];
        foreach ($elements as $element) {
            $id = (string) ($element['id'] ?? '');
            self::assertNotSame('', $id);
            self::assertArrayNotHasKey($id, $ids, 'identifiant dupliqué : ' . $id);
            $ids[$id] = true;
            self::assertStringStartsWith('https://learn.microsoft.com/', (string) ($element['reference'] ?? ''));
            self::assertNotSame('', (string) ($element['titre'] ?? ''));
            self::assertNotSame([], (array) ($element['familles'] ?? []), 'famille absente : ' . $id);
        }
    }

    public function testChaqueElementAAUnStatutValideEtUneRaisonSiExclu(): void
    {
        $elements = $this->inventaire()['elements'];
        $decisions = $this->correspondance()['elements'];

        foreach ($elements as $element) {
            $id = (string) $element['id'];
            self::assertArrayHasKey($id, $decisions, 'élément sans décision : ' . $id);
            $statut = (string) ($decisions[$id]['statut'] ?? '');
            self::assertContains($statut, self::STATUTS, 'statut invalide pour : ' . $id);
            if ($statut === 'exclu') {
                self::assertNotSame('', trim((string) ($decisions[$id]['raison'] ?? '')),
                    'exclusion sans raison écrite : ' . $id);
            }
        }
        self::assertSame([], array_values(array_diff(array_keys($decisions), array_column($elements, 'id'))),
            'décision pour un élément hors inventaire');
    }

    public function testUnCouvertCiteUnEquivalentQuiExisteEtUnePreuveExecutable(): void
    {
        $decisions = $this->correspondance()['elements'];
        $racine = dirname(__DIR__, 3);

        foreach ($decisions as $id => $decision) {
            if (!in_array((string) $decision['statut'], ['couvert', 'couvert-autrement'], true)) {
                continue;
            }
            $equivalent = (string) ($decision['equivalent'] ?? '');
            self::assertTrue(class_exists($equivalent), 'classe introuvable pour ' . $id . ' : ' . $equivalent);
            $preuve = (string) ($decision['preuve'] ?? '');
            self::assertFileExists($racine . '/' . $preuve, 'preuve absente pour ' . $id . ' : ' . $preuve);
        }
    }

    public function testLaSynthesePublieeDitLesMemesChiffresQueLaRecette(): void
    {
        $racine = dirname(__DIR__, 3);
        $recetteFichier = $racine . '/recette/parite-sharepoint.json';
        $markdownFichier = $racine . '/docs/parite/PARITE-SHAREPOINT.md';
        self::assertFileExists($recetteFichier, 'recette absente : rejouez php tools/parite/juge-sharepoint.php');
        self::assertFileExists($markdownFichier);

        $recette = json_decode((string) file_get_contents($recetteFichier), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $recette['erreurs'] ?? null, 'le juge a des causes rouges');
        $attendu = sprintf('| %d | %d | %d | 0 | %d |',
            (int) $recette['total'],
            (int) $recette['couverts'] + (int) $recette['couverts-autrement'],
            (int) $recette['absents'],
            (int) $recette['exclus'],
        );
        self::assertStringContainsString($attendu, (string) file_get_contents($markdownFichier),
            'la synthèse publiée ne correspond plus à la recette');
    }
}
