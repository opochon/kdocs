<?php

declare(strict_types=1);

namespace Ged\Tests\Permissions;

use Ged\Explorateur\Portee;
use Ged\Jonctions\Catalogue;
use Ged\Recherche\Requete;
use Ged\Recherche\Service as Recherche;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\GardeCentrale;
use Ged\Securite\JournalAudit;
use Ged\Securite\RegistreSessions;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Une SEULE règle de droits, prouvée sur CINQ surfaces : explorateur, recherche, aperçu, API et
 * téléchargement.
 *
 * La référence est `DroitsDossiers::autorise($compte, dossier, 'lire')` ; l'explorateur en pose le
 * fragment SQL (`predicatLecture`). Le jeu de droits contient le cas qui avait divergé : un
 * SOUS-DOSSIER dont la règle la plus proche n'est PAS « lire » (ici un refus de DEPOSER). Cette règle
 * ne doit pas masquer le document, puisque la lecture reste accordée par le parent. La recherche
 * appliquait avant ce lot un fragment recopié qui, lui, la faisait disparaître.
 *
 * Le test compare les cinq réponses document par document, et vérifie le cas nommé explicitement :
 * si une surface se met à diverger, elle est citée.
 */
final class RegleDroitsUniqueTest extends TestCase
{
    use SupportPermissions;

    /** @var array<string, int> chemin => identifiant du document */
    private array $documents = [];
    private int $compte;
    private int $groupe;

    protected function setUp(): void
    {
        $this->setUpPermissions();
        $suffixe = substr(hash('sha256', (string) mt_rand()), 0, 8);
        $this->groupe = $this->creerGroupe('Groupe ' . $suffixe, 'utilisateur');
        $this->compte = $this->creerCompte('lecteur-' . $suffixe . '@gedv2.test', 'utilisateur');
        $this->ajouterAuGroupe($this->compte, $this->groupe);

        $racine = 'acl-' . $suffixe;
        $droits = new DroitsDossiers($this->pdo);

        // Racine : lecture accordée par « modifier » (un niveau supérieur inclut la lecture).
        $droits->poserDossier(7301, null, $racine);
        $droits->poserRegle(7301, $this->groupe, 'modifier', true);

        // Sous-dossier dont la règle la plus proche n'est PAS « lire » : un refus de déposer ne doit
        // pas retirer la lecture héritée du parent.
        $droits->poserDossier(7302, 7301, $racine . '/FermeNonLire');
        $droits->poserRegle(7302, $this->groupe, 'deposer', false);

        // Refus explicite de LIRE : il gagne sur le parent.
        $droits->poserDossier(7303, 7301, $racine . '/RefusLire');
        $droits->poserRegle(7303, $this->groupe, 'lire', false);

        // Règle plus précise qui accorde la lecture.
        $droits->poserDossier(7304, 7301, $racine . '/Autorise');
        $droits->poserRegle(7304, $this->groupe, 'lire', true);

        $cas = [
            'visible-racine' => $racine . '/document-racine.txt',
            'visible-sous-dossier-non-lire' => $racine . '/FermeNonLire/document-nonlire.txt',
            'refuse-lire' => $racine . '/RefusLire/document-refus.txt',
            'visible-regle-precise' => $racine . '/Autorise/document-autorise.txt',
            'hors-acl' => 'hors-acl-' . $suffixe . '/document-hors.txt',
        ];
        foreach ($cas as $nom => $chemin) {
            $this->documents[$nom] = $this->semerDocument($chemin, $nom);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownPermissions();
    }

    public function testLesCinqSurfacesPrennentLaMemeDecisionQueLaReference(): void
    {
        $attendu = $this->reference();
        self::assertTrue($attendu['visible-sous-dossier-non-lire'],
            'un sous-dossier dont la règle la plus proche refuse seulement le DÉPÔT laisse la lecture héritée');
        self::assertFalse($attendu['refuse-lire'], 'un refus explicite de lire gagne');
        self::assertFalse($attendu['hors-acl'], 'sans dossier ACL, le refus est par défaut');

        $surfaces = [
            'explorateur' => $this->explorateur(),
            'recherche' => $this->recherche(),
            'apercu' => $this->garde('/documents/%d/apercu/fichier'),
            'telechargement' => $this->garde('/documents/%d/fichier'),
            'api' => $this->api(),
        ];

        foreach ($surfaces as $surface => $decision) {
            self::assertSame($attendu, $decision,
                "la surface « $surface » doit prendre exactement la décision de DroitsDossiers::autorise()");
        }
    }

    /** @return array<string, bool> */
    private function reference(): array
    {
        $droits = new DroitsDossiers($this->pdo);
        $decision = [];
        foreach ($this->documents as $nom => $id) {
            $dossier = $droits->dossierPourDocument($id);
            $decision[$nom] = $dossier !== null && $droits->autorise($this->compte, $dossier, 'lire');
        }

        return $decision;
    }

    /** @return array<string, bool> */
    private function explorateur(): array
    {
        $portee = new Portee($this->pdo, $this->compte, false, null);
        $decision = [];
        foreach ($this->documents as $nom => $id) {
            $decision[$nom] = $portee->documentLisible($id);
        }

        return $decision;
    }

    /** @return array<string, bool> */
    private function recherche(): array
    {
        $service = new Recherche($this->pdo, $this->compte, false, null);
        $resultat = $service->rechercher(new Requete(texte: 'perimetre', limite: 100));
        self::assertNull($resultat->erreur, 'la recherche ne doit pas rendre une erreur SQL');
        $trouves = array_fill_keys(array_map(static fn ($t): int => $t->id, $resultat->trouvailles), true);

        $decision = [];
        foreach ($this->documents as $nom => $id) {
            $decision[$nom] = isset($trouves[$id]);
        }

        return $decision;
    }

    /** @return array<string, bool> */
    private function api(): array
    {
        $catalogue = new Catalogue($this->config, $this->compte, false);
        $page = $catalogue->lister(['taille' => 100]);
        $trouves = array_fill_keys(array_map(static fn (array $d): int => (int) $d['id'], $page['documents']), true);

        $decision = [];
        foreach ($this->documents as $nom => $id) {
            $decision[$nom] = isset($trouves[$id]);
        }

        return $decision;
    }

    /**
     * La garde centrale est le point unique des aperçus ET des téléchargements : le gestionnaire ne
     * rend 200 que si la décision de dossier a laissé passer la requête.
     *
     * @return array<string, bool>
     */
    private function garde(string $motif): array
    {
        $repertoire = sys_get_temp_dir() . '/gedv2-regle-' . bin2hex(random_bytes(4));
        $sessions = new RegistreSessions($repertoire . '/sessions');
        $session = $sessions->ouvrir('lecteur@gedv2.test', (new DroitsDossiers($this->pdo))->permissionsPourCompte($this->compte), null, $this->compte);
        $garde = new GardeCentrale($sessions, new JournalAudit($repertoire . '/audit.ndjson'),
            new Vue(dirname(__DIR__, 3) . '/templates'), new DroitsDossiers($this->pdo));
        $gestionnaire = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };

        $decision = [];
        foreach ($this->documents as $nom => $id) {
            $requete = (new ServerRequestFactory())->createServerRequest('GET', sprintf($motif, $id))
                ->withCookieParams(['gedv2_session' => $session['id']])
                ->withHeader('X-GED-Teste-Garde', '1');
            $decision[$nom] = $garde->process($requete, $gestionnaire)->getStatusCode() === 200;
        }

        return $decision;
    }

    /** Un document vivant, indexé pour la recherche et présent dans l'API. */
    private function semerDocument(string $chemin, string $nom): int
    {
        $texte = 'perimetre document fictif ' . $nom;
        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, empreinte, taille, mime, meta, date_document, statut)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$chemin, basename($chemin), 'Document ' . $nom, hash('sha256', $texte), strlen($texte),
                'text/plain', '{}', '2026-12-01', 'valide']);
        $id = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare('INSERT INTO recherche_textes (cle, chemin, document_id, titre, type, emetteur, date_document, montant, contenu, signature)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $chemin), $chemin, $id, 'Document ' . $nom, 'Facture', 'Emetteur fictif',
                '2026-12-01', 100.0, $texte, hash('sha256', $texte)]);

        return $id;
    }
}
