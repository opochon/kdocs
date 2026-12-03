<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Formulaires\ListeNom;
use Ged\Socle\Formulaires\ListeValeur;
use Ged\Socle\Validation;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des LISTES DE VALEURS des métadonnées : la liste et ses valeurs étaient jugées seulement
 * par des exceptions du service. Les règles sont désormais déclarées (action fermée, nom/libellé
 * obligatoire et borné, identifiants existants) et les actions d'activation n'exigent pas de nom.
 */
final class ValidationListesMetadonneesTest extends TestCase
{
    public function testUneListeValideEstAcceptee(): void
    {
        $formulaire = ListeNom::depuis(['action' => 'ajouter', 'nom' => 'Pays']);
        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame('Pays', $formulaire->nom);
    }

    public function testUneListeSansNomEstRefusee(): void
    {
        $resultat = (new Validation())->valider(ListeNom::depuis(['action' => 'ajouter', 'nom' => '   ']));

        self::assertSame(['Le champ nom est obligatoire.'], $resultat->erreurs()['nom'] ?? []);
    }

    public function testUnNomDeListeTropLongEstRefuse(): void
    {
        $resultat = (new Validation())->valider(ListeNom::depuis([
            'action' => 'ajouter', 'nom' => str_repeat('a', 101),
        ]));

        self::assertSame(
            ['Le champ nom ne doit pas dépasser 100 caractères.'],
            $resultat->erreurs()['nom'] ?? [],
        );
    }

    public function testUneActionDeListeInconnueEstRefusee(): void
    {
        $resultat = (new Validation())->valider(ListeNom::depuis(['action' => 'supprimer', 'id' => '1']));

        self::assertSame(
            ['Le champ action ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['action'] ?? [],
        );
    }

    public function testUneListeInconnueEstRefuseeAuRenommage(): void
    {
        $resultat = (new Validation())->valider(ListeNom::depuis(
            ['action' => 'renommer', 'id' => '99', 'nom' => 'Nouveau nom'],
            static fn (int $id): bool => false,
        ));

        self::assertSame(['La liste demandée n’existe pas.'], $resultat->erreurs()['id'] ?? []);
    }

    public function testUneActivationSansNomEstAcceptee(): void
    {
        $formulaire = ListeNom::depuis(
            ['action' => 'activer', 'id' => '3', 'nom' => ''],
            static fn (int $id): bool => $id === 3,
        );
        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame(3, $formulaire->id);
    }

    public function testUneValeurDeListeValideEstAcceptee(): void
    {
        $formulaire = ListeValeur::depuis(
            ['action' => 'ajouter', 'liste' => '2', 'libelle' => 'Suisse'],
            static fn (int $id): bool => $id === 2,
        );
        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame(2, $formulaire->liste);
        self::assertSame('Suisse', $formulaire->libelle);
    }

    public function testUneValeurSansLibelleEstRefusee(): void
    {
        $resultat = (new Validation())->valider(ListeValeur::depuis([
            'action' => 'ajouter', 'liste' => '2', 'libelle' => ' ',
        ]));

        self::assertSame(['Le champ libellé est obligatoire.'], $resultat->erreurs()['libelle'] ?? []);
    }

    public function testUnLibelleTropLongEstRefuse(): void
    {
        $resultat = (new Validation())->valider(ListeValeur::depuis([
            'action' => 'ajouter', 'liste' => '2', 'libelle' => str_repeat('a', 201),
        ]));

        self::assertSame(
            ['Le champ libellé ne doit pas dépasser 200 caractères.'],
            $resultat->erreurs()['libelle'] ?? [],
        );
    }

    public function testUneListeInconnueEstRefuseePourUneValeur(): void
    {
        $resultat = (new Validation())->valider(ListeValeur::depuis(
            ['action' => 'ajouter', 'liste' => '99', 'libelle' => 'Suisse'],
            static fn (int $id): bool => false,
        ));

        self::assertSame(['La liste demandée n’existe pas.'], $resultat->erreurs()['liste'] ?? []);
    }

    public function testUneValeurInconnueEstRefuseeAuRetrait(): void
    {
        $resultat = (new Validation())->valider(ListeValeur::depuis(
            ['action' => 'retirer', 'liste' => '2', 'valeur' => '8'],
            static fn (int $id): bool => true,
            static fn (int $liste, int $valeur): bool => false,
        ));

        self::assertSame(
            ['La valeur demandée n’existe pas dans cette liste.'],
            $resultat->erreurs()['valeur'] ?? [],
        );
    }

    public function testUnRetraitSansLibelleEstAccepte(): void
    {
        $formulaire = ListeValeur::depuis(
            ['action' => 'retirer', 'liste' => '2', 'valeur' => '8', 'libelle' => ''],
            static fn (int $id): bool => true,
            static fn (int $liste, int $valeur): bool => true,
        );
        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
    }
}
