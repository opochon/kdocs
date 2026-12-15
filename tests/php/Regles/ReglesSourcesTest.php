<?php

declare(strict_types=1);

namespace Ged\Tests\Regles;

use Ged\Kernel;
use Ged\Securite\Droits;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RbacSchema;
use Ged\Securite\RegistreSessions;
use Ged\Securite\Schema;
use Ged\Socle\BaseYii;
use Ged\Socle\DepotFichiers;
use Ged\Sources\Schema as SchemaSources;
use Ged\Sources\Sources;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * RC — « une source non autorisée est invisible et inaccessible ».
 *
 * Deux comptes, deux groupes, deux sources montées et deux pièces réelles : chaque compte ne voit
 * QUE sa source dans la liste, l'arbre et la recherche ; une URL directe vers la source ou la pièce
 * de l'autre rend 403 et laisse une entrée `refus_acces_source` dans le journal d'audit.
 */
final class ReglesSourcesTest extends TestCase
{
    use SupportCorpus;

    private RequestHandlerInterface $app;
    private string|false $securiteAvant;
    private string $prefixe;
    private int $sourceA;
    private int $sourceB;
    private int $docA;
    private int $docB;
    private string $sessionA;
    private string $sessionB;
    private string $nomSourceA;
    private string $nomSourceB;

    protected function setUp(): void
    {
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        $this->setUpCorpus();
        putenv('SECURITE_DOSSIER=' . $this->racine);
        Schema::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        SchemaSources::installer($this->pdo);
        (new Sources($this->config, $this->pdo))->assurerDefaut();

        $this->prefixe = 'SourcesRC-' . bin2hex(random_bytes(5));
        $acl = new DroitsDossiers($this->pdo);
        $droits = new Droits($this->config, $this->pdo);
        $groupeA = $acl->creerGroupe($this->prefixe . '-alpha', 'utilisateur');
        $groupeB = $acl->creerGroupe($this->prefixe . '-beta', 'utilisateur');
        $compteA = $this->compte($this->prefixe . '-alpha@exemple.test', $groupeA, $droits);
        $compteB = $this->compte($this->prefixe . '-beta@exemple.test', $groupeB, $droits);

        $this->nomSourceA = $this->prefixe . '-SourceA';
        $this->nomSourceB = $this->prefixe . '-SourceB';
        $this->sourceA = $this->source($this->nomSourceA, [$this->prefixe . '-alpha']);
        $this->sourceB = $this->source($this->nomSourceB, [$this->prefixe . '-beta']);

        $this->docA = (new DepotFichiers($this->config, null, $this->sourceA))->deposer(
            $this->pieceADeposer('PieceA.pdf', '%PDF-piece-source-A'),
            ['titre' => 'TitreSourceA', 'dossier' => $this->prefixe . '/A', 'statut' => 'valide'],
        );
        $this->docB = (new DepotFichiers($this->config, null, $this->sourceB))->deposer(
            $this->pieceADeposer('PieceB.pdf', '%PDF-piece-source-B'),
            ['titre' => 'TitreSourceB', 'dossier' => $this->prefixe . '/B', 'statut' => 'valide'],
        );

        // Les DEUX groupes ont droit de lire les DEUX dossiers : seule la source sépare les comptes.
        foreach ([
            $this->prefixe . '/A/PieceA.pdf' => [$groupeA, $groupeB],
            $this->prefixe . '/B/PieceB.pdf' => [$groupeA, $groupeB],
        ] as $chemin => $groupes) {
            $dossier = $acl->assurerDossierPourChemin($chemin);
            self::assertNotNull($dossier);
            foreach ($groupes as $groupe) {
                $acl->poserRegle($dossier, $groupe, 'lire', true);
            }
        }

        $sessions = new RegistreSessions($this->racine . '/sessions');
        $this->sessionA = $sessions->ouvrir($this->prefixe . '-alpha@exemple.test',
            $droits->permissionsPourCompte($compteA), compte: $compteA)['id'];
        $this->sessionB = $sessions->ouvrir($this->prefixe . '-beta@exemple.test',
            $droits->permissionsPourCompte($compteB), compte: $compteB)['id'];
        $this->app = Kernel::creer(dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        $prefixe = $this->prefixe . '%';
        try {
            $this->pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE ?')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM document_versions WHERE document_id IN (SELECT id FROM documents WHERE chemin_relatif LIKE ?)')
                ->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM sources_dossiers WHERE nom LIKE ?')->execute([$this->prefixe . '%']);
            $this->pdo->prepare('DELETE FROM securite_dossiers_droits WHERE dossier_id IN (SELECT id FROM securite_dossiers WHERE chemin_relatif LIKE ?)')
                ->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM securite_dossiers WHERE chemin_relatif LIKE ?')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id IN (SELECT id FROM comptes WHERE identifiant LIKE ?)')
                ->execute([$this->prefixe . '%']);
            $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute([$this->prefixe . '%']);
            $this->pdo->prepare('DELETE FROM comptes WHERE identifiant LIKE ?')->execute([$this->prefixe . '%']);
        } catch (\Throwable) {
            // Le nettoyage ne masque jamais l'échec du test.
        }
        putenv($this->securiteAvant === false ? 'SECURITE_DOSSIER' : 'SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->tearDownCorpus();
    }

    public function testRC_UneSourceNonAutoriseeEstInvisibleEtInaccessible(): void
    {
        $listeA = $this->obtenir('/explorateur/liste?taille=50', $this->sessionA, 200);
        self::assertStringContainsString('TitreSourceA', $listeA);
        self::assertStringNotContainsString('TitreSourceB', $listeA,
            'la liste du compte alpha ne montre jamais la source beta');

        $arbreA = $this->obtenir('/explorateur/arbre-complet', $this->sessionA, 200);
        self::assertStringContainsString($this->nomSourceA, $arbreA);
        self::assertStringNotContainsString($this->nomSourceB, $arbreA,
            'l’arbre du compte alpha n’expose pas la racine de la source beta');

        $rechercheA = $this->obtenir('/explorateur/liste?q=TitreSourceB&taille=50', $this->sessionA, 200);
        self::assertStringNotContainsString('TitreSourceB', $rechercheA,
            'la recherche du compte alpha ne trouve pas la source beta');

        $fichierA = $this->obtenir('/documents/' . $this->docA . '/fichier', $this->sessionA, 200);
        self::assertStringContainsString('%PDF-piece-source-A', $fichierA);
        $refusFichier = $this->obtenir('/documents/' . $this->docB . '/fichier', $this->sessionA, 403);
        self::assertStringContainsString('source non autorisée', $refusFichier);
        $refusFiche = $this->obtenir('/documents/' . $this->docB, $this->sessionA, 403);
        self::assertStringContainsString('source non autorisée', $refusFiche);
        $refusSource = $this->obtenir('/explorateur/liste?source=' . $this->sourceB, $this->sessionA, 403);
        self::assertStringContainsString('source non autorisée', $refusSource);

        // Le compte beta voit l'inverse, et se voit refuser la source alpha par URL directe.
        $listeB = $this->obtenir('/explorateur/liste?taille=50', $this->sessionB, 200);
        self::assertStringContainsString('TitreSourceB', $listeB);
        self::assertStringNotContainsString('TitreSourceA', $listeB);
        $arbreB = $this->obtenir('/explorateur/arbre-complet', $this->sessionB, 200);
        self::assertStringContainsString($this->nomSourceB, $arbreB);
        self::assertStringNotContainsString($this->nomSourceA, $arbreB);
        $refusB = $this->obtenir('/documents/' . $this->docA . '/fichier', $this->sessionB, 403);
        self::assertStringContainsString('source non autorisée', $refusB);

        $journal = (string) file_get_contents($this->racine . '/audit.ndjson');
        self::assertStringContainsString('"action":"refus_acces_source"', $journal);
        self::assertStringContainsString('"source_id":' . $this->sourceB, $journal);
        self::assertStringContainsString('"source_id":' . $this->sourceA, $journal);
    }

    private function compte(string $identifiant, int $groupe, Droits $droits): int
    {
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('secret', PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $this->pdo->lastInsertId();
        $droits->affecterRole('utilisateur', $compte);
        (new DroitsDossiers($this->pdo))->ajouterCompteAuGroupe($compte, $groupe);

        return $compte;
    }

    /** @param list<string> $groupes */
    private function source(string $nom, array $groupes): int
    {
        $dir = $this->racine . '/' . $nom;
        mkdir($dir, 0775, true);

        return (new Sources($this->config, $this->pdo))->enregistrer([
            'nom' => $nom,
            'chemin' => $dir,
            'lecture_seule' => false,
            'groupes' => $groupes,
        ]);
    }

    private function obtenir(string $url, string $session, int $statut): string
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $url)
            ->withHeader('X-GED-Teste-Garde', '1')
            ->withCookieParams(['gedv2_session' => $session]);
        $reponse = $this->app->handle($requete);
        $corps = (string) $reponse->getBody();
        self::assertSame($statut, $reponse->getStatusCode(), $url . ' : ' . strip_tags($corps));

        return $corps;
    }
}
