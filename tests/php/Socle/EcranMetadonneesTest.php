<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\Champs;
use Ged\Socle\EcranMetadonnees;
use Ged\Socle\Listes;
use Ged\Socle\Nomenclature;
use PHPUnit\Framework\TestCase;

/**
 * Oracle V2-04 : l'écran Métadonnées est une lecture PURE — un GET n'écrit jamais dans le fonds.
 * Le contrat HTTP et la sonde parcourent les routes déclarées sur des fonds de TEST en lecture
 * seule (tests/corpus…) : y poser la graine au premier regard les écrirait (constaté 30-09).
 * La nomenclature n'est jamais vide : un fonds neuf rend en lecture les sept types ratifiés, et la
 * graine (action « graine », Nomenclature::assurer) écrit exactement ce même jeu.
 */
final class EcranMetadonneesTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
    }

    public function testLOuvertureDeLÉcranNEcritJamaisDansLeFonds(): void
    {
        $ecran = new EcranMetadonnees($this->config);
        $donnees = $ecran->donnees([], 'jeton');

        self::assertSame(
            ['Facture', 'Note de crédit', 'Contrat', 'Correspondance', 'Reçu', 'Document RH', 'Autre',
                'Relevé', 'Décompte', 'Courrier', 'Confirmation de commande', 'Police d’assurance', 'Décision', 'Attestation'],
            array_column($donnees['types'], 'nom'),
            'une installation neuve n’a jamais une nomenclature vide',
        );
        self::assertFalse($donnees['graineAPoser'], 'le jeu par défaut est déjà lisible : rien à poser');
        self::assertFileDoesNotExist($this->racine . '/fonds/.ged/nomenclature.json',
            'un GET n’écrit jamais : ni graine, ni dossier .ged');
    }

    public function testAprèsLaGraineLÉcranMontreLesTypesLivrés(): void
    {
        (new Nomenclature($this->config))->assurer();   // l’acte d’administration (POST action=graine)

        $donnees = (new EcranMetadonnees($this->config))->donnees([], 'jeton');
        self::assertSame(
            ['Facture', 'Note de crédit', 'Contrat', 'Correspondance', 'Reçu', 'Document RH', 'Autre',
                'Relevé', 'Décompte', 'Courrier', 'Confirmation de commande', 'Police d’assurance', 'Décision', 'Attestation'],
            array_column($donnees['types'], 'nom'),
            'l’écran lit la nomenclature du fonds',
        );
        self::assertFalse($donnees['graineAPoser']);
        self::assertSame('facture', $donnees['typeChoisi']['slug'], 'le type affiché en premier se désigne par son slug');
    }

    public function testLÉcranExposeLesListesNommeesEtLaCarteDynamiqueDeLaClasseChoisie(): void
    {
        (new Nomenclature($this->config))->assurer();
        (new Listes($this->config))->assurer();
        $contrat = (new Nomenclature($this->config))->idDuType('Contrat');
        self::assertNotNull($contrat);
        (new Champs($this->config))->ajouter($contrat, 'Statut', 'liste', [], true, 'statut');

        $donnees = (new EcranMetadonnees($this->config))->donnees(['type' => (string) $contrat], 'jeton');

        self::assertNotEmpty($donnees['listes'], 'l’écran expose les listes de valeurs nommées du fonds');
        self::assertContains('Statut', array_column($donnees['listes'], 'nom'));
        self::assertNotEmpty($donnees['carteApercu']['proprietes'], 'la carte dynamique de la classe choisie est affichée');
        self::assertSame('statut', $donnees['carteApercu']['proprietes'][0]['cle']);
        self::assertTrue($donnees['carteApercu']['proprietes'][0]['obligatoire']);
    }
}
