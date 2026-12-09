<?php

declare(strict_types=1);

namespace Ged\Tests\Recette;

use PHPUnit\Framework\TestCase;

/**
 * Oracle du seuil C de mise en production (`tools/recette/seuils.php`, passe 6 du lot v4-coherence).
 *
 * Le seuil C juge TOUS les écrans du rail : « 0 écart R1..R9 » et « rendu ≤ 1 500 ms ». Une mesure de
 * temps prise sur UNE navigation d'un `php -S` mono-processus partagé avec d'autres agents n'est pas
 * une mesure : le 04.12.2026, `/permissions` a rendu 280, 289, 324, 1144 puis 1999 ms sur cinq passes
 * consécutives, sans qu'une ligne de code ne change. Le seuil juge donc désormais la MÉDIANE par écran
 * sur plusieurs passes.
 *
 * Ce que cet oracle protège, dans les deux sens :
 *  - un pic de charge isolé ne condamne plus un écran sain (médiane) ;
 *  - un écran réellement lent reste refusé (lent à CHAQUE passe) ;
 *  - un écart R1..R9 vu une seule fois reste un écart (jamais moyenné, dédoublonné pour ne pas tripler) ;
 *  - une mesure impossible (`erreur`, statut inattendu) n'est jamais perdue.
 *
 * Les fonctions testées sont celles qu'exécute la commande : aucune recopie du calcul dans le test.
 */
final class SeuilsEcransTest extends TestCase
{
    private const SEUIL_MS = 1500;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/tools/recette/seuils.php';
    }

    public function testUnPicDeChargeIsoleNeCondamnePasUnEcranSain(): void
    {
        $fusion = fusionnerPasses([
            ['ecrans' => ['/a-traiter' => ['statut' => 200, 'duree_ms' => 320, 'ecarts' => []]]],
            ['ecrans' => ['/a-traiter' => ['statut' => 200, 'duree_ms' => 1999, 'ecarts' => []]]],
            ['ecrans' => ['/a-traiter' => ['statut' => 200, 'duree_ms' => 340, 'ecarts' => []]]],
        ]);

        self::assertSame(3, $fusion['passes']);
        self::assertSame(340, $fusion['ecrans']['/a-traiter']['duree_ms'],
            'la durée jugée est la médiane, pas le pic');
        self::assertSame([320, 340, 1999], $fusion['ecrans']['/a-traiter']['durees_ms'],
            'les trois mesures restent publiées, pour que la mesure soit vérifiable');

        $jugement = jugerEcrans($fusion['ecrans'], self::SEUIL_MS, 0);
        self::assertSame([], $jugement['lents'], 'aucun écran lent : le pic isolé ne compte pas');
        self::assertTrue($jugement['reussi']);
    }

    public function testUnEcranReellementLentEstRefuse(): void
    {
        $fusion = fusionnerPasses([
            ['ecrans' => ['/groupes' => ['statut' => 200, 'duree_ms' => 1900, 'ecarts' => []]]],
            ['ecrans' => ['/groupes' => ['statut' => 200, 'duree_ms' => 2100, 'ecarts' => []]]],
            ['ecrans' => ['/groupes' => ['statut' => 200, 'duree_ms' => 1800, 'ecarts' => []]]],
        ]);

        $jugement = jugerEcrans($fusion['ecrans'], self::SEUIL_MS, 0);
        self::assertSame(['/groupes médiane 1900 ms'], $jugement['lents']);
        self::assertFalse($jugement['reussi'], 'un écran lent à chaque passe est un échec du seuil');
    }

    public function testUnEcartVuUneSeuleFoisResteUnEcartSansEtreTriple(): void
    {
        $ecart = ['regle' => 'R4 chevauchement', 'element' => '.volet-proposition', 'detail' => '10 px'];
        $fusion = fusionnerPasses([
            ['ecrans' => ['/a-traiter' => ['statut' => 200, 'duree_ms' => 300, 'ecarts' => [$ecart]]]],
            ['ecrans' => ['/a-traiter' => ['statut' => 200, 'duree_ms' => 310, 'ecarts' => [$ecart]]]],
            ['ecrans' => ['/a-traiter' => ['statut' => 200, 'duree_ms' => 290, 'ecarts' => []]]],
        ]);

        self::assertCount(1, $fusion['ecrans']['/a-traiter']['ecarts'],
            'le même écart vu par trois passes ne compte qu\'une fois');

        $jugement = jugerEcrans($fusion['ecrans'], self::SEUIL_MS, 0);
        self::assertSame(1, $jugement['ecarts'], 'un écart vu une seule fois n\'est jamais moyenné à zéro');
        self::assertFalse($jugement['reussi']);
    }

    public function testUneMesureImpossibleNestJamaisPerdueParLaFusion(): void
    {
        $fusion = fusionnerPasses([
            ['ecrans' => ['/recherche' => ['statut' => 0, 'erreur' => 'timeout après 20 s', 'ecarts' => [
                ['regle' => 'MESURE impossible', 'element' => '/recherche', 'detail' => 'timeout après 20 s'],
            ]]]],
            ['ecrans' => ['/recherche' => ['statut' => 200, 'duree_ms' => 400, 'ecarts' => []]]],
        ]);

        self::assertSame(200, $fusion['ecrans']['/recherche']['statut'],
            'un rendu réel l\'emporte sur une passe en échec');
        self::assertSame('timeout après 20 s', $fusion['ecrans']['/recherche']['erreur'],
            'l\'erreur reste publiée : elle ne disparaît pas parce qu\'une autre passe a réussi');

        $jugement = jugerEcrans($fusion['ecrans'], self::SEUIL_MS, 0);
        self::assertNotSame([], $jugement['enErreur'], 'une mesure impossible reste signalée');
        self::assertFalse($jugement['reussi']);
    }

    public function testUnRefusDeDroitsResteUneReponseNormaleDuRail(): void
    {
        $jugement = jugerEcrans([
            '/archives' => ['statut' => 403, 'ecarts' => []],
        ], self::SEUIL_MS, 0);

        self::assertSame([], $jugement['enErreur']);
        self::assertSame(0, $jugement['dureeMax'], 'la durée d\'un refus immédiat n\'est pas jugée');
        self::assertTrue($jugement['reussi']);
        // Un refus PARMI des rendus (le cas de `/archives` avec le compte `testeur@`) n'est pas une
        // session refusée : le rail est mesuré normalement sur les autres écrans.
        self::assertFalse(tousRefuses([
            '/archives' => ['statut' => 403, 'ecarts' => []],
            '/a-traiter' => ['statut' => 200, 'duree_ms' => 350, 'ecarts' => []],
        ]));
    }

    public function testUneSessionRefuseePartoutNestPasUneCompositionEnEchec(): void
    {
        // Cas réel du 04.12.2026 : le compte de mesure `mesure-ecrans@` est retiré par un nettoyage
        // concurrent. Les 16 écrans répondent 403 et le vérificateur voit « R9 rail absent » partout.
        // Ce n'est pas la composition du produit qui est en cause : aucune page n'a été rendue.
        $refus = ['regle' => 'R9 rail-commun', 'element' => 'nav.rail', 'detail' => 'absent ou invisible'];
        $ecrans = [];
        foreach (['/tableau-de-bord', '/a-traiter', '/documents/3'] as $nom) {
            $ecrans[$nom] = ['statut' => 403, 'duree_ms' => 170, 'ecarts' => [$refus]];
        }

        self::assertTrue(tousRefuses($ecrans),
            'tous les écrans refusés = session refusée, jamais un verdict de composition');

        // Et le cas mixte ne doit pas être pris pour une session refusée (un seul refus est normal).
        $ecrans['/a-traiter']['statut'] = 200;
        self::assertFalse(tousRefuses($ecrans));
    }

    public function testUnePasseRefuseeNApportePasDEcartFantome(): void
    {
        // Cas réel du 04.12.2026 : l'affectation RBAC du compte de mesure est vidée par un test
        // concurrent AU MILIEU des cinq passes. Les passes refusées voyaient « R9 rail absent » : cet
        // écart décrit la page de refus, pas la composition de l'écran. Seules les passes qui ont RENDU
        // l'écran comptent — et leurs durées, sinon un refus immédiat (170 ms) tirerait la médiane vers
        // le bas et masquerait un écran lent.
        $refus = ['regle' => 'R9 rail-commun', 'element' => 'nav.rail', 'detail' => 'absent ou invisible'];
        $fusion = fusionnerPasses([
            ['ecrans' => ['/a-traiter' => ['statut' => 200, 'duree_ms' => 1800, 'ecarts' => []]]],
            ['ecrans' => ['/a-traiter' => ['statut' => 403, 'duree_ms' => 170, 'ecarts' => [$refus]]]],
            ['ecrans' => ['/a-traiter' => ['statut' => 403, 'duree_ms' => 165, 'ecarts' => [$refus]]]],
        ]);

        $ecran = $fusion['ecrans']['/a-traiter'];
        self::assertSame(200, $ecran['statut']);
        self::assertSame([], $ecran['ecarts'], 'un refus ne produit pas d\'écart de composition');
        self::assertSame(2, $ecran['passes_refusees'], 'les passes refusées sont comptées et publiées');
        self::assertSame([1800], $ecran['durees_ms'], 'la durée ne vient que des passes rendues');
        self::assertSame(1800, $ecran['duree_ms'], 'un refus rapide ne tire pas la médiane vers le bas');

        self::assertFalse(jugerEcrans($fusion['ecrans'], self::SEUIL_MS, 0)['reussi'],
            'l\'écran reste jugé lent : la passe refusée ne le sauve pas');
    }

    public function testUneSeulePasseResteUneMesureComplete(): void
    {
        $fusion = fusionnerPasses([
            ['ecrans' => ['/documents/3' => ['statut' => 200, 'duree_ms' => 355, 'ecarts' => []]]],
        ]);

        self::assertSame(1, $fusion['passes']);
        self::assertSame(355, $fusion['ecrans']['/documents/3']['duree_ms']);
        self::assertTrue(jugerEcrans($fusion['ecrans'], self::SEUIL_MS, 0)['reussi']);
    }

    /**
     * Cas réel du 04.12.2026 : l'analyse des arguments existait DEUX fois dans la commande. La seconde
     * copie, plus ancienne, ne connaissait pas `--passes=N` et refusait donc l'option documentée
     * (« Option inconnue : --passes=5 ») alors que le rapport de la passe 6 la présentait comme usable.
     * L'analyse est désormais une seule fonction pure, éprouvée ici : l'option est lue ET bornée.
     */
    public function testLOptionPassesEstAccepteeUneSeuleFoisEtBornee(): void
    {
        $defauts = [
            'base' => 'http://127.0.0.1:8871',
            'ecrans' => '/a-traiter',
            'ecrans-json' => '',
            'sortie' => 'var/recette/seuils.json',
            'passes' => 5,
            'json' => false,
        ];

        $analyse = analyserArguments(['--passes=7', '--ecrans=/a-traiter,/tableau-de-bord'], $defauts);
        self::assertSame('mesurer', $analyse['action']);
        self::assertSame(7, $analyse['options']['passes'], 'l\'option documentée est lue');
        self::assertSame('/a-traiter,/tableau-de-bord', $analyse['options']['ecrans']);

        $bornee = analyserArguments(['--passes=0'], $defauts);
        self::assertSame(1, $bornee['options']['passes'], 'zéro passe n\'est pas une mesure : au moins une');

        $inconnue = analyserArguments(['--faux'], $defauts);
        self::assertSame('erreur', $inconnue['action']);
        self::assertSame('--faux', $inconnue['inconnu'], 'une option inconnue est nommée, jamais ignorée');

        $aide = analyserArguments(['--passes=3', '--aide'], $defauts);
        self::assertSame('aide', $aide['action'], 'l\'aide ne lance aucune mesure');
    }

    /**
     * La commande elle-même doit accepter `--passes=N` : la fonction pure ne suffit pas si le script
     * réintroduisait une seconde boucle d'arguments. Le cas mesure zéro navigateur (sortie du
     * vérificateur fournie) ; le verdict A/B peut être 0 ou 1, mais jamais 2 (« option inconnue »).
     */
    public function testLaCommandeAccepteLOptionPassesSansLaRefuser(): void
    {
        $racine = dirname(__DIR__, 3);
        $ecrans = tempnam(sys_get_temp_dir(), 'ecrans-seuils-');
        $sortie = tempnam(sys_get_temp_dir(), 'seuils-');
        self::assertNotFalse($ecrans);
        self::assertNotFalse($sortie);
        try {
            file_put_contents($ecrans, (string) json_encode([
                'ecrans' => ['/a-traiter' => ['statut' => 200, 'duree_ms' => 300, 'ecarts' => []]],
            ]));
            $commande = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($racine . '/tools/recette/seuils.php')
                . ' --passes=1 --ecrans-json=' . escapeshellarg($ecrans)
                . ' --sortie=' . escapeshellarg($sortie) . ' 2>&1';
            $lignes = [];
            $code = 0;
            exec($commande, $lignes, $code);

            self::assertNotSame(2, $code, '--passes est documenté : la commande ne doit pas le refuser');
            self::assertStringNotContainsString('Option inconnue', implode("\n", $lignes));
            self::assertFileExists($sortie);
        } finally {
            @unlink($ecrans);
            @unlink($sortie);
        }
    }

    /**
     * La commande UNIQUE doit mesurer avec un compte qui porte le rôle RBAC. Le 05.12.2026, lancée
     * telle que documentée en tête de `docs/recette/SEUILS.md` (sans `GED_UI_COMPTE`), elle mesurait
     * avec `testeur@`, qui n'a pas `archivage:consulter` : `/archives` rendait 403 et le seuil C
     * affichait « 1 écart » sur une composition intacte. Le compte de mesure préparé par
     * `tests/e2e/preparer-ecrans.php` porte, lui, le rôle `administrateur`.
     */
    public function testLaCommandeUniqueMesureAvecLeCompteQuiPorteLeRoleRbac(): void
    {
        self::assertSame('mesure-ecrans@gedv2.test', compteDeMesure(null),
            'sans compte imposé, la mesure prend le compte préparé avec le rôle RBAC');
        self::assertSame('mesure-ecrans@gedv2.test', compteDeMesure(''));
        self::assertSame('mesure-ecrans@gedv2.test', compteDeMesure('   '),
            'une variable vide n\'est pas un compte');
    }

    /** Une instance déployée mesure avec le compte qu'on lui donne : jamais remplacé. */
    public function testUnCompteDeMesureExpliciteNEstJamaisRemplace(): void
    {
        self::assertSame('recette@exemple.test', compteDeMesure('recette@exemple.test'));
    }
}
