<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Formulaires\WorkflowCreation;
use Ged\Socle\Validation;
use Ged\Workflows\Action;
use Ged\Workflows\Declencheur;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de CRÉATION d'un workflow (`POST /workflows/admin`) : le nom, les types de déclencheur et
 * d'action, le filtre, le champ visé, le destinataire du courriel et l'URL du webhook sont jugés par
 * des règles déclarées avant l'écriture. L'édition (`WorkflowNom`) et les règles rapides étaient
 * déjà couvertes ; ceci ferme le verbe de création.
 */
final class ValidationWorkflowCreationTest extends TestCase
{
    public function testUnWorkflowMinimalValideEstAccepte(): void
    {
        $formulaire = WorkflowCreation::depuis([
            'nom' => 'Classer les factures',
            'declencheur_type' => (string) Declencheur::AJOUT,
            'declencheur_filtre' => 'filter_has_tags',
            'action_type' => (string) Action::AFFECTATION,
            'action_champ' => 'type',
        ]);

        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame(Declencheur::AJOUT, $formulaire->declencheur_type);
        self::assertSame(Action::AFFECTATION, $formulaire->action_type);
    }

    public function testUnWorkflowSansNomEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis(['nom' => '  ']));

        self::assertFalse($resultat->estValide());
        self::assertSame(['Le champ nom est obligatoire.'], $resultat->erreurs()['nom'] ?? []);
    }

    public function testUnNomTropLongEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis(['nom' => str_repeat('a', 129)]));

        self::assertSame(
            ['Le champ nom ne doit pas dépasser 128 caractères.'],
            $resultat->erreurs()['nom'] ?? [],
        );
    }

    public function testUnTypeDeDeclencheurInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique', 'declencheur_type' => '99',
        ]));

        self::assertSame(
            ['Le champ type de déclencheur ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['declencheur_type'] ?? [],
        );
    }

    public function testUnFiltreDeDeclencheurInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique', 'declencheur_filtre' => 'filter_magique',
        ]));

        self::assertSame(
            ['Le champ filtre du déclencheur ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['declencheur_filtre'] ?? [],
        );
    }

    public function testUnTypeDActionInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique', 'action_type' => '42',
        ]));

        self::assertSame(
            ['Le champ type d’action ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['action_type'] ?? [],
        );
    }

    public function testUnChampDActionInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique',
            'action_type' => (string) Action::AFFECTATION,
            'action_champ' => 'couleur',
        ]));

        self::assertSame(
            ['Le champ champ de l’action ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['action_champ'] ?? [],
        );
    }

    public function testUnRetraitDeTitreEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique',
            'action_type' => (string) Action::RETRAIT,
            'action_champ' => 'titre',
        ]));

        self::assertSame(
            ['Le titre ne se retire pas : choisissez « Affecter » ou un autre champ.'],
            $resultat->erreurs()['action_champ'] ?? [],
        );
    }

    public function testUneActionCourrielSansDestinataireEstRefusee(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique', 'action_type' => (string) Action::COURRIEL, 'courriel_to' => '',
        ]));

        self::assertSame(
            ['Le champ destinataire du courriel est obligatoire.'],
            $resultat->erreurs()['courriel_to'] ?? [],
        );
    }

    public function testUnCourrielInvalideEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique',
            'action_type' => (string) Action::COURRIEL,
            'courriel_to' => 'pas-un-courriel',
        ]));

        self::assertSame(
            ['Le champ destinataire du courriel doit être une adresse de courriel valide.'],
            $resultat->erreurs()['courriel_to'] ?? [],
        );
    }

    public function testUneActionWebhookSansURLestRefusee(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique', 'action_type' => (string) Action::WEBHOOK, 'webhook_url' => '',
        ]));

        self::assertSame(
            ['Le champ URL du webhook est obligatoire.'],
            $resultat->erreurs()['webhook_url'] ?? [],
        );
    }

    public function testUnOrdreNonNumeriqueEstRefuse(): void
    {
        $resultat = (new Validation())->valider(WorkflowCreation::depuis([
            'nom' => 'Workflow synthétique', 'ordre' => 'premier',
        ]));

        self::assertSame(
            ['Le champ ordre doit être un nombre.'],
            $resultat->erreurs()['ordre'] ?? [],
        );
    }
}
