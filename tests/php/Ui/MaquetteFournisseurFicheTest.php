<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\FournisseurFiche;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur FICHE (lot v5-brancher-fiche) : les clés rendues sont
 * EXACTEMENT celles de `renderVals()` de la maquette, et les versions, accès et
 * lignes d'activité viennent du fonds réel — jamais d'un texte figé.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class MaquetteFournisseurFicheTest extends TestCase
{
    use SupportArchivage;
    use ContratMaquette;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLeContratDeClefsEtDeFormesEstCeluiDeLaMaquette(): void
    {
        $id = $this->deposer('contrat-fictif.txt', ['titre' => 'Contrat fictif de maintenance', 'type' => 'Contrat']);
        $seconde = tempnam(sys_get_temp_dir(), 'gedv2-fiche-');
        self::assertIsString($seconde);
        file_put_contents($seconde, 'contenu de la deuxième version');
        $this->depot()->remplacerContenu($id, $seconde, 'testeur@gedv2.test');
        @unlink($seconde);

        $valeurs = (new FournisseurFiche(dirname(__DIR__, 3)))->valeurs($this->requete($id, 'Versions'));

        self::assertSame($this->clesContrat('Fiche'), array_keys($valeurs));
        self::assertCount(5, $valeurs['tabs']);
        self::assertSame(['label', 'pick', 'style'], array_keys($valeurs['tabs'][0]));
        self::assertTrue($valeurs['tVersions']);
        self::assertFalse($valeurs['tProps']);
        self::assertNotEmpty($valeurs['versions'], 'la version réellement archivée est rendue');
        self::assertSame(['n', 'quoi', 'quand', 'qui', 'action'], array_keys($valeurs['versions'][0]));
        self::assertSame(['nom', 'niveau', 'ini', 'coul'], array_keys($valeurs['acces'][0] ?? [
            'nom' => '', 'niveau' => '', 'ini' => '', 'coul' => '',
        ]));
        self::assertSame(['quoi', 'quand'], array_keys($valeurs['activite'][0] ?? ['quoi' => '', 'quand' => '']));
        self::assertStringContainsString('Version', (string) $valeurs['activite'][0]['quoi']);
    }

    public function testUnIdentifiantInconnuRetombeSurLesValeursDeLaMaquetteSansEchouer(): void
    {
        $valeurs = (new FournisseurFiche(dirname(__DIR__, 3)))->valeurs($this->requete(999999999, 'Propriétés'));

        self::assertSame($this->clesContrat('Fiche'), array_keys($valeurs));
        self::assertTrue($valeurs['tProps']);
        self::assertNotEmpty($valeurs['versions'], 'le repli de maquette reste rendable');
    }

    private function requete(int $id, string $onglet): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/documents/' . $id)
            ->withQueryParams(['onglet' => $onglet])
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test', 'compte' => null,
                'permissions' => ['*'], 'csrf' => 'jeton-test',
            ]);
    }
}
