<?php

declare(strict_types=1);

/**
 * Vérifie que les moteurs configurés répondent, et met à jour le cache court de disponibilité que
 * l'écran `/sante` lit sans lancer de sonde réseau.
 *
 *   GED_ENV=/chemin/instance.env php tools/verifier-niveaux.php
 *
 * Sortie JSON sur une ligne. Code de sortie 0 si tout ce qui est configuré répond, 1 sinon.
 * Aucune clé n'est écrite dans la sortie ni dans le journal. Ce script est prévu pour une tâche
 * planifiée courte (timer systemd ou cron) : il ne traite aucun document.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Config;
use Ged\Ingestion\Ocr\Disponibilite;
use Ged\Ingestion\Ocr\Tesseract;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;

$config = new Config(dirname(__DIR__));
$resultat = [];
$echec = false;

// Niveau 0 : Tesseract (binaire local, cache de disponibilité inclus).
$tesseract = (new Tesseract($config))->disponible();
$resultat['tesseract'] = $tesseract;

// Niveau 1 : moteur de vision local (LightOnOCR). La sonde écrit le cache lu par /sante.
$vision = new VisionCompatibleOpenAi($config);
if ($vision->configure()) {
    $resultat['vision'] = $vision->disponible();
    $echec = $echec || $resultat['vision'] !== true;
} else {
    $resultat['vision'] = null;
}

// Niveau 1 : modèle texte (Qwen) pour le classement. Une sonde authentifiée sur /v1/models
// prouve à la fois que le serveur écoute et que la clé est la bonne.
$texte = ClientCompatibleOpenAi::depuisConfig($config);
if ($texte->disponible()) {
    $url = rtrim(trim($config->get('IA_URL')), '/');
    $urlModeles = ClientCompatibleOpenAi::pointEntreeModeles($url);
    $cle = trim($config->get('IA_CLE'));
    // `/v1/models` exige la clé : un 200 prouve l'écoute ET l'authentification.
    $joignable = false;
    $requete = curl_init($urlModeles);
    if ($requete !== false) {
        curl_setopt_array($requete, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => $cle !== '' ? ['Authorization: Bearer ' . $cle, 'Accept: application/json'] : ['Accept: application/json'],
        ]);
        curl_exec($requete);
        $code = (int) curl_getinfo($requete, CURLINFO_RESPONSE_CODE);
        curl_close($requete);
        $joignable = $code >= 200 && $code < 300;
    }
    $resultat['texte'] = $joignable;
    Disponibilite::verifier('ia:' . $url, static fn (): bool => $joignable);
    $echec = $echec || !$joignable;
} else {
    $resultat['texte'] = null;
}

$resultat['ok'] = !$echec;
echo (string) json_encode($resultat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
exit($echec ? 1 : 0);
