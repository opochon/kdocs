<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use DateTimeImmutable;
use DateTimeZone;
use Ged\EspacePartage\EspacePerso;
use Ged\Socle\Preferences;
use Ged\Socle\Vues;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurAccueil;
use Ged\Ui\Maquette\FournisseurMonEspace;
use Ged\Ui\Widgets;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle des deux fournisseurs d'accueil (lots v5-brancher-accueil et v5-brancher-accueil2).
 *
 * Ce qui est vérifié ici :
 *   - le contrat `renderVals()` de la maquette est rendu clé pour clé (aucune clé renommée ni
 *     perdue) ; les deux clés HORS contrat `gestes` et `meta` s'ajoutent à la fin ;
 *   - les GESTES de la convention de bascule portent des destinations réelles (validation dans le
 *     widget, favoris, vues, personnalisation), jamais un lien de maquette ;
 *   - `meta` ne contient AUCUN littéral de la maquette : prénom déduit du lecteur, date du jour,
 *     compteurs réels, identifiants et actions des documents du fonds.
 */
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
        $this->assertContratPuisGestes('Accueil', $valeurs);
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

    public function testAccueilExposeSesGestesEtSesValeursReelles(): void
    {
        $id = $this->deposer('a-classer-fictif.pdf', [
            'titre' => 'Facture synthétique à classer', 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
            'date' => '2026-10-01', 'statut' => 'a_controler',
        ]);
        $valeurs = (new FournisseurAccueil(dirname(__DIR__, 3)))->valeurs($this->requete());

        // Gestes : les repères et la route de validation, jamais un lien de maquette.
        self::assertSame('bouton-modifier-page', $valeurs['gestes']['accueil.modifier-la-page']['testid']);
        self::assertSame('/a-traiter', $valeurs['gestes']['accueil.tout-voir']['href']);
        self::assertSame('/workflows', $valeurs['gestes']['accueil.tout-voir-2']['href']);
        self::assertSame('/explorateur?tri=date_desc', $valeurs['gestes']['accueil.tout-voir-3']['href']);
        // Le formulaire poste sur la pièce COURANTE de la file réelle — la tête de file du widget, qui
        // peut déjà porter d'autres pièces que celle de ce test (isolément, la base n'est jamais vide) —
        // et jamais sur l'identifiant 42 de la maquette. La pièce déposée, elle, porte sa propre action
        // dans la liste (vérifié plus bas).
        $file = Widgets::depuisRacine(dirname(__DIR__, 3), 'lecteur-fictif@gedv2.test')->contenu('tableau-de-bord', 'a-classer');
        self::assertMatchesRegularExpression('#^/a-traiter/\d+/valider$#', (string) $file['action']);
        self::assertSame((string) $file['action'], $valeurs['gestes']['accueil.formulaire']['action']);
        self::assertSame((int) $file['courant']['id'], (int) $valeurs['meta']['aclasser'][0]['id']);

        // Meta : prénom déduit du lecteur, date du jour, aucune valeur de la maquette.
        self::assertSame('Lecteur', $valeurs['meta']['prenom']);
        self::assertNotSame('Olivier', $valeurs['meta']['prenom']);
        self::assertSame(FournisseurAccueil::dateLongue(), $valeurs['meta']['date']);

        $documents = $valeurs['meta']['aclasser'];
        $trouve = array_values(array_filter($documents, static fn (array $d): bool => $d['id'] === $id));
        self::assertCount(1, $trouve);
        self::assertSame('Facture', $trouve[0]['type']);
        self::assertSame('2026-10-01', $trouve[0]['date']);
        self::assertSame('/a-traiter/' . $id . '/valider', $trouve[0]['action']);

        // Personnalisation : la disposition et le catalogue EXISTANTS, pas un second modèle.
        self::assertNotEmpty($valeurs['meta']['widgets']);
        self::assertNotEmpty($valeurs['meta']['catalogue']);
        self::assertSame('/tableau-de-bord/disposition', $valeurs['meta']['disposition_url']);
        self::assertContains('a-classer', array_values($valeurs['meta']['cartes']));
        foreach ($valeurs['meta']['catalogue'] as $widget) {
            self::assertNotEmpty($widget['tailles'], 'chaque widget du catalogue porte ses tailles');
        }
        // Aucune fonction de l'ancien accueil perdue : « Mes imports » reste accessible de la page.
        self::assertSame('/imports', $valeurs['meta']['mes_imports']);

        // Ligne technique : faits réels, détail réservé à qui peut ouvrir l'écran Application.
        $technique = $valeurs['meta']['etat_technique'];
        self::assertContains($technique['ocr'], ['disponible', 'indisponible']);
        self::assertStringContainsString('document', $technique['index']);
        self::assertMatchesRegularExpression('/^(\\d+ % utilisé|espace inconnu)$/', $technique['stockage']);
        self::assertIsArray($technique['problemes']);
        self::assertSame('', $technique['detail_url'], 'sans droit d’administration, pas de lien vers Application');
    }

    public function testLEtatTechniqueNeLieApplicationQuAQuiEnADroit(): void
    {
        $requete = $this->requete()->withAttribute('ged.session', [
            'utilisateur' => 'admin-fictif@gedv2.test', 'permissions' => ['*'],
        ]);
        $technique = (new FournisseurAccueil(dirname(__DIR__, 3)))->valeurs($requete)['meta']['etat_technique'];

        self::assertSame('/application', $technique['detail_url']);
    }

    public function testMonEspaceLitLesFavorisEtRecentsDuLecteurUniquement(): void
    {
        $id = $this->deposer('contrat-fictif.pdf', ['titre' => 'Contrat synthétique', 'type' => 'Contrat']);
        $espace = new EspacePerso($this->configArchivage());
        $espace->ajouterFavori('lecteur-fictif@gedv2.test', $id);
        $espace->enregistrerConsultation('lecteur-fictif@gedv2.test', $id);
        $fournisseur = new FournisseurMonEspace(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete());
        $this->assertContratPuisGestes('MonEspace', $valeurs);
        self::assertSame('Contrat synthétique', $valeurs['favoris'][0]['nom']);
        self::assertSame('Contrat synthétique', $valeurs['recents'][0]['nom']);
        self::assertSame(['nom', 'lieu', 'quand', 'ico', 'fond', 'trait'], array_keys($valeurs['favoris'][0]));
        self::assertSame(['nom', 'quand', 'coul'], array_keys($valeurs['recents'][0]));
        // Date relative RÉELLE (« à l’instant », « il y a N min », « hier »…) ou date suisse.
        self::assertMatchesRegularExpression(
            '/^(à l’instant|il y a \d+ (min|h)|hier|lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche|\d{2}\.\d{2}\.\d{4}( \d{2}:\d{2})?)$/u',
            $valeurs['recents'][0]['quand'],
        );
        $autre = $this->requete()->withAttribute('ged.session', ['utilisateur' => 'autre-fictif@gedv2.test']);
        self::assertSame([], $fournisseur->valeurs($autre)['favoris']);
        self::assertSame([], $fournisseur->valeurs($autre)['recents']);
    }

    public function testMonEspaceExposeLesGestesDesFavorisDesVuesEtDeLaPersonnalisation(): void
    {
        $id = $this->deposer('favori-fictif.pdf', ['titre' => 'Favori synthétique', 'type' => 'Contrat']);
        (new EspacePerso($this->configArchivage()))->ajouterFavori('lecteur-fictif@gedv2.test', $id);
        (new Vues($this->configArchivage()))->enregistrer('Vue fictive', ['type' => 'Contrat'], 'lecteur-fictif@gedv2.test');
        $valeurs = (new FournisseurMonEspace(dirname(__DIR__, 3)))->valeurs($this->requete());

        self::assertSame('bouton-modifier-page', $valeurs['gestes']['monespace.modifier-la-page']['testid']);
        self::assertSame('monespace-nouvelle-vue', $valeurs['gestes']['monespace.nouvelle-vue']['testid']);
        self::assertSame('/vues', $valeurs['meta']['nouvelle_vue']);
        $favoris = $valeurs['meta']['favoris'];
        $trouve = array_values(array_filter($favoris, static fn (array $f): bool => $f['id'] === $id));
        self::assertCount(1, $trouve);
        self::assertSame('/documents/' . $id, $trouve[0]['href']);
        self::assertSame('/favoris/' . $id . '/retirer', $trouve[0]['retirer']);
        self::assertNotEmpty($valeurs['meta']['vues']);
        self::assertSame('/documents?vue=' . $valeurs['meta']['vues'][0]['id'], $valeurs['meta']['vues'][0]['href']);
        self::assertSame('/favoris/disposition', $valeurs['meta']['disposition_url']);
        self::assertContains('favoris', array_values($valeurs['meta']['cartes']));
        // Aucune fonction de l'ancien « Mon espace » perdue : bibliothèque et liens partagés restent
        // accessibles de la page, sur leurs écrans réels (jamais un lien de maquette).
        self::assertSame('/bibliotheque', $valeurs['meta']['bibliotheque']);
        self::assertSame('/liens-partages', $valeurs['meta']['liens_partages']);
    }

    public function testLesVuesPortentLeurRegleEtUnCompteurReel(): void
    {
        (new Vues($this->configArchivage()))->enregistrer('Contrats fictifs', ['type' => 'Contrat', 'de' => '2026-01-02'], 'lecteur-fictif@gedv2.test');
        $valeurs = (new FournisseurMonEspace(dirname(__DIR__, 3)))->valeurs($this->requete());
        self::assertSame('Contrats fictifs', $valeurs['vues'][0]['nom']);
        self::assertSame('Type = Contrat · Depuis = 02.01.2026', $valeurs['vues'][0]['regle']);
        // Compteur du MÊME moteur que Recherche (périmètre ACL), ou « — » quand la vue n'est pas
        // exprimable par ce moteur : jamais le fonds global, jamais un chiffre inventé.
        self::assertMatchesRegularExpression('/^\d+$|^—$/u', $valeurs['vues'][0]['n']);
    }

    public function testPrenomDateLongueEtDelaisNeReprennentAucunLitteralDeLaMaquette(): void
    {
        self::assertSame('Olivier', FournisseurAccueil::prenom('olivier.p@gedv2.test'));
        self::assertSame('Lecteur', FournisseurAccueil::prenom('lecteur-fictif@gedv2.test'));
        self::assertSame('', FournisseurAccueil::prenom('@gedv2.test'));
        $date = new DateTimeImmutable('2026-12-05 09:00:00', new DateTimeZone('Europe/Zurich'));
        self::assertSame('Samedi 5 décembre', FournisseurAccueil::dateLongue($date));
        self::assertSame('1 document à classer, 1 tâche de workflow', FournisseurAccueil::resume(1, 1));
        self::assertSame('4 documents à classer, 0 tâche de workflow', FournisseurAccueil::resume(4, 0));
        $maintenant = new DateTimeImmutable('2026-12-05 12:00:00', new DateTimeZone('Europe/Zurich'));
        self::assertSame('il y a 30 min', FournisseurMonEspace::quand('2026-12-05T11:30:00+01:00', $maintenant));
        self::assertSame('hier', FournisseurMonEspace::quand('2026-12-04T09:00:00+01:00', $maintenant));
        self::assertSame('—', FournisseurMonEspace::quand('', $maintenant));
    }

    public function testLeRenduMaquetteEchappeLesTitresDuFonds(): void
    {
        $id = $this->deposer('titre-fictif.pdf', ['titre' => '<script>fictif</script>', 'type' => 'Contrat']);
        (new EspacePerso($this->configArchivage()))->ajouterFavori('lecteur-fictif@gedv2.test', $id);
        $valeurs = (new FournisseurMonEspace(dirname(__DIR__, 3)))->valeurs($this->requete());
        $valeurs['_inc'] = [[], []];
        $html = (new Ecran(dirname(__DIR__, 3)))->html('MonEspace', $valeurs);
        self::assertStringContainsString('&lt;script&gt;fictif&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>fictif</script>', $html);
    }

    public function testLeGabaritRendLesGestesDuFournisseur(): void
    {
        $id = $this->deposer('geste-fictif.pdf', [
            'titre' => 'Pièce à valider', 'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA',
            'date' => '2026-10-01', 'statut' => 'a_controler',
        ]);
        $valeurs = (new FournisseurAccueil(dirname(__DIR__, 3)))->valeurs($this->requete());
        $valeurs['_inc'] = [[], []];
        $html = (new Ecran(dirname(__DIR__, 3)))->html('Accueil', $valeurs);
        self::assertStringContainsString('data-testid="bouton-modifier-page"', $html);
        self::assertStringNotContainsString('data-testid="accueil-validations"', $html, 'un seul bloc de travail : plus de « Mes validations »');
        self::assertStringContainsString('data-testid="accueil-etat-technique"', $html, 'ligne technique discrète');
        self::assertStringContainsString('data-testid="tb-tout-a-traiter"', $html);
        // Le repli de la maquette est un lien `ATraiter.dc.html` : ce href prouve la surcharge du geste.
        self::assertStringContainsString('href="/a-traiter"', $html);
        // LISTE UNIQUE : « À traiter » montre TOUTES les lignes (classement + approbations) avec
        // défilement interne ; le nombre affiché est celui du fournisseur.
        self::assertStringContainsString('data-testid="accueil-a-traiter"', $html);
        self::assertStringContainsString('>' . (int) $valeurs['meta']['a_traiter']['nombre'] . '</span>', $html);
        self::assertStringNotContainsString('<form method="post" action="/a-traiter/' . $id . '/valider"', $html, 'le geste part en ligne, sans formulaire ni changement de page');
        self::assertStringContainsString('data-testid="travail-valider-' . $id . '"', $html);
        foreach ((array) $valeurs['meta']['a_traiter']['premiers'] as $rangee) {
            self::assertStringContainsString('data-testid="accueil-document-' . $rangee['id'] . '"', $html);
        }
        self::assertCount((int) $valeurs['meta']['a_traiter']['nombre'], (array) $valeurs['meta']['a_traiter']['premiers'], 'toutes les lignes, pas cinq');
        // La pièce déposée par ce test est bien dans la file, avec sa propre action (donnée serveur).
        $actions = array_map(static fn (array $d): string => $d['action'], $valeurs['meta']['aclasser']);
        self::assertContains('/a-traiter/' . $id . '/valider', $actions);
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

    /** La page d'ouverture est mémorisée PAR COMPTE : le choix de l'un ne change pas celui de l'autre. */
    public function testLaPageDOuvertureEstPropreAChaqueCompte(): void
    {
        $alice = 'ouverture-a-' . bin2hex(random_bytes(4)) . '@gedv2.test';
        $bob = 'ouverture-b-' . bin2hex(random_bytes(4)) . '@gedv2.test';
        $preferences = new Preferences($this->configArchivage());
        $preferences->enregistrer($alice, ['page_accueil' => 'documents']);
        $preferences->enregistrer($bob, ['page_accueil' => 'recherche']);

        self::assertSame('documents', $preferences->lire($alice)['page_accueil']);
        self::assertSame('recherche', $preferences->lire($bob)['page_accueil']);
        // Un compte sans choix garde la destination historique, jamais celle d'un autre.
        self::assertSame('a-traiter', $preferences->lire('ouverture-neutre@gedv2.test')['page_accueil']);
    }

    /**
     * Le contrat de la maquette est rendu EN TÊTE et dans l'ordre ; les deux clés hors contrat
     * (`gestes`, `meta`) le suivent — c'est la convention additive du socle de bascule.
     *
     * @param array<string, mixed> $valeurs
     */
    private function assertContratPuisGestes(string $ecran, array $valeurs): void
    {
        $cles = $this->cles($ecran);
        self::assertSame($cles, array_slice(array_keys($valeurs), 0, count($cles)));
        self::assertSame(['gestes', 'meta'], array_slice(array_keys($valeurs), count($cles)));
        self::assertIsArray($valeurs['gestes']);
        self::assertIsArray($valeurs['meta']);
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
