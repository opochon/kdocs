<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\EspacePartage\PartageCourriel;
use Ged\Tests\EspacePartage\SupportEspace;
use Ged\Ui\Maquette\FournisseurPartages;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur PARTAGES (lot v5-brancher-fiche) : la seule clé `rows`
 * de la maquette est rendue. L'onglet « Par moi » liste aussi les partages par
 * COURRIEL (registre portable de `Ged\EspacePartage\PartageCourriel`) et les
 * partages internes historiques, sans doublon.
 *
 * Base gedv2_test seulement, fonds éphémère, adresses `@exemple.test`.
 */
final class MaquetteFournisseurPartagesTest extends TestCase
{
    use SupportEspace;
    use ContratMaquette;

    private string $mailsDir;
    private string|false $transportAvant;
    private string|false $mailsAvant;
    private string|false $expediteurAvant;
    private string|false $urlAvant;
    private string|false $urlPubliqueAvant;

    protected function setUp(): void
    {
        $this->setUpEspace();
        $this->mailsDir = $this->racine . '/mails';
        mkdir($this->mailsDir, 0775, true);
        $this->transportAvant = getenv('GED_MAIL_TRANSPORT');
        $this->mailsAvant = getenv('GED_MAIL_DOSSIER');
        $this->expediteurAvant = getenv('GED_MAIL_EXPEDITEUR');
        $this->urlAvant = getenv('APP_URL');
        $this->urlPubliqueAvant = getenv('APP_URL_PUBLIQUE');
        putenv('GED_MAIL_TRANSPORT=fichier');
        putenv('GED_MAIL_DOSSIER=' . $this->mailsDir);
        putenv('GED_MAIL_EXPEDITEUR=partage@exemple.test');
        putenv('APP_URL=http://ged.exemple.test');
        putenv('APP_URL_PUBLIQUE=https://ged.exemple.test');
        \Ged\Socle\Registre::oublier();
    }

    protected function tearDown(): void
    {
        $this->transportAvant === false ? putenv('GED_MAIL_TRANSPORT') : putenv('GED_MAIL_TRANSPORT=' . $this->transportAvant);
        $this->mailsAvant === false ? putenv('GED_MAIL_DOSSIER') : putenv('GED_MAIL_DOSSIER=' . $this->mailsAvant);
        $this->expediteurAvant === false ? putenv('GED_MAIL_EXPEDITEUR') : putenv('GED_MAIL_EXPEDITEUR=' . $this->expediteurAvant);
        $this->urlAvant === false ? putenv('APP_URL') : putenv('APP_URL=' . $this->urlAvant);
        $this->urlPubliqueAvant === false ? putenv('APP_URL_PUBLIQUE') : putenv('APP_URL_PUBLIQUE=' . $this->urlPubliqueAvant);
        $this->tearDownEspace();
    }

    public function testLignePartageeParCourrielAuModeleDeLaMaquette(): void
    {
        $document = $this->deposerPiece('Facture fictive partagée', 'Comptabilité/2026');
        $auteur = 'alice@exemple.test';
        $resultat = (new PartageCourriel(new \Ged\Config(dirname(__DIR__, 3))))
            ->partager($document, $auteur, 'bob@exemple.test', 'lecture', '2099-01-31', 'Voici la facture.', null, ['*']);
        self::assertCount(1, $resultat['partages']);

        $fournisseur = new FournisseurPartages(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete($auteur, 'par-moi'));

        self::assertSame($this->clesContrat('Partages'), array_values(array_intersect(array_keys($valeurs), $this->clesContrat('Partages'))));
        self::assertArrayHasKey('_meta', $valeurs, 'compteurs réels des onglets, hors contrat');
        self::assertNotEmpty($valeurs['rows'], 'le partage par courriel est listé');
        $ligne = $valeurs['rows'][0];
        self::assertSame(
            ['nom', 'chemin', 'par', 'ini', 'coul', 'le', 'droit', 'expire', 'expCoul', 'ico', 'fond', 'trait'],
            array_keys($ligne),
        );
        self::assertSame('Facture fictive partagée', $ligne['nom']);
        self::assertStringStartsWith('Documents ›', $ligne['chemin']);
        self::assertSame('bob@exemple.test', $ligne['par']);
        self::assertSame('Lecture', $ligne['droit']);
        self::assertSame('31.01.2099', $ligne['expire']);
        self::assertSame('#424242', $ligne['expCoul']);
        self::assertNotSame('', $ligne['ico']);
        self::assertMatchesRegularExpression('/^\d{2}\.\d{2}\.\d{4}$/', $ligne['le']);
        self::assertSame($document, $fournisseur->liens[$ligne['nom']] ?? null, 'le nom pointe le document réel');
        self::assertSame(['avec-moi', 'par-moi', 'liens-publics'], array_keys($fournisseur->compteurs));
        self::assertGreaterThanOrEqual(1, $fournisseur->compteurs['par-moi'], 'compteur réel de l’onglet');
        self::assertSame('par-moi', $fournisseur->onglet);
        self::assertNotSame('', $fournisseur->csrf, 'les actions de ligne portent un jeton CSRF');
        self::assertNotEmpty($fournisseur->meta, 'métadonnées des menus de ligne');
        self::assertSame($document, $fournisseur->meta[0]['document']);
        self::assertSame('par-moi', $fournisseur->meta[0]['onglet']);
        self::assertTrue($fournisseur->meta[0]['courriel'], 'le partage par courriel est identifié');
    }

    public function testLesOngletsSansPartageRendentUneListeVideSansEchouer(): void
    {
        $valeurs = (new FournisseurPartages(dirname(__DIR__, 3)))->valeurs($this->requete('inconnu@exemple.test', 'liens-publics'));

        self::assertSame(['rows', '_meta'], array_keys($valeurs));
        self::assertSame([], $valeurs['rows']);
    }

    private function requete(string $utilisateur, string $onglet): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/partages-avec-moi')
            ->withQueryParams(['onglet' => $onglet])
            ->withAttribute('ged.session', [
                'utilisateur' => $utilisateur, 'compte' => null,
                'permissions' => ['*'], 'csrf' => 'jeton-test',
            ]);
    }
}
