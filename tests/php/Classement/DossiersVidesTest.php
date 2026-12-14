<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Explorateur\Arbre;
use Ged\Explorateur\Dossiers;
use Ged\Tests\Explorateur\SupportExplorateur;
use PHPUnit\Framework\TestCase;

/**
 * Qualité du classement — dossiers d'année vides.
 *
 * Une année résiduelle vide (ex. 2016 avec 0 pièce) n'apparaît ni dans l'arbre ni dans la liste
 * plate. Elle reste visible si elle contient réellement quelque chose (fichier non caché, même non
 * indexé) ou si un humain l'a créée depuis la bibliothèque ; un dossier créé par un humain garde
 * aussi ses ancêtres visibles. Rien n'est supprimé du disque.
 */
final class DossiersVidesTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
        Arbre::viderCache($this->config());
    }

    protected function tearDown(): void
    {
        $this->tearDownExplorateur();
    }

    public function testUneAnneeVideResiduelleEstMasqueeSansRienSupprimer(): void
    {
        $racine = $this->fonds();
        self::assertTrue(mkdir($racine . '/2016', 0775, true) || is_dir($racine . '/2016'));

        // 2017 contient un fichier non indexé : le dossier « contient quelque chose » et reste visible.
        self::assertTrue(mkdir($racine . '/2017', 0775, true) || is_dir($racine . '/2017'));
        file_put_contents($racine . '/2017/note.txt', "Contenu synthétique\n");

        // 2018 est créé par un humain depuis la bibliothèque : vide mais volontaire.
        $dossiers = new Dossiers($this->config(), null, true);
        self::assertSame('2018', $dossiers->creer('', '2018')['chemin']);

        // 2019 existe sur le disque puis reçoit un sous-dossier créé par un humain : 2019 reste
        // visible comme ancêtre de ce dossier créé.
        self::assertTrue(mkdir($racine . '/2019', 0775, true) || is_dir($racine . '/2019'));
        self::assertSame('2019/Janvier', $dossiers->creer('2019', 'Janvier')['chemin']);

        Arbre::viderCache($this->config());

        // Arbre complet : 2016 n'est pas un nœud ; les autres le sont.
        $complet = (new Arbre($this->config(), null, true))->complet();
        $plats = array_column($complet['dossiers'], 'compte', 'chemin');
        self::assertArrayNotHasKey('2016', $plats, 'une année vide résiduelle n’apparaît pas dans l’arbre');
        self::assertArrayHasKey('2017', $plats, 'un dossier qui contient un fichier reste visible');
        self::assertArrayHasKey('2018', $plats, 'un dossier créé par un humain reste visible même vide');
        self::assertArrayHasKey('2019', $plats, 'un ancêtre d’un dossier créé par un humain reste visible');
        self::assertArrayHasKey('2019/Janvier', $plats);
        $nomsRacine = array_column($complet['arbre'], 'nom');
        self::assertNotContains('2016', $nomsRacine);
        self::assertContains('2018', $nomsRacine);

        // Enfants directs d'un nœud (route /explorateur/arbre).
        $enfantsRacine = array_column((new Arbre($this->config(), null, true))->enfants('')['enfants'], 'nom');
        self::assertNotContains('2016', $enfantsRacine);
        self::assertContains('2017', $enfantsRacine);
        self::assertContains('2018', $enfantsRacine);

        // Liste plate des dossiers (sélecteur de déplacement, route /explorateur/dossiers).
        $chemins = array_column($dossiers->tous(), 'chemin');
        self::assertNotContains('2016', $chemins);
        self::assertContains('2017', $chemins);
        self::assertContains('2018', $chemins);
        self::assertContains('2019/Janvier', $chemins);

        // Le disque et le balayage brut restent intacts : aucune suppression de donnée.
        self::assertDirectoryExists($racine . '/2016');
        self::assertContains('2016', $dossiers->dossiersDisque(''));
        self::assertFileExists($racine . '/.ged/dossiers-crees.json');
    }

    public function testUnDossierAvecPieceEstToujoursVisible(): void
    {
        $dossier = $this->prefixe() . '/2022/Facture/Atelier A';
        $this->deposer('Facture 2022', $dossier, [
            'type' => 'Facture', 'emetteur' => 'Atelier A', 'date' => '2022-01-10',
            'statut' => 'a_controler', 'texte' => 'facture atelier',
        ]);
        Arbre::viderCache($this->config());

        $complet = (new Arbre($this->config(), null, true))->complet();
        $plats = array_column($complet['dossiers'], 'compte', 'chemin');
        self::assertArrayHasKey($this->prefixe() . '/2022', $plats);
        self::assertSame(1, $plats[$this->prefixe() . '/2022']);
        self::assertArrayHasKey($dossier, $plats);
    }
}
