<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Regles;
use PHPUnit\Framework\TestCase;

/**
 * Vocabulaire des types (HE-053, volet type) : un seul nom pour une lettre, une décision de justice
 * reconnue à son vocabulaire même sans en-tête, et une lettre qui CITE une procédure reste une lettre.
 * Aucune donnée réelle : les textes sont fictifs.
 */
final class TypeVocabulaireTest extends TestCase
{
    public function testCourrierEtCorrespondanceSontLeMemeType(): void
    {
        self::assertTrue(Regles::memeType('Courrier', 'Correspondance'));
        self::assertTrue(Regles::memeType('correspondance', 'COURRIER'));
        self::assertFalse(Regles::memeType('Courrier', 'Contrat'));
    }

    /** Une page isolée d'un jugement n'a pas d'en-tête : le vocabulaire de procédure la type. */
    public function testUnFragmentDeJugementEstUneDecision(): void
    {
        $texte = "- 3 reconventionnellement, à l'attribution du logement familial.\n"
            . "5. Le requérant a déposé des observations le 8 juin 2023.\n"
            . "Lors de l'audience du 8 juin 2023, le Tribunal a entendu les parties.\n";

        $type = Regles::typeEtPreuve($texte);

        self::assertNotNull($type);
        self::assertSame('Décision', $type['type'], 'fragment de décision reconnu');
        self::assertSame('fragment de décision', $type['preuve']);
    }

    /** Une lettre qui parle d'un tribunal n'est pas un jugement : ses marques propres la protègent. */
    public function testUneLettreQuiCiteUnTribunalResteUneLettre(): void
    {
        $texte = "Etude Modele, avocats\nMadame, Monsieur,\nObjet : audience du Tribunal régional\n\n"
            . "Le requérant a déposé sa requête ; l'audience est fixée au 8 juin 2023.\n";

        $type = Regles::typeEtPreuve($texte);

        self::assertNotSame('Décision', $type['type'] ?? null, 'une lettre n\'est pas un jugement');
    }

    /** Une confirmation de commande qui porte ses CGV reste une confirmation de commande. */
    public function testUneConfirmationDeCommandeAvecSesCgvResteUneConfirmation(): void
    {
        $texte = "Confirmation de commande n° 1400\nDate : 20.10.2026\n\n"
            . "Conditions generales de vente applicables a la commande.\n";

        $type = Regles::typeEtPreuve($texte);

        self::assertNotNull($type);
        self::assertSame('Confirmation de commande', $type['type']);
    }

    /** Une pièce sans aucun marqueur n'est pas typée par la règle : le classeur garde un repli visible. */
    public function testUnePieceSansMarqueurNEstPasTypeeParLaRegle(): void
    {
        self::assertNull(Regles::typeEtPreuve("Karbonic Sàrl\nListe de courses\nLait, pain, café\n"));
    }
}
