<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\Config;
use Ged\DepotFileserver\EcranDepot;
use Ged\DepotFileserver\Manifeste;
use Ged\Tests\Socle\SupportCorpus;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE (maquette DepotSurveille) : la colonne « Résultat » des derniers fichiers reçus nomme ce qui
 * leur est arrivé — le classement réellement proposé (`Type · Émetteur · JJ.MM.AAAA`), l'attente de
 * classement, ou la disparition du serveur de fichiers. Le statut de la ligne suit ce résultat
 * (Classé / À traiter / Erreur). Aucune valeur n'est inventée : elle se lit dans l'index ouverte.
 */
final class EcranDepotTest extends TestCase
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

    public function testLeResultatDesDerniersFichiersVientDeLIndexEtNommeSonEtat(): void
    {
        $fonds = $this->racine . '/fonds';
        foreach (['2026/facture.txt', '2026/attente.txt', '2026/inconnu.txt'] as $relatif) {
            SupportDepot::ecrire($fonds . '/' . $relatif, 'contenu synthétique');
        }

        $this->document('2026/facture.txt', 'Facture', 'Swisscom Fictif SA', '2026-12-04', 'valide');
        $this->document('2026/attente.txt', 'Relevé', 'Banque Fictive', '2026-11-30', 'a_controler');

        $manifeste = new Manifeste($fonds);
        $manifeste->ecrire([
            '2026/facture.txt' => ['sha256' => str_repeat('a', 64), 'taille' => 21, 'vu_le' => '2026-12-04T08:42:00+00:00', 'etat' => 'present'],
            '2026/attente.txt' => ['sha256' => str_repeat('b', 64), 'taille' => 21, 'vu_le' => '2026-12-04T08:40:00+00:00', 'etat' => 'present'],
            '2026/inconnu.txt' => ['sha256' => str_repeat('c', 64), 'taille' => 21, 'vu_le' => '2026-12-04T08:38:00+00:00', 'etat' => 'present'],
            '2026/parti.txt' => ['sha256' => str_repeat('d', 64), 'taille' => 21, 'vu_le' => '2026-12-04T08:36:00+00:00', 'etat' => 'absent'],
        ], '2026-12-04T08:42:00+00:00');

        $donnees = (new EcranDepot(new Config(dirname(__DIR__, 3)), $this->pdo))->donnees([]);
        $par = [];
        foreach ($donnees['derniers'] as $fichier) {
            $par[$fichier['nom']] = $fichier;
        }

        self::assertSame('Facture · Swisscom Fictif SA · 04.12.2026', $par['facture.txt']['resultat']);
        self::assertSame('Classé', $par['facture.txt']['etat']);

        self::assertSame('Relevé · Banque Fictive · 30.11.2026', $par['attente.txt']['resultat']);
        self::assertSame('À traiter', $par['attente.txt']['etat'], 'une pièce à contrôler n’est pas « Classé »');

        self::assertSame('en attente de classement', $par['inconnu.txt']['resultat']);
        self::assertSame('À traiter', $par['inconnu.txt']['etat']);

        self::assertSame('disparu du serveur de fichiers', $par['parti.txt']['resultat']);
        self::assertSame('Erreur', $par['parti.txt']['etat']);
    }

    /**
     * Le compagnon `.meta.json` vit à côté de la pièce : c'est la fiche du document, pas un fichier reçu.
     * Le compter dupliquait chaque ligne (« Facture_de_démonstration.pdf » et sa fiche, même heure) et
     * gonflait « Reçus aujourd'hui » : la maquette montre une ligne par fichier déposé.
     */
    public function testLesFichiersRecusNeListentPasLeCompagnonMetaJson(): void
    {
        $fonds = $this->racine . '/fonds';
        foreach (['2026/facture.pdf', '2026/facture.pdf.meta.json', '2026/.ged/journal.txt'] as $relatif) {
            SupportDepot::ecrire($fonds . '/' . $relatif, 'contenu synthétique');
        }

        $manifeste = new Manifeste($fonds);
        $manifeste->ecrire([
            '2026/facture.pdf' => ['sha256' => str_repeat('a', 64), 'taille' => 20, 'vu_le' => '2026-12-04T08:42:00+00:00', 'etat' => 'present'],
            '2026/facture.pdf.meta.json' => ['sha256' => str_repeat('b', 64), 'taille' => 20, 'vu_le' => '2026-12-04T08:42:00+00:00', 'etat' => 'present'],
            '2026/.ged/journal.txt' => ['sha256' => str_repeat('c', 64), 'taille' => 20, 'vu_le' => '2026-12-04T08:41:00+00:00', 'etat' => 'present'],
        ], '2026-12-04T08:42:00+00:00');

        $donnees = (new EcranDepot(new Config(dirname(__DIR__, 3)), $this->pdo))->donnees([]);

        self::assertSame(['facture.pdf'], array_column($donnees['derniers'], 'nom'),
            'seule la pièce est un fichier reçu : ni sa fiche .meta.json, ni le journal interne du fonds');
    }

    /**
     * Persona : une pièce supprimée sur le serveur par un collègue doit rester retrouvable depuis l'écran,
     * même après un relevé suivant (le journal des changements, lui, ne montre que le dernier relevé).
     */
    public function testUnePieceDisparueResteListeeAvecUnLienVersSaPage(): void
    {
        $fonds = $this->racine . '/fonds';
        SupportDepot::ecrire($fonds . '/2026/present.txt', 'contenu synthétique');
        $this->document('2026/present.txt', 'Facture', 'Fournisseur Fictif', '2026-12-04', 'valide');
        $this->document('2026/parti.txt', 'Facture', 'Fournisseur Fictif', '2026-12-05', 'valide');
        $this->pdo->exec("UPDATE documents SET absent_depuis = '2026-12-15 23:29:56' WHERE nom = 'parti.txt'");

        $donnees = (new EcranDepot(new Config(dirname(__DIR__, 3)), $this->pdo))->donnees([]);

        self::assertCount(1, $donnees['disparus']);
        self::assertSame('parti.txt', $donnees['disparus'][0]['nom']);
        self::assertGreaterThan(0, $donnees['disparus'][0]['id']);
        self::assertMatchesRegularExpression('#^16/12/2026 00:29$#', $donnees['disparus'][0]['depuis']);
    }

    private function document(string $relatif, string $type, string $emetteur, string $date, string $statut): void
    {
        $requete = $this->pdo->prepare(
            'INSERT INTO documents (chemin_relatif, nom, titre, type, emetteur, date_document, statut,'
            . ' empreinte, taille, mime, meta, cree_le, maj_le)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, 21, ?, ?, NOW(), NOW())',
        );
        $requete->execute([
            $relatif, basename($relatif), basename($relatif), $type, $emetteur, $date, $statut,
            hash('sha256', $relatif), 'text/plain', json_encode(['titre' => basename($relatif)]),
        ]);
    }
}
