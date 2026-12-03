<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Formulaires\EmplacementSaisie;
use Ged\Socle\Validation;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des EMPLACEMENTS de classement de l'écran Application : nom et chemin obligatoires à la
 * création, identifiant existant pour changer le chemin ou l'état, état dans une liste fermée.
 */
final class ValidationEmplacementTest extends TestCase
{
    public function testUnEmplacementValideEstAccepte(): void
    {
        $formulaire = EmplacementSaisie::depuis([
            'action' => 'ajouter', 'nom' => 'Clients', 'chemin' => 'Clients/{annee}',
        ]);
        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame('Clients/{annee}', $formulaire->chemin);
    }

    public function testUnEmplacementSansNomEstRefuse(): void
    {
        $resultat = (new Validation())->valider(EmplacementSaisie::depuis([
            'action' => 'ajouter', 'nom' => '', 'chemin' => 'Clients',
        ]));

        self::assertSame(['Le champ nom est obligatoire.'], $resultat->erreurs()['nom'] ?? []);
    }

    public function testUnEmplacementSansCheminEstRefuse(): void
    {
        $resultat = (new Validation())->valider(EmplacementSaisie::depuis([
            'action' => 'ajouter', 'nom' => 'Clients', 'chemin' => ' ',
        ]));

        self::assertSame(['Le champ chemin est obligatoire.'], $resultat->erreurs()['chemin'] ?? []);
    }

    public function testUneActionDEmplacementInconnueEstRefusee(): void
    {
        $resultat = (new Validation())->valider(EmplacementSaisie::depuis(['action' => 'supprimer']));

        self::assertSame(
            ['Le champ action ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['action'] ?? [],
        );
    }

    public function testUnEmplacementInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(EmplacementSaisie::depuis(
            ['action' => 'chemin', 'id' => '99', 'chemin' => 'Clients'],
            static fn (int $id): bool => false,
        ));

        self::assertSame(['L’emplacement demandé n’existe pas.'], $resultat->erreurs()['id'] ?? []);
    }

    public function testUneActivationSansNomEstAcceptee(): void
    {
        $formulaire = EmplacementSaisie::depuis(
            ['action' => 'actif', 'id' => '3', 'nom' => '', 'valeur' => '0'],
            static fn (int $id): bool => $id === 3,
        );
        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame('0', $formulaire->valeur);
    }

    public function testUnEtatHorsListeEstRefuse(): void
    {
        $resultat = (new Validation())->valider(EmplacementSaisie::depuis([
            'action' => 'actif', 'id' => '3', 'valeur' => 'peut-être',
        ]));

        self::assertSame(
            ['Le champ état ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['valeur'] ?? [],
        );
    }
}
