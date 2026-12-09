<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\Arbre;
use Ged\Explorateur\Dossiers;
use Ged\Explorateur\ErreurExplorateur;
use Ged\Explorateur\Mutations;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des gestes de bibliothèque de l'explorateur : créer un dossier, déplacer un document,
 * le mettre à la corbeille. Chaque geste est vérifié sur le DISQUE, sur l'index et sur le journal
 * des déplacements — jamais sur le seul retour de la méthode. Aucune ligne n'est supprimée.
 */
final class MutationsTest extends TestCase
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

    public function testCreationDUnDossierLeMontreDansLArbre(): void
    {
        $prefixe = $this->prefixe();
        self::assertTrue(mkdir($this->fonds() . '/' . $prefixe, 0775, true) || is_dir($this->fonds() . '/' . $prefixe));
        $dossiers = new Dossiers($this->config(), null, true);

        $cree = $dossiers->creer($prefixe, 'Nouveau Dossier');

        self::assertSame($prefixe . '/Nouveau Dossier', $cree['chemin']);
        self::assertDirectoryExists($this->fonds() . '/' . $cree['chemin'], 'le dossier existe sur le disque');

        $arbre = (new Arbre($this->config(), null, true))->enfants($prefixe);
        $comptes = array_column($arbre['enfants'], 'compte', 'nom');
        self::assertArrayHasKey('Nouveau Dossier', $comptes, 'un dossier vide reste visible dans l’arbre');
        self::assertSame(0, $comptes['Nouveau Dossier']);
    }

    /**
     * Oracle de la porte du 04-12 : sur une base neuve, le schéma ACL peut manquer au moment où
     * l'utilisateur crée un dossier. La création doit aboutir sur le disque sans avertissement PHP
     * (« Trying to access array offset on int » émis par yiisoft en formatant l'INSERT en échec).
     * Le schéma est reposé en `finally` : l'oracle ne dépend pas de l'ordre de la suite.
     */
    public function testCreationDUnDossierSansSchemaAclNeCassePasLIndex(): void
    {
        $prefixe = $this->prefixe();
        self::assertTrue(mkdir($this->fonds() . '/' . $prefixe, 0775, true) || is_dir($this->fonds() . '/' . $prefixe));
        $this->pdo()->exec('DROP TABLE IF EXISTS securite_dossiers_droits, securite_dossiers');
        try {
            $cree = (new Dossiers($this->config(), null, true))->creer($prefixe, 'Sans ACL');
            self::assertDirectoryExists($this->fonds() . '/' . $cree['chemin'],
                'le dossier est créé : le dossier fait foi, les droits suivront');
        } finally {
            SchemaSecurite::installer($this->pdo());
        }
    }

    public function testCreationRefuseUnNomVideUnCheminEtUnDoublon(): void
    {
        self::assertTrue(mkdir($this->fonds() . '/' . $this->prefixe(), 0775, true) || is_dir($this->fonds() . '/' . $this->prefixe()));
        $dossiers = new Dossiers($this->config(), null, true);

        foreach (['', '   ', 'avec/slash', '..'] as $invalide) {
            try {
                $dossiers->creer($this->prefixe(), $invalide);
                self::fail('un nom de dossier invalide doit être refusé : ' . var_export($invalide, true));
            } catch (ErreurExplorateur $e) {
                self::assertSame(400, $e->statut, $e->cause);
            }
        }

        $dossiers->creer($this->prefixe(), 'Comptes');
        $this->expectException(ErreurExplorateur::class);
        $dossiers->creer($this->prefixe(), 'Comptes');
    }

    public function testDeplacementDeplaceLeFichierSesMetasEtLIndex(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $cible = $this->prefixe() . '/Cible';
        self::assertTrue(mkdir($this->fonds() . '/' . $cible, 0775, true) || is_dir($this->fonds() . '/' . $cible));

        $depot = new DepotFichiers($this->config());
        $avant = $depot->fiche($corpus['facture1']);
        self::assertNotNull($avant);
        $ancien = (string) $avant['chemin_relatif'];
        $absoluAvant = $depot->cheminAbsolu($ancien);
        self::assertFileExists($absoluAvant);
        self::assertFileExists($absoluAvant . '.meta.json');

        $deplaces = (new Mutations($this->config(), null, true))->deplacer([$corpus['facture1']], $cible);

        self::assertSame(1, $deplaces);
        self::assertFileDoesNotExist($absoluAvant, 'le fichier a quitté son ancien dossier');
        $apres = $depot->fiche($corpus['facture1']);
        self::assertNotNull($apres);
        self::assertStringStartsWith($cible . '/', (string) $apres['chemin_relatif']);
        self::assertFileExists($depot->cheminAbsolu((string) $apres['chemin_relatif']));
        self::assertFileExists($depot->cheminAbsolu((string) $apres['chemin_relatif']) . '.meta.json',
            'le .meta.json suit le document (le dossier fait foi)');

        $trace = $this->pdo()->prepare('SELECT chemin_avant, chemin_apres, cause FROM document_deplacements WHERE document_id = ?');
        $trace->execute([$corpus['facture1']]);
        $ligne = $trace->fetch();
        self::assertIsArray($ligne);
        self::assertSame($ancien, $ligne['chemin_avant']);
        self::assertSame((string) $apres['chemin_relatif'], $ligne['chemin_apres']);
        self::assertSame('deplacement', $ligne['cause']);
    }

    public function testRenommerChangeLeTitreAfficheEtLeMetaJson(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $depot = new DepotFichiers($this->config());
        $avant = $depot->fiche($corpus['facture1']);
        self::assertNotNull($avant);

        $titre = (new Mutations($this->config(), null, true))->renommer($corpus['facture1'], 'Facture renommée', 'oracle');

        self::assertSame('Facture renommée', $titre);
        $apres = $depot->fiche($corpus['facture1']);
        self::assertNotNull($apres);
        self::assertSame('Facture renommée', $apres['titre']);
        self::assertSame((string) $avant['chemin_relatif'], (string) $apres['chemin_relatif'],
            'le nom technique du fichier ne bouge pas : le titre est une propriété de l’objet');
        $meta = json_decode((string) file_get_contents($depot->cheminAbsolu((string) $apres['chemin_relatif']) . '.meta.json'), true);
        self::assertIsArray($meta);
        self::assertSame('Facture renommée', $meta['titre'], 'le .meta.json voisin fait foi');
    }

    public function testRenommerRefuseUnTitreVide(): void
    {
        $corpus = $this->semerCorpusDeBase();

        $this->expectException(ErreurExplorateur::class);
        (new Mutations($this->config(), null, true))->renommer($corpus['facture1'], '   ', 'oracle');
    }

    public function testDeplacementRefuseUneCibleAbsente(): void
    {
        $corpus = $this->semerCorpusDeBase();

        $this->expectException(ErreurExplorateur::class);
        (new Mutations($this->config(), null, true))->deplacer([$corpus['facture1']], $this->prefixe() . '/Inexistant');
    }

    public function testSuppressionMetALaCorbeilleSansEffacerLIndex(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $depot = new DepotFichiers($this->config());
        $avant = $depot->fiche($corpus['recu1']);
        self::assertNotNull($avant);

        $supprimes = (new Mutations($this->config(), null, true))->supprimer([$corpus['recu1']], 'oracle');

        self::assertSame(1, $supprimes);
        $apres = $depot->fiche($corpus['recu1']);
        self::assertNotNull($apres, 'la ligne d’index reste : GEDv2 ne supprime jamais');
        self::assertNotNull($apres['supprime_le'], 'le document porte sa date de corbeille');
        self::assertFileExists($this->fonds() . '/.corbeille/' . (string) $avant['chemin_relatif'],
            'le fichier (et ses annexes) vit dans la corbeille, arborescence conservée');
    }

    public function testListeDesDossiersDonneLesCheminsExistants(): void
    {
        $this->semerCorpusDeBase();

        $chemins = array_column((new Dossiers($this->config(), null, true))->tous(), 'chemin');

        self::assertContains($this->prefixe(), $chemins);
        self::assertContains($this->prefixe() . '/2026', $chemins);
        self::assertContains($this->prefixe() . '/2026/Facture/Atelier A', $chemins);
    }
}
