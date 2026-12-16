<?php

declare(strict_types=1);

namespace Ged\Classement;

use Closure;
use Ged\Config;

/**
 * Client générique pour tout service compatible OpenAI (llama-server local, Infomaniak, autre).
 *
 * - configuration : `IA_URL`, `IA_MODELE`, `IA_CLE`, `IA_DELAI` (défaut 180 s),
 *   `IA_RAISONNEMENT` (`auto`, `on`, `off` — `chat_template_kwargs.enable_thinking`) et
 *   `IA_MAX_TOKENS` (défaut 3000, raisonnement compris) ;
 * - une pièce déclenche UNE requête, délai borné ;
 * - repli sans blocage : panne, expiration ou réponse illisible rendent `null` ; le classeur se
 *   rabat sur les règles et les habitudes ;
 * - transport HTTP injectable : les tests ne touchent jamais le réseau.
 */
class ClientCompatibleOpenAi implements ClientIa
{
    public const DELAI_DEFAUT = 180;

    private readonly ?Closure $transport;
    private bool $dernierExpire = false;
    private int $appels = 0;
    private float $tempsAppelsS = 0.0;

    public function __construct(
        protected readonly Config $config,
        protected readonly ConfigurationIa $ia,
        ?callable $transport = null,
    ) {
        $this->transport = $transport !== null ? Closure::fromCallable($transport) : null;
    }

    public static function depuisConfig(Config $config, ?callable $transport = null): self
    {
        $modele = trim($config->get('IA_MODELE'));
        $url = trim($config->get('IA_URL'));
        $actif = $url !== '' && $modele !== '';

        $maxTokens = (int) $config->get('IA_MAX_TOKENS', (string) ConfigurationIa::MAX_TOKENS_DEFAUT);

        return new self($config, new ConfigurationIa(
            $url,
            $modele,
            trim($config->get('IA_CLE')),
            max(5, (int) $config->get('IA_DELAI', (string) self::DELAI_DEFAUT)),
            $actif,
            ConfigurationIa::normaliserRaisonnement($config->get('IA_RAISONNEMENT', ConfigurationIa::RAISONNEMENT_AUTO)),
            $maxTokens >= 64 ? $maxTokens : ConfigurationIa::MAX_TOKENS_DEFAUT,
        ), $transport);
    }

    public function disponible(): bool
    {
        return $this->ia->actif && $this->ia->url !== '' && $this->ia->modele !== '';
    }

    public function modele(): string
    {
        return $this->ia->modele;
    }

    public function aExpire(): bool
    {
        return $this->dernierExpire;
    }

    public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
    {
        $texte = trim($texte);
        if (!$this->disponible() || $texte === '') {
            return null;
        }

        $modele = $this->modele();
        $requete = [
            'model' => $modele,
            // Un modèle raisonneur peut consommer plus de 1500 jetons dans reasoning_content
            // avant d'écrire le JSON final ; 3000 laisse la place au raisonnement ET à la réponse.
            'max_tokens' => $this->ia->maxTokens,
            'temperature' => 0.1,
            'messages' => [
                ['role' => 'system', 'content' => 'Tu analyses des documents pour une GED fiduciaire suisse. Réponds UNIQUEMENT en JSON valide.'],
                ['role' => 'user', 'content' => $this->invite($texte, $nomFichier, $typesConnus)],
            ],
        ];
        if (in_array($this->ia->raisonnement, [ConfigurationIa::RAISONNEMENT_ON, ConfigurationIa::RAISONNEMENT_OFF], true)) {
            $requete['chat_template_kwargs'] = ['enable_thinking' => $this->ia->raisonnement === ConfigurationIa::RAISONNEMENT_ON];
        }
        $corps = (string) json_encode($requete, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $entetes = ['Accept: application/json', 'Content-Type: application/json'];
        if ($this->ia->cle !== '') {
            $entetes[] = 'Authorization: Bearer ' . $this->ia->cle;
        }

        $contenu = $this->appeler($this->pointEntree($this->ia->url), $entetes, $corps, $this->ia->delai);
        if ($contenu === null) {
            return null;
        }
        $parsed = self::extraireJson($contenu);
        if ($parsed === null) {
            return null;   // réponse illisible : on ne devine pas
        }

        return $this->depuisReponse($parsed, $typesConnus, $modele);
    }

    /**
     * Demande JSON générique (apprentissage : nommer des groupes que l'analyse statistique ne
     * tranche pas). Aucun appel n'est fait si l'IA n'est pas configurée ; une panne ou une réponse
     * illisible rend `null`, sans bloquer l'appelant.
     *
     * @return array<string, mixed>|null
     */
    public function demanderJson(string $systeme, string $invite, int $maxTokens = 800): ?array
    {
        if (!$this->disponible() || trim($invite) === '') {
            return null;
        }
        $corps = (string) json_encode([
            'model' => $this->modele(),
            'max_tokens' => max(64, $maxTokens),
            'temperature' => 0.1,
            'messages' => [
                ['role' => 'system', 'content' => $systeme],
                ['role' => 'user', 'content' => $invite],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $entetes = ['Accept: application/json', 'Content-Type: application/json'];
        if ($this->ia->cle !== '') {
            $entetes[] = 'Authorization: Bearer ' . $this->ia->cle;
        }
        $contenu = $this->appeler($this->pointEntree($this->ia->url), $entetes, $corps, $this->ia->delai);
        if ($contenu === null) {
            return null;
        }

        return self::extraireJson($contenu);
    }

    /** @return array{appels:int, temps_s:float} Mesure cumulée, exploitable par les bancs. */
    public function statistiques(): array
    {
        return ['appels' => $this->appels, 'temps_s' => round($this->tempsAppelsS, 3)];
    }

    /** @return array<string, mixed>|null */
    public static function extraireJson(string $texte): ?array
    {
        $texte = trim($texte);
        if (str_starts_with($texte, '```')) {
            $texte = (string) preg_replace('/^```(?:json)?\s*/i', '', $texte);
            $texte = (string) preg_replace('/\s*```$/', '', $texte);
        }
        if (preg_match('/\{[\s\S]*\}/m', $texte, $m)) {
            $texte = $m[0];
        }
        $donnees = json_decode($texte, true);

        return is_array($donnees) && json_last_error() === JSON_ERROR_NONE ? $donnees : null;
    }

    /**
     * Point d'entrée « chat completions » d'un service compatible OpenAI. La configuration porte
     * souvent la BASE (`http://hôte:port/v1`) : sans ce complément, la requête partait sur `/v1` et
     * le service répondait 404 - le classeur croyait alors l'IA indisponible (constaté le 09.12
     * sur le llama.cpp de la GMKtec).
     */
    private function pointEntree(string $url): string
    {
        $url = rtrim(trim($url), '/');

        return preg_match('#/chat/completions$#', $url) === 1 ? $url : $url . '/chat/completions';
    }

    /**
     * Point d'entrée « models » d'un service compatible OpenAI. La décision du 08.12.2026 documente
     * `IA_URL=http://hôte:port/v1/chat/completions` : la sonde de disponibilité ne doit pas coller
     * `/models` derrière ce chemin complet (`.../chat/completions/models` répond 404) et déclarer à
     * tort le moteur de classement indisponible.
     */
    public static function pointEntreeModeles(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $url = (string) preg_replace('#/chat/completions$#', '', $url);

        return $url . '/models';
    }

    /**
     * @param list<string> $entetes
     */
    protected function appeler(string $url, array $entetes, string $corps, int $delai): ?string
    {
        $this->dernierExpire = false;
        $debut = microtime(true);
        $this->appels++;
        $reponse = $this->transport !== null
            ? ($this->transport)($url, $entetes, $corps, $delai)
            : $this->curl($url, $entetes, $corps, $delai);
        $this->tempsAppelsS += microtime(true) - $debut;

        if (($reponse['expire'] ?? false) === true) {
            $this->dernierExpire = true;

            return null;
        }
        $code = (int) ($reponse['code'] ?? 0);
        if ($code < 200 || $code >= 300) {
            return null;
        }
        $donnees = json_decode((string) ($reponse['corps'] ?? ''), true);
        $message = is_array($donnees) ? ($donnees['choices'][0]['message'] ?? null) : null;
        if (!is_array($message)) {
            return null;
        }
        $contenu = $message['content'] ?? null;
        if (is_string($contenu) && trim($contenu) !== '') {
            return trim($contenu);
        }
        // Certains serveurs (llama.cpp, modèles raisonneurs) renvoient le raisonnement à part dans
        // `reasoning_content`. Si `content` est vide (budget épuisé avant la réponse finale), on
        // récupère le dernier objet JSON de classement complet écrit dans le raisonnement, au lieu
        // de déclarer l'IA indisponible et de perdre montant/étiquettes.
        $raisonnement = $message['reasoning_content'] ?? null;
        if (is_string($raisonnement) && trim($raisonnement) !== '') {
            return self::dernierJsonClassement($raisonnement);
        }

        return null;
    }

    /** Dernier objet JSON complet ressemblant à une réponse de classement trouvé dans un texte. */
    private static function dernierJsonClassement(string $texte): ?string
    {
        $longueur = strlen($texte);
        $dernier = null;
        for ($i = 0; $i < $longueur; $i++) {
            if ($texte[$i] !== '{') {
                continue;
            }
            $profondeur = 0;
            $enChaine = false;
            $echappe = false;
            for ($j = $i; $j < $longueur; $j++) {
                $caractere = $texte[$j];
                if ($enChaine) {
                    if ($echappe) {
                        $echappe = false;
                    } elseif ($caractere === '\\') {
                        $echappe = true;
                    } elseif ($caractere === '"') {
                        $enChaine = false;
                    }
                    continue;
                }
                if ($caractere === '"') {
                    $enChaine = true;
                } elseif ($caractere === '{') {
                    $profondeur++;
                } elseif ($caractere === '}') {
                    $profondeur--;
                    if ($profondeur === 0) {
                        $bloc = substr($texte, $i, $j - $i + 1);
                        $decode = json_decode($bloc, true);
                        if (is_array($decode) && (array_key_exists('document_type_name', $decode)
                            || array_key_exists('correspondent_name', $decode)
                            || array_key_exists('title', $decode))) {
                            $dernier = $bloc;
                        }
                        $i = $j;
                        break;
                    }
                }
            }
        }

        return $dernier;
    }

    /**
     * @param array<string, mixed> $parsed
     * @param list<string>         $typesConnus
     */
    private function depuisReponse(array $parsed, array $typesConnus, string $modele): ReponseIa
    {
        return ReponseIa::depuisTableau($parsed, $typesConnus, $modele);
    }

    /** @param list<string> $typesConnus */
    private function invite(string $texte, string $nomFichier, array $typesConnus): string
    {
        $liste = implode(', ', $typesConnus);
        $identites = [];
        foreach (['GED_ORGANISATION', 'GED_NOM', 'GED_MAIL_EXPEDITEUR_NOM', 'GED_ORGANISATION_ADRESSE',
            'GED_ADRESSE', 'GED_ADRESSE_LIGNE'] as $cle) {
            $valeur = trim((string) $this->config->get($cle, ''));
            if ($valeur !== '') {
                $identites[] = $valeur;
            }
        }
        $proprietaire = $identites !== []
            ? '- « ' . implode(' », « ', $identites) . " » désigne(nt) le propriétaire de la GED et ses adresses (destinataire) : jamais correspondant.\n"
            : '';
        $apercu = mb_substr($texte, 0, 3000);
        $nomFichier = $nomFichier !== '' ? $nomFichier : 'piece';

        return <<<PROMPT
        Analyse ce document et propose son classement.

        Fichier : {$nomFichier}
        Contenu :
        {$apercu}

        Types disponibles : {$liste}

        Règles :
        - Le correspondant est l'ÉMETTEUR du document (qui l'a écrit ou envoyé), jamais le destinataire.
          Donne sa raison sociale COMPLÈTE (marque et forme juridique si elle figure). Jamais un pays, une
          ville, un libellé de formulaire (« Invoice », « Payable par », « Bill to ») ni un mot générique.
          Ignore les lignes OCR illisibles, adresses et phrases de corps ; cherche aussi dans le logo ou pied de page.
        {$proprietaire}- document_type_name DOIT être un des types disponibles ; si aucun ne convient vraiment, null.
        - document_date est la date D'ÉMISSION du document (libellés FR/DE/EN comme « Date de facture »,
          « Rechnungsdatum », « Invoice date », « Date of issue »), aux formats européens et américains.
          Pour un relevé ou extrait de compte, c'est la date d'arrêté ou la fin de la période couverte
          (jamais une échéance de paiement). Jamais une date de naissance, une période de prestation,
          une date d'échéance (« Due date », « Échéance », « Zahlbar bis ») ni une date seulement citée
          dans le corps. Si elle n'est pas sûre, null.
        - amount est le montant principal du document : pour une facture ou un avoir, le TOTAL À PAYER
          (Total, Total TTC, Montant dû, Amount due, Total à payer, Betrag, Rechnungsbetrag, Gesamtbetrag…),
          jamais un sous-total, la TVA, une quantité ou un prix unitaire ; pour un relevé, le solde
          (« Solde au… ») ; pour une quittance, la somme reçue.
        - confidence : ta probabilité réelle d'avoir juste sur le TYPE ; baisse-la en cas de doute.

        Réponds UNIQUEMENT en JSON valide avec ce format :
        {
          "document_type_name": "<un des types disponibles ou null>",
          "correspondent_name": "<nom de l'ÉMETTEUR si absent de la liste>",
          "title": "<titre court suggéré>",
          "document_date": "<YYYY-MM-DD ou null>",
          "amount": <nombre ou null>,
          "new_tags": ["<étiquette>", "..."],
          "confidence": <0.0-1.0>
        }
        PROMPT;
    }

    /**
     * @param list<string> $entetes
     *
     * @return array{code:int, corps:string, expire:bool}
     */
    private function curl(string $url, array $entetes, string $corps, int $delai): array
    {
        if (!function_exists('curl_init')) {
            return ['code' => 0, 'corps' => '', 'expire' => false];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['code' => 0, 'corps' => '', 'expire' => false];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $delai,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $entetes,
            CURLOPT_POSTFIELDS => $corps,
        ]);
        $brut = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $expire = $brut === false && curl_errno($ch) === CURLE_OPERATION_TIMEDOUT;
        curl_close($ch);

        return ['code' => $code, 'corps' => is_string($brut) ? $brut : '', 'expire' => $expire];
    }
}
