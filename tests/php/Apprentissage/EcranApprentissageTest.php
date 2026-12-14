<?php

declare(strict_types=1);

namespace Ged\Tests\Apprentissage;

use Ged\Classement\ApprentissageRegles\DepotRegles;
use Ged\Classement\ApprentissageRegles\RegleApprise;
use Ged\Classement\Correspondances;
use Ged\Kernel;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle HTTP de l'écran d'administration « Apprentissage » : rendu dans le cadre commun, analyse
 * déclenchée par le formulaire, puis Valider / Modifier / Refuser par les routes réelles. Un dossier
 * hors du fonds répond 422 avec une cause nommée, jamais un 500 muet.
 */
final class EcranApprentissageTest extends TestCase
{
    use SupportApprentissage;

    protected function setUp(): void
    {
        $this->setUpApprentissage();
        putenv('IA_URL');
        putenv('IA_MODELE');
    }

    public function testLEcranRendLeFormulaireEtLanceLAnalyseSansAppelIA(): void
    {
        $this->corpusWaelti();
        $page = $this->get('/apprentissage');
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        self::assertStringContainsString('data-testid="ecran-apprentissage"', $html);
        self::assertStringContainsString('data-testid="formulaire-analyse"', $html);
        self::assertStringContainsString('data-testid="champ-dossier-analyse"', $html);
        self::assertStringContainsString('data-testid="menu"', $html, 'le rail commun est présent');
        self::assertStringContainsString('IA non configurée', $html);
        self::assertStringContainsString('data-testid="apprentissage-vide"', $html);

        $reponse = $this->poster('/apprentissage/analyser', ['dossier' => '']);
        self::assertSame(303, $reponse->getStatusCode());
        $location = $reponse->getHeaderLine('Location');
        self::assertStringStartsWith('/apprentissage?', $location);
        self::assertStringContainsString('message=', $location);

        $apres = (string) $this->get('/apprentissage')->getBody();
        self::assertStringContainsString('data-testid="apprentissage-liste"', $apres);
        self::assertStringContainsString('Fournisseurs/Hornbach/{année}', $apres);
        self::assertStringContainsString('proposée', $apres);
        self::assertStringContainsString('pièce(s) confirment', $apres);
        self::assertStringContainsString('contre-exemple(s)', $apres);
        self::assertStringContainsString('data-testid="apprentissage-derniere-analyse"', $apres);
        self::assertStringContainsString('analyse statistique seule', $apres);
    }

    public function testValiderModifierEtRefuserPassentParLesRoutesReelles(): void
    {
        $this->corpusWaelti();
        self::assertSame(303, $this->poster('/apprentissage/analyser', ['dossier' => ''])->getStatusCode());
        $regles = (new DepotRegles($this->config))->regles();
        $delta = null;
        foreach ($regles as $regle) {
            if (RegleApprise::condition($regle, 'emetteur') === 'Delta') {
                $delta = $regle;
            }
        }
        self::assertNotNull($delta);
        $id = (string) $delta['id'];

        $modifiee = $this->poster('/apprentissage/regle/' . $id . '/modifier', [
            'nom' => 'Delta — factures fournisseurs',
            'condition_type' => '',
            'condition_emetteur' => 'Delta',
            'action_dossier' => 'Fournisseurs/Delta/Neuf/{année}',
        ]);
        self::assertSame(303, $modifiee->getStatusCode());
        $relue = (new DepotRegles($this->config))->trouver($id);
        self::assertNotNull($relue);
        self::assertSame('Delta — factures fournisseurs', $relue['nom']);
        self::assertSame('Fournisseurs/Delta/Neuf/{année}', RegleApprise::actionDossier($relue));

        $validee = $this->poster('/apprentissage/regle/' . $id . '/valider', []);
        self::assertSame(303, $validee->getStatusCode());
        $relue = (new DepotRegles($this->config))->trouver($id);
        self::assertNotNull($relue);
        self::assertSame('validee', $relue['etat']);
        $correspondances = (new Correspondances($this->config))->regles();
        $reelle = array_values(array_filter($correspondances, static fn (array $r): bool =>
            $r['champ'] === 'dossier' && $r['valeur'] === 'Fournisseurs/Delta/Neuf/{année}'));
        self::assertCount(1, $reelle);
        self::assertTrue($reelle[0]['actif']);

        $refusee = $this->poster('/apprentissage/regle/' . $id . '/refuser', []);
        self::assertSame(303, $refusee->getStatusCode());
        $relue = (new DepotRegles($this->config))->trouver($id);
        self::assertNotNull($relue);
        self::assertSame('refusee', $relue['etat']);
        $correspondance = (new Correspondances($this->config))->trouver((string) $reelle[0]['id']);
        self::assertNotNull($correspondance);
        self::assertFalse($correspondance['actif'], 'refuser désactive la correspondance sans la supprimer');
        $html = (string) $this->get('/apprentissage')->getBody();
        self::assertStringContainsString('refusée', $html);
    }

    public function testUnDossierHorsDuFondsRepond422Nomme(): void
    {
        $this->corpusWaelti();
        $reponse = $this->poster('/apprentissage/analyser', ['dossier' => '../evasion']);

        self::assertSame(422, $reponse->getStatusCode());
        $corps = (string) $reponse->getBody();
        self::assertStringContainsString('hors du fonds', $corps);
        self::assertStringContainsString('POST /apprentissage/analyser', $corps);
    }

    private function get(string $chemin): ResponseInterface
    {
        return Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('GET', $chemin),
        );
    }

    /** @param array<string, string> $corps */
    private function poster(string $chemin, array $corps): ResponseInterface
    {
        return Kernel::creer(dirname(__DIR__, 3))->handle(
            (new ServerRequestFactory())->createServerRequest('POST', $chemin)->withParsedBody($corps),
        );
    }
}
