<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Edition\AgentPoste;
use Ged\Edition\CodeAppairage;
use Ged\Jonctions\Jetons;
use Ged\Ui\Ecrans;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran APPAREILS RELIÉS (Réglages › Appareils reliés) : l'agent
 * local K-Docs et les postes appairés du compte.
 *
 * La maquette de cet écran n'a pas de `renderVals()` propre : il n'existe pas de
 * `templates/maquette/donnees/AppareilsRelies.js`. Le fournisseur ne fabrique
 * donc aucune valeur de contrat ; il expose les données RÉELLES lues par les
 * services du secteur Édition (`AgentPoste`, `CodeAppairage`) :
 *  - les appareils `kdocs` actifs/du compte, avec leurs dates suisses ;
 *  - le paquet de l'agent réellement publié (ou `null`, nommé à l'écran) ;
 *  - le code d'appairage de la session, affiché une seule fois, et sa commande ;
 *  - le jeton CSRF des gestes POST existants (appairage, révocation).
 *
 * Aucun jeton d'appareil n'est lu ni affiché : la base n'en garde que l'empreinte.
 */
final class FournisseurAppareilsRelies implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $identifiant = trim((string) ($session['utilisateur'] ?? ''));
        $compteId = is_int($session['compte'] ?? null) && (int) $session['compte'] > 0
            ? (int) $session['compte']
            : null;
        $parametres = $requete->getQueryParams();

        $appareils = [];
        $agent = null;
        $connecteur = null;
        $appairage = null;
        $commande = '';
        $erreurLecture = null;
        try {
            $jetons = new Jetons(Base::pdo($config));
            $agentPoste = new AgentPoste($config, $jetons);
            $appareils = $agentPoste->appareils($compteId, $identifiant);
            $agent = $agentPoste->archive();
            $connecteur = $agentPoste->connecteur();
            $appairage = (new CodeAppairage($config))->consommer($this->sessionId($requete));
            $serveur = $this->serveur($config, $requete);
            if ($appairage !== null) {
                // Le connecteur Rust, quand il est publié, remplace l'agent C# : la commande
                // affichée est celle du binaire réellement proposé au téléchargement.
                $commande = $connecteur !== null
                    ? $agentPoste->commandeConnecteur(
                        $serveur,
                        (string) $appairage['code'],
                        (string) $appairage['verification'],
                        (string) gethostname(),
                    )
                    : $agentPoste->commande(
                        $serveur,
                        (string) $appairage['code'],
                        (string) $appairage['verification'],
                        (string) gethostname(),
                    );
            }
        } catch (Throwable $e) {
            // Une base ou un service indisponible est une cause NOMMÉE : l'écran
            // l'affiche, il ne rend jamais un tableau de bord muet.
            $erreurLecture = 'appareils indisponibles : ' . $e->getMessage();
            error_log('[GEDv2 maquette AppareilsRelies] ' . $e->getMessage());
            $serveur = $this->serveur($config, $requete);
        }

        $csrf = Ecrans::jetonCsrf($requete);
        $message = (string) ($parametres['message'] ?? '');
        $erreur = trim((string) ($parametres['erreur'] ?? ''));

        // Le rail lit la base (compteurs réels) : une panne ne doit pas transformer
        // l'écran en 500 muet. Le repli garde le cadre et nomme la cause.
        try {
            $contexte = new Contexte($racine, $requete);
            $inclusions = [$contexte->entete(), $contexte->rail('reglages')];
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette AppareilsRelies] rail indisponible : ' . $e->getMessage());
            $erreurLecture ??= 'cadre du compte indisponible : ' . $e->getMessage();
            $inclusions = [
                ['initiales' => Contexte::initiales((string) ($session['utilisateur'] ?? ''))],
                ['titre' => 'Administration', 'haut' => [], 'admin' => [], 'bas' => []],
            ];
        }

        return [
            'appareils' => $appareils,
            'agent' => $agent,
            'connecteur' => $connecteur,
            'nom_archive' => AgentPoste::NOM_ARCHIVE,
            'nom_connecteur' => AgentPoste::NOM_CONNECTEUR,
            'appairage' => $appairage,
            'commande' => $commande,
            'serveur' => $serveur,
            'message' => $this->message($message),
            'erreur' => $erreur !== '' ? $erreur : (string) $erreurLecture,
            'csrf' => $csrf,
            'gestes' => [
                'appareils.installer-lagent' => [
                    'href' => '/reglages/appareils/agent',
                    'testid' => 'appareils-installer-agent',
                ],
                'appareils.installer-le-connecteur' => [
                    'href' => '/reglages/appareils/connecteur',
                    'testid' => 'appareils-installer-connecteur',
                ],
                'appareils.creer-un-code-dappairage' => [
                    'action' => '/reglages/appareils/appairage',
                    'method' => 'post',
                    'csrf' => $csrf,
                    'testid' => 'appareils-creer-appairage',
                ],
                'appareils.revoquer' => [
                    'action' => '/reglages/appareils',
                    'method' => 'post',
                    'csrf' => $csrf,
                    'testid' => 'appareil-revoquer',
                ],
            ],
            // Le contrat de cet écran n'existe pas dans `contrat.json` : les
            // inclusions communes sont posées ici, avec Réglages actif dans le rail.
            '_inc' => $inclusions,
        ];
    }

    private function serveur(Config $config, Requete $requete): string
    {
        $serveur = rtrim((string) $config->get('APP_URL', ''), '/');
        if ($serveur !== '') {
            return $serveur;
        }
        $uri = $requete->getUri();
        $scheme = $uri->getScheme() !== '' ? $uri->getScheme() : 'http';

        return $scheme . '://' . $uri->getAuthority();
    }

    private function sessionId(Requete $requete): string
    {
        return (string) ($requete->getCookieParams()['gedv2_session'] ?? '');
    }

    private function message(string $code): string
    {
        return match ($code) {
            'appairage' => 'Code d’appairage créé : recopiez-le dans la commande d’installation (il n’est affiché qu’une fois).',
            'revoque' => 'Appareil révoqué : il ne peut plus ouvrir ni déposer de version.',
            'installe' => 'Agent téléchargé : décompressez l’archive et lancez l’installateur (aucun droit administrateur).',
            default => '',
        };
    }
}
