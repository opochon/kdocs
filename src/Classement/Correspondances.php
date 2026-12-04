<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;
use Ged\Socle\Registre;
use Throwable;

/**
 * Correspondances EXPLICITES configurables dans les métadonnées du fonds
 * (`.ged/correspondances.json`, que l'écran des métadonnées enregistrera par `enregistrer()`)
 * — l'équivalent des règles de `matching.py` de Paperless-ngx : un motif par champ, un algorithme,
 * une valeur.
 *
 * Un fichier absent ou illisible ne bloque jamais le classement : il n'y a simplement aucune règle
 * explicite, et le classifieur appris + les règles ordinaires continuent de travailler.
 *
 * Format :
 * {
 *   "regles": [
 *     {"champ":"type",      "algorithme":"MATCH_ANY",   "motif":"carte grise immatriculation", "valeur":"Vehicule"},
 *     {"champ":"emetteur",  "algorithme":"MATCH_REGEX", "motif":"\\bGarage\\s+Fictif\\b",       "valeur":"Garage Fictif"},
 *     {"champ":"etiquettes","algorithme":"MATCH_LITERAL","motif":"assurance emprunteur",       "valeur":"assurance"}
 *   ]
 * }
 */
final class Correspondances
{
    /** Champs que l'écran de métadonnées peut configurer. */
    public const CHAMPS = ['type', 'emetteur', 'dossier', 'etiquettes'];

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Règles valides du fonds, dans l'ordre du fichier. Une règle incomplète, hors champ ou portant
     * un algorithme qui ne sait pas correspondre est ignorée : elle ne peut ni casser le classement,
     * ni produire une valeur vide, ni rester « acceptée » puis ne jamais s'appliquer en silence.
     *
     * @return list<array{champ:string, algorithme:string, motif:string, valeur:string, insensible:bool}>
     */
    public function regles(): array
    {
        try {
            $brut = (new Registre($this->config))->lire('correspondances');
        } catch (Throwable $e) {
            error_log('correspondances : registre illisible — ' . $e->getMessage());

            return [];
        }

        return self::normaliserListe($brut);
    }

    /**
     * Enregistre la liste complète des correspondances du fonds, sous le verrou et l'écriture
     * atomique du registre. L'écran des métadonnées est le seul appelant prévu : il lit `regles()`,
     * ajoute ou retire une ligne, puis enregistre la liste entière. Les règles invalides sont
     * écartées avant écriture, sans bloquer les autres : une saisie à moitié remplie ne casse ni le
     * fichier ni le classement. Rend les règles réellement écrites.
     *
     * @param array<int, array<string, mixed>> $regles
     * @return list<array{champ:string, algorithme:string, motif:string, valeur:string, insensible:bool}>
     */
    public function enregistrer(array $regles): array
    {
        $propres = self::normaliserListe(['regles' => $regles]);
        (new Registre($this->config))->modifier(
            'correspondances',
            static fn (array $etat): array => ['regles' => $propres],
        );

        return $propres;
    }

    /**
     * Normalise le contenu d'un registre, qu'il porte l'enveloppe `regles` ou une liste nue (fonds
     * antérieurs au format documenté).
     *
     * @param array<string, mixed> $brut
     * @return list<array{champ:string, algorithme:string, motif:string, valeur:string, insensible:bool}>
     */
    private static function normaliserListe(array $brut): array
    {
        $liste = $brut['regles'] ?? $brut;
        if (!is_array($liste)) {
            return [];
        }
        $regles = [];
        foreach ($liste as $regle) {
            if (!is_array($regle)) {
                continue;
            }
            $propre = self::normaliser($regle);
            if ($propre !== null) {
                $regles[] = $propre;
            }
        }

        return $regles;
    }

    /**
     * @param array<string, mixed> $regle
     * @return array{champ:string, algorithme:string, motif:string, valeur:string, insensible:bool}|null
     */
    private static function normaliser(array $regle): ?array
    {
        $champ = trim((string) ($regle['champ'] ?? ''));
        $algorithme = trim((string) ($regle['algorithme'] ?? ''));
        $motif = (string) ($regle['motif'] ?? '');
        $valeur = trim((string) ($regle['valeur'] ?? ''));
        if (!in_array($champ, self::CHAMPS, true)
            || !in_array($algorithme, Correspondance::ALGORITHMES_TEXTUELS, true)
            || trim($motif) === ''
            || $valeur === '') {
            return null;
        }

        return [
            'champ' => $champ,
            'algorithme' => $algorithme,
            'motif' => $motif,
            'valeur' => $valeur,
            'insensible' => (bool) ($regle['insensible'] ?? false),
        ];
    }

    /**
     * Première correspondance explicite d'un champ, avec sa preuve (motif et algorithme).
     *
     * @return array{champ:string, valeur:string, motif:string, algorithme:string, score:float}|null
     */
    public function pourChamp(string $texte, string $champ): ?array
    {
        foreach ($this->regles() as $regle) {
            if ($regle['champ'] !== $champ) {
                continue;
            }
            if (Correspondance::correspond($regle['algorithme'], $regle['motif'], $texte, $regle['insensible'])) {
                return [
                    'champ' => $champ,
                    'valeur' => $regle['valeur'],
                    'motif' => $regle['motif'],
                    'algorithme' => $regle['algorithme'],
                    'score' => 0.99,
                ];
            }
        }

        return null;
    }
}
