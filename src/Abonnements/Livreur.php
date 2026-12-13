<?php

declare(strict_types=1);

namespace Ged\Abonnements;

use Ged\Config;
use Ged\Socle\Registre;

/**
 * LIVREUR : vide la file des abonnements. Appelé HORS requête (CLI `tools/abonnements/livrer.php`
 * ou tâche planifiée) : un dépôt n'attend jamais un récepteur HTTP. La signature HMAC-SHA256 porte
 * le corps exact ; le secret ne sort jamais du serveur ni du journal.
 */
final class Livreur
{
    private readonly PortLivraison $port;

    public function __construct(private readonly Config $config, ?PortLivraison $port = null)
    {
        $this->port = $port ?? new LivraisonHttp();
    }

    /** @return array{traitees:int, livrees:int, echouees:int} */
    public function traiter(int $lot = 50): array
    {
        $registre = new Registre($this->config);
        $etat = $registre->lire(Diffuseur::REGISTRE, ['livraisons' => []]);
        $file = is_array($etat['livraisons'] ?? null) ? $etat['livraisons'] : [];
        $aFaire = [];
        foreach ($file as $index => $livraison) {
            if (is_array($livraison) && ($livraison['etat'] ?? '') === 'attente') {
                $aFaire[$index] = $livraison;
                if (count($aFaire) >= max(1, $lot)) {
                    break;
                }
            }
        }
        if ($aFaire === []) {
            return ['traitees' => 0, 'livrees' => 0, 'echouees' => 0];
        }

        $resultats = [];
        foreach ($aFaire as $index => $livraison) {
            $corps = (string) json_encode([
                'id' => (int) ($livraison['id'] ?? 0),
                'evenement' => (string) ($livraison['evenement'] ?? ''),
                'cree_le' => (string) ($livraison['cree_le'] ?? ''),
                'document' => (array) ($livraison['charge'] ?? []),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $secret = (new Abonnements($this->config))->secret((int) ($livraison['abonnement'] ?? 0)) ?? '';
            $entetes = [
                'Content-Type' => 'application/json; charset=utf-8',
                'User-Agent' => 'K-GED-abonnements/1',
                'X-GED-Evenement' => (string) ($livraison['evenement'] ?? ''),
                'X-GED-Livraison' => (string) ($livraison['id'] ?? ''),
                'X-GED-Signature' => 'sha256=' . hash_hmac('sha256', $corps, $secret),
            ];
            $resultat = $this->port->envoyer((string) ($livraison['url'] ?? ''), $entetes, $corps);
            $resultats[$index] = $resultat;
        }

        $livrees = 0;
        $echouees = 0;
        $registre->modifier(Diffuseur::REGISTRE, static function (array $etat) use ($resultats, &$livrees, &$echouees): array {
            $file = is_array($etat['livraisons'] ?? null) ? $etat['livraisons'] : [];
            foreach ($resultats as $index => $resultat) {
                if (!isset($file[$index]) || !is_array($file[$index])) {
                    continue;
                }
                $code = (int) $resultat['code'];
                $ok = $code >= 200 && $code < 300;
                $file[$index]['etat'] = $ok ? 'livre' : 'echec';
                $file[$index]['tentatives'] = (int) ($file[$index]['tentatives'] ?? 0) + 1;
                $file[$index]['tente_le'] = (string) gmdate('c');
                $file[$index]['code_http'] = $code > 0 ? $code : null;
                $file[$index]['duree_ms'] = (int) $resultat['duree_ms'];
                $file[$index]['erreur'] = $ok ? '' : ($resultat['erreur'] !== '' ? $resultat['erreur'] : 'réponse non 2xx');
                $ok ? $livrees++ : $echouees++;
            }
            $etat['livraisons'] = array_values($file);

            return $etat;
        }, ['livraisons' => []]);

        return ['traitees' => count($resultats), 'livrees' => $livrees, 'echouees' => $echouees];
    }
}
