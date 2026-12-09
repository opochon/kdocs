<?php

declare(strict_types=1);

namespace Ged\Tests\Contrats;

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIa;
use Ged\Classement\Habitudes;
use Ged\Classement\ReponseIa;
use Ged\Classement\Schema;
use Ged\Config;
use Ged\Contrats\Classeur;
use PDO;
use PHPUnit\Framework\TestCase;

/** Une proposition automatique est toujours explicable et jamais une catégorie fourre-tout. */
abstract class ClasseurContrat extends TestCase
{
    protected PDO $pdo;
    protected Config $config;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 2));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        Schema::installer($this->pdo);
        $this->pdo->beginTransaction();
        // Le contrat mesure une proposition AUTOMATIQUE sur un état neutre : aucune habitude ni modèle
        // appris par un autre fichier de test ne doit décider à sa place (échec d'ordre du 03.12 :
        // un modèle bayésien laissé dans la base gedv2_test faisait échouer la validation corroborée,
        // « confiance insuffisante (0.81 < 0.85) » sur une pièce que l'IA corroborait à 0,99).
        // Les trois tables d'apprentissage sont vidées DANS la transaction du cas : quel que soit
        // l'ordre des fichiers de la porte, le contrat ne dépend plus de ce qu'un autre banc a appris.
        foreach (['classement_choix', 'classement_modele', 'classement_expertise'] as $table) {
            $this->pdo->exec('DELETE FROM ' . $table);
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM classement_modele')->fetchColumn(),
            'état d’apprentissage neutre exigé : le contrat ne mesure pas un modèle appris ailleurs');
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    abstract protected function classeur(?ClientIa $ia = null): Classeur;

    public function testUnePropositionRespecteLaFormeDuContrat(): void
    {
        $p = $this->classeur()->proposer('Texte sans indice de classement.', [], 'piece.pdf');
        self::assertSame(['titre', 'type', 'emetteur', 'date', 'montant', 'devise', 'etiquettes', 'dossier', 'suggestions', 'confiance', 'source', 'preuve', 'justifications', 'valide', 'raison'], array_keys($p));
        self::assertSame('bool', get_debug_type($p['valide']), 'valide est un booléen');
        self::assertSame('array', get_debug_type($p['etiquettes']), 'les étiquettes sont une liste');
        self::assertSame('array', get_debug_type($p['suggestions']),
            'chaque valeur proposée porte sa source et sa raison courte');
        self::assertSame('array', get_debug_type($p['justifications']),
            'chaque champ proposé porte sa justification, même vide');
        foreach ($p['justifications'] as $champ => $justification) {
            self::assertSame('string', get_debug_type($champ), 'le champ justifié est nommé');
            self::assertArrayHasKey('source', $justification, 'la source du champ ' . $champ . ' est nommée');
            self::assertArrayHasKey('passage', $justification, 'le passage du champ ' . $champ . ' est nommé');
        }
        self::assertGreaterThanOrEqual(0.0, $p['confiance']);
        self::assertLessThanOrEqual(1.0, $p['confiance']);
    }

    public function testAutreNEstJamaisValideSeul(): void
    {
        $ia = new IaContrat(new ReponseIa('Autre', null, null, null, null, [], 0.99, 'contrat'));
        $p = $this->classeur($ia)->proposer('Bonjour, pièce non classable.', [], 'piece.pdf');
        self::assertSame('Autre', $p['type']);
        self::assertFalse($p['valide']);
        self::assertNotEmpty($p['raison']);
    }

    public function testUnTypeSansPreuveNEstJamaisValideSeul(): void
    {
        $ia = new IaContrat(new ReponseIa('Contrat', null, null, null, null, [], 0.99, 'contrat'));
        $p = $this->classeur($ia)->proposer('Bonjour, pièce sans mot-clé métier.', [], 'piece.pdf');
        self::assertSame('Contrat', $p['type']);
        self::assertFalse($p['valide']);
        self::assertNotEmpty($p['raison']);
    }

    public function testUneValidationAutomatiquePorteToujoursUnePreuve(): void
    {
        $ia = new IaContrat(new ReponseIa('Facture', 'Atelier Exemple SA', 'Facture F-2026-01', '2026-09-29', 12.50, [], 0.99, 'contrat'));
        $p = $this->classeur($ia)->proposer("Atelier Exemple SA\nFACTURE N° F-2026-01\nDate : 29.09.2026", [], 'piece.pdf');
        self::assertTrue($p['valide']);
        self::assertNotEmpty($p['preuve']);
    }

    public function testUneValidationAutomatiqueExigeUneDateCredibleEtConcordante(): void
    {
        $ia = new IaContrat(new ReponseIa('Facture', 'Atelier Exemple SA', null, null, null, [], 0.99, 'contrat'));
        $p = $this->classeur($ia)->proposer("Atelier Exemple SA\nFACTURE N° F-2026-02", [], 'piece.pdf');

        self::assertFalse($p['valide']);
        self::assertStringContainsString('date', (string) $p['raison']);
    }

    /** Une compatibilité de famille ne permet jamais d'inventer le sous-type IA. */
    public function testUneFamilleCompatibleNeValideQueLeTypeGeneralProuveParLesDeuxSources(): void
    {
        $ia = new IaContrat(new ReponseIa('Police d’assurance', 'Banque Exemple SA', null,
            '2026-09-29', null, [], 0.99, 'contrat'));
        $p = $this->classeur($ia)->proposer("Banque Exemple SA\nCONTRAT de crédit hypothécaire\nDate : 29.09.2026", [], 'credit.pdf');

        self::assertSame('Police d’assurance', $p['type'], 'le sous-type reste une suggestion, pas une validation');
        self::assertFalse($p['valide']);
        self::assertStringContainsString('sous-type', (string) $p['raison']);
    }
}

final class IaContrat implements ClientIa
{
    public function __construct(private readonly ?ReponseIa $reponse) {}
    public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa { return $this->reponse; }
    public function aExpire(): bool { return false; }
    public function disponible(): bool { return $this->reponse !== null; }
    public function modele(): string { return 'contrat'; }
}
