<?php

declare(strict_types=1);

namespace Ged\Classement\ApprentissageRegles;

use Ged\Classement\ClientCompatibleOpenAi;
use Ged\Config;

/**
 * Connecteur IA FACULTATIF de l'apprentissage, au format API OpenAI-compatible (URL, modèle et clé
 * dans la configuration de l'instance : `IA_URL`, `IA_MODELE`, `IA_CLE`, `IA_DELAI`).
 *
 * Il n'est JAMAIS appelé quand la configuration est absente (`ClientCompatibleOpenAi::disponible()`
 * est faux). Il ne sert qu'à NOMMER ou REGROUPER les groupes que l'analyse statistique n'a pas
 * tranchés : il ne crée aucune règle, ne compte aucune pièce et n'écrit rien. Une panne ou une
 * réponse illisible rend un tableau vide, jamais une exception.
 */
final class AssistantIa
{
    private const SYSTEME = 'Tu aides une GED à nommer des groupes de documents. Réponds UNIQUEMENT en JSON valide.';

    public function __construct(private readonly ClientCompatibleOpenAi $client)
    {
    }

    public static function depuisConfig(Config $config, ?callable $transport = null): self
    {
        return new self(ClientCompatibleOpenAi::depuisConfig($config, $transport));
    }

    public function disponible(): bool
    {
        return $this->client->disponible();
    }

    public function modele(): string
    {
        return $this->client->modele();
    }

    /** Nombre d'appels réellement effectués (0 quand l'IA n'est pas configurée). */
    public function appels(): int
    {
        return (int) $this->client->statistiques()['appels'];
    }

    /**
     * Envoie les groupes non tranchés au modèle configuré et rend les libellés proposés, indexés par
     * la clé du groupe. Seules les clés demandées sont acceptées.
     *
     * @param list<array<string, mixed>> $groupes
     * @return array<string, string>
     */
    public function nommerGroupes(array $groupes): array
    {
        if (!$this->disponible() || $groupes === []) {
            return [];
        }
        $demandes = [];
        $cles = [];
        foreach (array_slice($groupes, 0, 12) as $groupe) {
            $cle = trim((string) ($groupe['cle'] ?? ''));
            if ($cle === '') {
                continue;
            }
            $cles[$cle] = true;
            $demandes[] = [
                'cle' => $cle,
                'description' => mb_substr(trim((string) ($groupe['description'] ?? '')), 0, 240),
                'pieces' => (int) ($groupe['pieces'] ?? 0),
                'dossiers' => array_slice(array_map('strval', (array) ($groupe['dossiers'] ?? [])), 0, 5),
                'exemples' => array_map(
                    static fn (mixed $exemple): string => mb_substr(trim((string) $exemple), 0, 120),
                    array_slice((array) ($groupe['exemples'] ?? []), 0, 2),
                ),
            ];
        }
        if ($demandes === []) {
            return [];
        }
        $invite = "Voici des groupes de documents qu'une analyse statistique n'a pas su trancher.\n"
            . "Pour chaque groupe, propose un libellé métier court (2 à 6 mots) qui le nomme ou le regroupe.\n"
            . "Ne crée aucune règle, ne devine aucun dossier, ne modifie aucun compteur.\n"
            . "Réponds UNIQUEMENT en JSON : {\"groupes\":[{\"cle\":\"...\",\"libelle\":\"...\"}]}\n\n"
            . (string) json_encode($demandes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $reponse = $this->client->demanderJson(self::SYSTEME, $invite, 800);
        if ($reponse === null) {
            return [];
        }
        $brut = $reponse['groupes'] ?? $reponse['libelles'] ?? $reponse;
        if (!is_array($brut)) {
            return [];
        }
        $libelles = [];
        foreach ($brut as $cle => $valeur) {
            if (is_array($valeur)) {
                $cle = trim((string) ($valeur['cle'] ?? $cle));
                $valeur = $valeur['libelle'] ?? '';
            }
            $cle = trim((string) $cle);
            if (!isset($cles[$cle]) || !is_string($valeur)) {
                continue;
            }
            $libelle = trim((string) preg_replace('/\s+/u', ' ', $valeur));
            if ($libelle !== '') {
                $libelles[$cle] = mb_substr($libelle, 0, 120);
            }
        }

        return $libelles;
    }
}
