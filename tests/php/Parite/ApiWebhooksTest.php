<?php

declare(strict_types=1);

namespace Ged\Tests\Parite;

use Ged\Kernel;
use Ged\Jonctions\Jetons;
use Ged\Tests\Jonctions\SupportJonctions;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * API des ABONNEMENTS WEBHOOK (parité SharePoint « webhooks de liste »), lot ged-sharepoint-webhooks.
 *
 * Rejeu de la surface REST réelle (`/api/v1/abonnements`) sur la base `gedv2_test` et un fonds
 * éphémère : la création rend 201 + `Location` et le secret HMAC UNE SEULE FOIS ; aucune lecture ne
 * le rend ; la révocation est un DELETE daté (204) qui laisse la trace ; les refus sont nommés
 * (401 jeton absent, 403 portée ou rôle, 422 URL interdite) et un compte ne voit que ses abonnements.
 */
final class ApiWebhooksTest extends TestCase
{
    use SupportJonctions;

    private App $app;

    protected function setUp(): void
    {
        $this->setUpJonctions();
        $this->app = Kernel::creer(dirname(__DIR__, 3));
    }

    public function testLeCycleCompletDUnAbonnementEstSousJeton(): void
    {
        [$admin, $adminJeton] = $this->compte('admin', Jetons::PORTEE_ECRITURE);

        // 1. Création : 201, Location, secret rendu une seule fois, événements validés.
        [$statut, $entetes, $corps] = $this->reponse('POST', '/api/v1/abonnements', $adminJeton, [
            'url' => 'https://exemple.test/livraison',
            'evenements' => ['document_depose', 'document_supprime'],
            'libelle' => 'Récepteur de test',
        ]);
        self::assertSame(201, $statut);
        $id = (int) ($corps['id'] ?? 0);
        self::assertGreaterThan(0, $id);
        self::assertSame('/api/v1/abonnements/' . $id, $entetes['Location'] ?? null);
        self::assertTrue($corps['actif'] ?? false);
        self::assertSame(['document_depose', 'document_supprime'], $corps['evenements'] ?? null);
        self::assertNotSame('', (string) ($corps['secret'] ?? ''), 'le secret est rendu à la création');

        // 2. Lecture : le secret n'est JAMAIS rendu, ni en liste ni en détail.
        [$statut, , $liste] = $this->reponse('GET', '/api/v1/abonnements', $adminJeton);
        self::assertSame(200, $statut);
        self::assertCount(1, $liste['abonnements']);
        self::assertArrayNotHasKey('secret', $liste['abonnements'][0]);

        [$statut, , $detail] = $this->reponse('GET', '/api/v1/abonnements/' . $id, $adminJeton);
        self::assertSame(200, $statut);
        self::assertArrayNotHasKey('secret', $detail);
        self::assertSame('Récepteur de test', $detail['libelle'] ?? null);

        // 3. Remplacement (PUT) puis modification partielle (PATCH) : même contrôleur.
        [$statut, , $remplace] = $this->reponse('PUT', '/api/v1/abonnements/' . $id, $adminJeton, [
            'url' => 'https://exemple.test/v2',
            'evenements' => ['document_mis_a_jour'],
            'libelle' => 'Récepteur renommé',
        ]);
        self::assertSame(200, $statut);
        self::assertSame('https://exemple.test/v2', $remplace['url'] ?? null);
        self::assertSame(['document_mis_a_jour'], $remplace['evenements'] ?? null);
        self::assertArrayNotHasKey('secret', $remplace, 'remplacer ne re-rend pas le secret');
        self::assertSame($admin, (int) ($remplace['compte'] ?? 0));

        [$statut, , $modifie] = $this->reponse('PATCH', '/api/v1/abonnements/' . $id, $adminJeton, [
            'url' => 'https://exemple.test/v3',
            'evenements' => ['document_depose'],
        ]);
        self::assertSame(200, $statut);
        self::assertSame('https://exemple.test/v3', $modifie['url'] ?? null);

        // 4. Révocation datée : 204, puis 404 à la lecture, et absente de la liste par défaut.
        self::assertSame(204, $this->reponse('DELETE', '/api/v1/abonnements/' . $id, $adminJeton)[0]);
        self::assertSame(404, $this->reponse('GET', '/api/v1/abonnements/' . $id, $adminJeton)[0]);
        [, , $liste] = $this->reponse('GET', '/api/v1/abonnements', $adminJeton);
        self::assertSame([], $liste['abonnements'], 'un abonnement révoqué ne s\'annonce plus');

        // La trace reste lisible quand on la demande explicitement.
        [, , $avecRevoques] = $this->reponse('GET', '/api/v1/abonnements?inclure_revoques=1', $adminJeton);
        self::assertCount(1, $avecRevoques['abonnements']);
        self::assertFalse($avecRevoques['abonnements'][0]['actif'] ?? true);
        self::assertNotSame('', (string) ($avecRevoques['abonnements'][0]['revoque_le'] ?? ''));

        // Une seconde révocation est un 404 (déjà révoqué), jamais un 204 trompeur.
        self::assertSame(404, $this->reponse('DELETE', '/api/v1/abonnements/' . $id, $adminJeton)[0]);
    }

    public function testLesRefusSontNommesEtLaPorteeEstVerifiee(): void
    {
        [$admin, $adminJeton] = $this->compte('admin', Jetons::PORTEE_ECRITURE);
        [, $lectureJeton] = $this->compte('utilisateur', Jetons::PORTEE_LECTURE);
        [, $utilisateurEcriture] = $this->compte('utilisateur', Jetons::PORTEE_ECRITURE);

        // 401 : aucun jeton.
        [$statut, , $corps] = $this->reponse('GET', '/api/v1/abonnements');
        self::assertSame(401, $statut);
        self::assertStringContainsString('jeton absent', (string) ($corps['erreur']['cause'] ?? ''));

        // 401 : jeton inconnu.
        self::assertSame(401, $this->reponse('GET', '/api/v1/abonnements', str_repeat('a', 64))[0]);

        // 403 : un jeton de LECTURE ne crée pas d'abonnement.
        [$statut, , $corps] = $this->reponse('POST', '/api/v1/abonnements', $lectureJeton, [
            'url' => 'https://exemple.test/livraison', 'evenements' => ['document_depose'],
        ]);
        self::assertSame(403, $statut);
        self::assertStringContainsString('portée insuffisante', (string) ($corps['erreur']['cause'] ?? ''));

        // 403 : un utilisateur (hors administrateur) ne peut pas créer une URL de livraison.
        [$statut, , $corps] = $this->reponse('POST', '/api/v1/abonnements', $utilisateurEcriture, [
            'url' => 'https://exemple.test/livraison', 'evenements' => ['document_depose'],
        ]);
        self::assertSame(403, $statut);
        self::assertStringContainsString('administrateur', (string) ($corps['erreur']['cause'] ?? ''));

        // 422 : anti-SSRF — hôte local, schéma interdit, identifiants dans l'URL.
        foreach (['http://localhost/livraison', 'https://127.0.0.1/livraison',
            'ftp://exemple.test/livraison', 'https://user:pass@exemple.test/livraison'] as $url) {
            [$statut, , $corps] = $this->reponse('POST', '/api/v1/abonnements', $adminJeton, [
                'url' => $url, 'evenements' => ['document_depose'],
            ]);
            self::assertSame(422, $statut, "URL attendue refusée : $url");
            self::assertNotSame('', (string) ($corps['erreur']['cause'] ?? ''));
        }

        // 422 : événement hors nomenclature.
        [$statut] = $this->reponse('POST', '/api/v1/abonnements', $adminJeton, [
            'url' => 'https://exemple.test/livraison', 'evenements' => ['evenement_inconnu'],
        ]);
        self::assertSame(422, $statut);

        // 404 : modifier ou révoquer un identifiant inexistant se nomme (jamais un 500).
        self::assertSame(404, $this->reponse('PUT', '/api/v1/abonnements/999999', $adminJeton, [
            'url' => 'https://exemple.test/livraison', 'evenements' => ['document_depose'],
        ])[0]);
        self::assertSame(404, $this->reponse('DELETE', '/api/v1/abonnements/999999', $adminJeton)[0]);
    }

    public function testUnCompteNeVoitQueSesAbonnementsEtLAdministrateurVoitTout(): void
    {
        [$admin, $adminJeton] = $this->compte('admin', Jetons::PORTEE_ECRITURE);
        [$autre, $autreJeton] = $this->compte('admin', Jetons::PORTEE_ECRITURE);

        [, , $cree] = $this->reponse('POST', '/api/v1/abonnements', $adminJeton, [
            'url' => 'https://exemple.test/un', 'evenements' => ['document_depose'], 'libelle' => 'du premier',
        ]);
        $id = (int) ($cree['id'] ?? 0);

        // Un administrateur voit tout (la liste est globale pour ce rôle).
        [, , $listeAdmin] = $this->reponse('GET', '/api/v1/abonnements', $adminJeton);
        self::assertCount(1, $listeAdmin['abonnements']);
        self::assertSame($admin, (int) ($listeAdmin['abonnements'][0]['compte'] ?? 0));

        // Un AUTRE administrateur voit aussi la ligne (pas de fuite du secret pour autant).
        [, , $listeAutre] = $this->reponse('GET', '/api/v1/abonnements', $autreJeton);
        self::assertCount(1, $listeAutre['abonnements']);
        self::assertArrayNotHasKey('secret', $listeAutre['abonnements'][0]);

        // Un utilisateur simple, lui, ne voit rien d'autre que ce qu'il possède.
        [, $utilisateurJeton] = $this->compte('utilisateur', Jetons::PORTEE_LECTURE);
        [, , $listeUtilisateur] = $this->reponse('GET', '/api/v1/abonnements', $utilisateurJeton);
        self::assertSame([], $listeUtilisateur['abonnements'], 'isolation par compte');
        self::assertSame(404, $this->reponse('GET', '/api/v1/abonnements/' . $id, $utilisateurJeton)[0]);
    }

    /**
     * Un compte réel du rôle demandé et un jeton lié de la portée demandée.
     *
     * @return array{0:int, 1:string}
     */
    private function compte(string $role, string $portee): array
    {
        $identifiant = 'cmm-' . $this->sel . '-' . $role . '-' . bin2hex(random_bytes(3)) . '@exemple.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('secret-' . $this->sel, PASSWORD_DEFAULT), $role]);
        $compte = (int) $this->pdo->lastInsertId();

        return [$compte, (new Jetons($this->pdo))->creerPourCompte('webhooks-test', $portee, $compte, $identifiant)];
    }

    /**
     * Joue une requête REST réelle et rend [statut, en-têtes, corps décodé].
     *
     * @param array<string, mixed>|null $corps
     * @return array{0:int, 1:array<string, string>, 2:array<string, mixed>}
     */
    private function reponse(string $methode, string $chemin, ?string $jeton = null, ?array $corps = null): array
    {
        $requete = (new ServerRequestFactory())->createServerRequest($methode, $chemin);
        if ($jeton !== null) {
            $requete = $requete->withHeader('Authorization', 'Bearer ' . $jeton);
        }
        if ($corps !== null) {
            $requete = $requete->withParsedBody($corps);
        }
        $reponse = $this->app->handle($requete);

        return [$reponse->getStatusCode(), $this->entetes($reponse), $this->decoder($reponse)];
    }

    /** @return array<string, string> */
    private function entetes(ResponseInterface $reponse): array
    {
        $entetes = [];
        foreach ($reponse->getHeaders() as $nom => $valeurs) {
            $entetes[$nom] = implode(', ', $valeurs);
        }

        return $entetes;
    }

    /** @return array<string, mixed> */
    private function decoder(ResponseInterface $reponse): array
    {
        $brut = (string) $reponse->getBody();
        if (trim($brut) === '') {
            return [];
        }
        $decode = json_decode($brut, true);

        return is_array($decode) ? $decode : [];
    }
}
