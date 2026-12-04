<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientIaNul;
use Ged\Classement\Evaluation;
use Ged\Ingestion\Ocr\TexteNatifPdf;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Porte v3 du classement : le banc `tests/corpus/classement-eval/` (65 PDF synthétiques) doit tenir les
 * cibles mesurées. Le test échoue si une exactitude repasse sous la cible, si un titre redevient
 * purement numérique, ou si un document classé sans contrôle est faux.
 *
 * Aucune donnée réelle, aucun appel réseau : le mode IA utilise la vérité du corpus.
 */
final class EvaluationClassementTest extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testLeBancReglesAtteintLesCiblesV3(): void
    {
        $mesure = $this->mesurer(new ClientIaNul());

        self::assertGreaterThanOrEqual(40, $mesure['documents'], 'au moins 40 PDF synthétiques');
        self::assertGreaterThanOrEqual(0.90, $mesure['type']['taux'], 'type ≥ 90 %');
        self::assertGreaterThanOrEqual(0.85, $mesure['emetteur']['taux'], 'émetteur ≥ 85 %');
        self::assertGreaterThanOrEqual(0.90, $mesure['date']['taux'], 'date ≥ 90 %');
        self::assertSame($mesure['titre']['total'], $mesure['titre']['non_numeriques'], 'aucun titre purement numérique');
        self::assertSame(0, $mesure['erreurs_parmi_valides'], 'aucune erreur validée sans contrôle');
    }

    public function testLeBancIaSimuleeNeValideAucuneErreurEtNeDescendPas(): void
    {
        $attendu = $this->evaluation(new ClientIaNul())->attendu();
        $mesure = $this->mesurer(Evaluation::clientSimule($attendu['pieces']));

        self::assertGreaterThanOrEqual(0.90, $mesure['type']['taux'], 'type ≥ 90 %');
        self::assertGreaterThanOrEqual(0.85, $mesure['emetteur']['taux'], 'émetteur ≥ 85 %');
        self::assertGreaterThanOrEqual(0.90, $mesure['date']['taux'], 'date ≥ 90 %');
        self::assertSame($mesure['titre']['total'], $mesure['titre']['non_numeriques'], 'aucun titre purement numérique');
        self::assertSame(0, $mesure['erreurs_parmi_valides'], '0 erreur parmi les classés sans contrôle');
        // Mesure d'avant le lot : 32/65 (49,2 %). La justesse ne doit pas se payer par moins d'automatisme.
        self::assertGreaterThanOrEqual(0.49, $mesure['taux_valide'], 'le taux de classé sans contrôle ne descend pas');
    }

    /** @return array{type:array{ok:int,total:int,taux:float}, emetteur:array{ok:int,total:int,taux:float}, date:array{ok:int,total:int,taux:float}, titre:array{non_numeriques:int,total:int}, erreurs_parmi_valides:int, taux_valide:float, documents:int} */
    private function mesurer(\Ged\Classement\ClientIa $client): array
    {
        return $this->evaluation($client)->mesurer();
    }

    private function evaluation(\Ged\Classement\ClientIa $client): Evaluation
    {
        $corpus = dirname(__DIR__, 2) . '/corpus/classement-eval';

        return new Evaluation($corpus, $this->classeur($client), static function (string $pdf): string {
            $lecture = (new TexteNatifPdf())->lireFichier($pdf);
            if ($lecture === null) {
                throw new RuntimeException('pdftotext indisponible ou PDF illisible : ' . $pdf);
            }

            return implode("\f", $lecture);
        });
    }
}
