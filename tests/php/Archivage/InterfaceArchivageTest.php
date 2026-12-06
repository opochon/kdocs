<?php

declare(strict_types=1);

namespace Ged\Tests\Archivage;

use Ged\Archivage\EcranArchives;
use Ged\Archivage\Scellement;
use Ged\Archivage\TacheVerification;
use PHPUnit\Framework\TestCase;

/**
 * Oracle V2-09b : les données affichables viennent du fonds scellé et la vérification est une
 * tâche reprise, jamais un traitement HTTP long. La TSA reste la simulation du SupportArchivage.
 */
final class InterfaceArchivageTest extends TestCase
{
    use SupportArchivage;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testArchivesListeLeScellementEtLesEcheancesProches(): void
    {
        $id = $this->deposer('facture-interface.pdf', [
            'titre' => 'Facture interface synthétique', 'type' => 'facture', 'date' => '2016-05-01',
        ]);
        $this->scelleur()->sceller($id, 'recette');

        $ecran = new EcranArchives($this->configArchivage(), $this->horloge());
        $donnees = $ecran->donnees(['type' => 'facture', 'echeance' => 'proche']);

        self::assertCount(1, $donnees['documents']);
        self::assertSame($id, $donnees['documents'][0]['document_id']);
        self::assertSame('2026-05-01', $donnees['documents'][0]['echeance']);
        self::assertCount(1, $donnees['a_echeance'], 'une échéance à moins de 90 jours est signalée');
    }

    public function testOngletDestructionProposeSansEffacer(): void
    {
        $id = $this->deposer('facture-destruction-interface.pdf', [
            'titre' => 'Facture destruction synthétique', 'type' => 'facture', 'date' => '2010-06-30',
        ]);

        $ecran = new EcranArchives($this->configArchivage(), $this->horloge());
        $donnees = $ecran->donnees(['onglet' => 'destruction']);

        self::assertSame('destruction', $donnees['onglet']);
        self::assertCount(1, $donnees['a_detruire'], 'la proposition liste la pièce échue');
        self::assertSame($id, $donnees['a_detruire'][0]['document_id']);
        self::assertIsArray($donnees['pvs']);
        self::assertNotEmpty($donnees['durees'], 'les durées par type sont affichables');
        self::assertFileExists($this->absolu($id), 'ouvrir l’onglet ne détruit rien');
    }

    public function testOngletDestructionRendDansLeCadreCommunDesArchives(): void
    {
        $html = \Ged\Ui\Maquette\Ecran::depuisRacine(dirname(__DIR__, 3))->html('Archives', [
            'arch' => [],
            '_meta' => [
                'onglet' => 'destruction',
                'destruction_donnees' => [
                    'a_detruire' => [], 'pvs' => [], 'durees' => [],
                    'erreur' => null, 'csrf' => 'jeton-test', 'message' => null, 'pv' => '',
                ],
            ],
        ]);

        self::assertStringContainsString('data-testid="entete"', $html, 'le cadre transposé reste en place');
        self::assertStringContainsString('data-testid="menu"', $html, 'le rail commun reste en place');
        self::assertStringContainsString('data-testid="destruction-onglet"', $html, 'le corps de destruction est rendu');
        self::assertStringContainsString('data-testid="archives-onglet-destruction"', $html, 'l’onglet est posé côté serveur');
        self::assertStringContainsString('aria-current="page">À détruire</a>', $html, 'l’onglet Destruction est actif');
    }

    public function testVerificationRepriseNommeUnFichierModifie(): void
    {
        $id = $this->deposer('facture-verification-interface.pdf', [
            'titre' => 'Facture vérification synthétique', 'type' => 'facture', 'date' => '2026-03-01',
        ]);
        $this->scelleur()->sceller($id, 'recette');
        file_put_contents($this->absolu($id), 'octet modifié');

        $taches = new TacheVerification($this->racineArchivage());
        $tache = $taches->demarrer();
        while ($tache['etat'] === 'en_cours') {
            $tache = $taches->reprendre($tache['id'], 10);
        }

        self::assertSame('terminee', $tache['etat']);
        self::assertFalse($tache['ok']);
        self::assertStringContainsString('empreinte du fichier différente', implode("\n", $tache['ecarts']));
        self::assertFileExists(Scellement::cheminJson($this->absolu($id)));
    }
}
