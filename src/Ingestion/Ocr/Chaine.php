<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

use Ged\Config;

/**
 * Chaîne de lecture des niveaux 0 et 1.
 *
 * Niveau 0 (toujours disponible) : texte natif du PDF, puis Tesseract s'il est installé, puis le
 * greffon CMD v4 s'il répond. Niveau 1 (différé) : moteur de vision compatible OpenAI, utilisé page
 * par page pour remplacer le texte d'un scan sans jamais bloquer l'ingestion.
 */
final class Chaine
{
    public function __construct(
        private readonly MoteurOcr $natif,
        private readonly ?MoteurOcr $tesseract = null,
        private readonly ?MoteurOcr $cmd4 = null,
        private readonly ?VisionCompatibleOpenAi $vision = null,
    ) {
    }

    public static function depuisConfig(Config $config, ?Transport $transportVision = null): self
    {
        return new self(
            new TexteNatifPdf(),
            new Tesseract($config),
            new Cmd4($config),
            new VisionCompatibleOpenAi($config, $transportVision),
        );
    }

    /**
     * Lecture immédiate d'un fichier : le premier moteur qui rend du texte gagne.
     *
     * @return array{texte:string, moteur:string, pages:int}
     */
    public function niveau0(string $fichier): array
    {
        foreach ([$this->natif, $this->tesseract, $this->cmd4] as $moteur) {
            if ($moteur === null || !$moteur->disponible()) {
                continue;
            }
            $pages = $moteur->lireFichier($fichier);
            if ($pages === null) {
                continue;
            }
            $texte = trim(implode("\n", array_map('strval', $pages)));
            if ($texte !== '') {
                return ['texte' => $texte, 'moteur' => $moteur->nom(), 'pages' => count($pages)];
            }
        }

        // Aucun moteur : le document reste ingéré, simplement sans texte. Jamais une erreur.
        return ['texte' => '', 'moteur' => 'aucun', 'pages' => 0];
    }

    public function vision(): ?VisionCompatibleOpenAi
    {
        return $this->vision;
    }

    public function visionConfiguree(): bool
    {
        return $this->vision !== null && $this->vision->configure();
    }

    public function visionDisponible(): bool
    {
        return $this->vision !== null && $this->vision->disponible();
    }

    /** @return list<MoteurOcr> */
    public function moteurs(): array
    {
        return array_values(array_filter([$this->natif, $this->tesseract, $this->cmd4],
            static fn (?MoteurOcr $m): bool => $m !== null));
    }
}
