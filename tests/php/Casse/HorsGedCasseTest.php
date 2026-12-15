<?php

declare(strict_types=1);

namespace Ged\Tests\Casse;

use Ged\DepotFileserver\Arborescence;
use Ged\DepotFileserver\DepotSepare;
use Ged\DepotFileserver\HorlogeFigee;
use Ged\DepotFileserver\Restauration;
use Ged\DepotFileserver\Veille;
use Ged\Socle\Indexeur;
use Ged\Tests\DepotFileserver\SupportDepot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Atelier de casse, cas 4 : un fichier modifié, renommé et supprimé DIRECTEMENT sur le serveur de fichiers,
 * hors GED, dans le même passage. Chaque geste est détecté, daté, et l'état précédent est retrouvable.
 * Le détail de chaque mécanisme a ses propres tests (Veille, Reconciliation, Restauration, Surveillance,
 * crash-test des instantanés) ; ici on prouve la CHAÎNE, trois gestes à la fois.
 */
#[Group('casse')]
final class HorsGedCasseTest extends TestCase
{
    use SupportCasse;

    protected function setUp(): void
    {
        $this->setUpCasse();
    }

    protected function tearDown(): void
    {
        $this->tearDownCasse();
    }

    /** Côté serveur de fichiers : veille, journal (quand), dépôt séparé et restauration des deux états d'avant. */
    public function testLaVeilleDetecteLesTroisGestesHorsGedEtRestitueLesEtatsPrecedents(): void
    {
        $fonds = SupportDepot::dossier('casse-fonds');
        $garantie = SupportDepot::dossier('casse-garantie');
        try {
            $veille = static fn (string $t): Veille => new Veille($fonds, new DepotSepare($garantie), new HorlogeFigee($t));
            SupportDepot::ecrire("$fonds/compta/budget.txt", 'BUDGET V1');
            SupportDepot::ecrire("$fonds/compta/ancien-nom.txt", 'RENOMMÉ');
            SupportDepot::ecrire("$fonds/compta/perdu.txt", 'EFFACÉ PAR ERREUR');
            $veille('2026-11-02T09:00:00+01:00')->passer();

            // Hors GED : un utilisateur écrase, renomme, supprime directement dans le partage.
            SupportDepot::ecrire("$fonds/compta/budget.txt", 'BUDGET ÉCRASÉ');
            rename("$fonds/compta/ancien-nom.txt", "$fonds/compta/nouveau-nom.txt");
            unlink("$fonds/compta/perdu.txt");
            $stats = $veille('2026-11-02T10:30:00+01:00')->passer();

            self::assertSame(1, $stats['modifies'], 'l\'écrasement est détecté');
            self::assertSame(1, $stats['deplaces'], 'le renommage est reconnu (même contenu), pas pris pour une perte');
            self::assertSame(1, $stats['supprimes'], 'la suppression est détectée');
            $types = [];
            foreach ($veille('2026-11-02T10:30:00+01:00')->journal() as $evenement) {
                if ($evenement['instant'] === '2026-11-02T10:30:00+01:00') {
                    $types[$evenement['type']] = $evenement;
                }
            }
            self::assertEqualsCanonicalizing(['modifie', 'deplace', 'supprime'], array_keys($types));
            foreach ($types as $type => $evenement) {
                self::assertNotEmpty($evenement['chemin'], "$type : le chemin est dit");
                self::assertSame('2026-11-02T10:30:00+01:00', $evenement['instant'], "$type : le « quand » est lisible");
            }

            // L'état précédent est retrouvable et restaurable, octet pour octet.
            $restauration = new Restauration($fonds, new DepotSepare($garantie), null);
            $parEmpreinte = [];
            foreach ($restauration->inventaire()['entrees'] as $entree) {
                $parEmpreinte[(string) $entree['empreinte']] = $entree;
            }
            $v1 = hash('sha256', 'BUDGET V1');
            $perdu = hash('sha256', 'EFFACÉ PAR ERREUR');
            self::assertArrayHasKey($v1, $parEmpreinte, 'le contenu d\'avant l\'écrasement est listé');
            self::assertArrayHasKey($perdu, $parEmpreinte, 'le fichier supprimé est listé');
            self::assertSame('supprime', $parEmpreinte[$perdu]['motif']);
            self::assertNotSame('—', $parEmpreinte[$perdu]['date_affichage'], 'avec sa date');

            $restauration->restaurer($perdu, 'compta/perdu.txt', 'olivia');
            self::assertSame('EFFACÉ PAR ERREUR', file_get_contents("$fonds/compta/perdu.txt"));
            $r = $restauration->restaurer($v1, 'compta/budget.txt', 'olivia');
            self::assertSame('BUDGET V1', file_get_contents("$fonds/compta/budget.txt"));
            self::assertNotNull($r['copie'], 'le contenu écrasé qui était en place est copié avant d\'être remplacé');
            self::assertSame('BUDGET ÉCRASÉ', file_get_contents((string) $r['copie']), 'rien n\'est perdu dans la restauration non plus');
            self::assertSame('RENOMMÉ', file_get_contents("$fonds/compta/nouveau-nom.txt"));
        } finally {
            SupportDepot::supprimer($fonds);
            SupportDepot::supprimer($garantie);
        }
    }

    /** Côté index de la GED : l'indexeur suit le dossier, dit « quand » et « qui », et les versions restent intactes. */
    public function testLIndexeurSuitLesTroisGestesHorsGedSansRienPerdre(): void
    {
        $a = $this->depot->deposer($this->pieceADeposer('a.pdf', 'A UN'), ['titre' => 'Alpha', 'type' => 'note', 'date' => '2026-08-01']);
        $b = $this->depot->deposer($this->pieceADeposer('b.pdf', 'B CONTENU'), ['titre' => 'Bravo', 'type' => 'note', 'date' => '2026-08-02']);
        $c = $this->depot->deposer($this->pieceADeposer('c.pdf', 'C CONTENU'), ['titre' => 'Charlie', 'type' => 'note', 'date' => '2026-08-03']);
        $relA = $this->ligne($a)['chemin_relatif'];
        $relB = $this->ligne($b)['chemin_relatif'];
        $relC = $this->ligne($c)['chemin_relatif'];
        $indexeur = new Indexeur($this->config);
        $indexeur->passer();   // premier relevé : mémoire des signatures

        // Hors GED, directement sur le disque.
        file_put_contents($this->absolu($relA), 'A ÉCRASÉ PAR UN TIERS, PLUS LONG');
        rename($this->absolu($relB), dirname($this->absolu($relB)) . '/bravo-renomme.pdf');
        unlink($this->absolu($relC));
        $indexeur->passer();
        $stats = $indexeur->passer();

        // Modifié : nouvelle version, l'ancienne intacte et restaurable.
        $versionsA = $this->pdo->query("SELECT numero, empreinte FROM document_versions WHERE document_id = $a ORDER BY numero")->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertContains(hash('sha256', 'A UN'), $versionsA, 'la v1 est toujours là');
        self::assertContains(hash('sha256', 'A ÉCRASÉ PAR UN TIERS, PLUS LONG'), $versionsA, 'l\'écrasement est une nouvelle version');
        $this->depot->restaurerVersion($a, (int) array_search(hash('sha256', 'A UN'), $versionsA, true), 'olivia');
        self::assertSame('A UN', file_get_contents($this->absolu($relA)), 'l\'état d\'avant est restauré');

        // Renommé : même document, déplacement tracé avec « qui » et « quand ».
        $ligneB = $this->ligne($b);
        self::assertSame(dirname($relB) . '/bravo-renomme.pdf', $ligneB['chemin_relatif'], 'la ligne suit le fichier : ' . json_encode($stats));
        $trace = $this->pdo->query("SELECT chemin_avant, chemin_apres, cause, auteur, date_deplacement FROM document_deplacements WHERE document_id = $b")->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($trace, 'le déplacement hors application est tracé');
        self::assertSame($relB, $trace['chemin_avant']);
        self::assertSame('indexeur', $trace['auteur'], '« qui » : l\'indexeur l\'a constaté');
        self::assertNotEmpty($trace['date_deplacement'], '« quand » : daté');
        self::assertSame('B CONTENU', file_get_contents($this->absolu($ligneB['chemin_relatif'])));

        // Supprimé : daté absent, JAMAIS retiré de l'index, et son contenu reste dans .versions/.
        $ligneC = $this->ligne($c);
        self::assertNotNull($ligneC['absent_depuis'], '« quand » : le document est daté absent');
        self::assertNull($ligneC['supprime_le'], 'ce n\'est pas une mise à la corbeille de la GED');
        $archives = glob(dirname($this->absolu($relC)) . '/.versions/' . basename($relC) . '/v*') ?: [];
        self::assertCount(1, $archives);
        self::assertSame('C CONTENU', file_get_contents($archives[0]), 'l\'état précédent est retrouvable');
        self::assertFileExists($this->absolu($relC) . '.meta.json', 'ses métadonnées restent à côté');
    }
}
