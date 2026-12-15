<?php

declare(strict_types=1);

namespace Ged\Tests\Fiche;

use Ged\Config;
use Ged\Fiche\Historique;
use Ged\Ui\Maquette\FournisseurJournaux;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Test utilisateur « qui a fait quoi » : la fiche d'une pièce dit qui l'a déposée et qui a corrigé son
 * classement, et le journal général nomme la pièce au lieu d'afficher « document:143 ».
 */
final class ActiviteQuiATFaitQuoiTest extends TestCase
{
    private string $bac;
    private string|false $securiteAvant;
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
        $this->bac = sys_get_temp_dir() . '/gedv2-activite-' . bin2hex(random_bytes(4));
        mkdir($this->bac, 0775, true);
        $this->securiteAvant = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $this->bac);
        $entrees = [
            ['2026-12-15T23:33:51+00:00', 'depot_document', 'alice@exemple.test',
                ['objet' => 'document:9001', 'document' => 9001, 'chemin' => '2026/Facture/Fournisseur/Facture 12.pdf']],
            ['2026-12-15T23:34:10+00:00', 'classement_document', 'alice@exemple.test',
                ['objet' => 'document:9001', 'document' => 9001, 'initial' => true, 'deplace' => false,
                    'type' => 'Facture', 'emetteur' => 'Fournisseur Fictif SA', 'source_classement' => 'regle']],
            ['2026-12-16T08:00:00+00:00', 'classement_document', 'marie.dupont@exemple.test',
                ['objet' => 'document:9001', 'document' => 9001, 'deplace' => false,
                    'type' => 'Note de crédit', 'emetteur' => 'Fournisseur Fictif SA', 'source_classement' => 'humain']],
            ['2026-12-16T08:05:00+00:00', 'connexion', 'marie.dupont@exemple.test', ['objet' => 'compte:marie.dupont@exemple.test']],
            ['2026-12-16T08:06:00+00:00', 'classement_document', 'bob@exemple.test',
                ['objet' => 'document:9002', 'document' => 9002, 'deplace' => false, 'type' => 'Contrat', 'source_classement' => 'humain']],
        ];
        $lignes = [];
        foreach ($entrees as [$quand, $action, $acteur, $contexte]) {
            $lignes[] = json_encode(['horodatage' => $quand, 'action' => $action, 'utilisateur' => $acteur,
                'contexte' => $contexte, 'precedent' => ''], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        file_put_contents($this->bac . '/audit.ndjson', implode("\n", $lignes) . "\n");
    }

    protected function tearDown(): void
    {
        $this->securiteAvant === false ? putenv('SECURITE_DOSSIER') : putenv('SECURITE_DOSSIER=' . $this->securiteAvant);
        @unlink($this->bac . '/audit.ndjson');
        @rmdir($this->bac);
    }

    public function testLaFicheNommeCeluiQuiADeposeEtCeluiQuiACorrigeLeClassement(): void
    {
        $historique = (new Historique(new Config($this->racine)))->pour(9001);
        $quois = array_column($historique, 'quoi');

        self::assertContains('Déposé par Alice', $quois);
        self::assertContains('Classé automatiquement : Facture · Fournisseur Fictif SA', $quois);
        self::assertContains('Classement corrigé ou confirmé par Marie Dupont : Note de crédit · Fournisseur Fictif SA', $quois);
        self::assertSame('Classement corrigé ou confirmé par Marie Dupont : Note de crédit · Fournisseur Fictif SA', $quois[0],
            'le geste le plus récent est en tête');
        $texte = implode(' | ', $quois);
        self::assertStringNotContainsString('Bob', $texte, 'le geste d’une autre pièce n’apparaît pas');
        self::assertStringNotContainsString('Connexion', $texte, 'une connexion ne regarde pas la fiche');
        self::assertStringNotContainsString('@exemple.test', $texte, 'jamais l’identifiant brut');
    }

    public function testLeJournalNommeLaPieceAuLieuDeDocumentDeuxPointsNumero(): void
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', '/journaux')->withCookieParams(['gedv2_csrf' => 'jeton']);
        $valeurs = (new FournisseurJournaux($this->racine))->valeurs($requete);
        $objets = array_column($valeurs['lignes'], 'o');

        self::assertContains('Facture 12', $objets, 'le dépôt est nommé par le fichier de la pièce');
        foreach ($objets as $objet) {
            self::assertDoesNotMatchRegularExpression('~^document:\d+$~', $objet, 'aucun numéro interne nu à l’écran');
        }
    }

    public function testLActiviteDeLAccueilEcritLesGestesEnMotsEtNommeLaPiece(): void
    {
        $widgets = new \Ged\Ui\Widgets(new Config($this->racine), null, 'alice@exemple.test', null, true);
        $contenu = $widgets->contenu('tableau-de-bord', 'activite');
        $lignes = array_map(static fn (array $e): string => $e['action'] . ' · ' . $e['objet'], $contenu['entrees']);

        self::assertContains('Dépôt du document · Facture 12', $lignes);
        self::assertContains('Classement du document · Document n° 9001', $lignes);
        self::assertSame([], array_filter($lignes, static fn (string $l): bool => str_contains($l, '_') || str_contains($l, 'document:')),
            'ni clé brute ni numéro interne nu');
    }
}
