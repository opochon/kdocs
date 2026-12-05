<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Ui\Schema;
use Ged\Ui\Widgets;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Disposition des widgets par utilisateur et contenus bornés de l'accueil (lot v3-accueil).
 *
 * La disposition est une donnée d'INDEX reconstructible : une ligne par couple (utilisateur, écran),
 * jamais une suppression — « Rétablir par défaut » réécrit la ligne.
 */
final class WidgetsTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $utilisateur;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'les tests ne touchent que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        Schema::installer($this->pdo);
        $this->utilisateur = 'test-widgets-' . bin2hex(random_bytes(4)) . '@gedv2.test';
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM ui_dispositions WHERE utilisateur = ?')->execute([$this->utilisateur]);
        $this->pdo->exec("DELETE FROM documents WHERE chemin_relatif LIKE 'test-widgets/%'");
        try {
            $this->pdo->exec("DELETE FROM recherche_textes WHERE chemin LIKE 'test-widgets/%'");
        } catch (\PDOException) {
            // La table de recherche n'est installée que par le test qui l'exerce.
        }
    }

    public function testLaDispositionParDefautDistingueAdministrateurEtUtilisateur(): void
    {
        $admin = Widgets::depuisRacine(dirname(__DIR__, 3), 'admin@gedv2.test', null, true)->disposition('tableau-de-bord');
        $utilisateur = Widgets::depuisRacine(dirname(__DIR__, 3), 'lecteur@gedv2.test', null, false)->disposition('tableau-de-bord');

        self::assertSame(['a-classer', 'workflows', 'recents', 'activite'], array_column($admin, 'id'), 'composition de la maquette pour l’administrateur');
        self::assertSame(array_column($admin, 'id'), array_column($utilisateur, 'id'), 'même composition ; les services filtrent les données selon les droits');
        foreach ($admin as $widget) {
            self::assertContains($widget['taille'], Widgets::TAILLES);
        }
    }

    public function testLaDispositionEstEnregistreeParUtilisateurEtRelue(): void
    {
        $widgets = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, false);
        $widgets->enregistrer('tableau-de-bord', [
            ['id' => 'recherche', 'taille' => '1-2'],
            ['id' => 'recents', 'taille' => '1-2'],
            ['id' => 'favoris', 'taille' => 'pleine', 'reduit' => true],
        ]);

        $relue = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, false)->disposition('tableau-de-bord');
        self::assertSame(['recherche', 'recents', 'favoris'], array_column($relue, 'id'));
        self::assertSame(['1-2', '1-2', 'pleine'], array_column($relue, 'taille'));
        self::assertTrue($relue[2]['reduit']);

        $autre = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur . '.autre', null, false)->disposition('tableau-de-bord');
        self::assertNotSame(array_column($relue, 'id'), array_column($autre, 'id'), 'chaque utilisateur a sa page');
    }

    /**
     * Oracle v3-perf : la page du tableau de bord reçoit le contenu de TOUS ses widgets d'un coup.
     * Avant, chaque widget rappelait sa route JSON après le chargement (huit requêtes en file sur un
     * serveur mono-processus, networkidle médian ~1,8 s).
     */
    public function testLesContenusInitiauxCouvrentTouteLaDispositionEnUneLecture(): void
    {
        $widgets = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, true);
        $disposition = $widgets->disposition('tableau-de-bord');
        $contenus = $widgets->contenus('tableau-de-bord');

        self::assertSame(array_column($disposition, 'id'), array_keys($contenus),
            'un contenu initial par widget de la disposition, dans le même ordre');
        foreach ($contenus as $id => $contenu) {
            self::assertArrayHasKey('ok', $contenu, $id);
            self::assertTrue($contenu['ok'], $id . ' : ' . json_encode($contenu['erreur'] ?? null));
            self::assertArrayHasKey('donnees', $contenu, $id);
        }
    }

    public function testUnWidgetOuUneTailleInconnueEstRefuseNommement(): void
    {
        $widgets = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, false);
        foreach ([
            [[['id' => 'widget-inconnu', 'taille' => '1-2']], 'widget-inconnu'],
            [[['id' => 'recents', 'taille' => 'quatre-cinquiemes']], 'taille'],
            [[['id' => 'recents', 'taille' => '1-2'], ['id' => 'recents', 'taille' => 'pleine']], 'doublon'],
        ] as $cas) {
            try {
                $widgets->enregistrer('tableau-de-bord', $cas[0]);
                self::fail('disposition invalide acceptée');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($cas[1], $e->getMessage());
            }
        }
    }

    public function testRetablirEcritLaDispositionParDefautSansSupprimerLaLigne(): void
    {
        $widgets = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, false);
        $widgets->enregistrer('tableau-de-bord', [['id' => 'recherche', 'taille' => 'pleine']]);
        $widgets->reinitialiser('tableau-de-bord');

        $requete = $this->pdo->prepare('SELECT widgets FROM ui_dispositions WHERE utilisateur = ? AND ecran = ?');
        $requete->execute([$this->utilisateur, 'tableau-de-bord']);
        $brut = $requete->fetchColumn();
        self::assertIsString($brut);
        $decoded = json_decode($brut, true);
        self::assertIsArray($decoded);
        self::assertContains('a-classer', array_column($decoded, 'id'));
    }

    public function testAClasserEstBorneEtNeLitPasToutLeFonds(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->insererDocument('a_controler', '2026-10-' . str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT));
        }
        $widgets = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, true);
        $contenu = $widgets->contenu('tableau-de-bord', 'a-classer');

        self::assertSame(Widgets::MAX_CONTENU, count($contenu['documents']));
        self::assertGreaterThanOrEqual(25, $contenu['total']);
        self::assertArrayHasKey('types', $contenu);
        self::assertArrayHasKey('courant', $contenu);
    }

    public function testEtatDuFondsCompteLesVivantsEtDonneUnLienParChiffre(): void
    {
        $this->insererDocument('a_controler', null);
        $this->insererDocument('valide', '2026-11-01');
        $this->insererDocument('valide', null, true);

        $widgets = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, true);
        $contenu = $widgets->contenu('tableau-de-bord', 'etat-fonds');

        self::assertGreaterThanOrEqual(2, $contenu['documents']);
        self::assertGreaterThanOrEqual(1, $contenu['a_classer']);
        self::assertGreaterThanOrEqual(1, $contenu['classes_semaine']);
        self::assertGreaterThanOrEqual(1, $contenu['sans_date']);
        foreach (['documents', 'a_classer', 'classes_semaine', 'sans_date'] as $cle) {
            self::assertStringStartsWith('/explorateur', $contenu['liens'][$cle]);
        }
    }

    /**
     * Le chiffre « Documents » compte TOUT le fonds : son lien doit ouvrir la liste transverse
     * (un `tri` force la vue transverse dans documents.js), pas la racine du dossier qui n'affiche
     * que ses enfants directs. Sans cela, le chiffre annoncé et la liste ouverte ne concordent pas.
     */
    public function testLeChiffreDocumentsOuvreLaVueTransverseDeToutLeFonds(): void
    {
        $this->insererDocument('valide', '2026-11-01');

        $widgets = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, true);
        $contenu = $widgets->contenu('tableau-de-bord', 'etat-fonds');

        self::assertSame('/explorateur?tri=date_desc', $contenu['liens']['documents'],
            'le chiffre Documents ouvre la liste de tout le fonds, pas la racine seule');
        $widgets->enregistrer('tableau-de-bord', [['id' => 'etat-fonds', 'taille' => '1-3']]);
        $rendus = $widgets->disposition('tableau-de-bord');
        $etatFonds = array_values(array_filter($rendus, static fn (array $w): bool => $w['id'] === 'etat-fonds'));
        self::assertSame('/explorateur?tri=date_desc', $etatFonds[0]['tout_voir'] ?? null,
            '« Tout voir » de l’État du fonds montre le même périmètre que le chiffre Documents');
    }

    public function testLaRechercheRapideRendCinqResultatsAuPlusAvecUnExtrait(): void
    {
        \Ged\Recherche\Schema::installer($this->pdo);
        for ($i = 0; $i < 7; $i++) {
            $id = $this->insererDocument('valide', '2026-10-01');
            $this->pdo->prepare('INSERT INTO recherche_textes (cle, chemin, document_id, titre, contenu, signature)'
                . ' VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE contenu = VALUES(contenu)')
                ->execute([hash('sha256', 'test-widgets/' . $id), 'test-widgets/' . $id . '.txt', $id,
                    'Contrat de maintenance ' . $i, 'Le contrat de maintenance annuelle prévoit une visite.', 'sig-' . $i]);
        }

        $widgets = Widgets::depuisRacine(dirname(__DIR__, 3), $this->utilisateur, null, true);
        $contenu = $widgets->contenu('tableau-de-bord', 'recherche', ['q' => 'maintenance']);

        self::assertLessThanOrEqual(5, count($contenu['resultats']));
        self::assertNotSame('', $contenu['resultats'][0]['extrait'] ?? '');
    }

    private function insererDocument(string $statut, ?string $date, bool $supprime = false): int
    {
        $jeton = bin2hex(random_bytes(6));
        $chemin = 'test-widgets/' . $jeton . '.txt';
        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, emetteur, date_document, statut,'
            . ' empreinte, taille, mime, meta, supprime_le) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 12, ?, ?, ?)')
            ->execute([$chemin, $jeton . '.txt', 'Document synthétique ' . $jeton, 'Facture', 'Atelier Fictif SA',
                $date, $statut, hash('sha256', $jeton), 'text/plain', json_encode(['titre' => 'Document synthétique ' . $jeton]),
                $supprime ? date('Y-m-d H:i:s') : null]);

        return (int) $this->pdo->lastInsertId();
    }
}
