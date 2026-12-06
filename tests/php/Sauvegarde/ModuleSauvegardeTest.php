<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use Ged\Kernel;
use Ged\Sauvegarde\RegistreSauvegardes;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle HTTP des gestes de sauvegarde de l'écran Application : le bouton Lancer soumet vraiment
 * une sauvegarde, les réglages s'enregistrent, et une restauration sans confirmation revient avec
 * une cause NOMMÉE (jamais un 500 muet).
 */
final class ModuleSauvegardeTest extends TestCase
{
    use SupportSauvegarde;

    private string|false $reglagesAvant;
    private string|false $securiteAvant;

    protected function setUp(): void
    {
        $this->setUpSauvegarde();
        $this->reglagesAvant = getenv('SAUVEGARDE_REGLAGES');
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('SAUVEGARDE_REGLAGES=' . $this->bac() . '/sauvegarde.json');
        putenv('SECURITE_DOSSIER=' . $this->bac() . '/securite');
    }

    protected function tearDown(): void
    {
        $this->reglagesAvant === false ? putenv('SAUVEGARDE_REGLAGES') : putenv('SAUVEGARDE_REGLAGES=' . $this->reglagesAvant);
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->tearDownSauvegarde();
    }

    public function testLeBoutonLancerSoumetVraimentUneSauvegarde(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf', 'pièce du parcours HTTP');

        $reponse = $this->poster('/application/sauvegarde/lancer');
        self::assertSame(303, $reponse->getStatusCode());
        self::assertStringContainsString('sauvegarde=reussie', $reponse->getHeaderLine('Location'));
        $archives = glob($this->destination() . '/*.tar.gz') ?: [];
        self::assertCount(1, $archives);
        $registre = (new RegistreSauvegardes($this->destination()))->lire();
        self::assertSame('reussie', $registre['archives'][0]['etat'] ?? '');
        self::assertSame(1, (int) ($registre['archives'][0]['documents'] ?? 0));
    }

    public function testLesReglagesSeEnregistrent(): void
    {
        $reponse = $this->poster('/application/sauvegarde/configurer', [
            'destination' => $this->destination(),
            'quotidiennes' => '9',
            'hebdomadaires' => '3',
            'mensuelles' => '6',
            'heure' => '3',
            'seuil_disque' => '25',
        ]);
        self::assertSame(303, $reponse->getStatusCode());
        self::assertStringContainsString('sauvegarde=reglages', $reponse->getHeaderLine('Location'));
        $json = json_decode((string) file_get_contents($this->bac() . '/sauvegarde.json'), true);
        self::assertSame(9, $json['quotidiennes']);
        self::assertSame(3, $json['hebdomadaires']);
        self::assertSame(6, $json['mensuelles']);
        self::assertSame(3, $json['heure']);
        self::assertSame(25, (int) $json['seuil_disque']);
    }

    public function testUneRestaurationSansConfirmationRevientAvecSaCause(): void
    {
        $this->documentFactice('2026/Facture/Exemple.pdf');
        $this->poster('/application/sauvegarde/lancer');
        $archive = basename((string) (glob($this->destination() . '/*.tar.gz') ?: [''])[0]);

        $reponse = $this->poster('/application/sauvegarde/restaurer', [
            'archive' => $archive,
            'confirmation' => 'non',
        ]);
        self::assertSame(303, $reponse->getStatusCode());
        $location = rawurldecode($reponse->getHeaderLine('Location'));
        self::assertStringContainsString('sauvegarde=echec', $location);
        self::assertStringContainsString('confirmation', $location);
    }

    /** @param array<string, string> $corps */
    private function poster(string $chemin, array $corps = []): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }
}
