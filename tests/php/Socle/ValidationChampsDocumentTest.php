<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Formulaires\ChampsDocument;
use Ged\Socle\Validation;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des VALEURS des champs personnalisés d'un document : tout est jugé avant la première
 * écriture (document existant, clé du type, valeur conforme à la nature). Une valeur vide efface,
 * donc n'est pas jugée.
 */
final class ValidationChampsDocumentTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function definitions(): array
    {
        return [
            'reference' => ['cle' => 'reference', 'nature' => 'texte', 'options' => []],
            'date_facture' => ['cle' => 'date_facture', 'nature' => 'date', 'options' => []],
            'montant_ht' => ['cle' => 'montant_ht', 'nature' => 'montant', 'options' => []],
            'pays' => ['cle' => 'pays', 'nature' => 'liste', 'options' => ['Suisse', 'France']],
        ];
    }

    public function testDesValeursValidesSontAcceptees(): void
    {
        $formulaire = ChampsDocument::depuis(
            ['doc' => '12', 'champ' => [
                'reference' => 'FAC-2026-001',
                'date_facture' => '2026-12-03',
                'montant_ht' => '1250.50',
                'pays' => 'Suisse',
            ]],
            $this->definitions(),
            static fn (int $id): bool => $id === 12,
        );

        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
        self::assertSame('FAC-2026-001', $formulaire->champ['reference']);
    }

    public function testUnDocumentSansIdentifiantEstRefuse(): void
    {
        $resultat = (new Validation())->valider(ChampsDocument::depuis(
            ['doc' => '0', 'champ' => []], $this->definitions(),
        ));

        self::assertSame(
            ['Le champ document doit être supérieur ou égal à 1.'],
            $resultat->erreurs()['doc'] ?? [],
        );
    }

    public function testUnDocumentInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(ChampsDocument::depuis(
            ['doc' => '99', 'champ' => []],
            $this->definitions(),
            static fn (int $id): bool => false,
        ));

        self::assertSame(['Le document demandé n’existe pas.'], $resultat->erreurs()['doc'] ?? []);
    }

    public function testUnChampInconnuEstRefuse(): void
    {
        $resultat = (new Validation())->valider(ChampsDocument::depuis(
            ['doc' => '12', 'champ' => ['couleur' => 'bleu']], $this->definitions(),
        ));

        self::assertSame(
            ['Le champ « couleur » n’existe pas pour ce type de document.'],
            $resultat->erreurs()['champ'] ?? [],
        );
    }

    public function testUnTexteTropLongEstRefuse(): void
    {
        $resultat = (new Validation())->valider(ChampsDocument::depuis(
            ['doc' => '12', 'champ' => ['reference' => str_repeat('a', 501)]], $this->definitions(),
        ));

        self::assertSame(
            ['champ texte : 500 caractères au plus'],
            $resultat->erreurs()['champ'] ?? [],
        );
    }

    public function testUneDateImpossibleEstRefusee(): void
    {
        $resultat = (new Validation())->valider(ChampsDocument::depuis(
            ['doc' => '12', 'champ' => ['date_facture' => '2026-02-30']], $this->definitions(),
        ));

        self::assertSame(
            ['champ date : « 2026-02-30 » n’est pas une date AAAA-MM-JJ valide'],
            $resultat->erreurs()['champ'] ?? [],
        );
    }

    public function testUnMontantNonNumeriqueEstRefuse(): void
    {
        $resultat = (new Validation())->valider(ChampsDocument::depuis(
            ['doc' => '12', 'champ' => ['montant_ht' => 'mille francs']], $this->definitions(),
        ));

        self::assertSame(
            ['champ montant : « mille francs » n’est pas un nombre'],
            $resultat->erreurs()['champ'] ?? [],
        );
    }

    public function testUneValeurHorsListeEstRefusee(): void
    {
        $resultat = (new Validation())->valider(ChampsDocument::depuis(
            ['doc' => '12', 'champ' => ['pays' => 'Italie']], $this->definitions(),
        ));

        self::assertSame(
            ['champ liste : « Italie » n’est pas dans les options (Suisse, France)'],
            $resultat->erreurs()['champ'] ?? [],
        );
    }

    public function testUneValeurVideEstAccepteePourEffacerLeChamp(): void
    {
        $formulaire = ChampsDocument::depuis(
            ['doc' => '12', 'champ' => ['reference' => '', 'pays' => '   ']], $this->definitions(),
        );
        $resultat = (new Validation())->valider($formulaire);

        self::assertTrue($resultat->estValide(), $resultat->message());
    }
}
