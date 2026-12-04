<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Ui\Widgets;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/** Le badge Workflows compte les étapes accessibles, jamais les huit cartes visibles du widget. */
final class CadreCompteurTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $lecteur;
    private int $compte;
    private int $definition;
    private string $prefixe;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        \Ged\Socle\Schema::installer($this->pdo);
        \Ged\Securite\Schema::installer($this->pdo);
        \Ged\Workflows\Schema::installer($this->pdo);
        $this->pdo->beginTransaction();
        $jeton = bin2hex(random_bytes(5));
        $this->lecteur = 'oracle-cadre-' . $jeton . '@gedv2.test';
        $this->prefixe = 'oracle-cadre-' . $jeton;
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$this->lecteur, 'compte-synthetique-inconnectable', 'utilisateur']);
        $this->compte = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO workflow_definitions (genre, nom, actif, corps) VALUES (?, ?, 1, ?)')
            ->execute(['circuit', 'Validation fictive ' . $jeton, json_encode([
                'etats' => [['nom' => 'a_valider']],
                'transitions' => [['de' => 'a_valider', 'vers' => 'valide', 'libelle' => 'Approuver']],
            ], JSON_THROW_ON_ERROR)]);
        $this->definition = (int) $this->pdo->lastInsertId();
        $this->donnerLecture($this->prefixe . '/autorise');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testLeCompteurDepasseLaLimiteDuWidgetEtRespecteAssignationPresenceEtAcl(): void
    {
        $attendus = [];
        for ($i = 0; $i < 10; ++$i) {
            $attendus[] = $this->ajouterEtape($this->lecteur);
        }
        $this->ajouterEtape('autre-compte-fictif@gedv2.test');
        $this->ajouterEtape($this->lecteur, supprime: true);
        $this->ajouterEtape($this->lecteur, absent: true);
        $this->ajouterEtape($this->lecteur, lisible: false);

        $widgets = new Widgets($this->config, $this->pdo, $this->lecteur, $this->compte, false);
        self::assertSame(10, $widgets->compterWorkflows(),
            'dix étapes assignées et lisibles, hors documents supprimés/absents ou non autorisés');
        $cartes = $widgets->contenu('tableau-de-bord', 'workflows')['etapes'];
        self::assertCount(8, $cartes, 'le widget garde sa limite de présentation');
        foreach ($cartes as $carte) {
            self::assertContains($carte['document'], $attendus);
            self::assertSame($this->lecteur, $carte['assigne_a']);
        }
    }

    public function testUnCompteurVideEstZeroMaisUneBaseIndisponibleResteInconnue(): void
    {
        $widgets = new Widgets($this->config, $this->pdo, $this->lecteur, $this->compte, false);
        self::assertSame(0, $widgets->compterWorkflows());

        $sansBase = new Widgets($this->config, null, $this->lecteur, $this->compte, false);
        self::assertNull($sansBase->compterWorkflows(), 'une base absente ne signifie jamais zéro étape');
        self::assertStringContainsString('indisponibles', $sansBase->contenu('tableau-de-bord', 'workflows')['message']);
    }

    public function testUneErreurDeLectureDuCompteurNeDevientPasUnFauxZero(): void
    {
        $baseMuette = $this->createMock(PDO::class);
        $baseMuette->method('prepare')->willThrowException(new PDOException('panne synthétique du compteur'));
        $widgets = new Widgets($this->config, $baseMuette, $this->lecteur, $this->compte, false);

        self::assertNull($widgets->compterWorkflows());
        self::assertStringContainsString('panne synthétique du compteur',
            $widgets->contenu('tableau-de-bord', 'workflows')['message']);
    }

    private function donnerLecture(string $chemin): void
    {
        $this->pdo->prepare('INSERT INTO securite_groupes (nom, role_code) VALUES (?, ?)')
            ->execute([$this->prefixe, 'utilisateur']);
        $groupe = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO securite_groupes_comptes (groupe_id, compte_id) VALUES (?, ?)')
            ->execute([$groupe, $this->compte]);
        $this->pdo->prepare('INSERT INTO securite_dossiers (parent_id, chemin_relatif) VALUES (NULL, ?)')
            ->execute([$chemin]);
        $dossier = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO securite_dossiers_droits (dossier_id, groupe_id, action_code, autorise) VALUES (?, ?, ?, 1)')
            ->execute([$dossier, $groupe, 'lire']);
    }

    private function ajouterEtape(string $assigne, bool $supprime = false, bool $absent = false, bool $lisible = true): int
    {
        $jeton = bin2hex(random_bytes(5));
        $chemin = $this->prefixe . ($lisible ? '/autorise/' : '/confidentiel/') . $jeton . '.txt';
        $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, statut, empreinte, taille, mime, meta, supprime_le, absent_depuis)'
            . ' VALUES (?, ?, ?, ?, ?, ?, 12, ?, ?, ?, ?)')
            ->execute([$chemin, $jeton . '.txt', 'Facture fictive ' . $jeton, 'Facture', 'valide',
                hash('sha256', $jeton), 'text/plain', '{}', $supprime ? '2026-12-04 10:00:00' : null,
                $absent ? '2026-12-04 10:00:00' : null]);
        $document = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO workflow_instances (definition_id, document_id, etat, assigne_a) VALUES (?, ?, ?, ?)')
            ->execute([$this->definition, $document, 'a_valider', $assigne]);

        return $document;
    }
}
