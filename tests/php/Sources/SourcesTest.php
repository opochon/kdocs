<?php

declare(strict_types=1);

namespace Ged\Tests\Sources;

use Ged\Base;
use Ged\Config;
use Ged\Explorateur\Arbre;
use Ged\Explorateur\Liste;
use Ged\Explorateur\MenuContextuel;
use Ged\Explorateur\Mutations;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Sources\ErreurSource;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Preuves du domaine « Dossiers sources » : migration idempotente, visibilité par groupes,
 * lecture seule, source indisponible et refus journalisé. Base `gedv2_test` uniquement, corpus
 * synthétique éphémère, aucun nom de client.
 */
final class SourcesTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $bac;
    private string $fonds;
    private string|false $storageAvant;
    private string|false $securiteAvant;
    private string $prefixe;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'les sources ne testent que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSources::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        SchemaRecherche::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        (new Sources($this->config, $this->pdo))->assurerDefaut();

        $this->prefixe = 'SourcesTest-' . bin2hex(random_bytes(5));
        $this->bac = sys_get_temp_dir() . '/gedv2-sources-' . bin2hex(random_bytes(5));
        $this->fonds = $this->bac . '/fonds';
        mkdir($this->fonds, 0775, true);
        $this->storageAvant = getenv('STORAGE_ROOT');
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('STORAGE_ROOT=' . $this->fonds);
        putenv('SECURITE_DOSSIER=' . $this->bac . '/securite');
    }

    protected function tearDown(): void
    {
        $prefixe = $this->prefixe . '%';
        try {
            $this->pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE ?')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM document_versions WHERE document_id IN (SELECT id FROM documents WHERE chemin_relatif LIKE ?)')
                ->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM document_deplacements WHERE document_id IN (SELECT id FROM documents WHERE chemin_relatif LIKE ?)')
                ->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM sources_dossiers WHERE nom LIKE ?')->execute([$this->prefixe . '%']);
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id IN (SELECT id FROM comptes WHERE identifiant LIKE ?)')
                ->execute([$this->prefixe . '%']);
            $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute([$this->prefixe . '%']);
            $this->pdo->prepare('DELETE FROM comptes WHERE identifiant LIKE ?')->execute([$this->prefixe . '%']);
        } catch (\Throwable) {
            // Nettoyage best-effort : il ne masque jamais l'échec du test lui-même.
        }
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        self::supprimerDossier($this->bac);
    }

    public function testMigrationIdempotenteEtCheminsExistantsInchanges(): void
    {
        $chemin = $this->prefixe . '/Migration/Ancien.pdf';
        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, empreinte, taille, mime, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
                $chemin, 'Ancien.pdf', 'Ancien', str_repeat('a', 64), 1, 'application/pdf', '{}',
            ]);
        $id = (int) $this->pdo->lastInsertId();

        // Le domaine est déjà installé par SchemaSocle : rejouer la migration ne change rien.
        SchemaSources::installer($this->pdo);
        (new Sources($this->config, $this->pdo))->migrer();
        (new Sources($this->config, $this->pdo))->migrer();

        $sources = (new Sources($this->config, $this->pdo));
        $defaut = $sources->defaut();
        self::assertSame('Documents', $defaut['nom']);
        self::assertTrue($defaut['est_defaut']);
        self::assertNull($defaut['chemin'], 'la source par défaut suit STORAGE_ROOT, sans chemin dupliqué');
        $ligne = $this->pdo->prepare('SELECT source_id, chemin_relatif FROM documents WHERE id = ?');
        $ligne->execute([$id]);
        self::assertSame(['source_id' => 1, 'chemin_relatif' => $chemin], $ligne->fetch(PDO::FETCH_ASSOC),
            'le document existant garde son chemin et rejoint la source Documents');
        $defauts = (int) $this->pdo->query('SELECT COUNT(*) FROM sources_dossiers WHERE est_defaut = 1')->fetchColumn();
        self::assertSame(1, $defauts, 'une seule source par défaut, même après deux migrations');
    }

    public function testUnCompteNeVoitQueLesSourcesDeSesGroupes(): void
    {
        $groupeA = $this->groupe($this->prefixe . '-compta');
        $groupeB = $this->groupe($this->prefixe . '-direction');
        $compteA = $this->compte($this->prefixe . '-alice@exemple.test', $groupeA);
        $compteB = $this->compte($this->prefixe . '-bob@exemple.test', $groupeB);

        $sourceA = $this->source('Compta', ['groupes' => [$this->prefixe . '-compta']]);
        $sourceB = $this->source('Direction', ['groupes' => [$this->prefixe . '-direction']]);
        $sourceC = $this->source('Tous', ['groupes' => []]);

        $sources = new Sources($this->config, $this->pdo);
        $idsA = array_column($sources->accessibles($compteA), 'id');
        $idsB = array_column($sources->accessibles($compteB), 'id');
        self::assertContains($sourceA, $idsA);
        self::assertContains($sourceC, $idsA);
        self::assertNotContains($sourceB, $idsA, 'une source d’un autre groupe reste invisible');
        self::assertContains($sourceB, $idsB);
        self::assertNotContains($sourceA, $idsB);
        self::assertFalse($sources->autorise($sourceB, $compteA));
        self::assertTrue($sources->autorise($sourceB, $compteB));

        // Chaque source a son document indexé ; la liste du compte A ne montre jamais celui de B.
        $this->document($sourceA, $this->prefixe . '/A/DocumentA.pdf');
        $this->document($sourceB, $this->prefixe . '/B/DocumentB.pdf');
        $this->document($sourceC, $this->prefixe . '/C/DocumentC.pdf');
        // L'ACL de dossier autorise AUSSI le dossier de B : seule la source fermée doit le retirer.
        $acl = new DroitsDossiers($this->pdo);
        foreach (['A', 'B', 'C'] as $branche) {
            $dossier = $acl->assurerDossierPourChemin($this->prefixe . '/' . $branche . '/Document' . $branche . '.pdf');
            self::assertNotNull($dossier);
            $acl->poserRegle($dossier, $groupeA, 'lire', true);
        }
        $liste = (new Liste($this->config, $compteA, false))->donnees(['tri' => 'date_desc', 'taille' => 50]);
        $chemins = array_column($liste['documents'], 'chemin');
        self::assertContains($this->prefixe . '/A/DocumentA.pdf', $chemins);
        self::assertContains($this->prefixe . '/C/DocumentC.pdf', $chemins);
        self::assertNotContains($this->prefixe . '/B/DocumentB.pdf', $chemins,
            'la liste filtre les documents par source autorisée');

        $arbre = (new Arbre($this->config, $compteA, false))->complet();
        $idsArbre = array_map('intval', array_column($arbre['sources'] ?? [], 'id'));
        self::assertContains($sourceA, $idsArbre);
        self::assertNotContains($sourceB, $idsArbre, 'l’arbre n’expose pas les sources fermées');

        // L'API applique le même périmètre de sources que les écrans.
        $api = new \Ged\Jonctions\Catalogue($this->config, $compteA, false);
        $pageApi = $api->lister(['taille' => 50]);
        $idsApi = array_map('intval', array_column($pageApi['documents'], 'id'));
        $idA = (int) $this->pdo->query("SELECT id FROM documents WHERE source_id = $sourceA LIMIT 1")->fetchColumn();
        $idB = (int) $this->pdo->query("SELECT id FROM documents WHERE source_id = $sourceB LIMIT 1")->fetchColumn();
        self::assertContains($idA, $idsApi);
        self::assertNotContains($idB, $idsApi, 'l’API ne liste pas un document d’une source fermée');
        try {
            $api->fiche($idB, 'GET /api/v1/documents/{id}');
            self::fail('la fiche API d’une source fermée devait être refusée');
        } catch (\Ged\Jonctions\ErreurApi $e) {
            self::assertSame(403, $e->statut);
            self::assertStringContainsString('non autorisée', $e->cause);
        }

        // Accès direct : 403 nommé ET journalisé.
        try {
            $sources->exigerAcces($sourceB, $compteA, false, 'test direct', 'alice');
            self::fail('la source fermée devait être refusée');
        } catch (ErreurSource $e) {
            self::assertSame(403, $e->statut);
            self::assertStringContainsString('non autorisée', $e->cause);
        }
        $journal = $this->bac . '/securite/audit.ndjson';
        self::assertFileExists($journal);
        self::assertStringContainsString('"action":"refus_acces_source"', (string) file_get_contents($journal));
        self::assertStringContainsString('"source_id":' . $sourceB, (string) file_get_contents($journal));
    }

    public function testUneSourceEnLectureSeuleRefuseLesEcrituresEtDesactiveLeMenu(): void
    {
        $dir = $this->bac . '/lecture-seule';
        mkdir($dir, 0775, true);
        $sourceId = $this->source('Lecture seule', ['chemin' => $dir]);
        $depot = new DepotFichiers($this->config, null, $sourceId);
        $piece = $this->piece('Piece.pdf', '%PDF-piece');
        $docId = $depot->deposer($piece, ['titre' => 'Piece', 'dossier' => 'Dossier']);

        $sources = new Sources($this->config, $this->pdo);
        $sources->enregistrer(['nom' => $this->prefixe . ' Lecture seule', 'chemin' => $dir, 'lecture_seule' => true], $sourceId);

        $this->expectRefusEcriture(fn () => (new DepotFichiers($this->config, null, $sourceId))
            ->deposer($this->piece('Autre.pdf', '%PDF-autre'), ['titre' => 'Autre']), 'dépôt');
        $mutations = new Mutations($this->config, null, true, $sourceId);
        $this->expectRefusEcriture(fn () => $mutations->renommer($docId, 'Nouveau titre', 'test'), 'renommage');
        $this->expectRefusEcriture(fn () => $mutations->supprimer([$docId], 'test'), 'suppression');
        $this->expectRefusEcriture(fn () => $mutations->deplacer([$docId], 'Dossier'), 'déplacement');

        $menu = (new MenuContextuel($this->config, null, true, ['*'], 'test'))
            ->construire(['type' => 'document', 'id' => $docId]);
        self::assertTrue($menu['source_lecture_seule']);
        $entrees = [];
        foreach ($menu['entrees'] as $entree) {
            $entrees[$entree['code']] = $entree;
        }
        foreach (['renommer', 'deplacer', 'corbeille', 'nouvelle_version'] as $code) {
            self::assertFalse($entrees[$code]['actif'], "l’entrée $code est désactivée");
            self::assertStringContainsString('lecture seule', $entrees[$code]['raison'], "la raison de $code est nommée");
        }
        $fiche = $depot->fiche($docId);
        self::assertIsArray($fiche);
        self::assertSame($docId, (int) $fiche['id'], 'aucune écriture n’a retiré l’index');
        self::assertSame('Piece', (string) $fiche['titre']);

        // Le dépôt UI refuse aussi, avec la même raison nommée (aucun envoi silencieux).
        $contexte = (new \Ged\Ui\Depot($this->config))->contexte(null, ['*'], 'Dossier', 0, $sourceId);
        self::assertFalse($contexte['autorise']);
        self::assertStringContainsString('lecture seule', $contexte['cause']);
    }

    public function testUneSourceIndisponibleEstSignaleeSansEffacerSonIndex(): void
    {
        $absent = $this->bac . '/montage-absent';
        $sourceId = $this->source('Hors ligne', ['chemin' => $absent]);
        $chemin = $this->prefixe . '/Hors-ligne/Indexe.pdf';
        $this->document($sourceId, $chemin);

        $sources = new Sources($this->config, $this->pdo);
        $source = $sources->parId($sourceId);
        self::assertIsArray($source);
        self::assertFalse($source['disponible']);
        self::assertSame('indisponible', $source['statut']);

        $arbre = (new Arbre($this->config, null, true))->complet();
        $sourcesArbre = [];
        foreach ($arbre['sources'] ?? [] as $ligneSource) {
            $sourcesArbre[(int) $ligneSource['id']] = $ligneSource;
        }
        self::assertArrayHasKey($sourceId, $sourcesArbre);
        self::assertFalse($sourcesArbre[$sourceId]['disponible']);
        self::assertArrayHasKey(1, $sourcesArbre, 'la source par défaut reste disponible');

        $menu = (new MenuContextuel($this->config, null, true, ['*'], 'test'))
            ->construire(['type' => 'document', 'id' => (int) $this->pdo->query(
                'SELECT id FROM documents WHERE source_id = ' . $sourceId . ' LIMIT 1'
            )->fetchColumn()]);
        self::assertTrue($menu['source_indisponible']);
        foreach ($menu['entrees'] as $entree) {
            if ($entree['code'] === 'copier_vers') {
                self::assertFalse($entree['actif']);
                self::assertStringContainsString('indisponible', $entree['raison']);
            }
        }

        // L'index n'est jamais effacé : la source disparue reste reconstituable au retour du montage.
        $requete = $this->pdo->prepare('SELECT COUNT(*) FROM documents WHERE source_id = ? AND chemin_relatif = ?');
        $requete->execute([$sourceId, $chemin]);
        self::assertSame(1, (int) $requete->fetchColumn());
        $this->expectRefusEcriture(fn () => (new DepotFichiers($this->config, null, $sourceId))
            ->deposer($this->piece('Nouveau.pdf', '%PDF'), ['titre' => 'Nouveau']), 'dépôt', 503, 'indisponible');
        $contexte = (new \Ged\Ui\Depot($this->config))->contexte(null, ['*'], 'Hors-ligne', 0, $sourceId);
        self::assertFalse($contexte['autorise']);
        self::assertStringContainsString('indisponible', $contexte['cause']);
    }

    private function source(string $nom, array $options = []): int
    {
        $dir = $options['chemin'] ?? null;
        if ($dir === null) {
            $dir = $this->bac . '/' . preg_replace('/[^a-z0-9]+/i', '-', $nom) . '-' . bin2hex(random_bytes(3));
            mkdir($dir, 0775, true);
        }

        return (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => $this->prefixe . ' ' . $nom,
            'chemin' => $dir,
            'lecture_seule' => $options['lecture_seule'] ?? false,
            'groupes' => $options['groupes'] ?? [],
        ]);
    }

    private function groupe(string $nom): int
    {
        return (new DroitsDossiers($this->pdo))->creerGroupe($nom, 'utilisateur');
    }

    private function compte(string $identifiant, int $groupe): int
    {
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('secret', PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $this->pdo->lastInsertId();
        (new DroitsDossiers($this->pdo))->ajouterCompteAuGroupe($compte, $groupe);

        return $compte;
    }

    private function document(int $sourceId, string $chemin): int
    {
        $this->pdo->prepare('INSERT INTO documents (source_id, chemin_relatif, nom, titre, empreinte, taille, mime, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                $sourceId, $chemin, basename($chemin), basename($chemin), hash('sha256', $chemin),
                strlen($chemin), 'application/pdf', '{}',
            ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function piece(string $nom, string $contenu): string
    {
        $fichier = $this->bac . '/' . bin2hex(random_bytes(4)) . '-' . $nom;
        file_put_contents($fichier, $contenu);

        return $fichier;
    }

    /** @param callable(): mixed $action */
    private function expectRefusEcriture(callable $action, string $etape, int $statut = 403, string $motif = 'lecture seule'): void
    {
        try {
            $action();
            self::fail("la source en lecture seule ou hors ligne devait refuser : $etape");
        } catch (ErreurSource $e) {
            self::assertSame($statut, $e->statut);
            self::assertStringContainsString($motif, $e->cause);
        }
    }

    private static function supprimerDossier(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $fichier) {
            $fichier->isDir() ? rmdir($fichier->getPathname()) : unlink($fichier->getPathname());
        }
        rmdir($chemin);
    }
}
