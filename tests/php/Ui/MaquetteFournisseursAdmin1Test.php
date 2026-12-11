<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Kernel;
use Ged\Socle\Champs;
use Ged\Socle\Nomenclature;
use Ged\Tests\Permissions\SupportPermissions;
use Ged\Ui\Maquette\FournisseurDepotSurveille;
use Ged\Ui\Maquette\FournisseurMetadonnees;
use Ged\Ui\Maquette\FournisseurPersonnes;
use Ged\Ui\Maquette\FournisseurWorkflows;
use Ged\Workflows\Circuits;
use Ged\Workflows\Gabarits;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle des quatre fournisseurs d'administration (lot v5-brancher-admin1) :
 * les clés sont EXACTEMENT celles de `renderVals()` extraites du JS de la
 * maquette, et chaque route rend le gabarit de la maquette avec ses repères serveur.
 *
 * Base gedv2_test seulement ; comptes, circuits et pièces synthétiques.
 */
#[Group('lent')]
final class MaquetteFournisseursAdmin1Test extends TestCase
{
    use SupportPermissions;

    protected function setUp(): void
    {
        $this->setUpPermissions();
    }

    protected function tearDown(): void
    {
        $this->tearDownPermissions();
    }

    public function testMetadonneesRendLesClesEtLesValeursDeLaNomenclature(): void
    {
        (new Nomenclature($this->config))->assurer();
        $champs = new Champs($this->config);
        $champs->ajouter(1, 'Référence', 'texte', [], true);

        $valeurs = (new FournisseurMetadonnees($this->config->racine()))->valeurs($this->requete('/metadonnees'));

        self::assertSame($this->clesContrat('Metadonnees'), array_keys($valeurs));
        self::assertSame($this->clesContrat('Metadonnees', 'types'), array_keys($valeurs['types'][0]));
        self::assertSame($this->clesContrat('Metadonnees', 'cur'), array_keys($valeurs['cur']));
        self::assertSame($this->clesContrat('Metadonnees', 'champs'), array_keys($valeurs['champs'][0]));
        self::assertSame('Facture', $valeurs['cur']['nom']);
        self::assertSame('Référence', $valeurs['champs'][0]['nom']);
        self::assertSame('Texte', $valeurs['champs'][0]['nature']);
        self::assertSame('Oui', $valeurs['champs'][0]['obl']);
    }

    public function testPersonnesRendLesComptesReelsEtLaMatriceDesDroits(): void
    {
        $role = (string) $this->pdo->query('SELECT code FROM securite_roles ORDER BY code LIMIT 1')->fetchColumn();
        $id = $this->creerCompte('marie.b@gedv2.test', $role !== '' ? $role : 'utilisateur');
        $groupe = $this->creerGroupe('Comptabilité', $role !== '' ? $role : 'utilisateur');
        $this->ajouterAuGroupe($id, $groupe);
        $this->pdo->exec("INSERT IGNORE INTO securite_permissions (code, libelle) VALUES ('documents:lire', 'Lire les documents')");
        $this->pdo->exec("INSERT IGNORE INTO securite_roles_permissions (role_code, permission_code) VALUES ('" . ($role !== '' ? $role : 'utilisateur') . "', 'documents:lire')");

        $valeurs = (new FournisseurPersonnes($this->config->racine()))->valeurs($this->requete('/administration/comptes'));
        // `_meta` est hors contrat (détail réel du volet) : les clés de `renderVals()`
        // gardent leur ordre exact, comme pour les autres fournisseurs.
        self::assertSame($this->clesContrat('Personnes'), array_values(array_intersect(array_keys($valeurs), $this->clesContrat('Personnes'))));
        self::assertArrayHasKey('_meta', $valeurs);
        self::assertSame($this->clesContrat('Personnes', 'tabs'), array_keys($valeurs['tabs'][0]));
        self::assertSame($this->clesContrat('Personnes', 'comptes'), array_keys($valeurs['comptes'][0]));
        self::assertTrue($valeurs['tComptes']);
        self::assertFalse($valeurs['tMatrice']);
        $compte = $valeurs['comptes'][0];
        self::assertSame('marie.b@gedv2.test', $compte['mail']);
        self::assertStringContainsString('Comptabilité', $compte['groupes']);

        $matrice = (new FournisseurPersonnes($this->config->racine()))->valeurs($this->requete('/administration/comptes', ['onglet' => 'matrice']));
        self::assertTrue($matrice['tMatrice']);
        self::assertNotSame([], $matrice['matrice']);
        self::assertSame($this->clesContrat('Personnes', 'matrice'), array_keys($matrice['matrice'][0]));
        self::assertContains($matrice['matrice'][0]['a'], ['●', '○']);
    }

    public function testDepotSurveilleRendLesCompteursEtLesSourcesReelles(): void
    {
        $valeurs = (new FournisseurDepotSurveille($this->config->racine()))->valeurs($this->requete('/depot-fileserver'));

        self::assertSame($this->clesContrat('DepotSurveille'), array_values(array_intersect(array_keys($valeurs), $this->clesContrat('DepotSurveille'))));
        self::assertArrayHasKey('_meta', $valeurs);
        self::assertCount(4, $valeurs['kpis']);
        self::assertSame($this->clesContrat('DepotSurveille', 'kpis'), array_keys($valeurs['kpis'][0]));
        self::assertSame($this->clesContrat('DepotSurveille', 'sources'), array_keys($valeurs['sources'][0]));
        self::assertSame('Reçus aujourd’hui', $valeurs['kpis'][0]['l']);
        self::assertSame('0', $valeurs['kpis'][0]['v']);
        self::assertSame('Dépôt du fonds', $valeurs['sources'][0]['nom']);
    }

    public function testWorkflowsRendLesTachesEtLesCircuitsReels(): void
    {
        Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);
        $circuit = (new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL);
        self::assertNotNull($circuit);

        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, statut, empreinte, taille, mime, meta, cree_le, maj_le)'
            . ' VALUES (?, ?, ?, ?, ?, ?, 10, ?, ?, NOW(), NOW())')->execute([
            '2026/Facture/facture-workflow.pdf', 'facture-workflow.pdf', 'Facture workflow synthétique', 'Facture',
            'a_controler', hash('sha256', 'workflow'), 'application/pdf', '{}',
        ]);
        $document = (int) $this->pdo->lastInsertId();
        $initial = Circuits::etatInitial($circuit);
        self::assertIsString($initial);
        (new Circuits($this->pdo))->demarrer((int) $circuit['id'], $document, $initial, 'direction');

        $valeurs = (new FournisseurWorkflows($this->config->racine()))->valeurs($this->requete('/workflows'));

        // `_meta` est hors contrat (gabarits, règles et jeton des gestes d'administration) :
        // les clés de `renderVals()` gardent leur ordre exact.
        self::assertSame($this->clesContrat('Workflows'), array_values(array_intersect(array_keys($valeurs), $this->clesContrat('Workflows'))));
        self::assertArrayHasKey('_meta', $valeurs);
        self::assertSame($this->clesContrat('Workflows', 'taches'), array_keys($valeurs['taches'][0]));
        self::assertSame($this->clesContrat('Workflows', 'circuits'), array_keys($valeurs['circuits'][0]));
        self::assertSame($this->clesContrat('Workflows', 'circuits', 'etapes'), array_keys($valeurs['circuits'][0]['etapes'][0]));
        self::assertSame($this->clesContrat('Workflows', 'suivi'), array_keys($valeurs['suivi'][0]));
        self::assertSame('Facture workflow synthétique', $valeurs['taches'][0]['doc']);
        self::assertSame('Facture à seuil', $valeurs['circuits'][0]['nom']);
        self::assertSame('Actif', $valeurs['circuits'][0]['etat']);
    }

    public function testLeRenommageDepuisLEcranMaquetteRevientSurLEcranMaquette(): void
    {
        $nomenclature = new Nomenclature($this->config);
        $nomenclature->assurer();
        $type = $nomenclature->lister(false)[0];
        $id = (int) $type['id'];
        $ancien = (string) $type['nom'];

        $maquette = Kernel::creer($this->config->racine())->handle(
            (new ServerRequestFactory())->createServerRequest('POST', '/metadonnees/type')
                ->withParsedBody(['action' => 'renommer', 'id' => $id, 'nom' => $ancien . ' test', 'origine' => 'maquette'])
        );
        self::assertSame(303, $maquette->getStatusCode());
        self::assertSame('/metadonnees?onglet=types&type=' . $id, $maquette->getHeaderLine('Location'));

        // L'ancien écran (formulaire sans `origine`) garde sa redirection vers lui-même.
        $classique = Kernel::creer($this->config->racine())->handle(
            (new ServerRequestFactory())->createServerRequest('POST', '/metadonnees/type')
                ->withParsedBody(['action' => 'renommer', 'id' => $id, 'nom' => $ancien])
        );
        self::assertSame(303, $classique->getStatusCode());
        self::assertSame('/metadonnees?classique=1&onglet=types', $classique->getHeaderLine('Location'));
    }

    /**
     * @param array<string, string> $parametres
     */
    private function requete(string $chemin, array $parametres = []): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withQueryParams($parametres)
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
    }

    public function testLesQuatreRoutesRendentLeGabaritMaquetteEtSesReperes(): void
    {
        (new Nomenclature($this->config))->assurer();
        $this->creerCompte('route-admin@gedv2.test', 'utilisateur');

        foreach ([
            ['/metadonnees', 'ecran-metadonnees'],
            ['/administration/comptes', 'ecran-comptes'],
            ['/depot-fileserver', 'ecran-depot-fileserver'],
            ['/workflows', 'ecran-workflows'],
        ] as [$chemin, $testid]) {
            $reponse = Kernel::creer($this->config->racine())->handle(
                (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            );
            $html = (string) $reponse->getBody();
            self::assertSame(200, $reponse->getStatusCode(), $chemin . ' : ' . $html);
            self::assertStringContainsString('data-testid="' . $testid . '"', $html, $chemin);
            self::assertStringContainsString('data-testid="menu"', $html, $chemin);
            // Le composant Rail généré porte déjà `data-testid="menu"` : le rendu ne doit jamais
            // le dupliquer (attribut en double, invalide et ambigu pour les parcours).
            self::assertSame(1, substr_count($html, 'data-testid="menu"'), $chemin);
            self::assertStringContainsString('id="ged-maquette-valeurs"', $html, $chemin);
        }
    }

    /**
     * Liste EXACTE des clés de `renderVals()` (ou d'une de ses collections),
     * lue en exécutant le JS de la maquette : aucune liste n'est recopiée.
     *
     * @return list<string>
     */
    private function clesContrat(string $ecran, string $collection = '', string $sousCollection = ''): array
    {
        $code = 'const fs=require("fs");'
            . 'const code=fs.readFileSync(process.argv[2],"utf8");'
            . 'class DCLogic{constructor(p){this.props=p||{};this.state={};this.setState=(s)=>Object.assign(this.state,s);}}'
            . 'const C=new Function("DCLogic",code+"\\nreturn Component;")(DCLogic);'
            . 'const v=new C({}).renderVals();'
            . 'const c=process.argv[3];'
            . 'const s=process.argv[4];'
            . 'let x=c?v[c]:v;'
            . 'if(s)x=Array.isArray(x)?x[0][s]:x[s];'
            . 'const premier=Array.isArray(x)?x[0]:x;'
            . 'process.stdout.write(JSON.stringify(Object.keys(premier||{})));';
        $script = tempnam(sys_get_temp_dir(), 'gedv2-cles-');
        self::assertIsString($script);
        $script .= '.cjs';
        file_put_contents($script, $code);
        $sortie = [];
        $commande = 'node ' . escapeshellarg($script) . ' '
            . escapeshellarg($this->config->racine() . '/templates/maquette/donnees/' . $ecran . '.js') . ' '
            . escapeshellarg($collection) . ' ' . escapeshellarg($sousCollection);
        exec($commande, $sortie, $codeRetour);
        @unlink($script);
        self::assertSame(0, $codeRetour, 'extraction des clés JS impossible');
        $cles = json_decode(implode('', $sortie), true);
        self::assertIsArray($cles, 'clés JS illisibles : ' . implode('', $sortie));

        return array_values(array_map('strval', $cles));
    }
}
