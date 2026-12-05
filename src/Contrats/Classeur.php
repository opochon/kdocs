<?php

declare(strict_types=1);

namespace Ged\Contrats;

/**
 * Contrat entre Ingestion (qui a lu une pièce) et Classement (qui propose ses métadonnées).
 * Implémenté par le secteur Classement.
 */
interface Classeur
{
    /**
     * @param array<string, mixed> $analyse ce que le moteur a lu (facture QR, origine : lot, pages, clés)
     * @return array{
     *   titre:?string, type:?string, emetteur:?string, date:?string, montant:?float, etiquettes:list<string>,
     *   dossier:?string, suggestions:list<array<string, mixed>>,
     *   confiance:float, source:string, preuve:?string,
     *   justifications:array<string, array{source:string, passage:?string}>,
     *   valide:bool, raison:?string
     * } `valide` = classé seul (confiance ≥ seuil ET preuve) ; sinon le document va dans « À traiter » avec `raison`.
     * `justifications` nomme, pour chaque champ proposé, sa source et le passage réel de la pièce qui le porte
     * (aucun passage inventé pour un champ vide).
     * `dossier` n'est rempli que pour un dossier EXPLICITE (règle utilisateur) ; le dossier dérivé reste une
     * suggestion de `suggestions` et le dépôt le recalcule. `suggestions` porte, pour catégorie, dossier et
     * étiquettes, la valeur proposée avec sa source et sa raison courte (lot v5-suggestion-regles).
     */
    public function proposer(string $texte, array $analyse, string $nomFichier): array;
}
