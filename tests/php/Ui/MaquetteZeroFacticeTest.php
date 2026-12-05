<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\Contexte;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\Registre;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle transversal du lot v5-zero-factice : aucun écran enregistré au Registre
 * ne rend une chaîne de données de la maquette quand il est alimenté par des
 * données réelles de test.
 *
 * La liste des chaînes n'est PAS recopiée : elle est extraite en exécutant
 * `templates/maquette/donnees/<Ecran>.js` (valeurs texte de plus de 6 caractères),
 * comme le fait `tools/ui/maquette-valeurs.mjs`. Une chaîne que le fournisseur
 * fournit réellement (libellé d'onglet, valeur du fonds) n'est pas comptée comme
 * un repli : elle est retirée de l'oracle.
 *
 * Base gedv2_test uniquement, fonds éphémère, données synthétiques.
 */
final class MaquetteZeroFacticeTest extends TestCase
{
    use SupportArchivage;

    private string $racine;

    /** @var array<string, list<string>> */
    private array $chainesExtraites = [];

    private int $document;

    protected function setUp(): void
    {
        $this->setUpArchivage();
        $this->racine = dirname(__DIR__, 3);
        // Les fournisseurs d'administration lisent la nomenclature, les comptes, les sources et les
        // circuits : on installe les schémas idempotents de tous les secteurs de test.
        $pdo = Base::pdo($this->configArchivage());
        foreach (['Securite', 'Socle', 'Ingestion', 'Classement', 'Recherche', 'Jonctions', 'Workflows',
            'Archivage', 'Ui', 'Instantanes', 'SourcesDistantes'] as $secteur) {
            ('Ged\\' . $secteur . '\\Schema')::installer($pdo);
        }

        $this->document = $this->deposer('contrat-zero-factice.pdf', [
            'titre' => 'Contrat fictif zéro factice',
            'type' => 'Contrat',
            'emetteur' => 'Émetteur Réel Fictif',
            'date' => '2026-10-03',
            'montant' => 1234.56,
            'statut' => 'valide',
            'dossier' => '2026/Contrat',
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testChaqueEcranBrancheNeRendAucuneChaineDeLaMaquette(): void
    {
        $ecran = Ecran::depuisRacine($this->racine);
        $verifies = 0;
        foreach ($this->ecransBranches() as $nom) {
            if (!$ecran->existe($nom)) {
                continue;
            }
            $fournisseur = Registre::fournisseur($nom, $this->racine);
            self::assertNotNull($fournisseur, "fournisseur du Registre : $nom");
            $requete = $this->requete($nom);
            $valeurs = $fournisseur->valeurs($requete);
            $html = $ecran->html($nom, $valeurs, $requete);
            $visible = $this->texteAffiche($html);
            $reelles = $this->chainesDe($valeurs + $this->chainesCommunes($requete));
            $texteReel = implode("\n", array_keys($reelles));

            foreach ($this->chainesDeLaMaquette($nom, $ecran) as $chaine) {
                if (isset($reelles[$chaine]) || str_contains($texteReel, $chaine)) {
                    continue;
                }
                self::assertStringNotContainsString(
                    $chaine,
                    $visible,
                    sprintf('%s : chaîne de la maquette rendue comme une donnée réelle : « %s »', $nom, $chaine),
                );
            }
            ++$verifies;
        }

        self::assertGreaterThanOrEqual(10, $verifies, 'au moins dix écrans branchés vérifiés');
    }

    public function testLaFicheDUnePieceReelleNaffichePasLaPieceDeDemonstration(): void
    {
        $fournisseur = Registre::fournisseur('Fiche', $this->racine);
        self::assertNotNull($fournisseur);
        $requete = $this->requete('Fiche');
        $html = Ecran::depuisRacine($this->racine)->html('Fiche', $fournisseur->valeurs($requete), $requete);
        $visible = $this->texteAffiche($html);

        foreach ([
            'Informatique des Monts Sàrl',
            'Exemple Sàrl',
            'Prestation principale',
            '4 800.00',
            'CM-2027-04',
        ] as $donneeDeMaquette) {
            self::assertStringNotContainsString($donneeDeMaquette, $visible, 'donnée de maquette affichée');
        }
        self::assertInstanceOf(\Ged\Ui\Maquette\FournisseurFiche::class, $fournisseur);
        self::assertStringStartsWith('Émetteur Réel Fictif', (string) $fournisseur->meta['emetteur'],
            'la donnée réelle, elle, est fournie');
        // Les initiales du lecteur viennent de la session (« TE »), jamais du « OP » figé.
        self::assertStringContainsString('data-testid="entete-initiales">TE<', $html);
        self::assertStringNotContainsString('>OP<', $html);
    }

    /** @return list<string> */
    private function ecransBranches(): array
    {
        $ecrans = [];
        foreach (glob($this->racine . '/templates/maquette/pages/*.twig') ?: [] as $fichier) {
            $nom = basename($fichier, '.twig');
            if (Registre::branche($nom, $this->racine)) {
                $ecrans[] = $nom;
            }
        }

        return $ecrans;
    }

    private function requete(string $nom): ServerRequestInterface
    {
        $chemins = [
            'Fiche' => '/documents/' . $this->document,
            'Main' => '/documents?dossier=2026%2FContrat&doc=' . $this->document,
            'Pieces' => '/documents?ecran=pieces&ids=' . $this->document,
            'Recherche' => '/recherche?q=fictif',
            'ATraiter' => '/a-traiter?doc=' . $this->document,
            'Conflit' => '/documents/' . $this->document . '/conflit',
            'Corbeille' => '/corbeille',
            'Journaux' => '/journaux',
            'Metadonnees' => '/metadonnees',
            'Personnes' => '/administration/comptes',
            'DepotSurveille' => '/depot-fileserver',
            'Workflows' => '/workflows',
            'BilanImport' => '/imports',
            'Partages' => '/partages-avec-moi',
        ];

        return (new ServerRequestFactory())->createServerRequest('GET', $chemins[$nom] ?? '/')
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
    }

    /**
     * Chaînes texte de `donnees/<Ecran>.js` (et de la pièce de démonstration si l'écran l'inclut),
     * extraites en exécutant le JS de la maquette : aucune liste recopiée à la main.
     *
     * @return list<string>
     */
    private function chainesDeLaMaquette(string $nom, Ecran $ecran): array
    {
        if (isset($this->chainesExtraites[$nom])) {
            return $this->chainesExtraites[$nom];
        }

        $fichiers = [$this->racine . '/templates/maquette/donnees/' . $nom . '.js'];
        $contrat = json_decode((string) @file_get_contents($this->racine . '/templates/maquette/contrat.json'), true);
        foreach (is_array($contrat) ? (array) ($contrat[$nom]['inclusions'] ?? []) : [] as $inclusion) {
            if (is_array($inclusion) && ($inclusion['nom'] ?? '') === 'Piece') {
                $fichiers[] = $this->racine . '/templates/maquette/donnees/Piece.js';
            }
        }

        $chaines = [];
        foreach (array_unique($fichiers) as $fichier) {
            if (!is_file($fichier)) {
                continue;
            }
            foreach ($this->extraireChaines($fichier) as $chaine) {
                if (!Ecran::chaineTechnique($chaine)) {
                    $chaines[$chaine] = true;
                }
            }
        }

        $this->chainesExtraites[$nom] = array_keys($chaines);

        return $this->chainesExtraites[$nom];
    }

    /** @return list<string> */
    private function extraireChaines(string $fichier): array
    {
        $code = 'const fs=require("fs");'
            . 'const code=fs.readFileSync(process.argv[2],"utf8");'
            . 'class DCLogic{constructor(p){this.props=p||{};this.state={};this.setState=(s)=>Object.assign(this.state,s);}}'
            . 'const C=new Function("DCLogic",code+"\\nreturn Component;")(DCLogic);'
            . 'const v=new C({}).renderVals()||{};'
            . 'const out=[];'
            . 'const walk=(o,k)=>{if(typeof o==="string"){if(o.length>6)out.push([k,o]);return;}'
            . 'if(Array.isArray(o)){o.forEach((x)=>walk(x,k));return;}'
            . 'if(o&&typeof o==="object"){for(const [c,x] of Object.entries(o)){if(c!=="_inc")walk(x,c);}}};'
            . 'walk(v,"");process.stdout.write(JSON.stringify(out));';
        $script = tempnam(sys_get_temp_dir(), 'gedv2-chaines-');
        self::assertIsString($script);
        $script .= '.cjs';
        file_put_contents($script, $code);
        $sortie = [];
        exec('node ' . escapeshellarg($script) . ' ' . escapeshellarg($fichier), $sortie, $codeRetour);
        @unlink($script);
        self::assertSame(0, $codeRetour, 'extraction des chaînes de maquette impossible : ' . $fichier);
        $paires = json_decode(implode('', $sortie), true);
        self::assertIsArray($paires, 'chaînes de maquette illisibles : ' . implode('', $sortie));

        $chaines = [];
        foreach ($paires as $paire) {
            $cle = is_array($paire) ? (string) ($paire[0] ?? '') : '';
            $valeur = is_array($paire) ? trim((string) ($paire[1] ?? '')) : '';
            if ($valeur === '' || in_array($cle, Ecran::CLES_TECHNIQUES, true)) {
                continue;
            }
            $chaines[] = $valeur;
        }

        return $chaines;
    }

    /**
     * Texte réellement AFFICHÉ : les nœuds texte (hors script/style) et les valeurs de champs.
     * Les noms d'attributs (`name="montant"`, `data-testid`) ne sont pas des données affichées.
     */
    private function texteAffiche(string $html): string
    {
        $sansScripts = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html);
        $sansBalises = (string) preg_replace('/<[^>]+>/u', ' ', $sansScripts);
        preg_match_all('/\bvalue="([^"]*)"/u', $html, $valeurs);
        $texte = $sansBalises . ' ' . implode(' ', $valeurs[1] ?? []);

        return (string) preg_replace('/\s+/u', ' ', html_entity_decode($texte, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Valeurs COMMUNES (en-tête et rail) réellement rendues : libellés de navigation, initiales.
     * Elles ne sont pas des données de l'écran et ne comptent jamais comme un repli de maquette.
     *
     * @return array<string, mixed>
     */
    private function chainesCommunes(ServerRequestInterface $requete): array
    {
        $contexte = new Contexte($this->racine, $requete);

        return ['_inc' => [$contexte->entete(), $contexte->rail('documents')]];
    }

    /**
     * Toutes les chaînes d'un tableau de valeurs réelles (pour ne pas confondre un libellé
     * réellement fourni avec un repli de la maquette).
     *
     * @param array<string, mixed> $valeurs
     * @return array<string, bool>
     */
    private function chainesDe(array $valeurs): array
    {
        $chaines = [];
        $parcourir = static function (mixed $valeur) use (&$parcourir, &$chaines): void {
            if (is_string($valeur)) {
                $texte = trim($valeur);
                if ($texte !== '') {
                    $chaines[$texte] = true;
                }

                return;
            }
            if (is_array($valeur)) {
                foreach ($valeur as $element) {
                    $parcourir($element);
                }
            }
        };
        $parcourir($valeurs);

        return $chaines;
    }
}
