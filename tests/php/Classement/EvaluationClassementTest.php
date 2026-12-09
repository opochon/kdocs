<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientIaNul;
use Ged\Classement\Evaluation;
use Ged\Contrats\Classeur;
use Ged\Ingestion\Ocr\TexteNatifPdf;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Porte v3 du classement : le banc `tests/corpus/classement-eval/` (65 PDF synthétiques) doit tenir les
 * cibles mesurées. Le test échoue si une exactitude repasse sous la cible, si un titre redevient
 * purement numérique, ou si un document classé sans contrôle est faux.
 *
 * Aucune donnée réelle, aucun appel réseau : le mode IA utilise la vérité du corpus.
 */
#[Group('lent')]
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
        self::assertGreaterThanOrEqual(0.90, $mesure['titre_exact'] / $mesure['titre']['total'], 'titre tiré du contenu ≥ 90 %');
        self::assertSame(0, $mesure['erreurs_parmi_valides'], 'aucune erreur validée sans contrôle');
        self::assertSame(0.0, $mesure['taux_erreurs_parmi_valides'], 'aucun taux d\'erreur parmi les validés');
    }

    /**
     * Le banc doit garder les mises en page qui ont fait échouer la lecture sur le papier réel :
     * facture en colonnes (titre dans une cellule), mot coupé en fin de ligne, CGV longue sur
     * plusieurs pages, lettre avec en-tête d'expéditeur ET bloc destinataire. Sans ces pièces, le
     * 100 % mesurerait un corpus trop propre.
     */
    public function testLeBancCouvreLesMisesEnPageReelles(): void
    {
        $textes = array_map(
            static fn (array $piece): string => (string) $piece['texte'],
            $this->evaluation(new ClientIaNul())->attendu()['pieces'],
        );

        self::assertTrue((bool) array_filter($textes, static fn (string $t): bool => str_contains($t, '|')
            && preg_match('/\|[^|\r\n]*facture/iu', $t) === 1), 'une facture en colonnes (titre dans une cellule)');
        self::assertTrue((bool) array_filter($textes, static fn (string $t): bool => preg_match('/[a-zéè]-[ \t]*\R/iu', $t) === 1),
            'un mot coupé en fin de ligne');
        self::assertTrue((bool) array_filter($textes, static fn (string $t): bool => count(preg_split('/\R/', $t) ?: []) >= 52),
            'une CGV longue (plus d’une page)');
        self::assertTrue((bool) array_filter($textes, static fn (string $t): bool => preg_match('/^Madame|^Monsieur/mu', $t) === 1
            && preg_match('/^Objet\s*:/mu', $t) === 1), 'une lettre avec bloc destinataire');
    }

    public function testLeBancIaSimuleeNeValideAucuneErreurEtNeDescendPas(): void
    {
        $attendu = $this->evaluation(new ClientIaNul())->attendu();
        $mesure = $this->mesurer(Evaluation::clientSimule($attendu['pieces']));

        self::assertGreaterThanOrEqual(0.90, $mesure['type']['taux'], 'type ≥ 90 %');
        self::assertGreaterThanOrEqual(0.85, $mesure['emetteur']['taux'], 'émetteur ≥ 85 %');
        self::assertGreaterThanOrEqual(0.90, $mesure['date']['taux'], 'date ≥ 90 %');
        self::assertSame($mesure['titre']['total'], $mesure['titre']['non_numeriques'], 'aucun titre purement numérique');
        self::assertGreaterThanOrEqual(0.90, $mesure['titre_exact'] / $mesure['titre']['total'], 'titre tiré du contenu ≥ 90 %');
        self::assertSame(0, $mesure['erreurs_parmi_valides'], '0 erreur parmi les classés sans contrôle');
        self::assertSame(0.0, $mesure['taux_erreurs_parmi_valides'], '0 % d\'erreur parmi les classés sans contrôle');
        // Mesure d'avant le lot : 32/65 (49,2 %). La justesse ne doit pas se payer par moins d'automatisme.
        self::assertGreaterThanOrEqual(0.49, $mesure['taux_valide'], 'le taux de classé sans contrôle ne descend pas');
    }

    /**
     * Oracle de la mesure : un document classé sans contrôle dont le titre est purement numérique est
     * une erreur, même si type, émetteur et date sont justes (constat 5 du lot). Le compteur des passes
     * précédentes ne regardait que trois champs : il publiait « 0 erreur » sur 32 validés dont 31
     * portaient un titre numérique. Le taux d'erreur doit donc inclure le titre.
     */
    public function testUnTitreNumeriqueParmiLesValidesCompteCommeUneErreur(): void
    {
        $source = dirname(__DIR__, 2) . '/corpus/classement-eval/pdf/003.pdf';
        $corpus = sys_get_temp_dir() . '/gedv2-eval-titre-' . bin2hex(random_bytes(4));
        mkdir($corpus . '/pdf', 0775, true);
        copy($source, $corpus . '/pdf/003.pdf');

        $pieces = [];
        for ($i = 0; $i < 40; $i++) {
            $pieces[] = [
                'id' => 'titre-numerique-' . $i,
                'fichier' => '003.pdf',
                'type' => 'Courrier',
                'emetteur' => 'Bricolux Modèle SA',
                'date' => '2026-02-12',
                'titre' => 'Confirmation de commande 2026-4471',
            ];
        }
        file_put_contents($corpus . '/attendu.json', json_encode([
            'version' => 'oracle-metrique',
            'cibles' => ['type' => 0.9, 'emetteur' => 0.85, 'date' => 0.9, 'titres_numeriques' => 0],
            'pieces' => $pieces,
        ], JSON_THROW_ON_ERROR));

        $classeur = new class implements Classeur {
            /** @param array<string, mixed> $analyse */
            public function proposer(string $texte, array $analyse, string $nomFichier): array
            {
                return [
                    'titre' => '005',
                    'type' => 'Courrier',
                    'emetteur' => 'Bricolux Modèle SA',
                    'date' => '2026-02-12',
                    'montant' => null,
                    'etiquettes' => [],
                    'dossier' => null,
                    'suggestions' => [],
                    'confiance' => 0.99,
                    'source' => 'test',
                    'preuve' => 'test',
                    'justifications' => [],
                    'valide' => true,
                    'raison' => null,
                ];
            }
        };

        try {
            $evaluation = new Evaluation($corpus, $classeur, static function (string $pdf): string {
                $lecture = (new TexteNatifPdf())->lireFichier($pdf);
                if ($lecture === null) {
                    throw new RuntimeException('pdftotext indisponible ou PDF illisible : ' . $pdf);
                }

                return implode("\f", $lecture);
            });
            $mesure = $evaluation->mesurer();
        } finally {
            foreach ([$corpus . '/pdf/003.pdf', $corpus . '/attendu.json'] as $fichier) {
                if (is_file($fichier)) {
                    unlink($fichier);
                }
            }
            foreach ([$corpus . '/pdf', $corpus] as $dossier) {
                if (is_dir($dossier)) {
                    rmdir($dossier);
                }
            }
        }

        self::assertSame(40, $mesure['valides']);
        self::assertSame(40, $mesure['erreurs_parmi_valides'], 'un titre numérique est une erreur validée');
        self::assertSame(1.0, $mesure['taux_erreurs_parmi_valides'], 'taux d\'erreur parmi les classés sans contrôle');
    }

    /**
     * La porte CLI doit garder la cible du titre exact, pas seulement « non numérique » : une pièce
     * titrée par sa seule référence (« NET-2026-0087 ») faisait afficher FRANCHIE à 53/65, alors que
     * la cible du banc est ≥ 90 % de titres exacts.
     */
    public function testLaPorteExigeAussiLeTitreExact(): void
    {
        $mesure = [
            'type' => ['ok' => 100, 'total' => 100, 'taux' => 1.0],
            'emetteur' => ['ok' => 100, 'total' => 100, 'taux' => 1.0],
            'date' => ['ok' => 100, 'total' => 100, 'taux' => 1.0],
            'titre' => ['non_numeriques' => 65, 'total' => 65],
            'titre_exact' => 53,
            'erreurs_parmi_valides' => 0,
        ];
        $cibles = ['type' => 0.9, 'emetteur' => 0.85, 'date' => 0.9, 'titres_numeriques' => 0, 'titre' => 0.9];

        self::assertFalse(Evaluation::porte($mesure, $cibles), '53/65 de titres exacts ne franchit pas la cible de 90 %');

        $mesure['titre_exact'] = 60;
        self::assertTrue(Evaluation::porte($mesure, $cibles), '60/65 de titres exacts franchit la cible');
    }

    /**
     * Même shape que `Evaluation::mesurer()` : le test lit `titre_exact` et
     * `taux_erreurs_parmi_valides`, que l'ancien docblock omettait.
     *
     * @return array{
     *   documents:int, type:array{ok:int,total:int,taux:float}, emetteur:array{ok:int,total:int,taux:float},
     *   date:array{ok:int,total:int,taux:float},
     *   titre:array{non_numeriques:int,non_numeriques_strict:int,total:int,taux:float,taux_strict:float},
     *   titre_exact:int, valides:int, taux_valide:float, erreurs_parmi_valides:int,
     *   taux_erreurs_parmi_valides:float,
     *   confusion:array<string, array<string, int>>, detail:list<array<string, mixed>>
     * }
     */
    private function mesurer(\Ged\Classement\ClientIa $client): array
    {
        return $this->evaluation($client)->mesurer();
    }

    private function evaluation(\Ged\Classement\ClientIa $client): Evaluation
    {
        $corpus = dirname(__DIR__, 2) . '/corpus/classement-eval';

        return new Evaluation($corpus, $this->classeur($client), static function (string $pdf): string {
            /*
             * LOT L0.3 : les trois oracles de cette classe relisent le MÊME corpus de 65 PDF, chacun
             * par un `pdftotext` (un processus par pièce). Le corpus est en lecture seule et versionné :
             * le texte extrait ne peut pas changer pendant la passe. On le garde donc une fois par
             * fichier (clé = chemin + date), ce qui divise par trois le coût du banc sans changer un
             * seul attendu — la date dans la clé périme le cache si le corpus est régénéré.
             */
            $cle = $pdf . '|' . (string) @filemtime($pdf);
            if (isset(self::$textesExtraits[$cle])) {
                return self::$textesExtraits[$cle];
            }
            $lecture = (new TexteNatifPdf())->lireFichier($pdf);
            if ($lecture === null) {
                throw new RuntimeException('pdftotext indisponible ou PDF illisible : ' . $pdf);
            }

            return self::$textesExtraits[$cle] = implode("\f", $lecture);
        });
    }

    /** @var array<string, string> Textes extraits, par PDF et par date de modification. */
    private static array $textesExtraits = [];
}
