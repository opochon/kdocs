<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Formulaires\VueReglages;
use Ged\Socle\Validation;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des RÉGLAGES d'une vue enregistrée (`POST /vues/{id}`) : les mêmes listes fermées et les
 * mêmes bornes que `Vues`, déclarées dans le formulaire au lieu d'être découvertes par exception
 * du service. La création d'une vue était déjà jugée par `VueNom` ; ceci couvre le second verbe.
 */
final class ValidationVuesReglagesTest extends TestCase
{
    public function testDesReglagesValidesSontAcceptes(): void
    {
        $formulaire = VueReglages::depuis([
            'display_fields' => ['title', 'created'],
            'display_mode' => 'table',
            'page_size' => '50',
            'sort_field' => 'title',
            'show_in_sidebar' => '1',
        ]);

        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame(['title', 'created'], $formulaire->display_fields);
        self::assertSame('table', $formulaire->display_mode);
        self::assertSame('50', $formulaire->page_size);
    }

    public function testUnChampAfficheInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(VueReglages::depuis([
            'display_fields' => ['title', 'prix_imaginaire'],
        ]));

        self::assertFalse($resultat->estValide());
        self::assertSame(
            ['Le champ « prix_imaginaire » ne fait pas partie des champs affichables autorisés.'],
            $resultat->erreurs()['display_fields'] ?? [],
        );
    }

    public function testUnModeDAffichageInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(VueReglages::depuis(['display_mode' => 'mosaïque']));

        self::assertSame(
            ['Le champ mode d’affichage ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['display_mode'] ?? [],
        );
    }

    public function testUneTailleDePageHorsBornesEstRefusee(): void
    {
        $resultat = (new Validation())->valider(VueReglages::depuis(['page_size' => '5']));

        self::assertSame(
            ['Le champ taille de page doit être supérieur ou égal à 10.'],
            $resultat->erreurs()['page_size'] ?? [],
        );
    }

    public function testUneTailleDePageNonNumeriqueEstRefusee(): void
    {
        $resultat = (new Validation())->valider(VueReglages::depuis(['page_size' => 'cinquante']));

        self::assertSame(
            ['Le champ taille de page doit être un nombre.'],
            $resultat->erreurs()['page_size'] ?? [],
        );
    }

    public function testUnChampDeTriTropLongEstRefuse(): void
    {
        $resultat = (new Validation())->valider(VueReglages::depuis(['sort_field' => str_repeat('a', 65)]));

        self::assertSame(
            ['Le champ champ de tri ne doit pas dépasser 64 caractères.'],
            $resultat->erreurs()['sort_field'] ?? [],
        );
    }
}
