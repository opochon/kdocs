<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\Chemin;
use Ged\Explorateur\ErreurExplorateur;
use Ged\Explorateur\MenuContextuel;
use Ged\Explorateur\Mutations;
use Ged\Explorateur\Proprietes;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du menu contextuel : copier vers un dossier, cloner dans le même dossier, propriétés de
 * document et de dossier, droits refusés et catalogue d'entrées. Chaque geste est vérifié sur le
 * DISQUE, sur l'index et sur le journal d'audit. Aucune donnée utilisateur n'est supprimée.
 */
final class ContextuelTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
    }

    protected function tearDown(): void
    {
        $this->tearDownExplorateur();
    }

    public function testCopierDupliqueLeFichierSesMetasEtSesVersionsDansLaCible(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $cible = $this->prefixe() . '/Cible';
        self::assertTrue(mkdir($this->fonds() . '/' . $cible, 0775, true) || is_dir($this->fonds() . '/' . $cible));
        $depot = new DepotFichiers($this->config());
        $source = $depot->fiche($corpus['facture1']);
        self::assertNotNull($source);
        $sourceAbsolu = $depot->cheminAbsolu((string) $source['chemin_relatif']);
        $contenuAvant = (string) file_get_contents($sourceAbsolu);

        $copies = (new Mutations($this->config(), null, true))->copier([$corpus['facture1']], $cible, 'oracle');

        self::assertCount(1, $copies);
        $copie = $copies[0];
        self::assertNotSame($corpus['facture1'], $copie['id']);
        self::assertStringStartsWith($cible . '/', $copie['chemin']);
        self::assertSame('Facture F-001', $copie['titre']);
        $copieAbsolue = $depot->cheminAbsolu($copie['chemin']);
        self::assertFileExists($copieAbsolue, 'le fichier copié existe dans la cible');
        self::assertFileExists($copieAbsolue . '.meta.json', 'le .meta.json accompagne la copie');
        self::assertSame($contenuAvant, (string) file_get_contents($copieAbsolue));
        self::assertFileExists($sourceAbsolu, 'la source reste intacte');
        self::assertSame($contenuAvant, (string) file_get_contents($sourceAbsolu));

        $metaCopie = json_decode((string) file_get_contents($copieAbsolue . '.meta.json'), true);
        self::assertIsArray($metaCopie);
        self::assertSame($copie['id'], (int) ($metaCopie['_ged_id'] ?? 0), 'la copie porte son propre identifiant');
        self::assertSame($cible, (string) ($metaCopie['dossier'] ?? ''));

        $versions = $this->pdo()->prepare('SELECT COUNT(*) FROM document_versions WHERE document_id = ?');
        $versions->execute([$copie['id']]);
        self::assertGreaterThanOrEqual(1, (int) $versions->fetchColumn(), 'la copie a son historique de version');

        $index = $depot->fiche($copie['id']);
        self::assertNotNull($index);
        self::assertSame($copie['chemin'], (string) $index['chemin_relatif']);
        self::assertTrue($this->auditContient('document_copie', 'document:' . $copie['id']));
    }

    public function testClonerCopieDansLeMemeDossierAvecSuffixeCopie(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $depot = new DepotFichiers($this->config());
        $source = $depot->fiche($corpus['facture1']);
        self::assertNotNull($source);
        $dossierSource = dirname((string) $source['chemin_relatif']);

        $clones = (new Mutations($this->config(), null, true))->cloner([$corpus['facture1']], 'oracle');

        self::assertCount(1, $clones);
        $clone = $clones[0];
        self::assertNotSame($corpus['facture1'], $clone['id']);
        self::assertSame('Facture F-001 (copie)', $clone['titre']);
        self::assertSame($dossierSource, dirname($clone['chemin']), 'le clone reste dans le dossier source');
        self::assertFileExists($depot->cheminAbsolu($clone['chemin']));
        self::assertFileExists($depot->cheminAbsolu((string) $source['chemin_relatif']), 'l’original reste intact');

        $originalApres = $depot->fiche($corpus['facture1']);
        self::assertNotNull($originalApres);
        self::assertSame('Facture F-001', $originalApres['titre'], 'le titre de l’original ne change pas');
        $metaClone = json_decode((string) file_get_contents($depot->cheminAbsolu($clone['chemin']) . '.meta.json'), true);
        self::assertIsArray($metaClone);
        self::assertSame($clone['id'], (int) ($metaClone['_ged_id'] ?? 0));
        self::assertSame('Facture F-001 (copie)', (string) ($metaClone['titre'] ?? ''));
        self::assertTrue($this->auditContient('document_clone', 'document:' . $clone['id']));
    }

    public function testCopierDossierRecreeLArborescenceEtIndexeLesCopies(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $source = $this->prefixe() . '/2026';
        $cible = $this->prefixe() . '/CopieCible';
        self::assertTrue(mkdir($this->fonds() . '/' . $cible, 0775, true) || is_dir($this->fonds() . '/' . $cible));

        $destination = (new Mutations($this->config(), null, true))->copierDossier($source, $cible, 'oracle');

        self::assertSame($cible . '/2026', $destination);
        self::assertDirectoryExists($this->fonds() . '/' . $destination);
        foreach (['Facture/Atelier A', 'Contrat/Beta SA', 'Facture/Atelier A/Archive'] as $sousDossier) {
            self::assertDirectoryExists($this->fonds() . '/' . $destination . '/' . $sousDossier, 'sous-dossier copié : ' . $sousDossier);
        }

        $compter = $this->pdo()->prepare('SELECT COUNT(*) FROM documents WHERE chemin_relatif LIKE BINARY ?');
        $compter->execute([Chemin::motifLike($destination) . '/%']);
        self::assertSame(4, (int) $compter->fetchColumn(), 'les quatre documents du sous-arbre sont indexés dans la copie');
        $ids = $this->pdo()->prepare('SELECT id FROM documents WHERE chemin_relatif LIKE BINARY ?');
        $ids->execute([Chemin::motifLike($destination) . '/%']);
        foreach ($ids->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            self::assertNotContains((int) $id, array_values($corpus));
        }
        $depot = new DepotFichiers($this->config());
        $sourceAbsolue = $depot->cheminAbsolu((string) $depot->fiche($corpus['facture1'])['chemin_relatif']);
        self::assertFileExists($sourceAbsolue, 'la source reste en place');
        self::assertTrue($this->auditContient('dossier_copie', 'dossier:' . $destination));
    }

    public function testProprietesDeDocumentDonneTailleTypeDatesVersionEmpreinteChemin(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $depot = new DepotFichiers($this->config());
        $fiche = $depot->fiche($corpus['facture1']);
        self::assertNotNull($fiche);

        $proprietes = (new Proprietes($this->config(), null, true))->document($corpus['facture1']);

        self::assertSame('document', $proprietes['type']);
        self::assertSame((int) $fiche['taille'], $proprietes['taille']);
        self::assertGreaterThan(0, $proprietes['taille']);
        self::assertStringContainsString('text/plain', (string) $proprietes['type_fichier']);
        self::assertStringContainsString('Créé le', (string) $proprietes['dates']);
        self::assertGreaterThanOrEqual(1, $proprietes['version']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $proprietes['empreinte']);
        self::assertSame((string) $fiche['chemin_relatif'], $proprietes['chemin']);

        $cles = array_column((array) $proprietes['lignes'], 'cle');
        foreach (['taille', 'type', 'dates', 'version', 'empreinte', 'chemin'] as $cle) {
            self::assertContains($cle, $cles, 'propriété attendue : ' . $cle);
        }
    }

    public function testProprietesDeDossierCompteTailleFichiersEtSousDossiers(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $dossier = $this->prefixe() . '/2026';
        $depot = new DepotFichiers($this->config());
        $tailleAttendue = 0;
        foreach ($corpus as $id) {
            $fiche = $depot->fiche($id);
            self::assertNotNull($fiche);
            if (str_starts_with((string) $fiche['chemin_relatif'], $dossier . '/')) {
                $tailleAttendue += (int) $fiche['taille'];
            }
        }

        $proprietes = (new Proprietes($this->config(), null, true))->dossier($dossier);

        self::assertSame('dossier', $proprietes['type']);
        self::assertSame($dossier, $proprietes['chemin']);
        self::assertSame(4, $proprietes['fichiers'], 'quatre fichiers visibles dans le sous-arbre');
        self::assertSame(5, $proprietes['sous_dossiers'], 'cinq vrais sous-dossiers, sans .versions ni multi');
        self::assertSame($tailleAttendue, $proprietes['taille'], 'taille totale = somme des fichiers visibles');
        $cles = array_column((array) $proprietes['lignes'], 'cle');
        foreach (['taille', 'fichiers', 'sous_dossiers'] as $cle) {
            self::assertContains($cle, $cles);
        }
    }

    public function testDroitsRefusesPourCopieCloneEtDossiers(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $compte = $this->compteLectureSeule();
        $cible = $this->prefixe() . '/Cible';
        self::assertTrue(mkdir($this->fonds() . '/' . $cible, 0775, true) || is_dir($this->fonds() . '/' . $cible));
        $mutations = new Mutations($this->config(), $compte, false);

        $refus = [
            'copier' => fn () => $mutations->copier([$corpus['facture1']], $cible, 'oracle'),
            'cloner' => fn () => $mutations->cloner([$corpus['facture1']], 'oracle'),
            'renommerDossier' => fn () => $mutations->renommerDossier($this->prefixe() . '/2026', 'Renomme', 'oracle'),
            'deplacerDossier' => fn () => $mutations->deplacerDossier($this->prefixe() . '/2026', $cible, 'oracle'),
            'copierDossier' => fn () => $mutations->copierDossier($this->prefixe() . '/2026', $cible, 'oracle'),
        ];
        foreach ($refus as $nom => $geste) {
            try {
                $geste();
                self::fail($nom . ' doit être refusé à un compte en lecture seule');
            } catch (ErreurExplorateur $e) {
                self::assertSame(403, $e->statut, $nom . ' : ' . $e->cause);
            }
        }

        $depot = new DepotFichiers($this->config());
        self::assertFileExists($depot->cheminAbsolu((string) $depot->fiche($corpus['facture1'])['chemin_relatif']));
        $compter = $this->pdo()->prepare('SELECT COUNT(*) FROM documents WHERE chemin_relatif LIKE BINARY ?');
        $compter->execute([Chemin::motifLike($cible) . '/%']);
        self::assertSame(0, (int) $compter->fetchColumn(), 'aucune copie n’est créée quand le droit manque');
    }

    public function testProprietesEtMenuRefusentOuDesactiventSelonLesDroits(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $refus = $this->compteAvecRefusContrat();

        try {
            (new Proprietes($this->config(), $refus['compte'], false))->dossier($this->prefixe() . '/2026/Contrat');
            self::fail('les propriétés d’un dossier refusé doivent être refusées');
        } catch (ErreurExplorateur $e) {
            self::assertSame(403, $e->statut, $e->cause);
        }

        $permissions = ['documents:lire', 'documents:modifier', 'documents:deposer'];
        $menu = new MenuContextuel($this->config(), $refus['compte'], false, $permissions, 'oracle');
        $donnees = $menu->construire(['type' => 'document', 'ids' => (string) $corpus['facture1']]);
        $parCode = [];
        foreach ((array) $donnees['entrees'] as $entree) {
            if (is_array($entree)) {
                $parCode[(string) $entree['code']] = $entree;
            }
        }
        self::assertFalse($parCode['renommer']['actif']);
        self::assertNotSame('', $parCode['renommer']['raison']);
        self::assertFalse($parCode['droits']['actif'], 'sans dossiers:gerer, Droits… est désactivé');
        self::assertStringContainsString('dossiers:gerer', (string) $parCode['droits']['raison']);
        self::assertTrue($parCode['proprietes']['actif'], 'un lecteur autorisé garde Propriétés');
    }

    public function testMenuContextuelExposeLesEntreesAttendues(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $permissions = ['documents:lire', 'documents:traiter', 'documents:modifier', 'documents:deposer',
            'recherche:lire', 'workflows:lire', 'application:administrer'];
        $menu = new MenuContextuel($this->config(), null, false, $permissions, 'testeur@gedv2.test');

        $document = $menu->construire(['type' => 'document', 'ids' => (string) $corpus['facture1']]);
        $testidsDocument = array_column(array_filter((array) $document['entrees'], 'is_array'), 'testid');
        foreach (['menu-contextuel-ouvrir', 'menu-contextuel-apercu', 'menu-contextuel-telecharger',
            'menu-contextuel-renommer', 'menu-contextuel-deplacer', 'menu-contextuel-copier-vers',
            'menu-contextuel-cloner', 'menu-contextuel-partager', 'menu-contextuel-droits',
            'menu-contextuel-proprietes', 'menu-contextuel-versions', 'menu-contextuel-corbeille',
            'menu-contextuel-version', 'menu-contextuel-copier'] as $testid) {
            self::assertContains($testid, $testidsDocument);
        }

        $dossier = $menu->construire(['type' => 'dossier', 'dossier' => $this->prefixe() . '/2026']);
        $testidsDossier = array_column(array_filter((array) $dossier['entrees'], 'is_array'), 'testid');
        foreach (['menu-contextuel-ouvrir-dossier', 'menu-contextuel-nouveau-dossier',
            'menu-contextuel-importer-ici', 'menu-contextuel-renommer-dossier',
            'menu-contextuel-deplacer-dossier', 'menu-contextuel-copier-dossier',
            'menu-contextuel-droits-dossier', 'menu-contextuel-proprietes-dossier',
            'menu-contextuel-corbeille-dossier'] as $testid) {
            self::assertContains($testid, $testidsDossier);
        }

        $fond = $menu->construire(['type' => 'fond', 'dossier' => $this->prefixe()]);
        $testidsFond = array_column(array_filter((array) $fond['entrees'], 'is_array'), 'testid');
        foreach (['menu-contextuel-nouveau-dossier', 'menu-contextuel-importer',
            'menu-contextuel-coller', 'menu-contextuel-actualiser'] as $testid) {
            self::assertContains($testid, $testidsFond);
        }
    }

    /** Compte réel dont le groupe ne porte QUE la lecture sur la racine du test. */
    private function compteLectureSeule(): int
    {
        $identifiant = 'explorateur-' . $this->prefixe() . '-lecture@exemple.test';
        $this->pdo()->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('secret-lecture', PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $this->pdo()->lastInsertId();
        $droits = new DroitsDossiers($this->pdo());
        $groupe = $droits->creerGroupe('explorateur-lecture-' . $this->prefixe(), 'utilisateur');
        $droits->ajouterCompteAuGroupe($compte, $groupe);
        $racineId = $droits->dossierPourChemin($this->prefixe());
        self::assertNotNull($racineId, 'le dossier racine du test doit être rattaché');
        $droits->poserRegle($racineId, $groupe, 'lire', true);

        return $compte;
    }

    private function auditContient(string $action, string $valeur): bool
    {
        $fichier = $this->config()->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        if (!is_file($fichier)) {
            return false;
        }
        $lignes = file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lignes === false) {
            return false;
        }
        foreach (array_slice($lignes, -120) as $ligne) {
            $entree = json_decode($ligne, true);
            if (is_array($entree) && ($entree['action'] ?? '') === $action && str_contains($ligne, $valeur)) {
                return true;
            }
        }

        return false;
    }
}
