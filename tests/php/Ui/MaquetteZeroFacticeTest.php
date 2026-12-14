<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Libelles;
use Ged\Ui\Maquette\Contexte;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurInstantanes;
use Ged\Ui\Maquette\FournisseurMain;
use Ged\Ui\Maquette\FournisseurPersonnes;
use Ged\Ui\Maquette\Registre;
use Ged\Ui\Maquette\TextesMaquette;
use PHPUnit\Framework\Attributes\Group;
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
#[Group('lent')]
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
            $reelles = $this->chainesDe($this->valeursReelles($fournisseur, $valeurs, $requete));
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

    /**
     * Oracle transversal v5-zero-maquette-2 : une valeur écrite EN DUR dans un gabarit
     * généré (date, compte, OS, compteur) ne reste jamais affichée sur un écran branché.
     * La liste est extraite automatiquement par `TextesMaquette`, jamais recopiée.
     */
    public function testAucuneValeurFigeeDesGabaritsNeResteAffichee(): void
    {
        $ecran = Ecran::depuisRacine($this->racine);
        $verifies = 0;
        foreach ($this->ecransBranches() as $nom) {
            $fournisseur = Registre::fournisseur($nom, $this->racine);
            self::assertNotNull($fournisseur, "fournisseur du Registre : $nom");
            $requete = $this->requete($nom);
            $valeurs = $fournisseur->valeurs($requete);
            $html = $ecran->html($nom, $valeurs, $requete);
            $visible = $this->texteAffiche($html);
            $reelles = $this->chainesDe($this->valeursReelles($fournisseur, $valeurs, $requete));
            $texteReel = implode("\n", array_keys($reelles));

            $chaines = array_merge(
                $this->chainesDeLaMaquette($nom, $ecran),
                TextesMaquette::duGabarit($this->racine, $nom, TextesMaquette::ongletsReels($nom)),
            );
            foreach ($chaines as $chaine) {
                if (isset($reelles[$chaine]) || str_contains($texteReel, $chaine)) {
                    continue;
                }
                self::assertStringNotContainsString(
                    $chaine,
                    $visible,
                    sprintf('%s : valeur figée du gabarit rendue comme une donnée réelle : « %s »', $nom, $chaine),
                );
            }
            // Un code technique de statut ne doit jamais s'afficher, même avec un underscore.
            foreach (Libelles::STATUTS as $code) {
                if (!str_contains($code, '_')) {
                    continue;
                }
                self::assertStringNotContainsString($code, $visible, sprintf('%s : code de statut brut « %s »', $nom, $code));
            }
            ++$verifies;
        }
        self::assertGreaterThanOrEqual(10, $verifies, 'au moins dix écrans branchés vérifiés');
    }

    public function testLesOngletsDesEcransBranchesNeMontrentPasLeCompteDeLaMaquette(): void
    {
        $attendu = [
            'Workflows' => ['Mes tâches (', 'Circuits ('],
            'Metadonnees' => ['Types de document ('],
            'Partages' => ['Avec moi ('],
            'Archives' => ['Documents archivés ('],
            'Instantanes' => ['Instantanés ('],
        ];
        $refuses = [
            'Workflows' => ['Mes tâches (3)', 'Suivis par moi (5)', 'Circuits (4)'],
            'Metadonnees' => ['Listes de valeurs (6)', 'Étiquettes (24)'],
            'Partages' => ['Avec moi (6)', 'Par moi (4)', 'Liens publics (2)'],
            'Archives' => ['Documents archivés (1 204)', 'Échéances de conservation (9)', 'Paquets exportés (3)'],
            'Instantanes' => ['Instantanés (168)'],
        ];
        foreach ($attendu as $nom => $libelles) {
            $fournisseur = Registre::fournisseur($nom, $this->racine);
            self::assertNotNull($fournisseur);
            $requete = $this->requete($nom);
            $html = Ecran::depuisRacine($this->racine)->html($nom, $fournisseur->valeurs($requete), $requete);
            foreach ($libelles as $libelle) {
                self::assertStringContainsString($libelle, $html, $nom . ' : onglet réel absent');
            }
            foreach ($refuses[$nom] as $ancien) {
                self::assertStringNotContainsString($ancien, $html, $nom . ' : compte figé de la maquette');
            }
            self::assertDoesNotMatchRegularExpression('/<button class="k-tab"[^>]*>—<\/button>/u', $html,
                $nom . ' : un onglet ne doit pas être réduit à un tiret');
        }
    }

    public function testLesStatutsDeLaBibliothequeSontDesLibelles(): void
    {
        $aControler = $this->deposer('facture-a-controler.pdf', [
            'titre' => 'Facture synthétique à contrôler',
            'type' => 'Facture',
            'emetteur' => 'Fournisseur Fictif SA',
            'date' => '2026-10-04',
            'statut' => 'a_controler',
            'dossier' => '2026/Facture',
        ]);
        $requete = $this->requete('Main')->withQueryParams(['dossier' => '2026/Facture']);
        $valeurs = (new FournisseurMain($this->racine))->valeurs($requete);
        $statuts = array_map(static fn (array $ligne): string => (string) ($ligne['statut'] ?? ''), $valeurs['rows']);
        self::assertContains('À contrôler', $statuts, 'le code a_controler est rendu par la table unique');
        self::assertNotContains('a_controler', $statuts, 'le code brut ne doit jamais être rendu');
        foreach (Libelles::STATUTS as $code) {
            self::assertNotContains($code, $statuts, 'statut brut affiché : ' . $code);
        }

        $html = Ecran::depuisRacine($this->racine)->html('Main', $valeurs, $requete);
        self::assertStringContainsString('À contrôler', $this->texteAffiche($html));
        self::assertStringNotContainsString('a_controler', $this->texteAffiche($html));
    }

    public function testUnDossierReelNommeCommeUnExempleDeLaMaquetteGardeSonNomDansLArbre(): void
    {
        // 11.12 (Olivier) : dans le dossier 2010, l'arbre affichait « — » à la place de « 2025 ». « 2025 »
        // est aussi un dossier d'exemple de la maquette, et le garde-fou ne tenait pour réel qu'un texte de
        // plus de 6 caractères : il effaçait le vrai dossier dès que la page ne citait pas 2025 ailleurs.
        $this->deposer('piece-2025.pdf', ['titre' => 'Pièce rangée ailleurs', 'type' => 'Contrat', 'dossier' => '2025/Contrat']);
        $this->deposer('piece-2010.pdf', ['titre' => 'Pièce de 2010', 'type' => 'Contrat', 'dossier' => '2010']);
        $requete = $this->requete('Main')->withQueryParams(['dossier' => '2010']);
        $valeurs = (new FournisseurMain($this->racine))->valeurs($requete);
        $html = Ecran::depuisRacine($this->racine)->html('Main', $valeurs, $requete);

        self::assertMatchesRegularExpression('/data-chemin="2025"[^>]*>.*?class="arbre-nom[^"]*" title="2025">2025</su', $html,
            'le dossier réel 2025 garde son nom dans l’arbre');
        self::assertDoesNotMatchRegularExpression('/class="arbre-nom[^"]*" title="([^"]+)">—</u', $html,
            'aucun nom de dossier remplacé par « — »');
    }

    public function testLaColonneTitreNeMontrePasUnNomDeFichierSansNumero(): void
    {
        $this->deposer('Releve_de_compte_sans_numero.pdf', [
            'titre' => 'Relevé de compte synthétique',
            'type' => 'Relevé',
            'emetteur' => 'Banque Fictive',
            'date' => '2026-10-05',
            'statut' => 'a_controler',
            'dossier' => '2026/Releve',
        ]);
        $requete = $this->requete('Main')->withQueryParams(['dossier' => '2026/Releve']);
        $valeurs = (new FournisseurMain($this->racine))->valeurs($requete);
        self::assertNotSame([], $valeurs['rows']);
        // La base de test peut garder des pièces d'autres parcours : on cible la nôtre.
        $ligne = null;
        foreach ($valeurs['rows'] as $candidate) {
            if ((string) ($candidate['titre'] ?? '') === 'Relevé de compte synthétique') {
                $ligne = $candidate;
                break;
            }
        }
        self::assertIsArray($ligne, 'la pièce déposée est dans la liste réelle');
        self::assertSame('', (string) $ligne['num'], 'sans numéro, la colonne n’annonce pas « n° »');

        $html = Ecran::depuisRacine($this->racine)->html('Main', $valeurs, $requete);
        $visible = $this->texteAffiche($html);
        self::assertStringContainsString('Relevé de compte synthétique', $visible);
        self::assertStringNotContainsString('>n° <', $html, 'aucun préfixe « n° » vide');
        self::assertStringNotContainsString('n° Releve_de_compte_sans_numero', $visible);
        self::assertStringNotContainsString('Releve_de_compte_sans_numero', $visible);
    }

    public function testLeVoletDUnePersonneMontreLeCompteReelEtNonLaMaquette(): void
    {
        $identifiant = 'compte.zero.' . bin2hex(random_bytes(3)) . '@gedv2.test';
        $this->pdo->exec("INSERT IGNORE INTO securite_roles (code, libelle) VALUES ('utilisateur', 'Utilisateur')");
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('MotDePasse-Synthetique-2026!', PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO securite_groupes (nom, role_code) VALUES (?, ?)')
            ->execute(['Groupe Zero Fictif', 'utilisateur']);
        $groupe = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT IGNORE INTO securite_groupes_comptes (groupe_id, compte_id) VALUES (?, ?)')
            ->execute([$groupe, $compte]);

        try {
            $requete = $this->requete('Personnes')->withQueryParams(['compte' => (string) $compte]);
            $valeurs = (new FournisseurPersonnes($this->racine))->valeurs($requete);
            $detail = $valeurs['_meta']['detail'] ?? null;
            self::assertIsArray($detail);
            self::assertSame($identifiant, $detail['mail']);
            self::assertContains('Groupe Zero Fictif', $detail['groupes']);
            self::assertStringContainsString('Double authentification non configurée', $detail['securite']);
            self::assertSame([], $detail['acces'], 'aucune ACL inventée : « non configuré »');

            $html = Ecran::depuisRacine($this->racine)->html('Personnes', $valeurs, $requete);
            $visible = $this->texteAffiche($html);
            self::assertStringContainsString($identifiant, $visible);
            self::assertStringContainsString('Groupe Zero Fictif', $visible);
            self::assertStringNotContainsString('Marie B.', $visible);
            self::assertStringNotContainsString('marie.b@exemple.ch', $visible);
            self::assertStringNotContainsString('Double authentification active', $visible);
            self::assertStringNotContainsString('08:12', $visible);
            self::assertStringNotContainsString('2026 › Facture', $visible);
            self::assertStringContainsString('non configuré', $visible);
        } finally {
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id = ?')->execute([$compte]);
            $this->pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$compte]);
            $this->pdo->prepare('DELETE FROM securite_groupes WHERE id = ?')->execute([$groupe]);
        }
    }

    public function testLesPastillesInstantanesViennentDeLaPlateforme(): void
    {
        $requete = $this->requete('Instantanes');
        $valeurs = (new FournisseurInstantanes($this->racine))->valeurs($requete);
        $pastilles = $valeurs['_meta']['pastilles'] ?? [];
        self::assertNotSame([], $pastilles);
        $html = Ecran::depuisRacine($this->racine)->html('Instantanes', $valeurs, $requete);
        $visible = $this->texteAffiche($html);
        self::assertStringNotContainsString('Windows Server 2022', $visible);
        self::assertStringNotContainsString('toutes les heures', $visible);
        self::assertStringNotContainsString('23 changements', $visible);
        self::assertStringNotContainsString('Plan atelier rez.pdf', $visible);
        self::assertStringNotContainsString('Restaurer la sélection (2)', $visible);
        self::assertStringNotContainsString('du 03.12.2026 18:00', $visible);
        // Chaque pastille rendue est celle de la détection réelle.
        foreach ($pastilles as $pastille) {
            self::assertStringContainsString((string) $pastille['libelle'], $visible);
        }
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
            "4'800.00",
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
     * Valeurs RÉELLES d'un écran : le contrat de clés rendu par `valeurs()`, plus les
     * métadonnées que la Fiche expose hors de ce contrat (`FournisseurFiche::$meta`,
     * posées ensuite par le script de l'écran). L'oracle doit les connaître : sans
     * elles, le dossier réel du document (« 2026 › Contrat ») serait pris pour une
     * chaîne figée du gabarit dès qu'une autre valeur réelle contient l'année.
     *
     * @param array<string, mixed> $valeurs
     * @return array<string, mixed>
     */
    private function valeursReelles(
        ?\Ged\Ui\Maquette\Fournisseur $fournisseur,
        array $valeurs,
        ServerRequestInterface $requete,
    ): array {
        $toutes = $valeurs + $this->chainesCommunes($requete);
        if ($fournisseur instanceof \Ged\Ui\Maquette\FournisseurFiche) {
            $toutes['_meta_fiche'] = $fournisseur->meta;
        }

        return $toutes;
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
