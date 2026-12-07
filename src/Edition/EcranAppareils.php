<?php

declare(strict_types=1);

namespace Ged\Edition;

use Ged\Config;
use Ged\Jonctions\Appairage;
use Ged\Jonctions\ErreurApi;
use Ged\Jonctions\Jetons;
use Ged\Ui\Maquette\Bascule;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\Psr7\Stream;
use Throwable;

/**
 * Écran « Réglages › Appareils reliés » : l'agent local K-Docs.
 *
 * Il n'invente rien : les appareils viennent des jetons `kdocs` actifs du compte, l'artefact du
 * dossier de publication, et le code d'appairage du service `Jonctions\Appairage` (le seul qui sait
 * échanger un code contre un jeton lié au compte). Aucun jeton n'est affiché ni journalisé ; l'URL ne
 * porte jamais de secret (le code clair reste en mémoire de session, quelques minutes).
 */
final class EcranAppareils
{
    public function __construct(
        private readonly Vue $vue,
        private readonly Config $config,
        private readonly Jetons $jetons,
        private readonly Appairage $appairage,
        private readonly AgentPoste $agent,
        private readonly CodeAppairage $codes,
    ) {
    }

    public function afficher(Requete $requete, Reponse $reponse): Reponse
    {
        // Lot v5-ecran-appareils : point de bascule UNIQUE de la maquette. Le
        // fournisseur du Registre rend le gabarit composé (cadre commun, appairage,
        // révocation, paquet réel) ; sans gabarit (ou sur mobile), l'ancien écran
        // complet reste la réponse, sans retirer aucune fonction.
        $bascule = Bascule::repondre($reponse, $requete, 'AppareilsRelies', $this->config);
        if ($bascule !== null) {
            return $bascule;
        }

        $session = $this->session($requete);
        $compteId = $this->compteId($session);
        $identifiant = (string) ($session['utilisateur'] ?? '');
        $parametres = $requete->getQueryParams();
        $appairage = $this->codes->consommer($this->sessionId($requete));
        $appareils = $this->agent->appareils($compteId, $identifiant);
        $serveur = rtrim($this->config->get('APP_URL', ''), '/');
        if ($serveur === '') {
            $uri = $requete->getUri();
            $serveur = ($uri->getScheme() !== '' ? $uri->getScheme() : 'http') . '://' . $uri->getAuthority();
        }

        return $this->vue->rendre($reponse, 'ecrans/edition-appareils.twig', [
            'ecran' => 'appareils',
            'appareils' => $appareils,
            'agent' => $this->agent->archive(),
            'nom_archive' => AgentPoste::NOM_ARCHIVE,
            'appairage' => $appairage,
            'commande' => $appairage === null ? '' : $this->agent->commande(
                $serveur,
                $appairage['code'],
                $appairage['verification'],
                (string) gethostname(),
            ),
            'serveur' => $serveur,
            'message' => $this->message((string) ($parametres['message'] ?? '')),
            'erreur' => trim((string) ($parametres['erreur'] ?? '')),
            'csrf' => (string) ($requete->getCookieParams()['gedv2_csrf'] ?? ''),
        ]);
    }

    /** Crée un appairage en attente et affiche UNE fois le code unique + le code de vérification. */
    public function ouvrirAppairage(Requete $requete, Reponse $reponse): Reponse
    {
        $session = $this->session($requete);
        try {
            $attente = $this->appairage->ouvrir($this->compteId($session), (string) ($session['utilisateur'] ?? ''));
            $this->codes->poser($this->sessionId($requete), [
                'code' => (string) $attente['code'],
                'verification' => (string) $attente['verification'],
                'expire_le' => (string) $attente['expire_le'],
                'adresse' => (string) $attente['adresse'],
            ]);

            return $this->rediriger($reponse, '/reglages/appareils?message=appairage');
        } catch (\InvalidArgumentException $e) {
            return $this->rediriger($reponse, '/reglages/appareils?erreur=' . rawurlencode($e->getMessage()));
        } catch (ErreurApi $e) {
            return $this->rediriger($reponse, '/reglages/appareils?erreur=' . rawurlencode($e->cause));
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 edition] POST /reglages/appareils/appairage : %s (%s:%d)', $e->getMessage(), $e->getFile(), $e->getLine()));

            return $this->rediriger($reponse, '/reglages/appareils?erreur=' . rawurlencode('l’appairage n’a pas pu être créé'));
        }
    }

    /** @param array<string, string> $args */
    public function revoquer(Requete $requete, Reponse $reponse, array $args): Reponse
    {
        $session = $this->session($requete);
        try {
            $fait = $this->jetons->revoquerAppareil(
                (int) ($args['id'] ?? 0),
                $this->compteId($session),
                (string) ($session['utilisateur'] ?? ''),
            );

            return $this->rediriger(
                $reponse,
                $fait ? '/reglages/appareils?message=revoque' : '/reglages/appareils?erreur=' . rawurlencode('cet appareil n’appartient pas à votre compte'),
            );
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 edition] POST /reglages/appareils/{id}/revoquer : %s (%s:%d)', $e->getMessage(), $e->getFile(), $e->getLine()));

            return $this->rediriger($reponse, '/reglages/appareils?erreur=' . rawurlencode('la révocation n’a pas pu être enregistrée'));
        }
    }

    /** Télécharge le paquet publié ; un artefact absent est une erreur NOMMÉE, jamais un lien mort. */
    public function telechargerAgent(Requete $requete, Reponse $reponse): Reponse
    {
        $archive = $this->agent->archive();
        if ($archive === null) {
            return $this->vue->rendre($reponse, 'erreur.twig', [
                'code' => 404,
                'etape' => 'GET /reglages/appareils/agent',
                'cause' => 'l’agent K-Docs n’est pas publié sur ce serveur (dossier '
                    . str_replace('\\', '/', $this->agent->dossierDistribution()) . ' : archive absente). '
                    . 'Publiez l’agent depuis l’atelier, puis rechargez cette page.',
                'reference' => substr(hash('sha256', 'agent-absent:' . microtime()), 0, 10),
            ], 404);
        }

        // 48 Mo : on STREAME l'archive au lieu de la charger en mémoire (hébergement mutualisé).
        $flux = fopen($archive['chemin'], 'rb');
        if ($flux === false) {
            return $this->vue->rendre($reponse, 'erreur.twig', [
                'code' => 500,
                'etape' => 'GET /reglages/appareils/agent',
                'cause' => 'le paquet de l’agent existe mais ne peut pas être lu (droits du dossier de publication).',
                'reference' => substr(hash('sha256', 'agent-illisible:' . microtime()), 0, 10),
            ], 500);
        }

        return $reponse
            ->withBody(new Stream($flux))
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $archive['nom'] . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withStatus(200);
    }

    /** @param array<string, mixed> $session */
    private function compteId(array $session): ?int
    {
        $compte = $session['compte'] ?? null;

        return is_int($compte) && $compte > 0 ? $compte : null;
    }

    /** @return array<string, mixed> */
    private function session(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');

        return is_array($session) ? $session : ['utilisateur' => '', 'compte' => null];
    }

    private function sessionId(Requete $requete): string
    {
        return (string) ($requete->getCookieParams()['gedv2_session'] ?? '');
    }

    private function rediriger(Reponse $reponse, string $location): Reponse
    {
        return $reponse->withHeader('Location', $location)->withStatus(303);
    }

    private function message(string $code): string
    {
        return match ($code) {
            'appairage' => 'Code d’appairage créé : recopiez-le ci-dessous dans la commande d’installation (il n’est affiché qu’une fois).',
            'revoque' => 'Appareil révoqué : il ne peut plus ouvrir ni déposer de version.',
            'installe' => 'Agent téléchargé : décompressez l’archive et lancez installer-agent.ps1 (aucun droit administrateur).',
            default => '',
        };
    }
}
