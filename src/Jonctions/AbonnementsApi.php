<?php

declare(strict_types=1);

namespace Ged\Jonctions;

use Ged\Abonnements\Abonnements;
use Ged\Config;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * API des ABONNEMENTS WEBHOOK (parité SharePoint « webhooks de liste »), sous la même porte jeton que
 * le reste de `/api/v1`. Le secret n'est rendu QU'UNE fois, à la création ; les lectures ne le
 * contiennent jamais. La révocation est un DELETE daté (aucune suppression).
 *
 *   POST   /api/v1/abonnements            créer        (administrateur ; URL validée anti-SSRF)
 *   GET    /api/v1/abonnements            lister
 *   GET    /api/v1/abonnements/{id}       lire
 *   PUT    /api/v1/abonnements/{id}       remplacer
 *   PATCH  /api/v1/abonnements/{id}       modifier
 *   DELETE /api/v1/abonnements/{id}       révoquer (204)
 */
final class AbonnementsApi
{
    public function __construct(
        private readonly Config $config,
        private readonly ApiJeton $apiJeton,
    ) {
    }

    public function lister(Requete $requete, Reponse $reponse): Reponse
    {
        $etape = 'GET /api/v1/abonnements';
        try {
            $session = $this->apiJeton->authentifier($requete, $etape, false);
            $inclure = (string) ($requete->getQueryParams()['inclure_revoques'] ?? '') === '1';

            return $this->json($reponse, 200, [
                'abonnements' => (new Abonnements($this->config))
                    ->lister($session['compte'], $session['administrateur'], $inclure),
            ]);
        } catch (ErreurApi $e) {
            return $this->erreur($reponse, $e);
        } catch (Throwable $e) {
            return $this->echec($reponse, $etape, $e);
        }
    }

    /** @param array<string, string> $args */
    public function lire(Requete $requete, Reponse $reponse, array $args): Reponse
    {
        $id = (int) ($args['id'] ?? 0);
        $etape = 'GET /api/v1/abonnements/' . $id;
        try {
            $session = $this->apiJeton->authentifier($requete, $etape, false);
            $abonnement = (new Abonnements($this->config))->lire($id, $session['compte'], $session['administrateur']);
            if ($abonnement === null) {
                throw new ErreurApi(404, 'abonnement introuvable', $etape);
            }

            return $this->json($reponse, 200, $abonnement);
        } catch (ErreurApi $e) {
            return $this->erreur($reponse, $e);
        } catch (Throwable $e) {
            return $this->echec($reponse, $etape, $e);
        }
    }

    public function creer(Requete $requete, Reponse $reponse): Reponse
    {
        $etape = 'POST /api/v1/abonnements';
        try {
            $session = $this->apiJeton->authentifier($requete, $etape, true);
            $this->exigerAdministrateur($session, $etape);
            $corps = $this->corps($requete);
            $abonnement = (new Abonnements($this->config))->creer(
                $session['compte'],
                (string) ($corps['url'] ?? ''),
                $this->evenements($corps),
                (string) ($corps['libelle'] ?? ''),
            );

            return $this->json($reponse, 201, $abonnement)
                ->withHeader('Location', '/api/v1/abonnements/' . $abonnement['id']);
        } catch (ErreurApi $e) {
            return $this->erreur($reponse, $e);
        } catch (\RuntimeException $e) {
            return $this->erreur($reponse, new ErreurApi(422, $e->getMessage(), $etape));
        } catch (Throwable $e) {
            return $this->echec($reponse, $etape, $e);
        }
    }

    /** @param array<string, string> $args */
    public function remplacer(Requete $requete, Reponse $reponse, array $args): Reponse
    {
        $id = (int) ($args['id'] ?? 0);
        $etape = 'PUT /api/v1/abonnements/' . $id;
        try {
            $session = $this->apiJeton->authentifier($requete, $etape, true);
            $this->exigerAdministrateur($session, $etape);
            $corps = $this->corps($requete);
            $abonnement = (new Abonnements($this->config))->remplacer(
                $id,
                $session['compte'],
                (string) ($corps['url'] ?? ''),
                $this->evenements($corps),
                (string) ($corps['libelle'] ?? ''),
                $session['administrateur'],
            );
            if ($abonnement === null) {
                throw new ErreurApi(404, 'abonnement introuvable ou révoqué', $etape);
            }

            return $this->json($reponse, 200, $abonnement);
        } catch (ErreurApi $e) {
            return $this->erreur($reponse, $e);
        } catch (\RuntimeException $e) {
            return $this->erreur($reponse, new ErreurApi(422, $e->getMessage(), $etape));
        } catch (Throwable $e) {
            return $this->echec($reponse, $etape, $e);
        }
    }

    /** @param array<string, string> $args */
    public function revoquer(Requete $requete, Reponse $reponse, array $args): Reponse
    {
        $id = (int) ($args['id'] ?? 0);
        $etape = 'DELETE /api/v1/abonnements/' . $id;
        try {
            $session = $this->apiJeton->authentifier($requete, $etape, true);
            $this->exigerAdministrateur($session, $etape);
            $fait = (new Abonnements($this->config))->revoquer($id, $session['compte'], $session['administrateur']);
            if (!$fait) {
                throw new ErreurApi(404, 'abonnement introuvable ou déjà révoqué', $etape);
            }

            return $reponse->withStatus(204);
        } catch (ErreurApi $e) {
            return $this->erreur($reponse, $e);
        } catch (Throwable $e) {
            return $this->echec($reponse, $etape, $e);
        }
    }

    /** @param array{compte:int, identifiant:string, application:string, administrateur:bool} $session */
    private function exigerAdministrateur(array $session, string $etape): void
    {
        if (!$session['administrateur']) {
            throw new ErreurApi(403, 'créer ou modifier une URL de livraison est réservé à un administrateur', $etape);
        }
    }

    /** @return array<string, mixed> */
    private function corps(Requete $requete): array
    {
        $corps = $requete->getParsedBody();
        if (is_array($corps)) {
            return $corps;
        }
        $brut = (string) $requete->getBody();
        $decode = json_decode($brut, true);

        return is_array($decode) ? $decode : [];
    }

    /**
     * @param array<string, mixed> $corps
     * @return list<string>
     */
    private function evenements(array $corps): array
    {
        $evenements = $corps['evenements'] ?? [];
        if (is_string($evenements)) {
            $evenements = [$evenements];
        }

        return array_values(array_map('strval', is_array($evenements) ? $evenements : []));
    }

    /** @param array<string, mixed> $donnees */
    private function json(Reponse $reponse, int $statut, array $donnees): Reponse
    {
        $reponse->getBody()->write((string) json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $reponse->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus($statut);
    }

    private function erreur(Reponse $reponse, ErreurApi $e): Reponse
    {
        return $this->json($reponse, $e->statut, ['erreur' => [
            'etape' => $e->etape, 'cause' => $e->cause,
            'reference' => substr(hash('sha256', $e->etape . $e->cause . microtime()), 0, 10),
        ]]);
    }

    private function echec(Reponse $reponse, string $etape, Throwable $e): Reponse
    {
        error_log('[GEDv2 abonnements api] ' . $etape . ' : ' . $e->getMessage());

        return $this->json($reponse, 500, ['erreur' => [
            'etape' => $etape, 'cause' => 'les abonnements sont indisponibles',
            'reference' => substr(hash('sha256', $etape . $e->getMessage() . microtime()), 0, 10),
        ]]);
    }
}
