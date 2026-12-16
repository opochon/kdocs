<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

use Ged\Config;

/**
 * Critère mesurable de qualité d'une page lue par l'OCR (niveau 0).
 *
 * La cascade décidée n'appelle le moteur de vision (LightOnOCR-2) que lorsque le texte du niveau 0
 * est insuffisant. Trois indicateurs simples, calculés sur le texte seul (aucun binaire ni appel
 * réseau supplémentaire) :
 *
 *  - longueur : nombre de caractères hors blancs ; une page quasi vide n'est pas exploitable ;
 *  - ratio de mots reconnus : part des jetons qui ressemblent à un mot ou un nombre (au moins deux
 *    lettres/chiffres, pas une répétition d'un même caractère) ;
 *  - ratio de lignes uniques : quand un moteur perd le contenu de lignes et répète la même phrase
 *    (constat sur une CGV longue : 55,9 % de lignes uniques), la page n'est plus fidèle.
 *
 * Les bornes se règlent dans l'instance (`OCR_QUALITE_MIN_CARACTERES`,
 * `OCR_QUALITE_RATIO_MOTS`, `OCR_QUALITE_RATIO_LIGNES_UNIQUES`). Une page dont la qualité est
 * suffisante n'est jamais envoyée à LightOnOCR-2 : le coût de la vision reste réservé aux pages
 * réellement dégradées.
 */
final class QualiteTexte
{
    public const MIN_CARACTERES_DEFAUT = 20;
    public const RATIO_MOTS_DEFAUT = 0.65;
    public const RATIO_LIGNES_UNIQUES_DEFAUT = 0.65;

    public function __construct(
        private readonly int $minCaracteres = self::MIN_CARACTERES_DEFAUT,
        private readonly float $ratioMots = self::RATIO_MOTS_DEFAUT,
        private readonly float $ratioLignesUniques = self::RATIO_LIGNES_UNIQUES_DEFAUT,
    ) {
    }

    public static function depuisConfig(Config $config): self
    {
        $min = (int) $config->get('OCR_QUALITE_MIN_CARACTERES', (string) self::MIN_CARACTERES_DEFAUT);
        $mots = (float) str_replace(',', '.', $config->get('OCR_QUALITE_RATIO_MOTS', (string) self::RATIO_MOTS_DEFAUT));
        $lignes = (float) str_replace(',', '.',
            $config->get('OCR_QUALITE_RATIO_LIGNES_UNIQUES', (string) self::RATIO_LIGNES_UNIQUES_DEFAUT));

        return new self(
            $min > 0 ? $min : self::MIN_CARACTERES_DEFAUT,
            $mots > 0.0 && $mots <= 1.0 ? $mots : self::RATIO_MOTS_DEFAUT,
            $lignes > 0.0 && $lignes <= 1.0 ? $lignes : self::RATIO_LIGNES_UNIQUES_DEFAUT,
        );
    }

    /**
     * @return array{suffisante:bool, raison:?string, caracteres:int, ratio_mots:float,
     *   ratio_lignes_uniques:float, lignes:int}
     */
    public function evaluer(string $texte): array
    {
        $propre = trim($texte);
        if ($propre === '') {
            return ['suffisante' => false, 'raison' => 'texte vide', 'caracteres' => 0,
                'ratio_mots' => 0.0, 'ratio_lignes_uniques' => 0.0, 'lignes' => 0];
        }

        $caracteres = mb_strlen(preg_replace('/\s+/u', '', $propre) ?? '');
        $mots = array_values(array_filter(
            preg_split('/\s+/u', $propre) ?: [],
            static fn (string $mot): bool => $mot !== '',
        ));
        $reconnus = 0;
        foreach ($mots as $mot) {
            if (self::motReconnu($mot)) {
                $reconnus++;
            }
        }
        $ratioMots = $mots === [] ? 0.0 : $reconnus / count($mots);

        $lignes = [];
        foreach (preg_split('/\R/u', $propre) ?: [] as $ligne) {
            $normalisee = trim((string) preg_replace('/\s+/u', ' ', $ligne));
            if ($normalisee !== '') {
                $lignes[] = $normalisee;
            }
        }
        $nombreLignes = count($lignes);
        $ratioLignes = $nombreLignes < 2 ? 1.0 : count(array_unique($lignes)) / $nombreLignes;

        $raison = null;
        if ($caracteres < $this->minCaracteres) {
            $raison = sprintf('texte trop court (%d < %d caractères)', $caracteres, $this->minCaracteres);
        } elseif ($ratioMots < $this->ratioMots) {
            $raison = sprintf('ratio de mots reconnus insuffisant (%.2f < %.2f)', $ratioMots, $this->ratioMots);
        } elseif ($ratioLignes < $this->ratioLignesUniques) {
            $raison = sprintf('lignes répétées (ratio de lignes uniques %.2f < %.2f)',
                $ratioLignes, $this->ratioLignesUniques);
        }

        return [
            'suffisante' => $raison === null,
            'raison' => $raison,
            'caracteres' => $caracteres,
            'ratio_mots' => round($ratioMots, 3),
            'ratio_lignes_uniques' => round($ratioLignes, 3),
            'lignes' => $nombreLignes,
        ];
    }

    /** Un jeton est reconnu s'il porte au moins deux lettres/chiffres et n'est pas un caractère répété. */
    private static function motReconnu(string $mot): bool
    {
        $nettoye = preg_replace('/[^\p{L}\p{N}]+/u', '', $mot) ?? '';
        if (mb_strlen($nettoye) < 2) {
            return false;
        }

        return preg_match('/^(\p{L}|\p{N})\1{4,}$/u', $nettoye) !== 1;
    }
}
