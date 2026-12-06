<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurApplication;
use Ged\Ui\Maquette\FournisseurArchives;
use Ged\Ui\Maquette\FournisseurInstantanes;
use Ged\Ui\Maquette\FournisseurReglages;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class MaquetteFournisseursAdmin2Test extends TestCase
{
    use \Ged\Tests\Archivage\SupportArchivage;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testArchivesLitLeScellementEtRespecteLesFiltres(): void
    {
        $id = $this->deposer('archive-fictive.pdf', ['titre' => '<b>Archive fictive</b>', 'type' => 'Facture']);
        $this->scelleur()->sceller($id, 'testeur-fictif');
        $fournisseur = new FournisseurArchives(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete());
        $this->contrat('Archives', $valeurs);
        self::assertCount(1, $valeurs['arch']);
        self::assertSame('<b>Archive fictive</b>', $valeurs['arch'][0]['t']);
        self::assertSame('01.04.2026', $valeurs['arch'][0]['le']);
        self::assertSame([], $fournisseur->valeurs($this->requete()->withQueryParams(['n' => 'absent-fictif']))['arch']);
        $valeurs['_inc'] = [[], []];
        $html = (new Ecran(dirname(__DIR__, 3)))->html('Archives', $valeurs);
        self::assertStringContainsString('&lt;b&gt;Archive fictive&lt;/b&gt;', $html);
    }

    public function testApplicationLitLeBuildEtLesEtatsDesServices(): void
    {
        $valeurs = (new FournisseurApplication(dirname(__DIR__, 3)))->valeurs($this->requete());
        $this->contrat('Application', $valeurs);
        self::assertSame(\Ged\Ui\Build::depuisRacine(dirname(__DIR__, 3))->libelle(), $valeurs['etat'][0]['v']);
        self::assertCount(6, $valeurs['etat']);
        self::assertNotEmpty($valeurs['taches']);
        self::assertTrue($valeurs['sEtat']);
        self::assertNull($valeurs['secs'][0]['pick']);
    }

    public function testInstantanesLitLeJournalSansSelectionImplicite(): void
    {
        require_once dirname(__DIR__) . '/Instantanes/SupportInstantanes.php';
        $securiteAvant = getenv('SECURITE_DOSSIER');
        $instantanesAvant = getenv('INSTANTANES_ROOT');
        putenv('SECURITE_DOSSIER=' . $this->racineArchivage() . '/securite');
        putenv('INSTANTANES_ROOT=' . $this->racineArchivage() . '/instantanes');
        mkdir($this->racineArchivage() . '/securite', 0775, true);
        file_put_contents($this->racineArchivage() . '/securite/audit.ndjson', json_encode([
            'horodatage' => '2026-12-04T09:14:07+00:00', 'action' => 'depot_document',
            'utilisateur' => 'lecteur-fictif', 'contexte' => ['chemin' => '2026/Facture/synthetique.pdf'],
        ]) . "\n");
        try {
            $service = new \Ged\Instantanes\EcranInstantanes($this->configArchivage(), new \Ged\Tests\Instantanes\ExecuteurFactice());
            $fournisseur = new FournisseurInstantanes(dirname(__DIR__, 3), $service);
            $valeurs = $fournisseur->valeurs($this->requete());
            $this->contrat('Instantanes', $valeurs);
            self::assertCount(1, $valeurs['ev']);
            self::assertSame('synthetique.pdf', $valeurs['ev'][0]['f']);
            self::assertSame('lecteur-fictif', $valeurs['ev'][0]['qui']);
            self::assertSame('Ajouté', $valeurs['ev'][0]['a']);
            self::assertFalse($valeurs['ev'][0]['sel'], 'aucune ligne sélectionnée d’office');
            self::assertNull($valeurs['_meta']['evenement'], 'le volet de détail reste vide sans `?evt=`');
            self::assertSame([], $fournisseur->valeurs($this->requete()->withQueryParams(['texte' => 'absent-fictif']))['ev']);
        } finally {
            $securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $securiteAvant);
            $instantanesAvant === false ? putenv('INSTANTANES_ROOT') : putenv('INSTANTANES_ROOT=' . $instantanesAvant);
        }
    }

    public function testReglagesExposeLesFormulairesDuLecteurSansInventerDeCle(): void
    {
        $fournisseur = new FournisseurReglages(dirname(__DIR__, 3));
        $this->contrat('Reglages', $fournisseur->valeurs($this->requete()));
        $formulaire = $fournisseur->formulaires($this->requete());
        self::assertSame('lecteur-fictif@gedv2.test', $formulaire['utilisateur']);
        self::assertSame('csrf-fictif', $formulaire['csrf']);
        self::assertArrayHasKey('theme', $formulaire['reglages']);
    }

    public function testArchivesRefuseUnLecteurSansComptePourLesDroits(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('compte absent pour vérifier les droits');
        (new FournisseurArchives(dirname(__DIR__, 3)))->valeurs($this->requete()
            ->withAttribute('ged.session', ['utilisateur' => 'lecteur-fictif', 'permissions' => []]));
    }

    /**
     * Une session absente ne lit AUCUNE archive et n'ouvre aucun formulaire de préférences.
     *
     * La règle du rendu diffère entre les deux fournisseurs, et c'est voulu : la route
     * `/archives` est déjà authentifiée et peut être rendue sans session par les oracles
     * unitaires (`GardeCentrale::renduUnitaire`, cf.
     * `MaquetteFournisseursResteTest::testLesRoutesRendentLeGabaritTransposeEtSesReperes`) ;
     * l'écran doit donc rester rendable, mais VIDE, la cause nommée dans `_meta`. Les
     * préférences, elles, n'ont aucun sens sans lecteur : elles sont refusées.
     */
    public function testUneSessionAbsenteNeLitPasLesArchivesEtRefuseLesPreferences(): void
    {
        $requete = $this->requete()->withoutAttribute('ged.session');
        $archives = (new FournisseurArchives())->valeurs($requete);
        self::assertSame([], $archives['arch'], 'aucune archive n’est lue sans identité');
        self::assertStringContainsString('session utilisateur absente', (string) ($archives['_meta']['erreur'] ?? ''));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('session utilisateur absente');
        (new FournisseurReglages())->formulaires($requete);
    }

    /**
     * Le contrat de l'écran est celui de `renderVals()` : mêmes clés de premier niveau et mêmes
     * clés de ligne. `_meta` est HORS contrat (données techniques relues par le JS de l'écran) :
     * la convention v2 l'exclut de la comparaison (cf. `docs/maquette/BRANCHEMENT.md`,
     * « `_meta` (hors contrat) », et `MaquetteFournisseursResteTest`, même `array_diff`).
     *
     * @param array<string,mixed> $valeurs
     */
    private function contrat(string $ecran, array $valeurs): void
    {
        $processus = proc_open(['node', __DIR__ . '/admin2-contrat.mjs', dirname(__DIR__, 3) . '/templates/maquette/donnees/' . $ecran . '.js'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux);
        self::assertIsResource($processus);
        $sortie = stream_get_contents($tuyaux[1]);
        $erreur = stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        self::assertSame(0, proc_close($processus), $erreur);
        $contrat = json_decode($sortie, true, 512, JSON_THROW_ON_ERROR);
        // `_meta` est la SEULE clé tolérée hors contrat : toute autre clé en trop échoue.
        self::assertArrayHasKey('_meta', $valeurs, $ecran . ' : le canal technique `_meta` manque');
        self::assertSame(array_keys($contrat), array_values(array_diff(array_keys($valeurs), ['_meta'])));
        foreach ($contrat as $cle => $forme) {
            if (!is_array($forme)) {
                continue;
            }
            foreach ($valeurs[$cle] as $ligne) {
                self::assertSame($forme, array_keys($ligne));
            }
        }
    }

    private function requete(): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/')
            ->withAttribute('ged.session', ['utilisateur' => 'lecteur-fictif@gedv2.test', 'permissions' => ['*']])
            ->withCookieParams(['gedv2_csrf' => 'csrf-fictif']);
    }
}
