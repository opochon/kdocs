<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Formulaire;
use Ged\Socle\Regles\DateReelle;
use Ged\Socle\Regles\Montant;
use Ged\Socle\Validation;
use PHPUnit\Framework\TestCase;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Oracle du lot « socle Yii3, étape 3 » : les saisies passent par `Yiisoft\Validator\Validator`
 * enveloppé par `Ged\Socle\Validation`, avec des messages en FRANÇAIS et des erreurs PAR CHAMP.
 *
 * Aucun test ne touche la base : le service est pur. Les messages attendus sont ceux que lisent
 * les gabarits existants (une seule chaîne) et l'API (une carte champ → messages).
 */
final class ValidationTest extends TestCase
{
    public function testUneSaisieValideEstAcceptee(): void
    {
        $formulaire = FormulaireEssai::depuis([
            'nom' => 'Dupont',
            'courriel' => 'jean.dupont@gedv2.test',
            'date' => '2026-12-03',
            'montant' => '1250.50',
            'type' => 'facture',
            'role' => 'admin',
        ]);

        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame([], $resultat->erreurs());
        self::assertSame('', $resultat->message());
    }

    public function testUnChampObligatoireVideEstRefuseEnFrancais(): void
    {
        $resultat = (new Validation())->valider(FormulaireEssai::depuis(['nom' => '   ']));

        self::assertFalse($resultat->estValide());
        self::assertSame(['Le champ nom est obligatoire.'], $resultat->erreurs()['nom'] ?? []);
        self::assertSame('nom : Le champ nom est obligatoire.', $resultat->message());
    }

    public function testUnChampTropLongEstRefuseEnFrancais(): void
    {
        $resultat = (new Validation())->valider(FormulaireEssai::depuis(['nom' => 'Beaucoup trop long']));

        self::assertfalse($resultat->estValide());
        self::assertSame(['Le champ nom ne doit pas dépasser 8 caractères.'], $resultat->erreurs()['nom'] ?? []);
    }

    public function testUnCourrielInvalideEstRefuseEnFrancais(): void
    {
        $resultat = (new Validation())->valider(FormulaireEssai::depuis([
            'nom' => 'Dupont',
            'courriel' => 'pas-un-courriel',
        ]));

        self::assertSame(
            ['Le champ courriel doit être une adresse de courriel valide.'],
            $resultat->erreurs()['courriel'] ?? [],
        );
    }

    public function testUneDateImpossibleEstRefuseeEnFrancais(): void
    {
        $resultat = (new Validation())->valider(FormulaireEssai::depuis([
            'nom' => 'Dupont',
            'date' => '2026-02-30',
        ]));

        self::assertSame(['Le champ date doit être une date réelle (AAAA-MM-JJ).'], $resultat->erreurs()['date'] ?? []);
    }

    public function testUnMontantNonNumeriqueEstRefuseEnFrancais(): void
    {
        $resultat = (new Validation())->valider(FormulaireEssai::depuis([
            'nom' => 'Dupont',
            'montant' => 'mille francs',
        ]));

        self::assertSame(['Le champ montant doit être un nombre.'], $resultat->erreurs()['montant'] ?? []);
    }

    public function testUneValeurHorsListeEstRefuseeEnFrancais(): void
    {
        $resultat = (new Validation())->valider(FormulaireEssai::depuis([
            'nom' => 'Dupont',
            'type' => 'type-invente',
        ]));

        self::assertSame(
            ['Le champ type ne fait pas partie des valeurs autorisées.'],
            $resultat->erreurs()['type'] ?? [],
        );
    }

    public function testUnIdentifiantInexistantEstRefuseEnFrancais(): void
    {
        $resultat = (new Validation())->valider(FormulaireEssai::depuis([
            'nom' => 'Dupont',
            'role' => 'role-invente',
        ]));

        self::assertSame(['Le champ role n’existe pas.'], $resultat->erreurs()['role'] ?? []);
    }

    public function testPlusieursErreursSontRenduesParChampSansEcraserLesAutres(): void
    {
        $resultat = (new Validation())->valider(FormulaireEssai::depuis([
            'courriel' => 'pas-un-courriel',
            'montant' => 'xxx',
        ]));

        self::assertArrayHasKey('nom', $resultat->erreurs());
        self::assertArrayHasKey('courriel', $resultat->erreurs());
        self::assertArrayHasKey('montant', $resultat->erreurs());
        self::assertStringContainsString('nom : ', $resultat->message());
        self::assertStringContainsString('courriel : ', $resultat->message());
        self::assertStringContainsString('montant : ', $resultat->message());
    }
}

/** Objet de formulaire de l'oracle : attributs PHP, libellés français, et une règle dynamique (existence). */
final class FormulaireEssai extends Formulaire
{
    #[Required]
    #[Length(max: 8)]
    public string $nom = '';

    #[Email(skipOnEmpty: true)]
    public string $courriel = '';

    #[DateReelle(skipOnEmpty: true)]
    public ?string $date = null;

    #[Montant(skipOnEmpty: true)]
    public ?string $montant = null;

    #[In(['facture', 'contrat'], skipOnEmpty: true)]
    public string $type = '';

    public string $role = '';

    private const LIBELLES = [
        'nom' => 'nom',
        'courriel' => 'courriel',
        'date' => 'date',
        'montant' => 'montant',
        'type' => 'type',
        'role' => 'role',
    ];

    /** @param array<string, mixed> $corps */
    public static function depuis(array $corps): self
    {
        $formulaire = new self();
        foreach (self::LIBELLES as $cle => $libelle) {
            if (array_key_exists($cle, $corps)) {
                $formulaire->{$cle} = (string) $corps[$cle];
            }
        }

        return $formulaire;
    }

    /** @return array<string, string> */
    public function getValidationPropertyLabels(): array
    {
        return self::LIBELLES;
    }

    /** @return array<string, list<object>> */
    protected function reglesDynamiques(): array
    {
        return [
            'role' => [Validation::existe(
                static fn (mixed $valeur): bool => in_array($valeur, ['admin', 'utilisateur'], true),
                'Le champ role n’existe pas.',
            )],
        ];
    }
}
