<?php

declare(strict_types=1);

namespace Ged\Tests\Banc;

use PHPUnit\Framework\TestCase;

/**
 * Oracle du banc n° 0 (`tools/banc/mesurer-corpus.php`) : les fonctions pures qui décident du
 * verdict doivent être éprouvées sans corpus réel, sans base et sans navigation.
 *
 * Ce que ce test protège : un document validé sans date ou sans émetteur est une ERREUR GROSSIÈRE,
 * le taux « classé seul » ne compte que les validations justes, et une mesure vide ne franchit
 * jamais la porte.
 */
final class MesurerCorpusTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/tools/banc/mesurer-corpus.php';
    }

    public function testUneValidationSansDateOuEmetteurEstUneErreurGrossiere(): void
    {
        $documents = [
            ['attendu' => ['chemin' => 'a.pdf', 'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA',
                'date' => '2026-01-31'], 'proposition' => [
                    'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA', 'date' => '2026-01-31',
                    'valide' => true, 'source' => 'preuve', 'confiance' => 0.97,
                ], 'texte_vide' => false],
            ['attendu' => ['chemin' => 'b.pdf', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif SA',
                'date' => '2026-02-01'], 'proposition' => [
                    'type' => 'Facture', 'emetteur' => null, 'date' => null,
                    'valide' => true, 'source' => 'ia', 'confiance' => 0.99,
                ], 'texte_vide' => false],
            ['attendu' => ['chemin' => 'c.pdf'], 'proposition' => null, 'texte_vide' => true],
        ];

        $mesure = mesurerBanc($documents, 1);

        self::assertSame(2, $mesure['documents'], 'une pièce sans texte n’est pas mesurée');
        self::assertSame(2, $mesure['type']['ok']);
        self::assertSame(1, $mesure['emetteur']['ok']);
        self::assertSame(1, $mesure['date']['ok']);
        self::assertSame(2, $mesure['valides']);
        self::assertSame(1, $mesure['valides_sans_erreur']);
        self::assertSame(1, $mesure['erreurs_grossieres']);
        self::assertSame(1, $mesure['valides_sans_date_ou_emetteur']);
        self::assertSame(0.5, $mesure['taux_classes_seuls_sans_erreur_grossiere']);
        self::assertSame(1.0, $mesure['taux_categorie_correcte']);
        self::assertFalse(porteBanc($mesure), 'une erreur grossière interdit la porte');
    }

    public function testLaPorteExigeCategorie50PourCentEtZeroValidationIncomplete(): void
    {
        $documents = [
            ['attendu' => ['chemin' => 'a.pdf', 'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA',
                'date' => '2026-01-31'], 'proposition' => [
                    'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA', 'date' => '2026-01-31',
                    'valide' => true, 'source' => 'preuve', 'confiance' => 0.97,
                ], 'texte_vide' => false],
            ['attendu' => ['chemin' => 'b.pdf', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif SA',
                'date' => '2026-02-01'], 'proposition' => [
                    'type' => 'Facture', 'emetteur' => 'Atelier Fictif SA', 'date' => '2026-02-01',
                    'valide' => true, 'source' => 'preuve', 'confiance' => 0.97,
                ], 'texte_vide' => false],
        ];

        $mesure = mesurerBanc($documents, 0);
        self::assertSame(1.0, $mesure['taux_classes_seuls_sans_erreur_grossiere']);
        self::assertSame(1.0, $mesure['taux_categorie_correcte']);
        self::assertSame(0, $mesure['erreurs_grossieres']);
        self::assertSame(0, $mesure['valides_sans_date_ou_emetteur']);
        self::assertTrue(porteBanc($mesure));

        $vide = mesurerBanc([], 0);
        self::assertFalse(porteBanc($vide), 'aucune mesure n’est jamais un vert');
    }

    public function testLAnalyseDesArgumentsNommeUneOptionInconnueEtBorneLaLimite(): void
    {
        $defauts = ['corpus' => '', 'verite' => '', 'mode' => 'texte', 'sortie' => '',
            'json' => false, 'limite' => 0, 'preuve' => false];

        $aide = analyserArgumentsBanc(['--aide'], $defauts);
        self::assertSame('aide', $aide['action']);

        $inconnue = analyserArgumentsBanc(['--faux'], $defauts);
        self::assertSame('erreur', $inconnue['action']);
        self::assertSame('--faux', $inconnue['inconnu']);

        $lue = analyserArgumentsBanc(['--corpus=C:/fonds', '--verite=C:/verite.json', '--limite=-4'], $defauts);
        self::assertSame('mesurer', $lue['action']);
        self::assertSame('C:/fonds', $lue['corpus']);
        self::assertSame(0, $lue['limite'], 'une limite négative ne peut pas être une mesure');
        self::assertFalse($lue['preuve']);

        $preuve = analyserArgumentsBanc(['--preuve'], $defauts);
        self::assertTrue($preuve['preuve'], 'la preuve structurée se demande depuis la commande du banc');
    }

    public function testLesModesSansNiveau1NappellentAucuneIa(): void
    {
        $client = clientPourModeBanc('texte', new \Ged\Config(dirname(__DIR__, 3)));

        self::assertInstanceOf(\Ged\Classement\ClientIaNul::class, $client);
        self::assertSame('aucune', $client->modele());
        self::assertFalse($client->disponible());
    }
}
