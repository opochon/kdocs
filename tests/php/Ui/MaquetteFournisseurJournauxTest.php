<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Maquette\FournisseurJournaux;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur JOURNAUX : les clés sont EXACTEMENT celles de
 * `renderVals()` de la maquette, et les textes figés (compteur, intégrité,
 * volet avant/après) viennent du journal d'audit réel.
 */
final class MaquetteFournisseurJournauxTest extends TestCase
{
    private string $bac;
    private string|false $securiteAvant;
    private string|false $storageAvant;
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
        $this->bac = sys_get_temp_dir() . '/gedv2-maquette-journaux-' . bin2hex(random_bytes(4));
        mkdir($this->bac, 0775, true);
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('SECURITE_DOSSIER=' . $this->bac);
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');
        $lignes = [];
        foreach ([
            ['e2e-journal', 'e2e', ['cible' => 'e2e-journal-abc'], '2026-12-04T10:00:00+00:00'],
            ['changement_metadonnees', 'marie.b', ['objet' => 'Facture fictive', 'avant' => 'Fournisseur inconnu', 'apres' => 'Fournisseur Fictif SA', 'document' => 7], '2026-12-04T10:01:00+00:00'],
        ] as $entree) {
            $ligne = [
                'horodatage' => $entree[3], 'action' => $entree[0],
                'utilisateur' => $entree[1], 'contexte' => $entree[2], 'precedent' => '',
            ];
            $encode = json_encode($ligne, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            self::assertIsString($encode);
            $lignes[] = $encode;
        }
        file_put_contents($this->bac . '/audit.ndjson', implode("\n", $lignes) . "\n");
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        @unlink($this->bac . '/audit.ndjson');
        @rmdir($this->bac . '/fonds');
        @rmdir($this->bac);
    }

    public function testLeContratDeClefsEstCeluiDeLaMaquette(): void
    {
        $valeurs = (new FournisseurJournaux($this->racine))->valeurs($this->requete([]));
        self::assertSame([
            'lignes', 'detail', 'onglets', 'actions', 'utilisateurs', 'periodes', 'par_page', 'onglet',
            'q', 'resume', 'verifiees', 'integrite_ok', 'integrite_ecarts', 'erreur', 'vide', 'csrf', 'export_url',
        ], array_keys($valeurs));
        self::assertSame(['d', 'p', 'a', 'o', 'src', 'c', 'detailJson', 'style'], array_keys($valeurs['lignes'][0]));
    }

    public function testLesTextesFigesDeLaMaquetteSontDesValeurs(): void
    {
        $valeurs = (new FournisseurJournaux($this->racine))->valeurs($this->requete([]));
        self::assertSame('2 événements · chaîne d’intégrité vérifiable', $valeurs['resume']);
        self::assertSame(2, count($valeurs['lignes']));
        self::assertTrue($valeurs['detail']['a_avant_apres']);
        self::assertSame('Fournisseur inconnu', $valeurs['detail']['avant_apres'][0]['avant']);
        self::assertSame('Fournisseur Fictif SA', $valeurs['detail']['avant_apres'][0]['apres']);
        self::assertSame('Empreinte', $valeurs['detail']['champs'][5]['libelle']);
        self::assertSame('/documents/7', $valeurs['detail']['lien']);
    }

    public function testLeFiltreParActionVientDeLaRequeteEtPasDeLaMaquette(): void
    {
        $valeurs = (new FournisseurJournaux($this->racine))->valeurs($this->requete(['action' => 'e2e-journal']));
        self::assertSame(1, count($valeurs['lignes']));
        self::assertSame('e2e-journal-abc', $valeurs['lignes'][0]['o']);
        self::assertTrue($valeurs['actions'][0]['sel'] || $valeurs['actions'][1]['sel']);
    }

    public function testLIntegriteVerifieeEstUneValeur(): void
    {
        $valeurs = (new FournisseurJournaux($this->racine))->valeurs($this->requete(['integrite' => 'ok', 'verifiees' => '2']));
        self::assertTrue($valeurs['integrite_ok']);
        self::assertSame(2, $valeurs['verifiees']);
        self::assertSame('2 événements · chaîne d’intégrité vérifiée ✓', $valeurs['resume']);
    }

    /** @param array<string, string> $parametres */
    private function requete(array $parametres): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/journaux')
            ->withQueryParams($parametres)
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
    }
}
