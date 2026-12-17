<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

use Ged\Config;

/**
 * Contrôles HTTP après bascule : `/sante` 200 avec la version attendue et aucun niveau
 * indisponible, puis un parcours minimal anonyme (redirection de `/`, page de connexion et
 * feuille de style servie). Aucune donnée n'est écrite ; un échec est NOMMÉ.
 */
final class ControleHttp
{
    public function __construct(
        private readonly Config $config,
        private readonly Reglages $reglages,
    ) {
    }

    /**
     * @return array{ok:bool,cause:?string,version:?string}
     */
    public function verifierSante(string $versionAttendue): array
    {
        $url = $this->appUrl() . '/sante';
        $reponse = $this->requete($url, false);
        if ($reponse['code'] !== 200) {
            return ['ok' => false, 'cause' => 'GET /sante a répondu HTTP ' . $reponse['code'] . $this->extrait($reponse['corps']), 'version' => null];
        }
        $json = json_decode($reponse['corps'], true);
        if (!is_array($json) || ($json['app'] ?? '') !== 'gedv2') {
            return ['ok' => false, 'cause' => 'GET /sante n’a pas renvoyé un état gedv2 valide', 'version' => null];
        }
        $produit = is_array($json['produit'] ?? null) ? $json['produit'] : [];
        $version = is_string($produit['version'] ?? null) ? $produit['version'] : '';
        if ($versionAttendue !== '' && $version !== $versionAttendue) {
            return [
                'ok' => false,
                'cause' => 'GET /sante annonce la version ' . ($version !== '' ? $version : 'inconnue')
                    . ' au lieu de ' . $versionAttendue,
                'version' => $version,
            ];
        }
        $niveaux = $json['niveaux'] ?? null;
        if (!is_array($niveaux) || $niveaux === []) {
            return ['ok' => false, 'cause' => 'GET /sante sans niveaux de lecture', 'version' => $version];
        }
        foreach ($niveaux as $niveau) {
            if (!is_array($niveau)) {
                return ['ok' => false, 'cause' => 'GET /sante : niveau illisible', 'version' => $version];
            }
            if (($niveau['niveau'] ?? '') === 'indisponible') {
                $message = is_string($niveau['message'] ?? null) ? $niveau['message'] : 'cause non fournie';

                return ['ok' => false, 'cause' => 'GET /sante : niveau indisponible — ' . $message, 'version' => $version];
            }
        }

        return ['ok' => true, 'cause' => null, 'version' => $version];
    }

    /**
     * Parcours minimal anonyme : `/` redirige vers la connexion, la page de connexion porte son
     * formulaire et la feuille de style unique `kg.css` est servie.
     *
     * @return array{ok:bool,cause:?string}
     */
    public function parcoursMinimal(): array
    {
        $base = $this->appUrl();
        $racine = $this->requete($base . '/', false);
        $location = $racine['headers']['location'] ?? '';
        if (!in_array($racine['code'], [301, 302, 303, 307, 308], true) || !str_contains($location, '/connexion')) {
            return ['ok' => false, 'cause' => 'parcours minimal : / n’a pas redirigé vers /connexion (HTTP ' . $racine['code'] . ')'];
        }
        $connexion = $this->requete($base . '/connexion', false);
        if ($connexion['code'] !== 200) {
            return ['ok' => false, 'cause' => 'parcours minimal : GET /connexion a répondu HTTP ' . $connexion['code']];
        }
        if (!str_contains($connexion['corps'], 'data-testid="formulaire-connexion"')
            || !str_contains($connexion['corps'], 'name="identifiant"')) {
            return ['ok' => false, 'cause' => 'parcours minimal : le formulaire de connexion est absent de la page'];
        }
        $css = $this->requete($base . '/assets/css/kg.css', false);
        if ($css['code'] !== 200 || strlen($css['corps']) < 100) {
            return ['ok' => false, 'cause' => 'parcours minimal : la feuille de style kg.css n’est pas servie (HTTP ' . $css['code'] . ')'];
        }

        return ['ok' => true, 'cause' => null];
    }

    private function appUrl(): string
    {
        $url = rtrim(trim($this->config->get('APP_URL', '')), '/');
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            throw new ErreurMiseAJour('contrôle HTTP : APP_URL absente ou invalide dans la configuration', 'controle');
        }

        return $url;
    }

    /** @return array{code:int,corps:string,headers:array<string,string>} */
    private function requete(string $url, bool $suivreRedirections): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new ErreurMiseAJour('contrôle HTTP : cURL indisponible', 'controle');
        }
        $entetes = [];
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => $suivreRedirections,
            CURLOPT_MAXREDIRS => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'K-GED-maj/1',
            CURLOPT_HEADERFUNCTION => static function ($courant, string $ligne) use (&$entetes): int {
                $position = strpos($ligne, ':');
                if ($position !== false) {
                    $entetes[strtolower(trim(substr($ligne, 0, $position)))] = trim(substr($ligne, $position + 1));
                }

                return strlen($ligne);
            },
        ]);
        $ca = $this->reglages->caTls();
        if ($ca !== '' && is_readable($ca)) {
            curl_setopt($curl, CURLOPT_CAINFO, $ca);
        }
        $parts = parse_url($url);
        if (is_array($parts)) {
            $hote = strtolower((string) ($parts['host'] ?? ''));
            $schema = strtolower((string) ($parts['scheme'] ?? 'https'));
            $port = isset($parts['port']) ? (int) $parts['port'] : ($schema === 'https' ? 443 : 80);
            if ($hote !== '' && (str_ends_with($hote, '.localhost') || str_ends_with($hote, '.local') || $hote === 'localhost')) {
                curl_setopt($curl, CURLOPT_RESOLVE, [$hote . ':' . $port . ':127.0.0.1']);
            }
        }
        $corps = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $erreur = curl_error($curl);
        curl_close($curl);
        if ($corps === false) {
            throw new ErreurMiseAJour('contrôle HTTP indisponible : ' . $url . ' — ' . $erreur, 'controle');
        }

        return ['code' => $code, 'corps' => (string) $corps, 'headers' => $entetes];
    }

    private function extrait(string $corps): string
    {
        $texte = trim(preg_replace('/\s+/', ' ', strip_tags($corps)) ?? '');
        if ($texte === '') {
            return '';
        }

        return ' — ' . mb_substr($texte, 0, 160);
    }
}
