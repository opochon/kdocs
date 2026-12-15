<?php

declare(strict_types=1);

namespace Ged\Securite;

use Ged\Annuaire\EtatDisponibilite;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;

final class ConnexionController
{
    public function __construct(
        private readonly Authentification $authentification,
        private readonly RegistreSessions $sessions,
        private readonly ProtectionBruteForce $protection,
        private readonly JournalAudit $audit,
        private readonly Vue $vue,
        // Lot ged-parite-api-4 : double authentification TOTP. Optionnel pour ne pas casser les appels
        // existants (oracle V2-07a) ; le Module de production le fournit toujours.
        private readonly ?Totp $totp = null,
        // Point 6b : la page d'ouverture choisie par le compte est lue après connexion.
        private readonly ?\Ged\Config $config = null,
    ) {
    }

    public function formulaire(Requete $requete, Reponse $reponse): Reponse
    {
        $csrf = $this->sessions->ouvrirJetonConnexion();
        $next = $this->destinationLocale($requete->getQueryParams()['next'] ?? null) ?? '';

        return $this->vue->rendre($reponse, 'connexion/connexion.twig',
            ['erreur' => null, 'csrf' => $csrf, 'next' => $next, 'mode_secours' => $this->modeSecoursActif()])
            ->withAddedHeader('Set-Cookie', $this->cookieCsrf($csrf, $this->https($requete)));
    }

    public function connecter(Requete $requete, Reponse $reponse): Reponse
    {
        $corps = is_array($requete->getParsedBody()) ? $requete->getParsedBody() : [];
        $identifiant = trim((string) ($corps['identifiant'] ?? ''));
        $csrf = (string) ($corps['csrf'] ?? '');
        $attendu = (string) ($requete->getCookieParams()['gedv2_csrf'] ?? '');
        if ($csrf === '' || $attendu === '' || !hash_equals($attendu, $csrf) || !$this->sessions->consommerJetonConnexion($csrf)) {
            $this->audit->ajouter('refus', JournalAudit::ACTEUR_ANONYME, ['methode' => 'POST', 'chemin' => '/connexion', 'cause' => 'jeton CSRF absent ou invalide', 'objet' => 'route:/connexion', 'ip' => self::adresseIp($requete)]);
            return $this->formulaireErreur(
                $requete,
                $reponse,
                'La connexion a été refusée : le jeton de sécurité est invalide.',
                'jeton CSRF absent ou invalide',
            );
        }
        if ($this->protection->attenteRestante($identifiant) > 0) {
            $this->audit->ajouter('refus', $identifiant !== '' ? $identifiant : JournalAudit::ACTEUR_ANONYME, ['methode' => 'POST', 'chemin' => '/connexion', 'cause' => 'attente anti-force brute', 'objet' => 'route:/connexion', 'ip' => self::adresseIp($requete)]);
            return $this->formulaireErreur(
                $requete,
                $reponse,
                'La connexion est temporairement bloquée après plusieurs essais.',
                'attente anti-force brute',
            );
        }
        $utilisateur = $this->authentification->verifier($identifiant, (string) ($corps['mot_de_passe'] ?? ''));
        if ($utilisateur === null) {
            $attente = $this->protection->echec($identifiant);
            if ($this->authentification->derniereCause() === 'annuaire_indisponible') {
                // Message clair, aucune erreur technique : le compte local de l'administrateur reste
                // la porte de secours voulue par Olivier quand l'annuaire est injoignable.
                $this->audit->ajouter('echec_connexion', $identifiant !== '' ? $identifiant : JournalAudit::ACTEUR_ANONYME, [
                    'cause' => 'annuaire injoignable', 'attente_secondes' => $attente,
                    'objet' => 'compte:' . $identifiant, 'ip' => self::adresseIp($requete),
                ]);
                return $this->formulaireErreur(
                    $requete,
                    $reponse,
                    'Annuaire indisponible, connexion en mode secours impossible pour ces identifiants. Réessayez plus tard, ou connectez-vous avec le compte administrateur local de la GED.',
                    'annuaire Active Directory injoignable — repli sur le compte administrateur local',
                    true,
                );
            }
            $this->audit->ajouter('echec_connexion', $identifiant !== '' ? $identifiant : JournalAudit::ACTEUR_ANONYME, ['attente_secondes' => $attente, 'objet' => 'compte:' . $identifiant, 'ip' => self::adresseIp($requete)]);
            return $this->formulaireErreur(
                $requete,
                $reponse,
                'Identifiant ou mot de passe incorrect.',
                'identifiant ou mot de passe incorrect',
            );
        }

        // Double authentification (lot ged-parite-api-4) : si le compte a activé le TOTP, le code est
        // exigé AVANT l'ouverture de la session. Aucun secret n'est journalisé.
        if ($this->totp !== null && $utilisateur['id'] !== null) {
            $etat = $this->totp->etat($utilisateur['id']);
            if ($etat !== null && $etat['actif']) {
                $code = (string) ($corps['code'] ?? '');
                if (trim($code) === '') {
                    $this->audit->ajouter('echec_connexion', $utilisateur['identifiant'], ['cause' => 'code MFA requis', 'objet' => 'compte:' . $utilisateur['identifiant'], 'ip' => self::adresseIp($requete)]);
                    return $this->formulaireErreur(
                        $requete,
                        $reponse,
                        'Code de vérification requis.',
                        'code de vérification à deux facteurs requis',
                    );
                }
                if (!$this->totp->verifier($etat['secret'], $code)) {
                    $attente = $this->protection->echec($identifiant);
                    $this->audit->ajouter('echec_connexion', $utilisateur['identifiant'], [
                        'cause' => 'code MFA invalide', 'attente_secondes' => $attente,
                        'objet' => 'compte:' . $utilisateur['identifiant'], 'ip' => self::adresseIp($requete),
                    ]);
                    return $this->formulaireErreur(
                        $requete,
                        $reponse,
                        'Code de vérification incorrect.',
                        'code de vérification à deux facteurs incorrect',
                    );
                }
            }
        }

        $this->protection->succes($identifiant);
        // Un nouvel identifiant cryptographiquement aléatoire neutralise toute fixation de session.
        $session = $this->sessions->ouvrir($utilisateur['identifiant'], $utilisateur['permissions'], null, $utilisateur['id']);
        $secours = $this->authentification->enModeSecours();
        $contexteAudit = ['objet' => 'compte:' . $utilisateur['identifiant'], 'ip' => self::adresseIp($requete)];
        if ($secours) {
            $contexteAudit['mode_secours'] = true;
            $contexteAudit['cause'] = 'annuaire injoignable';
        }
        $this->audit->ajouter($secours ? 'connexion_secours' : 'connexion', $utilisateur['identifiant'], $contexteAudit);

        // Retour à la page demandée par le visiteur (point 13 de la checklist), jamais une adresse
        // externe : seule une destination locale est acceptée, sinon /a-traiter comme avant.
        $destination = $this->destination($corps['next'] ?? null, $utilisateur['identifiant']);
        if ($secours) {
            $destination = $this->avecModeSecours($destination);
        }

        return $reponse->withHeader('Location', $destination)->withStatus(303)
            ->withAddedHeader('Set-Cookie', $this->sessions->enteteCookie($session['id'], $this->https($requete)));
    }

    /**
     * Connexion SSO Windows (Kerberos/SPNEGO via Apache mod_auth_gssapi).
     *
     * La sonde du formulaire appelle cette route en arrière-plan : si le navigateur n'offre pas de
     * ticket, le module Apache répond 401 et la page reste sur le formulaire, sans erreur. Si le
     * module a authentifié l'utilisateur, `REMOTE_USER` est posé par Apache avec le marqueur
     * `GED_SSO_MODULE` : la GED crée la session et rend la destination en JSON. Tout en-tête HTTP
     * `REMOTE_USER` forgé est ignoré et journalisé.
     */
    public function sso(Requete $requete, Reponse $reponse): Reponse
    {
        $identifiant = Sso::identifiant($requete);
        if ($identifiant === null) {
            if (Sso::tentativeForgee($requete)) {
                $this->audit->ajouter('refus', JournalAudit::ACTEUR_ANONYME, [
                    'methode' => $requete->getMethod(), 'chemin' => '/connexion/sso',
                    'cause' => 'REMOTE_USER ou marqueur SSO fourni sans le module GSSAPI',
                    'objet' => 'route:/connexion/sso', 'ip' => self::adresseIp($requete),
                ]);
            }

            return $reponse->withStatus(204);
        }
        $utilisateur = $this->authentification->connecterSso($identifiant);
        if ($utilisateur === null) {
            $indisponible = $this->authentification->derniereCause() === 'annuaire_indisponible';
            $this->audit->ajouter('echec_connexion', $identifiant, [
                'cause' => $indisponible ? 'annuaire injoignable (SSO)' : 'SSO refusé (compte inconnu ou désactivé)',
                'objet' => 'compte:' . $identifiant, 'ip' => self::adresseIp($requete), 'mode' => 'sso',
            ]);

            return $this->reponseJson($reponse, ['ok' => false, 'mode_secours' => $indisponible],
                $indisponible ? 200 : 403);
        }
        // La double authentification n'est jamais contournée par le SSO : le compte repasse par le
        // formulaire avec son code à usage unique.
        if ($this->totp !== null && $utilisateur['id'] !== null) {
            $etat = $this->totp->etat($utilisateur['id']);
            if ($etat !== null && $etat['actif']) {
                $this->audit->ajouter('echec_connexion', $utilisateur['identifiant'], [
                    'cause' => 'code MFA requis (SSO)', 'objet' => 'compte:' . $utilisateur['identifiant'],
                    'ip' => self::adresseIp($requete), 'mode' => 'sso',
                ]);

                return $this->reponseJson($reponse, ['ok' => false, 'mode_secours' => false, 'mfa' => true], 403);
            }
        }
        $this->protection->succes($utilisateur['identifiant']);
        $session = $this->sessions->ouvrir($utilisateur['identifiant'], $utilisateur['permissions'], null, $utilisateur['id']);
        $this->audit->ajouter('connexion', $utilisateur['identifiant'], [
            'objet' => 'compte:' . $utilisateur['identifiant'], 'ip' => self::adresseIp($requete),
            'mode' => 'sso', 'source' => 'annuaire',
        ]);
        $destination = $this->destination($requete->getQueryParams()['next'] ?? null, $utilisateur['identifiant']);

        return $this->reponseJson($reponse, ['ok' => true, 'destination' => $destination], 200)
            ->withAddedHeader('Set-Cookie', $this->sessions->enteteCookie($session['id'], $this->https($requete)));
    }

    public function deconnecter(Requete $requete, Reponse $reponse): Reponse
    {
        $id = (string) ($requete->getCookieParams()['gedv2_session'] ?? '');
        $session = $requete->getAttribute('ged.session');
        $this->sessions->fermer($id);
        $this->audit->ajouter('deconnexion', is_array($session) ? ($session['utilisateur'] ?? null) : null);

        return $reponse->withHeader('Location', '/connexion')->withStatus(303)
            ->withAddedHeader('Set-Cookie', 'gedv2_session=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0'
                . ($this->https($requete) ? '; Secure' : ''));
    }

    private function formulaireErreur(Requete $requete, Reponse $reponse, string $erreur, string $cause, bool $modeSecours = false): Reponse
    {
        $csrf = $this->sessions->ouvrirJetonConnexion();
        $corps = is_array($requete->getParsedBody()) ? $requete->getParsedBody() : [];
        $next = $this->destinationLocale($corps['next'] ?? $requete->getQueryParams()['next'] ?? null) ?? '';
        return $this->vue->rendre($reponse, 'connexion/connexion.twig', [
            'erreur' => $erreur,
            'etape' => 'connexion',
            'cause' => $cause,
            'csrf' => $csrf,
            'next' => $next,
            'mode_secours' => $modeSecours || $this->modeSecoursActif(),
        ], 403)
            ->withAddedHeader('Set-Cookie', $this->cookieCsrf($csrf, $this->https($requete)));
    }

    private function modeSecoursActif(): bool
    {
        if ($this->config === null) {
            return false;
        }
        try {
            return (new EtatDisponibilite($this->config))->indisponibleRecemment();
        } catch (\Throwable) {
            return false;
        }
    }

    private function avecModeSecours(string $destination): string
    {
        if (preg_match('/(?:[?&])mode_secours=1(?:&|$)/', $destination) === 1) {
            return $destination;
        }

        return $destination . (str_contains($destination, '?') ? '&' : '?') . 'mode_secours=1';
    }

    /** @param array<string, mixed> $donnees */
    private function reponseJson(Reponse $reponse, array $donnees, int $code): Reponse
    {
        $reponse->getBody()->write((string) json_encode($donnees, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $reponse->withHeader('Content-Type', 'application/json')->withStatus($code);
    }

    /**
     * Destination après connexion : le `next` local demandé s'il existe, sinon la page d'ouverture
     * CHOISIE PAR LE COMPTE (point 6b), sinon le comportement historique /a-traiter.
     */
    private function destination(mixed $next, string $utilisateur): string
    {
        $local = $this->destinationLocale($next);
        if ($local !== null) {
            return $local;
        }
        if ($this->config !== null && $utilisateur !== '') {
            try {
                $page = (string) ((new \Ged\Socle\Preferences($this->config))->lire($utilisateur)['page_accueil'] ?? '');
                if (in_array($page, \Ged\Ui\Reglages::PAGES_ACCUEIL, true)) {
                    return \Ged\Ui\Reglages::urlPageAccueil($page);
                }
            } catch (\Throwable) {
                // Préférences illisibles (fonds absent) : on garde la destination historique.
            }
        }

        return '/a-traiter';
    }

    /** Chemin local sûr, ou null quand la valeur n'est pas une destination de ce site. */
    private function destinationLocale(mixed $next): ?string
    {
        $next = trim((string) $next);
        if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//')
            || str_contains($next, '\\') || str_contains($next, "\r") || str_contains($next, "\n")) {
            return null;
        }

        return $next;
    }

    private function cookieCsrf(string $jeton, bool $securise): string
    {
        return sprintf('gedv2_csrf=%s; Path=/; HttpOnly; SameSite=Lax%s', $jeton, $securise ? '; Secure' : '');
    }

    /** Adresse du client, sans faire confiance à un en-tête de proxy non vérifié. */
    private static function adresseIp(Requete $requete): string
    {
        $ip = trim((string) ($requete->getServerParams()['REMOTE_ADDR'] ?? ''));

        return $ip !== '' ? $ip : JournalAudit::IP_INCONNUE;
    }

    private function https(Requete $requete): bool
    {
        return Transport::estHttps($requete);
    }
}
