<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Formulaires\FicheDocument;
use Ged\Socle\Formulaires\PartageExterne;
use Ged\Socle\Formulaires\ReglagesSaisie;
use Ged\Socle\Formulaires\VueNom;
use Ged\Socle\Formulaires\WorkflowNom;
use Ged\Socle\Validation;
use PHPUnit\Framework\TestCase;

/**
 * Oracles du lot « socle Yii3, étape 3 » pour la FICHE DOCUMENT, le PARTAGE, les RÉGLAGES, les
 * VUES et les WORKFLOWS. Le service est pur : on juge l'objet de formulaire, sans base ni fichier.
 *
 * Chaque refus porte le nom français du champ et la cause exacte ; une saisie valide ne produit
 * aucune erreur (la validation ne modifie jamais la donnée).
 */
final class ValidationFicheDocumentTest extends TestCase
{
    public function testUneFicheCompleteEtValideEstAcceptee(): void
    {
        $resultat = (new Validation())->valider(FicheDocument::depuis([
            'titre' => 'Facture 2026-001',
            'type' => 'Facture',
            'emetteur' => 'Atelier Fictif SA',
            'date' => '2026-12-03',
            'montant' => '1250.50',
        ]));

        self::assertTrue($resultat->estValide(), $resultat->message());
    }

    public function testUneFicheSansTypeEstRefusee(): void
    {
        $resultat = (new Validation())->valider(FicheDocument::depuis(['titre' => 'Sans type']));

        self::assertSame(['Le champ type est obligatoire.'], $resultat->erreurs()['type'] ?? []);
    }

    public function testUneDateImpossibleSurLaFicheEstRefusee(): void
    {
        $resultat = (new Validation())->valider(FicheDocument::depuis([
            'type' => 'Facture', 'date' => '2026-02-30',
        ]));

        self::assertSame(['Le champ date doit être une date réelle (AAAA-MM-JJ).'], $resultat->erreurs()['date'] ?? []);
    }

    public function testUnMontantNonNumeriqueSurLaFicheEstRefuse(): void
    {
        $resultat = (new Validation())->valider(FicheDocument::depuis([
            'type' => 'Facture', 'montant' => 'mille francs',
        ]));

        self::assertSame(['Le champ montant doit être un nombre.'], $resultat->erreurs()['montant'] ?? []);
    }

    public function testUnTitreTropLongSurLaFicheEstRefuse(): void
    {
        $resultat = (new Validation())->valider(FicheDocument::depuis([
            'type' => 'Facture', 'titre' => str_repeat('t', 513),
        ]));

        self::assertSame(['Le champ titre ne doit pas dépasser 512 caractères.'], $resultat->erreurs()['titre'] ?? []);
    }

    public function testUnPartageExterneSansDateEstRefuse(): void
    {
        $resultat = (new Validation())->valider(PartageExterne::depuis([]));

        self::assertSame(['Le champ date d’expiration est obligatoire.'], $resultat->erreurs()['expiration'] ?? []);
    }

    public function testUnPartageExterneAvecUneDateImpossibleEstRefuse(): void
    {
        $resultat = (new Validation())->valider(PartageExterne::depuis(['expiration' => '2026-02-30']));

        self::assertSame(
            ['Le champ date d’expiration doit être une date réelle (AAAA-MM-JJ).'],
            $resultat->erreurs()['expiration'] ?? [],
        );
    }

    public function testUnPartageExterneAvecUneDatePasseeEstRefuse(): void
    {
        $resultat = (new Validation())->valider(PartageExterne::depuis(['expiration' => '2020-01-01']));

        self::assertSame(['Le champ date d’expiration doit être une date future.'], $resultat->erreurs()['expiration'] ?? []);
    }

    public function testUnPartageExterneFuturEstAccepte(): void
    {
        $resultat = (new Validation())->valider(PartageExterne::depuis(['expiration' => '2030-01-01']));

        self::assertTrue($resultat->estValide(), $resultat->message());
    }

    public function testUneLangueHorsListeDansLesReglagesEstRefusee(): void
    {
        $resultat = (new Validation())->valider(ReglagesSaisie::depuis([
            'section' => 'reglages-generaux', 'langue' => 'es',
        ]));

        self::assertSame(
            ['Le champ langue ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['langue'] ?? [],
        );
    }

    public function testUnThemeHorsListeDansLesReglagesEstRefuse(): void
    {
        $resultat = (new Validation())->valider(ReglagesSaisie::depuis(['theme' => 'bleu-nuit']));

        self::assertSame(
            ['Le champ thème ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['theme'] ?? [],
        );
    }

    public function testUneTailleDePageNulleEstRefusee(): void
    {
        $resultat = (new Validation())->valider(ReglagesSaisie::depuis(['taille_page' => '0']));

        self::assertSame(['Le champ taille de page doit être supérieur ou égal à 1.'], $resultat->erreurs()['taille_page'] ?? []);
    }

    public function testDesReglagesValidesSontAcceptes(): void
    {
        $resultat = (new Validation())->valider(ReglagesSaisie::depuis([
            'section' => 'reglages-generaux', 'langue' => 'fr', 'theme' => 'sombre', 'taille_page' => '50',
        ]));

        self::assertTrue($resultat->estValide(), $resultat->message());
    }

    public function testUnNomDeVueVideEstRefuse(): void
    {
        $resultat = (new Validation())->valider(VueNom::depuis(['nom' => ' ']));

        self::assertSame(['Le champ nom est obligatoire.'], $resultat->erreurs()['nom'] ?? []);
    }

    public function testUnNomDeVueTropLongEstRefuse(): void
    {
        $resultat = (new Validation())->valider(VueNom::depuis(['nom' => str_repeat('v', 101)]));

        self::assertSame(['Le champ nom ne doit pas dépasser 100 caractères.'], $resultat->erreurs()['nom'] ?? []);
    }

    public function testUnNomDeWorkflowTropLongEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowNom::depuis(['nom' => str_repeat('w', 129)]));

        self::assertSame(['Le champ nom ne doit pas dépasser 128 caractères.'], $resultat->erreurs()['nom'] ?? []);
    }
}
