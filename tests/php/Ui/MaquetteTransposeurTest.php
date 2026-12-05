<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use PHPUnit\Framework\TestCase;

/**
 * Oracle du transposeur (lot v5-socle-bascule, passe 2).
 *
 * Le transposeur est la source des gabarits : ses garanties doivent être
 * vérifiées sur une maquette d'essai, pas seulement constatées dans les
 * fichiers déjà générés. Ce test transpose `fixtures/maquette` dans un dossier
 * temporaire et vérifie :
 *
 * - un en-tête et un rail recopiés deviennent l'inclusion des composants
 *   communs `Entete` / `Rail` (aucun en-tête ou rail en dur ne survit) ;
 * - l'en-tête commun porte la version (global `build`) ;
 * - liens, boutons, formulaires et champs sont paramétrables par la carte
 *   `gestes`, avec la valeur de la maquette en repli ;
 * - un identifiant `data-testid` de la maquette reste le repli mais devient
 *   paramétrable ;
 * - un jeton CSRF ne voit jamais son `name` réécrit, et un formulaire POST qui
 *   n'en porte pas en reçoit un ;
 * - une valeur déjà Twig n'est jamais réécrite.
 */
final class MaquetteTransposeurTest extends TestCase
{
    private string $racine;
    private string $sortie;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
        $this->sortie = sys_get_temp_dir() . '/ged-transposeur-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->supprimer($this->sortie);
    }

    public function testLeTransposeurGenereDesGestesParametrablesEtLesComposantsCommuns(): void
    {
        $this->transposer();

        $page = (string) file_get_contents($this->sortie . '/pages/Essai.twig');

        self::assertStringContainsString("{% include 'composants/Entete.twig'", $page);
        self::assertStringContainsString("{% include 'composants/Rail.twig'", $page);
        self::assertDoesNotMatchRegularExpression('/<header\b/', $page, 'aucun en-tête en dur');
        self::assertDoesNotMatchRegularExpression('/<nav\b[^>]*aria-label="Menu principal"/', $page, 'aucun rail en dur');

        // Lien : href et data-testid paramétrables, valeur de la maquette en repli.
        self::assertStringContainsString(
            "href=\"{{ gestes['essai.ouvrir-le-document'].href|default('/documents/42') }}\"",
            $page,
        );
        self::assertStringContainsString(
            "data-testid=\"{{ gestes['essai.ouvrir-le-document'].testid|default('essai-ouvrir') }}\"",
            $page,
            'un data-testid existant devient paramétrable sans changer le rendu',
        );

        // Bouton : identifiant paramétrable.
        self::assertStringContainsString(
            "data-testid=\"{{ gestes['essai.recharger'].testid|default('essai-recharger') }}\"",
            $page,
        );

        // Formulaire : clé stable tirée de son data-testid, action/method/testid.
        self::assertStringContainsString(
            "action=\"{{ gestes['essai.formulaire'].action|default('/essai/enregistrer') }}\"",
            $page,
        );
        self::assertStringContainsString(
            "method=\"{{ gestes['essai.formulaire'].method|default('post') }}\"",
            $page,
        );
        self::assertStringContainsString(
            "data-testid=\"{{ gestes['essai.formulaire'].testid|default('essai-formulaire') }}\"",
            $page,
        );

        // Champ d'un formulaire : name paramétrable par la carte du formulaire.
        self::assertStringContainsString(
            "name=\"{{ gestes['essai.formulaire'].champs.titre|default('titre') }}\"",
            $page,
        );
        // Un nom qui n'est pas un identifiant Twig (`documents[]`) garde la notation crochets :
        // `.champs.documents[]` serait une syntaxe Twig invalide et casserait le rendu.
        self::assertStringContainsString(
            "name=\"{{ gestes['essai.formulaire'].champs['documents[]']|default('documents[]') }}\"",
            $page,
        );
        self::assertStringNotContainsString('.champs.documents[]', $page);

        // CSRF existant : le name reste csrf, la valeur Twig n'est pas réécrite.
        self::assertStringContainsString('<input type="hidden" name="csrf" value="{{ csrf }}">', $page);

        // Formulaire POST sans jeton : clé tirée de son action, jeton injecté.
        self::assertStringContainsString(
            "action=\"{{ gestes['essai.sans-jeton'].action|default('/essai/sans-jeton') }}\"",
            $page,
        );
        self::assertStringContainsString(
            '<input type="hidden" name="csrf" value="{{ gestes[\'essai.sans-jeton\'].csrf|default(csrf|default(\'\')) }}">',
            $page,
            'le jeton injecté garde son name et se branche sur le geste du formulaire',
        );
        self::assertStringContainsString(
            "name=\"{{ gestes['essai.sans-jeton'].champs.note|default('note') }}\"",
            $page,
        );

        // Une valeur déjà Twig n'est jamais réécrite.
        self::assertStringContainsString('href="{{ lien_deja_branche }}"', $page);
        self::assertStringNotContainsString(
            "gestes['essai.lien-deja-branche'].href",
            $page,
            'un href déjà branché garde la main du fournisseur',
        );

        $entete = (string) file_get_contents($this->sortie . '/composants/Entete.twig');
        self::assertStringContainsString('produit-version-maquette', $entete, 'la version survit à la régénération');
        self::assertStringContainsString('build.libelle', $entete);
        self::assertStringContainsString('data-testid="entete"', $entete);
        self::assertStringContainsString("initiales|default('OP')", $entete);
    }

    /** Transpose la maquette d'essai dans le dossier temporaire, ou saute si Python manque. */
    private function transposer(): void
    {
        $python = getenv('CMD4_PYTHON') ?: (DIRECTORY_SEPARATOR === '\\' ? 'python' : 'python3');
        exec(escapeshellarg($python) . ' -V 2>&1', $version, $code);
        if ($code !== 0) {
            self::markTestSkipped("Transposeur non vérifié : interpréteur Python introuvable ($python).");
        }

        $sortie = [];
        $commande = escapeshellarg($python)
            . ' ' . escapeshellarg($this->racine . '/tools/ui/transposer.py')
            . ' ' . escapeshellarg($this->racine . '/tests/php/Ui/fixtures/maquette')
            . ' ' . escapeshellarg($this->sortie) . ' 2>&1';
        exec($commande, $sortie, $code);
        self::assertSame(0, $code, "Le transposeur doit réussir :\n" . implode("\n", $sortie));
        self::assertFileExists($this->sortie . '/pages/Essai.twig');
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        foreach (scandir($chemin) ?: [] as $entree) {
            if ($entree === '.' || $entree === '..') {
                continue;
            }
            $cible = $chemin . '/' . $entree;
            is_dir($cible) ? $this->supprimer($cible) : @unlink($cible);
        }
        @rmdir($chemin);
    }
}
