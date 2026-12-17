<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

/**
 * Client HTTP du point d'accès de diffusion karbonic.net.
 *
 * Chaque requête porte `instance` et `version` (version de départ) et, pour une archive, `cible`
 * (version demandée) : le point d'accès journalise ces seules informations, sans adresse IP ni
 * donnée client. La clé d'accès (en-tête `Authorization: Bearer`, lue dans le fichier de Reglages)
 * n'est jamais journalisée ni placée dans une exception. TLS est vérifié avec le magasin système ou l'autorité locale indiquée par
 * `MAJ_CA_TLS` ; un domaine `.localhost`/`.local` est résolu vers 127.0.0.1 pour les preuves.
 */
final class ClientCatalogue
{
    public function __construct(private readonly Reglages $reglages)
    {
    }

    /** @param array<string, string> $inventaire paramètres d'inventaire (voir Inventaire), jamais de donnée documentaire */
    public function catalogue(string $url, string $instance, string $version, ?string $cible = null, array $inventaire = []): Catalogue
    {
        $adresse = self::ajouterParametres($url, [
            'instance' => $instance,
            'version' => $version,
            'cible' => $cible ?? '',
        ] + $inventaire);
        $corps = $this->lire($adresse, 20);
        $donnees = json_decode($corps, true);
        if (!is_array($donnees)) {
            throw new ErreurMiseAJour('catalogue illisible : réponse non JSON de ' . $url, 'catalogue');
        }
        // Le décodeur du catalogue valide aussi la forme ; on recharge depuis le JSON pour
        // conserver une unique porte de validation.
        return Catalogue::depuisJson($corps);
    }

    public function telecharger(
        string $urlArchive,
        string $instance,
        string $version,
        ?string $cible,
        string $destination,
    ): void {
        $adresse = self::ajouterParametres($urlArchive, [
            'instance' => $instance,
            'version' => $version,
            'cible' => $cible ?? '',
        ]);
        $dossier = dirname($destination);
        if (!is_dir($dossier) && !@mkdir($dossier, 0755, true) && !is_dir($dossier)) {
            throw new ErreurMiseAJour('téléchargement : dossier inaccessible — ' . $dossier, 'telechargement');
        }
        $flux = @fopen($destination, 'wb');
        if ($flux === false) {
            throw new ErreurMiseAJour('téléchargement : écriture impossible — ' . $destination, 'telechargement');
        }
        $curl = curl_init($adresse);
        if ($curl === false) {
            fclose($flux);
            throw new ErreurMiseAJour('téléchargement : cURL indisponible', 'telechargement');
        }
        try {
            $this->configurer($curl, $adresse, 300);
            curl_setopt($curl, CURLOPT_FILE, $flux);
            $ok = curl_exec($curl);
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $erreur = curl_error($curl);
        } finally {
            curl_close($curl);
            fclose($flux);
        }
        if ($ok === false) {
            @unlink($destination);
            throw new ErreurMiseAJour('téléchargement de l’archive impossible : ' . $erreur, 'telechargement');
        }
        if ($code !== 200) {
            @unlink($destination);
            throw new ErreurMiseAJour('téléchargement refusé par le serveur (HTTP ' . $code . ')', 'telechargement');
        }
        if (!is_file($destination) || filesize($destination) === 0) {
            @unlink($destination);
            throw new ErreurMiseAJour('téléchargement : archive vide', 'telechargement');
        }
    }

    /** @param array<string, string|null> $parametres */
    public static function ajouterParametres(string $url, array $parametres): string
    {
        $sep = str_contains($url, '?') ? '&' : '?';
        $propres = [];
        foreach ($parametres as $cle => $valeur) {
            if ($valeur === null || $valeur === '') {
                continue;
            }
            $propres[$cle] = $valeur;
        }

        return $propres === [] ? $url : $url . $sep . http_build_query($propres, '', '&', PHP_QUERY_RFC3986);
    }

    private function lire(string $url, int $timeout): string
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new ErreurMiseAJour('catalogue : cURL indisponible', 'catalogue');
        }
        try {
            $this->configurer($curl, $url, $timeout);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            $corps = curl_exec($curl);
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $erreur = curl_error($curl);
        } finally {
            curl_close($curl);
        }
        if ($corps === false) {
            throw new ErreurMiseAJour('catalogue injoignable : ' . $url . ' — ' . $erreur, 'catalogue');
        }
        if ($code !== 200) {
            throw new ErreurMiseAJour('catalogue indisponible (HTTP ' . $code . ') : ' . $url, 'catalogue');
        }

        return (string) $corps;
    }

    /** @param \CurlHandle $curl */
    private function configurer($curl, string $url, int $timeout): void
    {
        curl_setopt_array($curl, [
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'K-GED-maj/1',
        ]);
        $cle = $this->reglages->catalogueCle();
        if ($cle !== '') {
            // Bearer géré par cURL : n'est pas renvoyé à un autre hôte lors d'une redirection.
            curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BEARER);
            curl_setopt($curl, CURLOPT_XOAUTH2_BEARER, $cle);
        }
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
    }
}
