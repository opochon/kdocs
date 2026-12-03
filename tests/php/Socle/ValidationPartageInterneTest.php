<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Formulaires\PartageInterne;
use Ged\Socle\Validation;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du partage INTERNE (écran fiche document) : le formulaire déclare ses règles au lieu de
 * laisser le contrôleur convertir des chaînes en entiers puis laisser le service refuser.
 *
 * Le partage externe était déjà jugé par `PartageExterne` ; ce test couvre l'autre verbe de la
 * même famille (`POST /documents/{id}/partages`) : destinataire (compte ou groupe) existant,
 * identifiant positif, ou révocation d'un partage existant.
 */
final class ValidationPartageInterneTest extends TestCase
{
    public function testUnPartageInterneValideEstAccepte(): void
    {
        $formulaire = PartageInterne::depuis(
            ['action' => 'interne', 'cible_type' => 'compte', 'cible' => '12'],
            static fn (string $type, int $cible): bool => $type === 'compte' && $cible === 12,
        );

        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame('compte', $formulaire->cible_type);
        self::assertSame(12, $formulaire->cible);
    }

    public function testUneActionInconnueEstRefusee(): void
    {
        $resultat = (new Validation())->valider(PartageInterne::depuis(['action' => 'transférer']));

        self::assertFalse($resultat->estValide());
        self::assertSame(
            ['Le champ action ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['action'] ?? [],
        );
    }

    public function testUnPartageInterneSansTypeDeDestinataireEstRefuse(): void
    {
        $resultat = (new Validation())->valider(PartageInterne::depuis([
            'action' => 'interne', 'cible_type' => '', 'cible' => '12',
        ]));

        self::assertSame(
            ['Le champ type de destinataire est obligatoire.'],
            $resultat->erreurs()['cible_type'] ?? [],
        );
    }

    public function testUnTypeDeDestinataireHorsListeEstRefuse(): void
    {
        $resultat = (new Validation())->valider(PartageInterne::depuis([
            'action' => 'interne', 'cible_type' => 'équipe', 'cible' => '12',
        ]));

        self::assertSame(
            ['Le champ type de destinataire ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['cible_type'] ?? [],
        );
    }

    public function testUnDestinataireSansIdentifiantPositifEstRefuse(): void
    {
        $resultat = (new Validation())->valider(PartageInterne::depuis([
            'action' => 'interne', 'cible_type' => 'compte', 'cible' => 'zéro',
        ]));

        self::assertSame(
            ['Le champ destinataire doit être supérieur ou égal à 1.'],
            $resultat->erreurs()['cible'] ?? [],
        );
    }

    public function testUnDestinataireInexistantEstRefuse(): void
    {
        $resultat = (new Validation())->valider(PartageInterne::depuis(
            ['action' => 'interne', 'cible_type' => 'groupe', 'cible' => '99'],
            static fn (string $type, int $cible): bool => false,
        ));

        self::assertSame(
            ['Le destinataire demandé n’existe pas.'],
            $resultat->erreurs()['cible'] ?? [],
        );
    }

    public function testUneRevocationValideEstAcceptee(): void
    {
        $formulaire = PartageInterne::depuis(
            ['action' => 'revoquer', 'partage' => '7'],
            null,
            static fn (int $partage): bool => $partage === 7,
        );

        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame(7, $formulaire->partage);
    }

    public function testUneRevocationSansIdentifiantEstRefusee(): void
    {
        $resultat = (new Validation())->valider(PartageInterne::depuis([
            'action' => 'revoquer', 'partage' => '0',
        ]));

        self::assertSame(
            ['Le champ partage doit être supérieur ou égal à 1.'],
            $resultat->erreurs()['partage'] ?? [],
        );
    }
}
