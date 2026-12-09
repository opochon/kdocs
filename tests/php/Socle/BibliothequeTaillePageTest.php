<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Socle\DepotFichiers;
use Ged\Socle\EcranBibliotheque;
use Ged\Socle\Preferences;
use Ged\Ui\Vue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oracle rc2-3 : le réglage « Documents par page » est RESPECTÉ par la Bibliothèque. Un compte qui
 * règle 50 doit voir 50 lignes (et une deuxième page), pas la constante de 100 lignes de l'écran.
 */
#[Group('lent')]
final class BibliothequeTaillePageTest extends TestCase
{
    use SupportCorpus;

    protected function setUp(): void
    {
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->tearDownCorpus();
        // `SupportCorpus` efface la table de recherche : on la repose pour ne pas laisser la base
        // partagée sans schéma aux tests suivants (hygiène de gedv2_test).
        \Ged\Recherche\Schema::installer($this->pdo);
    }

    private function deposer(int $numero): void
    {
        $source = $this->pieceADeposer('taille-page-' . $numero . '-' . bin2hex(random_bytes(3)) . '.txt', 'contenu');
        (new DepotFichiers($this->config))->deposer($source, [
            'titre' => 'Document de pagination ' . $numero . ' ' . bin2hex(random_bytes(2)),
            'type' => 'Facture',
            'date' => '2026-10-01',
            'statut' => 'valide',
        ]);
    }

    public function testUnReglageDe50Affiche50DocumentsEtDeuxPages(): void
    {
        (new Preferences($this->config))->enregistrer('olivia', ['taille_page' => 50]);
        for ($i = 1; $i <= 55; ++$i) {
            $this->deposer($i);
        }

        $ecran = new EcranBibliotheque($this->config, null, true, [], 'olivia');
        $page1 = $ecran->donnees([], 'jeton');
        $page2 = $ecran->donnees(['page' => 2], 'jeton');

        self::assertSame(50, $page1['pageTaille'], 'la taille de page vient du réglage de l’utilisateur');
        self::assertCount(50, $page1['docs'], '50 réglé = 50 documents affichés');
        self::assertSame(2, $page1['pages'], '55 documents sur des pages de 50 font deux pages');
        self::assertCount(5, $page2['docs'], 'la seconde page porte les 5 documents restants');
        self::assertNotSame($page1['docs'][0]['id'], $page2['docs'][0]['id'], 'les deux pages ne se répètent pas');
    }

    public function testSansReglageLaBibliothequeGardeSonDefautDe100(): void
    {
        for ($i = 1; $i <= 55; ++$i) {
            $this->deposer($i);
        }

        $donnees = (new EcranBibliotheque($this->config, null, true))->donnees([], 'jeton');

        self::assertSame(EcranBibliotheque::PAGE_TAILLE, $donnees['pageTaille']);
        self::assertCount(55, $donnees['docs']);
        self::assertSame(1, $donnees['pages']);
    }

    public function testLArborescenceNommeLesDossiersEnFrancaisEtGardeLeCheminReelEnInfobulle(): void
    {
        $source = $this->pieceADeposer('arbre.txt', 'contenu');
        (new DepotFichiers($this->config))->deposer($source, [
            'titre' => 'Facture arborescence', 'type' => 'Facture', 'emetteur' => 'Atelier Fictif SA',
            'date' => '2026-10-01', 'statut' => 'valide',
        ]);

        $donnees = (new EcranBibliotheque($this->config, null, true))->donnees([], 'jeton');
        $dossier = null;
        foreach ($donnees['arbre'] as $entree) {
            if ($entree['chemin'] === '2026/Facture/Atelier Fictif SA') {
                $dossier = $entree;
            }
        }
        self::assertNotNull($dossier, 'le dossier du fonds est dans l’arborescence');
        self::assertSame('Atelier Fictif SA', $dossier['libelle'], 'les tirets bas deviennent des espaces');
        self::assertSame('2026/Facture/Atelier Fictif SA', $dossier['chemin'], 'le chemin réel est conservé');

        $html = (new Vue(dirname(__DIR__, 3) . '/templates'))->html('ecrans/bibliotheque.twig', $donnees);
        self::assertStringContainsString('<span class="libelle" title="2026/Facture/Atelier Fictif SA">Atelier Fictif SA</span>', $html,
            'le libellé humain est affiché, le chemin réel est en infobulle');
        self::assertStringContainsString('title="2026/Facture/Atelier Fictif SA"', $html);
    }
}
