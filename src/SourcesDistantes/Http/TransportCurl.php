<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes\Http;

use Ged\SourcesDistantes\ErreurSource;

/**
 * Transport cURL réel (production seulement). Aucun test ne l'instancie : les adaptateurs sont
 * toujours exercés sur `TransportFactice`. Les redirections sont suivies, le corps d'une erreur est
 * borné, et un flux s'écrit dans `php://temp` (1 Mo en mémoire, puis fichier temporaire système)
 * ou dans le fichier demandé.
 */
final class TransportCurl implements Transport
{
    public function __construct (
        private readonly string $fournisseur = 'source distante',
        private readonly int $delai = 60,
        private readonly int $corpsMax = 4_194_304,
    ) {
    }

    public function requete(string $methode, string $url, array $entetes = [], ?string $corps = null): ReponseHttp
    {
        $entetesBrutes = [];
        foreach ($entetes as $nom => $valeur) {
            $entetesBrutes[] = $nom . ': ' . $valeur;
        }
        $entetesBrutes[] = 'Expect:';
        $reponseEntetes = [];
        $ch = curl_init($url);
        if ($ch === false) {
            throw ErreurSource::reseau($this->fournisseur, 'initialisation cURL impossible');
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($methode),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->delai,
            CURLOPT_HTTPHEADER => $entetesBrutes,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($ressource, string $ligne) use (&$reponseEntetes): int {
                $position = strpos($ligne, ':');
                if ($position !== false) {
                    $reponseEntetes[strtolower(trim(substr($ligne, 0, $position)))] = trim(substr($ligne, $position + 1));
                }

                return strlen($ligne);
            },
        ]);
        if ($corps !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $corps);
        }
        $resultat = curl_exec($ch);
        $statut = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erreur = curl_error($ch);
        curl_close($ch);
        if (!is_string($resultat)) {
            throw ErreurSource::reseau($this->fournisseur, $erreur !== '' ? $erreur : 'réponse vide');
        }

        return new ReponseHttp($statut, $reponseEntetes, substr($resultat, 0, $this->corpsMax));
    }

    public function flux(string $url, array $entetes = [], ?string $destination = null): array
    {
        $temporaire = null;
        if ($destination === null) {
            $temporaire = tempnam(sys_get_temp_dir(), 'gedv2-source-');
            if ($temporaire === false) {
                throw ErreurSource::reseau($this->fournisseur, 'fichier temporaire indisponible');
            }
            $destination = $temporaire;
        }
        $fichier = fopen($destination, 'wb');
        if ($fichier === false) {
            throw ErreurSource::reseau($this->fournisseur, 'destination du flux illisible');
        }
        $entetesBrutes = [];
        foreach ($entetes as $nom => $valeur) {
            $entetesBrutes[] = $nom . ': ' . $valeur;
        }
        $reponseEntetes = [];
        $ch = curl_init($url);
        if ($ch === false) {
            fclose($fichier);
            throw ErreurSource::reseau($this->fournisseur, 'initialisation cURL impossible');
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fichier,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->delai,
            CURLOPT_HTTPHEADER => $entetesBrutes,
            CURLOPT_HEADERFUNCTION => static function ($ressource, string $ligne) use (&$reponseEntetes): int {
                $position = strpos($ligne, ':');
                if ($position !== false) {
                    $reponseEntetes[strtolower(trim(substr($ligne, 0, $position)))] = trim(substr($ligne, $position + 1));
                }

                return strlen($ligne);
            },
        ]);
        $ok = curl_exec($ch);
        $statut = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erreur = curl_error($ch);
        curl_close($ch);
        fclose($fichier);
        if (!$ok || $statut < 200 || $statut > 299) {
            if ($temporaire !== null && is_file($temporaire)) {
                @unlink($temporaire);
            }
            throw ErreurSource::http($this->fournisseur, $statut > 0 ? $statut : 599, $erreur);
        }
        $flux = fopen($destination, 'rb');
        if ($flux === false) {
            if ($temporaire !== null) {
                @unlink($temporaire);
            }
            throw ErreurSource::reseau($this->fournisseur, 'flux téléchargé illisible');
        }

        return ['flux' => $flux, 'statut' => $statut, 'entetes' => $reponseEntetes, 'temporaire' => $temporaire];
    }

    public function televerser(string $methode, string $url, array $entetes, string $fichier): ReponseHttp
    {
        if (!is_file($fichier)) {
            throw ErreurSource::reseau($this->fournisseur, 'fichier à envoyer introuvable');
        }
        $entrees = fopen($fichier, 'rb');
        if ($entrees === false) {
            throw ErreurSource::reseau($this->fournisseur, 'fichier à envoyer illisible');
        }
        $entetesBrutes = [];
        foreach ($entetes as $nom => $valeur) {
            $entetesBrutes[] = $nom . ': ' . $valeur;
        }
        $entetesBrutes[] = 'Content-Length: ' . (int) filesize($fichier);
        $entetesBrutes[] = 'Expect:';
        $reponseEntetes = [];
        $ch = curl_init($url);
        if ($ch === false) {
            fclose($entrees);
            throw ErreurSource::reseau($this->fournisseur, 'initialisation cURL impossible');
        }
        curl_setopt_array($ch, [
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($methode),
            CURLOPT_INFILE => $entrees,
            CURLOPT_INFILESIZE => (int) filesize($fichier),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->delai,
            CURLOPT_HTTPHEADER => $entetesBrutes,
            CURLOPT_HEADERFUNCTION => static function ($ressource, string $ligne) use (&$reponseEntetes): int {
                $position = strpos($ligne, ':');
                if ($position !== false) {
                    $reponseEntetes[strtolower(trim(substr($ligne, 0, $position)))] = trim(substr($ligne, $position + 1));
                }

                return strlen($ligne);
            },
        ]);
        $resultat = curl_exec($ch);
        $statut = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erreur = curl_error($ch);
        curl_close($ch);
        fclose($entrees);
        if (!is_string($resultat)) {
            throw ErreurSource::reseau($this->fournisseur, $erreur !== '' ? $erreur : 'réponse vide');
        }

        return new ReponseHttp($statut, $reponseEntetes, substr($resultat, 0, $this->corpsMax));
    }
}
