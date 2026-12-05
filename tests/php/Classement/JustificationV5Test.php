<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientIa;
use Ged\Classement\ClientIaNul;
use Ged\Classement\ClasseurGed;
use Ged\Classement\Habitudes;
use Ged\Classement\Regles;
use Ged\Classement\ReponseIa;
use PHPUnit\Framework\TestCase;

/**
 * Oracles de la justification par champ (point 3 de la mission v5) : une pièce qui reste dans
 * « À traiter » doit pouvoir montrer, pour chaque champ proposé, la source ET le passage de la pièce
 * qui le porte. Le passage est toujours un extrait réel du texte, jamais un libellé inventé.
 */
final class JustificationV5Test extends TestCase
{
    use SupportClassement;

    private const ENTETE = "Papeterie des Sapins Fictive SA\nRue du Marche 12\n2300 La Chaux-de-Fonds\n";
    private const CORPS = "FACTURE N° PS-2026-101\nDate : 05.01.2026\nTotal TTC CHF 700.38\n";

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testChaqueChampProposePorteSonPassageDansLaPiece(): void
    {
        $texte = self::ENTETE . self::CORPS;

        $r = $this->classeur()->proposer($texte, ['facture' => ['amount' => 700.38]], 'courrier (p. 1).pdf');

        self::assertFalse($r['valide'], 'sans IA corroborante, la pièce reste à contrôler');
        self::assertArrayHasKey('justifications', $r);
        $justifications = $r['justifications'];
        self::assertSame(['type', 'emetteur', 'date', 'titre', 'montant'], array_keys($justifications),
            'les cinq champs publiés portent une justification');

        foreach ($justifications as $champ => $justification) {
            self::assertArrayHasKey('source', $justification, 'la source du champ ' . $champ . ' est nommée');
            self::assertArrayHasKey('passage', $justification, 'le passage du champ ' . $champ . ' est nommé');
            $passage = (string) $justification['passage'];
            self::assertNotSame('', $passage);
            self::assertLessThanOrEqual(160, mb_strlen($passage), 'un passage reste court');
            self::assertStringContainsString(Regles::normaliser($passage), Regles::normaliser($texte),
                'le passage est un extrait réel de la pièce, jamais un libellé fabriqué');
        }

        self::assertStringContainsString('FACTURE', (string) $justifications['type']['passage']);
        self::assertStringContainsString('Papeterie des Sapins Fictive SA', (string) $justifications['emetteur']['passage']);
        self::assertStringContainsString('05.01.2026', (string) $justifications['date']['passage']);
        self::assertStringContainsString('PS-2026-101', (string) $justifications['titre']['passage']);
        self::assertStringContainsString('700.38', (string) $justifications['montant']['passage']);
        self::assertSame('regle', $justifications['emetteur']['source']);
        self::assertSame('regle', $justifications['date']['source']);
    }

    public function testLaRaisonNommeLeChampEtSonPassage(): void
    {
        $texte = self::ENTETE . self::CORPS;

        $r = $this->classeur()->proposer($texte, [], 'facture.pdf');

        self::assertFalse($r['valide']);
        self::assertStringContainsString('passage', (string) $r['raison'],
            'la raison d’un « à contrôler » cite le passage qui l’a produite');
        self::assertStringContainsString('FACTURE', (string) $r['raison']);
    }

    public function testUnChampSansValeurNAPasDePassageInvente(): void
    {
        $texte = self::ENTETE . "FACTURE N° PS-2026-101\nTotal TTC CHF 700.38\n";

        $r = $this->classeur()->proposer($texte, [], 'facture.pdf');

        self::assertNull($r['date'], 'aucune date lisible ne doit être devinée');
        self::assertArrayNotHasKey('date', $r['justifications'],
            'un champ vide n’a pas de passage : mieux vaut rien qu’une justification inventée');
    }

    public function testUnePieceValideePorteAussiSesJustifications(): void
    {
        $texte = self::ENTETE . self::CORPS;
        $ia = $this->iaSimule(new ReponseIa('Facture', 'Papeterie des Sapins Fictive SA', 'Facture PS-2026-101',
            '2026-01-05', 700.38, [], 0.95, 'simule'));

        $r = $this->classeur($ia)->proposer($texte, [], 'facture.pdf');

        self::assertTrue($r['valide']);
        self::assertNull($r['raison']);
        self::assertSame('ia', $r['justifications']['type']['source']);
        self::assertStringContainsString('FACTURE', (string) $r['justifications']['type']['passage']);
    }

    private function classeur(?ClientIa $ia = null): ClasseurGed
    {
        return new ClasseurGed($this->config, $this->pdo, $ia ?? new ClientIaNul(), new Habitudes($this->pdo));
    }

    /** Client IA simulé local au fichier : aucun réseau, réponse figée. */
    private function iaSimule(?ReponseIa $reponse): ClientIa
    {
        return new class ($reponse) implements ClientIa {
            public function __construct(private readonly ?ReponseIa $reponse)
            {
            }

            public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
            {
                return $this->reponse;
            }

            public function aExpire(): bool
            {
                return false;
            }

            public function disponible(): bool
            {
                return true;
            }

            public function modele(): string
            {
                return 'simule';
            }
        };
    }
}
