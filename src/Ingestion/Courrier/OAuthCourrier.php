<?php

declare(strict_types=1);

namespace Ged\Ingestion\Courrier;

use Ged\Config;
use Ged\SourcesDistantes\{OAuth, JetonOAuth, ErreurSource};
use Ged\SourcesDistantes\Http\Transport;

/** Autorisation courrier indépendante des autorisations Drive, avec la même inscription d'application. */
final class OAuthCourrier
{
    /** Marque écrite à la place de la demande quand elle a servi : un rejeu est refusé sans rien effacer. */
    private const CONSOMMEE = 'demande-oauth-consommee';

    public function __construct(
        private readonly Config $config,
        private readonly Comptes $comptes,
        private readonly Coffre $coffre,
        private readonly Transport $http,
        private readonly string $dossier,
    ) {
    }

    /** @return array{authorize_url:string,token_url:string,client_id:string,client_secret:string,redirect_uri:string,scope:string,extra:array<string,string>} */
    public function configuration(int $type): array
    {
        $fournisseur = match ($type) {
            Compte::TYPE_GMAIL_OAUTH => 'google',
            Compte::TYPE_OUTLOOK_OAUTH => 'onedrive',
            default => throw new ErreurCourrier('OAuth : choisir Microsoft 365 ou Gmail'),
        };
        $configuration = \Ged\SourcesDistantes\Fabrique::configurationOAuth($this->config, $fournisseur);
        if ($fournisseur === 'onedrive') {
            $tenant = $this->config->get('ONEDRIVE_TENANT_ID', 'common');
            if (preg_match('/^[a-zA-Z0-9.-]+$/D', $tenant) !== 1) {
                throw new ErreurCourrier('OAuth : identifiant de tenant Microsoft invalide');
            }
            $base = 'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/';
            $configuration['authorize_url'] = $base . 'authorize';
            $configuration['token_url'] = $base . 'token';
        }
        $configuration['redirect_uri'] = rtrim($this->config->get('APP_URL', 'http://127.0.0.1:8870'), '/') . '/courrier/oauth';
        $configuration['scope'] = $type === Compte::TYPE_GMAIL_OAUTH
            ? 'https://mail.google.com/' : 'https://outlook.office.com/IMAP.AccessAsUser.All offline_access';
        if ($configuration['client_id'] === '') {
            throw new ErreurCourrier('OAuth : inscription ' . strtoupper($fournisseur) . '_CLIENT_ID absente');
        }
        return $configuration;
    }

    public function commencer(int $id, string $session): string
    {
        $compte = $this->compte($id);
        $configuration = $this->configuration($compte->typeCompte);
        if ($session === '') {
            throw new ErreurCourrier('OAuth : session requise');
        }
        $pkce = OAuth::pkce();
        $etat = OAuth::etat();
        $demande = ['id' => $id, 'type' => $compte->typeCompte, 'utilisateur' => $compte->utilisateur,
            'session' => hash('sha256', $session), 'verifier' => $pkce['verifier'], 'cree' => time(),
            'empreinte' => hash('sha256', json_encode($compte->pourTableau(), JSON_THROW_ON_ERROR))];
        $this->assurerDossier();
        $fichier = $this->demande($etat);
        if (file_put_contents($fichier, $this->coffre->chiffrer(json_encode($demande, JSON_THROW_ON_ERROR)), LOCK_EX) === false) {
            throw new ErreurCourrier('OAuth : écriture de la demande impossible');
        }
        chmod($fichier, 0600);
        return OAuth::urlAutorisation($configuration, $etat, $pkce['challenge']);
    }

    public function terminer(string $etat, string $code, string $session): void
    {
        $fichier = $this->demande($etat);
        $flux = @fopen($fichier, 'r+');
        if ($flux === false) {
            throw new ErreurCourrier('OAuth : état inconnu ou expiré');
        }
        try {
            if (!flock($flux, LOCK_EX)) {
                throw new ErreurCourrier('OAuth : demande verrouillée');
            }
            $brut = stream_get_contents($flux);
            if ($brut === false || $brut === '' || str_starts_with($brut, self::CONSOMMEE)) {
                throw new ErreurCourrier('OAuth : demande déjà consommée');
            }
            $d = json_decode($this->coffre->dechiffrer($brut), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($d) || $session === '' || !hash_equals((string) $d['session'], hash('sha256', $session))) {
                throw new ErreurCourrier('OAuth : session différente de la demande');
            }
            $this->consommer($flux, $brut); // preuve à usage unique, aucune donnée métier effacée
            if ((int) $d['cree'] < time() - 600 || $code === '') {
                throw new ErreurCourrier('OAuth : autorisation refusée ou expirée');
            }
            $compte = $this->compte((int) $d['id']);
            if (!hash_equals((string) $d['empreinte'], hash('sha256', json_encode($compte->pourTableau(), JSON_THROW_ON_ERROR)))) {
                throw new ErreurCourrier('OAuth : compte modifié depuis la demande');
            }
            $jeton = $this->echanger($compte, $code, (string) $d['verifier']);
            if ($jeton->rafraichissement === null || $jeton->rafraichissement === '') {
                throw new ErreurCourrier('OAuth : accès hors ligne absent, reconnectez le compte avec consentement');
            }
            $verrou = $this->verrou();
            try {
                $actuel = $this->compte($compte->id);
                if ($actuel->pourTableau() !== $compte->pourTableau()) {
                    throw new ErreurCourrier('OAuth : compte modifié pendant la connexion');
                }
                $this->comptes->enregistrerJetons($compte->id, $jeton, $compte);
                $this->journaliser($compte->id, 'connexion');
            } finally {
                flock($verrou, LOCK_UN);
                fclose($verrou);
            }
        } finally {
            flock($flux, LOCK_UN);
            fclose($flux);
        }
    }

    /** Relit sous verrou pour qu'un second job utilise le jeton déjà renouvelé. */
    public function acces(int $id): string
    {
        $flux = $this->verrou();
        try {
            $compte = $this->compte($id);
            if (!$compte->actif || !$compte->jeton || $compte->secretChiffre === '') {
                throw new ErreurCourrier('OAuth : compte déconnecté, cliquez sur Se connecter');
            }
            if ((int) $compte->expiration > time() + 60) {
                return $this->coffre->dechiffrer($compte->secretChiffre);
            }
            if (!$compte->jetonRafraichissement) {
                throw new ErreurCourrier('OAuth : accès hors ligne absent, reconnectez le compte');
            }
            try {
                $oauth = new OAuth($this->configuration($compte->typeCompte), $this->http);
                $jeton = $oauth->rafraichir($this->coffre->dechiffrer($compte->jetonRafraichissement));
            } catch (ErreurSource) {
                // La réponse distante peut contenir un secret : jamais de description fournisseur.
                throw new ErreurCourrier('OAuth : renouvellement refusé ou fournisseur indisponible ; reconnectez le compte si le refus persiste');
            }
            $this->comptes->enregistrerJetons($id, $jeton, $compte);
            $this->journaliser($id, 'renouvellement');
            return $jeton->acces;
        } finally {
            flock($flux, LOCK_UN);
            fclose($flux);
        }
    }

    /** Microsoft n'expose pas de révocation par refresh_token ; révocation locale immédiate. */
    public function revoquer(int $id): void
    {
        $verrou = $this->verrou();
        try {
            $compte = $this->compte($id);
            $this->comptes->revoquerJetons($id);
            $this->journaliser($id, 'revocation_locale');
        } finally {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
        if ($compte->typeCompte !== Compte::TYPE_GMAIL_OAUTH || !$compte->jetonRafraichissement) {
            return;
        }
        try {
            $rep = $this->http->requete('POST', 'https://oauth2.googleapis.com/revoke',
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                http_build_query(['token' => $this->coffre->dechiffrer($compte->jetonRafraichissement)]));
            if ($rep->statut !== 200) {
                throw new ErreurCourrier('OAuth : compte déconnecté localement ; retirez aussi son accès dans le compte Google');
            }
        } catch (ErreurSource) {
            throw new ErreurCourrier('OAuth : compte déconnecté localement ; révocation Google indisponible');
        }
    }

    private function echanger(Compte $compte, string $code, string $verifier): JetonOAuth
    {
        try {
            return (new OAuth($this->configuration($compte->typeCompte), $this->http))->echangerCode($code, $verifier);
        } catch (ErreurSource) {
            throw new ErreurCourrier('OAuth : échange du code refusé ou fournisseur indisponible');
        }
    }

    private function compte(int $id): Compte
    {
        return $this->comptes->parId($id) ?? throw new ErreurCourrier('OAuth : compte introuvable');
    }

    private function demande(string $etat): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{32}$/D', $etat) !== 1) {
            throw new ErreurCourrier('OAuth : état invalide');
        }
        return $this->dossier . '/oauth-' . hash('sha256', $etat) . '.demande';
    }

    /**
     * Brûle la demande en l'écrasant par une marque de MÊME longueur : le fichier garde sa taille et son
     * inode, aucune donnée métier n'est touchée, aucun ordre SQL n'est émis. Un second retour lit la
     * marque et se voit refuser.
     *
     * @param resource $flux
     */
    private function consommer($flux, string $brut): void
    {
        if (fseek($flux, 0) !== 0 || fwrite($flux, str_pad(self::CONSOMMEE, strlen($brut))) === false || !fflush($flux)) {
            throw new ErreurCourrier('OAuth : consommation de la demande impossible');
        }
    }

    private function assurerDossier(): void
    {
        if (!is_dir($this->dossier) && !mkdir($this->dossier, 0700, true) && !is_dir($this->dossier)) {
            throw new ErreurCourrier('OAuth : dossier indisponible');
        }
    }

    /** @return resource */
    private function verrou()
    {
        $this->assurerDossier();
        $flux = fopen($this->dossier . '/oauth-renouvellement.lock', 'c');
        if ($flux === false) {
            throw new ErreurCourrier('OAuth : verrou indisponible');
        }
        if (!flock($flux, LOCK_EX | LOCK_NB)) {
            fclose($flux);
            throw new ErreurCourrier('OAuth : opération en cours, réessayez au prochain passage');
        }
        return $flux;
    }

    private function journaliser(int $id, string $evenement): void
    {
        try {
            (new \Ged\Securite\JournalAudit($this->dossier . '/oauth-journal.jsonl'))
                ->ajouter('courrier_oauth_' . $evenement, 'courrier:' . $id, ['compte' => $id]);
        } catch (\RuntimeException) {
            throw new ErreurCourrier('OAuth : écriture du journal impossible');
        }
    }
}
