<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Classement\EmetteursEnDouble;
use Ged\Classement\Habitudes;
use Ged\Classement\Regles;
use Ged\Explorateur\Liste;
use Ged\Recherche\IndexPleinTexte;
use Ged\Recherche\Requete;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Recherche\Service as ServiceRecherche;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Emetteurs;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\TestCase;

/**
 * Qualité du classement — émetteurs en double.
 *
 * Les noms réels signalés par le propriétaire servent de cas : « Bricodepot » / « Brico Dépôt » /
 * « BRICO DÉPÔT SAS », « Crédit Agricole » et « CREDIT AGRICOLE FRANCHE-COMTE », la République et
 * Canton de Neuchâtel avec et sans accents. La fusion est humaine ; le canonique et ses alias
 * gouvernent ensuite le filtre, la recherche « dernière facture de X » et le classement futur.
 */
final class EmetteursDoublonsTest extends TestCase
{
    use SupportClassement;

    private string $dossierTest = '';

    protected function setUp(): void
    {
        $this->setUpClassement();
        SchemaSocle::installer($this->pdo);
        SchemaRecherche::installer($this->pdo);
        $this->dossierTest = 'EssaiDoublons-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        try {
            $prefixe = $this->dossierTest . '%';
            $this->pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE ?')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM document_versions WHERE document_id IN'
                . ' (SELECT id FROM documents WHERE chemin_relatif LIKE ?)')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM document_deplacements WHERE document_id IN'
                . ' (SELECT id FROM documents WHERE chemin_relatif LIKE ?)')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute([$prefixe]);
        } catch (\Throwable) {
            // Nettoyage best-effort : le test lui-même a déjà rendu son verdict.
        }
        $this->tearDownClassement();
    }

    public function testDetecteLesDoublonsReelsParNormalisationEtInclusion(): void
    {
        self::assertSame('bricodepot', EmetteursEnDouble::cle('Brico Dépôt SAS'));
        self::assertSame('bricodepot', EmetteursEnDouble::cle('Bricodepot'));
        self::assertSame('creditagricolefranchecomte', EmetteursEnDouble::cle('CREDiT AGRICOLE FRANCHE-COMTÉ'));

        self::assertTrue(EmetteursEnDouble::sontProbablementDoublons('Bricodepot', 'Brico Dépôt'));
        self::assertTrue(EmetteursEnDouble::sontProbablementDoublons('Brico Dépôt', 'BRICO DÉPÔT SAS'));
        self::assertTrue(EmetteursEnDouble::sontProbablementDoublons('Crédit Agricole', 'CREDIT AGRICOLE FRANCHE-COMTE'));
        self::assertTrue(EmetteursEnDouble::sontProbablementDoublons(
            'RÉPUBLIQUE ET CANTON DE NEUCHÂTEL',
            'Republique et Canton de Neuchatel',
        ));
        self::assertFalse(EmetteursEnDouble::sontProbablementDoublons('Banque', 'Banque du Lac SA'),
            'un mot générique seul ne fusionne pas une banque avec une autre');
        self::assertFalse(EmetteursEnDouble::sontProbablementDoublons('Atelier A', 'Atelier B'));

        $groupes = EmetteursEnDouble::groupes([
            'Bricodepot', 'Brico Dépôt', 'BRICO DÉPÔT SAS',
            'Crédit Agricole', 'CREDIT AGRICOLE FRANCHE-COMTE',
            'RÉPUBLIQUE ET CANTON DE NEUCHÂTEL', 'Republique et Canton de Neuchatel',
            'Banque', 'Banque du Lac SA',
        ], ['Bricodepot' => 3, 'Brico Dépôt' => 9]);
        $parCanonique = [];
        foreach ($groupes as $groupe) {
            $parCanonique[$groupe['canonique']] = $groupe['membres'];
        }
        self::assertArrayHasKey('Brico Dépôt', $parCanonique);
        self::assertContains('Bricodepot', $parCanonique['Brico Dépôt']);
        self::assertContains('BRICO DÉPÔT SAS', $parCanonique['Brico Dépôt']);
        self::assertArrayHasKey('Crédit Agricole', $parCanonique);
        self::assertContains('CREDIT AGRICOLE FRANCHE-COMTE', $parCanonique['Crédit Agricole']);
        self::assertArrayHasKey('RÉPUBLIQUE ET CANTON DE NEUCHÂTEL', $parCanonique);
        self::assertNotContains('Banque', array_merge(...array_values($parCanonique)));
    }

    public function testFusionneToutesLesPiecesDansLeCanoniqueEtMemoriseLAlias(): void
    {
        $emetteurs = new Emetteurs($this->config);
        $canonique = $emetteurs->ajouter('Brico Dépôt');
        $doublon = $emetteurs->ajouter('Bricodepot');

        $premier = $this->deposer('Facture Brico 2025', 'Bricodepot', '2025-03-12', 'Facture Brico 2025');
        $second = $this->deposer('Facture Brico 2026', 'Brico Dépôt', '2026-04-18', 'Facture Brico 2026');
        $autre = $this->deposer('Facture Crédit Agricole', 'CREDIT AGRICOLE FRANCHE-COMTE', '2026-02-01',
            'Facture Crédit Agricole');

        $resultat = $emetteurs->fusionner('Brico Dépôt', ['Bricodepot', 'BRICO DÉPÔT SAS'], 'test-doublons');

        self::assertSame('Brico Dépôt', $resultat['canonique']);
        self::assertSame(1, $resultat['pieces'], 'la pièce de l’alias passe au canonique');
        self::assertSame(0, $resultat['echecs']);

        // Toutes les pièces de l'alias portent désormais le canonique, sur disque et dans l'index.
        $ligne = $this->pdo->query("SELECT emetteur, meta FROM documents WHERE id = $premier")->fetch();
        self::assertIsArray($ligne);
        self::assertSame('Brico Dépôt', $ligne['emetteur']);
        $meta = json_decode((string) $ligne['meta'], true);
        self::assertIsArray($meta);
        self::assertSame('Brico Dépôt', $meta['emetteur']);
        $chemin = $this->pdo->query("SELECT chemin_relatif FROM documents WHERE id = $premier")->fetchColumn();
        self::assertIsString($chemin);
        $metaDisque = json_decode((string) file_get_contents($this->storageTest . '/' . $chemin . '.meta.json'), true);
        self::assertIsArray($metaDisque);
        self::assertSame('Brico Dépôt', $metaDisque['emetteur']);

        // Rien n'est supprimé : l'entrée du doublon reste dans le registre, en veille, avec sa trace.
        $toutes = $emetteurs->lister(false);
        self::assertCount(2, $toutes, 'aucune entrée de registre n’est supprimée');
        $entreeDoublon = array_values(array_filter($toutes, static fn (array $e): bool => $e['id'] === $doublon['id']));
        self::assertCount(1, $entreeDoublon);
        self::assertFalse($entreeDoublon[0]['actif']);
        $active = $emetteurs->lister();
        self::assertCount(1, $active);
        self::assertSame('Brico Dépôt', $active[0]['nom']);
        self::assertSame($canonique['id'], $active[0]['id']);
        self::assertContains('Bricodepot', $active[0]['variantes']);
        self::assertContains('BRICO DÉPÔT SAS', $active[0]['variantes']);

        self::assertSame('Brico Dépôt', $emetteurs->resoudre('Bricodepot'));
        self::assertSame('Brico Dépôt', $emetteurs->resoudre('BRICO DEPOT SAS'));
        self::assertContains('Bricodepot', $emetteurs->nomsEquivalents('Bricodepot'));

        // Les pièces d'un autre émetteur ne sont pas touchées par la fusion.
        $emetteurAutre = $this->pdo->query("SELECT emetteur FROM documents WHERE id = $autre")->fetchColumn();
        self::assertSame('CREDIT AGRICOLE FRANCHE-COMTE', $emetteurAutre);
        self::assertSame('Brico Dépôt', $this->pdo->query("SELECT emetteur FROM documents WHERE id = $second")->fetchColumn());

        // La fusion est journalisée (le NDJSON échappe les accents, on relit les écritures structurées).
        $journal = $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        self::assertFileExists($journal);
        $journalisee = false;
        foreach (file($journal, FILE_IGNORE_NEW_LINES) ?: [] as $ligneJournal) {
            $ecriture = json_decode($ligneJournal, true);
            if (is_array($ecriture) && ($ecriture['action'] ?? '') === 'emetteur_fusionne'
                && ($ecriture['contexte']['canonique'] ?? '') === 'Brico Dépôt') {
                $journalisee = true;
                break;
            }
        }
        self::assertTrue($journalisee, 'la fusion est écrite au journal d’audit');
    }

    public function testLeFiltreParEmetteurEtLaRechercheDerniereFacturePassentParLeCanonique(): void
    {
        $emetteurs = new Emetteurs($this->config);
        $emetteurs->ajouter('Brico Dépôt');
        $emetteurs->ajouter('Bricodepot');
        $this->deposer('Facture Brico 2025', 'Bricodepot', '2025-03-12', 'Facture de bricolage 2025');
        $this->deposer('Facture Brico 2026', 'Brico Dépôt', '2026-04-18', 'Facture de bricolage 2026');
        $this->deposer('Autre facture', 'Crédit Agricole', '2026-05-01', 'Facture autre émetteur');
        $emetteurs->fusionner('Brico Dépôt', ['Bricodepot'], 'test-doublons');

        // Filtre par émetteur : le libellé alias retrouve les pièces du canonique.
        $liste = new Liste($this->config, null, true);
        $resultat = $liste->donnees([
            'dossier' => $this->dossierTest,
            'emetteur' => 'Bricodepot',
            'facettes' => '0',
            'taille' => '50',
        ]);
        self::assertSame(2, $resultat['total'], 'le filtre par alias couvre tout le canonique');

        // Recherche « dernière facture de X » : l'alias devient le canonique, la plus récente en tête.
        IndexPleinTexte::depuis($this->config, $this->pdo)->synchroniser(null);
        $recherche = new ServiceRecherche($this->pdo, null, false, $this->config);
        $trouve = $recherche->rechercher(new Requete('la dernière facture de Bricodepot', dossier: $this->dossierTest));
        self::assertNull($trouve->erreur?->cause);
        self::assertSame(2, $trouve->total, 'la recherche retrouve les factures du canonique');
        self::assertSame('Facture Brico 2026', $trouve->trouvailles[0]->titre, 'la plus récente d’abord');

        // Le nom complet du canonique fonctionne aussi sur la demande en langage courant.
        $trouveCanonique = $recherche->rechercher(new Requete('dernière facture de Brico Dépôt', dossier: $this->dossierTest));
        self::assertSame(2, $trouveCanonique->total);
        self::assertSame('Facture Brico 2026', $trouveCanonique->trouvailles[0]->titre);
    }

    public function testLeClassementFuturResoutLAliasVersLeCanonique(): void
    {
        $emetteurs = new Emetteurs($this->config);
        $emetteurs->ajouter('Brico Dépôt');
        $emetteurs->ajouter('Bricodepot');
        $emetteurs->fusionner('Brico Dépôt', ['Bricodepot', 'BRICO DÉPÔT SAS'], 'test-doublons');
        $habitudes = new Habitudes($this->pdo);
        $classeur = new ClasseurGed($this->config, $this->pdo, new ClientIaNul(), $habitudes);

        $texte = "Bricodepot\nRue du Magasin 1\n2300 Modeleville\nFACTURE N° F-2026-77\nDate : 05.01.2026\n"
            . "Total TTC CHF 108.10\n";
        $proposition = $classeur->proposer($texte, [], 'Determinations_MAT_2025_242_ANNOTE_sources_8.docx');

        self::assertSame('Brico Dépôt', $proposition['emetteur'],
            'un futur document lu avec l’alias est classé sous le canonique');
        self::assertTrue(Regles::emetteursCorrespondent('Brico Dépôt', $proposition['emetteur']));
        self::assertSame('Facture', $proposition['type']);
        self::assertSame('2026-01-05', $proposition['date']);
    }

    private function deposer(string $titre, string $emetteur, string $date, string $texte): int
    {
        $source = sys_get_temp_dir() . '/gedv2-doublons-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($source, $texte . "\n");
        try {
            return (new DepotFichiers($this->config))->deposer($source, [
                'titre' => $titre,
                'type' => 'Facture',
                'emetteur' => $emetteur,
                'date' => $date,
                'dossier' => $this->dossierTest . '/2026/Facture/' . $emetteur,
                'texte' => $texte,
                'statut' => 'a_controler',
            ]);
        } finally {
            @unlink($source);
        }
    }
}
