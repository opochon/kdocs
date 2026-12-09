<?php

declare(strict_types=1);

namespace Ged\Tests\Perf;

use Ged\Kernel;
use Ged\Tests\Archivage\SupportArchivage;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Budgets de durée des écrans (défauts HE-060 relevés le 09.12 : « aperçu ~2 s », « Instantanés 2,7 s »).
 *
 * Ces deux défauts n'avaient AUCUN oracle de durée : on pouvait les constater à l'œil et les perdre de
 * vue. Deux seuils sont écrits ici, mesurés côté serveur (la part que l'application contrôle) :
 *
 * - **vue répétée < 1,5 s** : c'est ce que vit l'utilisateur qui revient sur l'écran. C'est le seuil
 *   de la plan, et c'est lui qui a fait tomber « Instantanés 2,7 s » : la détection de plateforme
 *   (1,6 s de commandes système) était refaite à CHAQUE affichage, elle est désormais en cache 60 s.
 * - **première vue < 4 s** : la découverte de la plateforme se paie une fois (VSS, outils, audit) ;
 *   le seuil large empêche seulement qu'elle dérive sans qu'on le voie.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class BudgetEcranTest extends TestCase
{
    use SupportArchivage;

    /** Seuil de la plan pour une vue répétée. */
    private const BUDGET_MS = 1500;

    /** Seuil de la PREMIÈRE vue : découverte de plateforme comprise. */
    private const BUDGET_PREMIERE_VUE_MS = 4000;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLeVoletDApercuRendSousLeBudget(): void
    {
        $id = $this->deposer('apercu-budget.pdf', [
            'titre' => 'Document du budget d\'aperçu',
            'type' => 'Facture',
            'emetteur' => 'Émetteur Fictif',
            'date' => '2026-12-01',
            'dossier' => '2026/Facture',
        ]);

        [$code, $html, $premier] = $this->chronometrer('/documents?doc=' . $id . '&details=1');
        self::assertSame(200, $code, substr($html, 0, 400));
        self::assertStringContainsString('data-testid="apercu-pdf"', $html);
        self::assertLessThan(self::BUDGET_PREMIERE_VUE_MS, $premier,
            'la première vue du volet reste bornée (mesuré ' . $premier . ' ms)');

        [$code2, $html2, $second] = $this->chronometrer('/documents?doc=' . $id . '&details=1');
        self::assertSame(200, $code2, substr($html2, 0, 400));
        self::assertLessThan(self::BUDGET_MS, $second,
            'le volet d\'aperçu se rend sous ' . self::BUDGET_MS . ' ms à la vue répétée (mesuré ' . $second . ' ms)');
    }

    public function testLEcranInstantanesRendSousLeBudgetALaVueRepetee(): void
    {
        [$code, $html, $premier] = $this->chronometrer('/instantanes');
        self::assertSame(200, $code, substr($html, 0, 400));
        self::assertStringContainsString('data-testid="ecran-instantanes"', $html);
        self::assertLessThan(self::BUDGET_PREMIERE_VUE_MS, $premier,
            'la première vue des Instantanés reste bornée (mesuré ' . $premier . ' ms)');

        [$code2, $html2, $second] = $this->chronometrer('/instantanes');
        self::assertSame(200, $code2, substr($html2, 0, 400));
        self::assertLessThan(self::BUDGET_MS, $second,
            'l\'écran Instantanés se rend sous ' . self::BUDGET_MS . ' ms à la vue répétée (mesuré ' . $second . ' ms)');
    }

    /** @return array{int, string, int} code, HTML, durée en millisecondes. */
    private function chronometrer(string $chemin): array
    {
        $debut = hrtime(true);
        [$code, $html] = $this->get($chemin);

        return [$code, $html, (int) ((hrtime(true) - $debut) / 1_000_000)];
    }

    /** @return array{int, string} */
    private function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle($this->requete($chemin));

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    private function requete(string $chemin): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
    }
}
