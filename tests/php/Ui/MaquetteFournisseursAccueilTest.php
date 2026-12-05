<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\EspacePartage\EspacePerso;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\FournisseurAccueil;
use Ged\Ui\Maquette\FournisseurMonEspace;
use Ged\Ui\Widgets;
use Ged\Socle\Vues;
use Ged\Ui\Maquette\Ecran;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class MaquetteFournisseursAccueilTest extends TestCase
{
    use SupportArchivage;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testAccueilRespecteLeContratEtLesCompteursDuService(): void
    {
        $requete = $this->requete();
        $valeurs = (new FournisseurAccueil(dirname(__DIR__, 3)))->valeurs($requete);
        self::assertSame($this->cles('Accueil'), array_keys($valeurs));
        $source = Widgets::depuisRacine(dirname(__DIR__, 3), 'lecteur-fictif@gedv2.test');
        $etat = $source->contenu('tableau-de-bord', 'etat-fonds');
        self::assertSame((string) $etat['a_classer'], $valeurs['kpi'][0]['n']);
        self::assertSame((string) $etat['classes_semaine'], $valeurs['kpi'][1]['n']);
        self::assertSame((string) $source->compterWorkflows(), $valeurs['kpi'][2]['n']);
        self::assertSame((string) $etat['documents'], $valeurs['kpi'][3]['n']);
        foreach ($valeurs['kpi'] as $kpi) {
            self::assertSame(['n', 'label', 'coul', 'href'], array_keys($kpi));
            self::assertStringStartsWith('/', $kpi['href']);
        }
    }

    public function testMonEspaceLitLesFavorisEtRecentsDuLecteurUniquement(): void
    {
        $id = $this->deposer('contrat-fictif.pdf', ['titre' => 'Contrat synthétique', 'type' => 'Contrat']);
        $espace = new EspacePerso($this->configArchivage());
        $espace->ajouterFavori('lecteur-fictif@gedv2.test', $id);
        $espace->enregistrerConsultation('lecteur-fictif@gedv2.test', $id);
        $fournisseur = new FournisseurMonEspace(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete());
        self::assertSame($this->cles('MonEspace'), array_keys($valeurs));
        self::assertSame('Contrat synthétique', $valeurs['favoris'][0]['nom']);
        self::assertSame('Contrat synthétique', $valeurs['recents'][0]['nom']);
        self::assertSame(['nom', 'lieu', 'quand', 'ico', 'fond', 'trait'], array_keys($valeurs['favoris'][0]));
        self::assertSame(['nom', 'quand', 'coul'], array_keys($valeurs['recents'][0]));
        self::assertMatchesRegularExpression('/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}$/', $valeurs['recents'][0]['quand']);
        $autre = $this->requete()->withAttribute('ged.session', ['utilisateur' => 'autre-fictif@gedv2.test']);
        self::assertSame([], $fournisseur->valeurs($autre)['favoris']);
        self::assertSame([], $fournisseur->valeurs($autre)['recents']);
    }

    public function testLesVuesGardentLeursFiltresSansCompteurInvente(): void
    {
        (new Vues($this->configArchivage()))->enregistrer('Contrats fictifs', ['type' => 'Contrat', 'de' => '2026-01-02'], 'lecteur-fictif@gedv2.test');
        $valeurs = (new FournisseurMonEspace(dirname(__DIR__, 3)))->valeurs($this->requete());
        self::assertSame([
            ['nom' => 'Contrats fictifs', 'regle' => 'Type = Contrat · Depuis = 02.01.2026', 'n' => '—'],
        ], $valeurs['vues']);
    }

    public function testLeRenduTransposeEchappeLesTitresDuFonds(): void
    {
        $id = $this->deposer('titre-fictif.pdf', ['titre' => '<script>fictif</script>', 'type' => 'Contrat']);
        (new EspacePerso($this->configArchivage()))->ajouterFavori('lecteur-fictif@gedv2.test', $id);
        $valeurs = (new FournisseurMonEspace(dirname(__DIR__, 3)))->valeurs($this->requete());
        $valeurs['_inc'] = [[], []];
        $html = (new Ecran(dirname(__DIR__, 3)))->html('MonEspace', $valeurs);
        self::assertStringContainsString('&lt;script&gt;fictif&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>fictif</script>', $html);
    }

    public function testUneSessionAbsenteNeLitPasLeFondsGlobal(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/favoris');
        foreach ([new FournisseurAccueil(), new FournisseurMonEspace()] as $fournisseur) {
            try {
                $fournisseur->valeurs($requete);
                self::fail('Une session absente doit être refusée avant toute lecture');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('session utilisateur absente', $e->getMessage());
            }
        }
    }

    /** Liste extraite de la source renderVals, indépendante du fournisseur PHP.
     * @return list<string>
     */
    private function cles(string $ecran): array
    {
        $js = file_get_contents(dirname(__DIR__, 3) . '/templates/maquette/donnees/' . $ecran . '.js');
        self::assertIsString($js);
        preg_match_all('/^      (\w+):/m', $js, $cles);
        self::assertNotEmpty($cles[1]);
        return $cles[1];
    }

    private function requete(): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/tableau-de-bord')
            ->withAttribute('ged.session', ['utilisateur' => 'lecteur-fictif@gedv2.test']);
    }
}
