<?php

declare(strict_types=1);

namespace Ged\Tests\RecetteMetier;

use Ged\Kernel;
use Ged\Securite\JournalAudit;
use Ged\Tests\Workflows\SupportWorkflows;
use Ged\Workflows\Circuits;
use Ged\Workflows\Gabarits;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle 3 de la recette 0.7.0-rc1 : un modèle de workflow ne route jamais dans le vide.
 *
 * À l'installation « Facture à seuil », les groupes cibles `direction` et `comptabilite` absents sont
 * créés (vides, nommés). Si la création n'est pas possible, l'installation est BLOQUÉE et l'écran
 * nomme les groupes manquants au lieu d'installer un circuit fantôme.
 */
#[Group('lent')]
final class GabaritsGroupesTest extends TestCase
{
    use SupportWorkflows;

    protected function setUp(): void
    {
        $this->setUpWorkflows();
        \Ged\Securite\Schema::installer($this->pdo, new JournalAudit($this->racine . '/audit.ndjson'));
        $this->pdo->exec("DELETE FROM securite_groupes WHERE nom IN ('direction', 'comptabilite', 'responsable')");
    }

    protected function tearDown(): void
    {
        $this->tearDownWorkflows();
    }

    public function testLesGroupesCiblesAbsentsSontCreesVidesEtNommes(): void
    {
        $resultat = Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL);

        self::assertTrue($resultat['installe'], 'le circuit est installé quand ses groupes existent');
        self::assertSame([], $resultat['avertissements']);
        self::assertContains('direction', $resultat['groupes_crees']);
        self::assertContains('comptabilite', $resultat['groupes_crees']);

        foreach (['direction', 'comptabilite'] as $nom) {
            $groupe = $this->groupe($nom);
            self::assertNotNull($groupe, "le groupe cible « $nom » existe");
            self::assertSame($groupe['id'], (int) $groupe['id']);
            self::assertSame(0, (int) $this->pdo->query(
                'SELECT COUNT(*) FROM securite_groupes_comptes WHERE groupe_id = ' . (int) $groupe['id']
            )->fetchColumn(), "le groupe « $nom » est créé VIDE");
        }
        self::assertNotNull((new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL));
    }

    public function testSansCreationPossibleLInstallationEstBloqueeEtNommeLesGroupes(): void
    {
        $resultat = Gabarits::installer($this->pdo, Gabarits::FACTURE_A_SEUIL, false);

        self::assertFalse($resultat['installe'], 'aucun circuit n’est installé dans le vide');
        self::assertTrue($resultat['bloquant']);
        self::assertStringContainsString('direction', implode(' ; ', $resultat['avertissements']));
        self::assertStringContainsString('comptabilite', implode(' ; ', $resultat['avertissements']));
        self::assertNull((new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL),
            'le circuit ne doit pas exister quand les groupes cibles manquent');
    }

    public function testLEcranNommeLesGroupesManquantsQuandLaTableDesGroupesEstAbsente(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS securite_groupes');
        try {
            $requete = (new ServerRequestFactory())->createServerRequest('POST', '/workflows/gabarits/' . Gabarits::FACTURE_A_SEUIL);
            $reponse = Kernel::creer(dirname(__DIR__, 3))->handle($requete);
            $corps = (string) $reponse->getBody();

            self::assertSame(422, $reponse->getStatusCode(), 'un avertissement bloquant n’est pas un succès muet');
            self::assertStringContainsString('direction', $corps);
            self::assertStringContainsString('comptabilite', $corps);
            self::assertStringContainsString('groupe', mb_strtolower($corps));
            self::assertNull((new Circuits($this->pdo))->parGabarit(Gabarits::FACTURE_A_SEUIL));
        } finally {
            \Ged\Securite\Schema::installer($this->pdo, new JournalAudit($this->racine . '/audit.ndjson'));
        }
    }

    /** @return array<string, mixed>|null */
    private function groupe(string $nom): ?array
    {
        $requete = $this->pdo->prepare('SELECT id, nom, role_code FROM securite_groupes WHERE nom = ?');
        $requete->execute([$nom]);
        $ligne = $requete->fetch();

        return $ligne === false ? null : $ligne;
    }
}
