<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

/**
 * Contrat commun des moteurs de lecture (niveau 0 local, niveau 1 local enrichi, greffon CMD v4).
 *
 * Un moteur rend le texte d'une page ou d'un fichier ; `null` signifie « indisponible ou échec »,
 * jamais une exception qui arrêterait l'ingestion. L'appelant choisit donc son repli sans connaître
 * le moteur : le dossier fait foi et un document sans texte reste un document ingéré.
 */
interface MoteurOcr
{
    /** Nom lisible par l'utilisateur (« texte du PDF », « Tesseract », « moteur local », « CMD v4 »). */
    public function nom(): string;

    /** Vrai si le moteur peut servir maintenant (binaire présent, service joignable). */
    public function disponible(): bool;

    /**
     * Texte de chaque page, dans l'ordre ; `null` = moteur indisponible ou échec global.
     *
     * @return list<string>|null
     */
    public function lireFichier(string $fichier): ?array;

    /** Texte d'une page (1 = première) ; `null` = indisponible ou page illisible. */
    public function lirePage(string $fichier, int $page): ?string;

    /** Nombre de pages du fichier, ou `null` si le moteur ne sait pas le compter. */
    public function pages(string $fichier): ?int;
}
