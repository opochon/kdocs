<?php

declare(strict_types=1);

namespace Ged\Classement\Nuage;

use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Classement\ReponseIa;
use Ged\Config;

/**
 * Base commune des clients de niveau 2 : une requête par document, délai borné, réponse JSON
 * ramenée à la nomenclature. Le coût est estimé à partir des jetons consommés, ou d'un forfait
 * configuré ; il est journalisé avec l'appel.
 */
abstract class ClientNuageAbstrait implements ClientNuage
{
    protected readonly Transport $transport;
    private float $dernierCout = 0.0;

    public function __construct(protected readonly Config $config, ?Transport $transport = null)
    {
        $this->transport = $transport ?? new CurlTransport();
    }

    /** @return list<string> */
    abstract protected function entetes(): array;

    abstract protected function corps(string $modele, string $invite): string;

    /** @param array<string, mixed> $json */
    abstract protected function extraireTexte(array $json): ?string;

    /**
     * @param array<string, mixed> $json
     * @return array{entree:int, sortie:int}
     */
    abstract protected function usage(array $json): array;

    public function disponible(): bool
    {
        return $this->modele() !== '' && $this->cle() !== '';
    }

    public function coutDernierAppel(): float
    {
        return $this->dernierCout;
    }

    public function classer(string $texte, array $typesConnus): ?ReponseIa
    {
        $this->dernierCout = 0.0;
        if (!$this->disponible() || trim($texte) === '') {
            return null;
        }
        $modele = $this->modele();
        $corps = $this->corps($modele, $this->invite($texte, $typesConnus));
        $reponse = $this->transport->appeler('POST', $this->url(), $this->entetes(), $corps, $this->delai());
        if ($reponse['expire'] || $reponse['code'] < 200 || $reponse['code'] >= 300) {
            return null;
        }
        $json = json_decode($reponse['corps'], true);
        if (!is_array($json)) {
            return null;
        }
        $this->dernierCout = $this->cout($this->usage($json));
        $contenu = $this->extraireTexte($json);
        if ($contenu === null || trim($contenu) === '') {
            return null;
        }
        $parsed = ClientCompatibleOpenAi::extraireJson($contenu);

        return $parsed === null ? null : ReponseIa::depuisTableau($parsed, $typesConnus, $modele);
    }

    /** @param list<string> $typesConnus */
    protected function invite(string $texte, array $typesConnus): string
    {
        $liste = implode(', ', $typesConnus);
        $apercu = mb_substr($texte, 0, 6000);

        return <<<PROMPT
        Tu es expert en classement documentaire d'une GED fiduciaire suisse.
        Analyse ce document et propose son classement. Réponds UNIQUEMENT en JSON valide.

        Contenu :
        {$apercu}

        Types disponibles : {$liste}

        Le correspondant est l'ÉMETTEUR du document, jamais le destinataire. La date est celle
        d'ÉMISSION, jamais une date de naissance ou une période citée dans le corps.

        Format :
        {"document_type_name":"<un des types ou null>","correspondent_name":"<émetteur>",
         "title":"<titre court>","document_date":"<YYYY-MM-DD ou null>","amount":<nombre ou null>,
         "new_tags":["..."],"confidence":<0.0-1.0>}
        PROMPT;
    }

    /** @param array{entree:int, sortie:int} $usage */
    protected function cout(array $usage): float
    {
        $entree = (float) $this->config->get('IA_NUAGE_COUT_ENTREE', '0');
        $sortie = (float) $this->config->get('IA_NUAGE_COUT_SORTIE', '0');
        $cout = $usage['entree'] * $entree / 1_000_000 + $usage['sortie'] * $sortie / 1_000_000;
        if ($cout > 0) {
            return round($cout, 4);
        }

        return round(max(0.0, (float) $this->config->get('IA_NUAGE_COUT_APPEL', '0')), 4);
    }

    protected function url(): string
    {
        return trim($this->config->get('IA_NUAGE_URL'));
    }

    protected function modele(): string
    {
        return trim($this->config->get('IA_NUAGE_MODELE'));
    }

    protected function cle(): string
    {
        return trim($this->config->get('IA_NUAGE_CLE'));
    }

    protected function delai(): int
    {
        return max(5, (int) $this->config->get('IA_NUAGE_DELAI', '120'));
    }
}
