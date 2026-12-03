<?php

declare(strict_types=1);

namespace Ged\Socle\Formulaires;

use Ged\Socle\Formulaire;
use Ged\Socle\Regles\DateReelle;
use Ged\Socle\Regles\Montant;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Fiche d'un document : titre, type, émetteur, date, montant. Le type est obligatoire (une pièce
 * sans type ne se range pas) ; les autres champs facultatifs restent facultatifs, mais une date
 * impossible ou un montant non numérique sont refusés AVANT l'écriture du `.meta.json`.
 */
final class FicheDocument extends Formulaire
{
    #[Length(max: 512, skipOnEmpty: true)]
    public string $titre = '';

    #[Required]
    #[Length(max: 64)]
    public string $type = '';

    #[Length(max: 255, skipOnEmpty: true)]
    public string $emetteur = '';

    #[DateReelle(skipOnEmpty: true)]
    public string $date = '';

    #[Montant(skipOnEmpty: true)]
    public string $montant = '';

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        $formulaire->titre = trim((string) ($corps['titre'] ?? ''));
        $formulaire->type = trim((string) ($corps['type'] ?? ''));
        $formulaire->emetteur = trim((string) ($corps['emetteur'] ?? ''));
        $formulaire->date = trim((string) ($corps['date'] ?? ''));
        $formulaire->montant = is_scalar($corps['montant'] ?? null) ? trim((string) $corps['montant']) : '';

        return $formulaire;
    }

    public function getValidationPropertyLabels(): array
    {
        return [
            'titre' => 'titre', 'type' => 'type', 'emetteur' => 'émetteur',
            'date' => 'date', 'montant' => 'montant',
        ];
    }
}
