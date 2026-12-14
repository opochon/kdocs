<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Socle\Schema as SchemaSocle;
use Ged\Ui\Maquette\FournisseurMain;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Avis du 14.12, point 1 : comme l'Explorateur, un dossier (la racine comprise) ne montre que SON contenu.
 * Les pièces rangées en sous-dossiers n'apparaissent pas en vrac à la racine ; elles reviennent dès que
 * l'utilisateur demande la sous-arborescence ou cherche.
 */
final class DocumentsVueDirecteTest extends TestCase
{
    private PDO $pdo;
    private string $prefixe;
    private string $marque;

    protected function setUp(): void
    {
        $config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $config->get('DB_NAME'));
        Base::assurerBase($config);
        $this->pdo = Base::pdo($config);
        SchemaSocle::installer($this->pdo);
        $this->prefixe = 'vuedirecte-' . bin2hex(random_bytes(4));
        $this->marque = 'Vue directe ' . bin2hex(random_bytes(3));
        $insertion = $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, empreinte, taille, mime, meta, '
            . 'titre, type, emetteur, date_document, montant, etiquettes, statut, source) '
            . "VALUES (?, ?, ?, 10, 'application/pdf', '{}', ?, 'Facture', 'Fournisseur', '2099-12-31', 1243.15, '[]', 'valide', 'dossier')");
        foreach ([1, 2] as $i) {
            $relatif = sprintf('%s/2099/Facture/piece-%d.pdf', $this->prefixe, $i);
            $insertion->execute([$relatif, basename($relatif), hash('sha256', $relatif), $this->marque . ' ' . $i]);
        }
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute([$this->prefixe . '/%']);
    }

    /** @param array<string, string> $parametres @return list<string> */
    private function titres(array $parametres): array
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/documents')
            ->withQueryParams($parametres)
            ->withAttribute('ged.session', ['utilisateur' => 'testeur@gedv2.test', 'compte' => null, 'permissions' => ['*'], 'csrf' => 'jeton']);
        $valeurs = (new FournisseurMain(dirname(__DIR__, 3)))->valeurs($requete);

        return array_values(array_filter(array_map(static fn (array $r): string => (string) ($r['titre'] ?? ''), $valeurs['rows']),
            fn (string $t): bool => str_starts_with($t, $this->marque)));
    }

    public function testLaRacineNueNeMontrePasLesPiecesDesSousDossiers(): void
    {
        self::assertSame([], $this->titres([]));
        self::assertSame([], $this->titres(['dossier' => $this->prefixe]));
    }

    public function testLeDossierQuiLesContientLesMontre(): void
    {
        self::assertCount(2, $this->titres(['dossier' => $this->prefixe . '/2099/Facture']));
    }

    public function testUnFiltreEtLaSousArborescenceLesRetrouvent(): void
    {
        // Un filtre (ici l'émetteur, lu dans l'index SQL) vaut demande de vue transverse, comme la recherche.
        self::assertCount(2, $this->titres(['emetteur' => 'Fournisseur', 'dossier' => $this->prefixe]));
        self::assertCount(2, $this->titres(['dossier' => $this->prefixe, 'recursif' => '1']));
    }
}
