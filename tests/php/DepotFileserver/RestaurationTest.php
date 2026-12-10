<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\Arborescence;
use Ged\DepotFileserver\DepotSepare;
use Ged\DepotFileserver\HorlogeFigee;
use Ged\DepotFileserver\Restauration;
use Ged\DepotFileserver\Veille;
use Ged\Securite\JournalAudit;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de la RESTAURATION depuis le dépôt séparé : ce que la veille a garanti doit pouvoir
 * revenir. Les quatre règles testées sont celles du lot : l'inventaire nomme les versions et les
 * fichiers disparus avec date et empreinte ; un fichier vivant est copié AVANT tout écrasement ;
 * l'écriture est atomique et l'empreinte vérifiée ; un fichier supprimé ne recouvre jamais une
 * place réoccupée. Chaque restauration laisse une entrée d'audit (qui, quoi, quand).
 */
final class RestaurationTest extends TestCase
{
    private string $fonds;
    private string $garantie;
    private string $audit;

    protected function setUp(): void
    {
        $this->fonds = SupportDepot::dossier('restauration-fonds');
        $this->garantie = SupportDepot::dossier('restauration-garantie');
        $this->audit = $this->fonds . '/' . Arborescence::INTERNE . '/audit.ndjson';
    }

    protected function tearDown(): void
    {
        SupportDepot::supprimer($this->fonds);
        SupportDepot::supprimer($this->garantie);
    }

    private function veille(string $instant = '2026-10-13T10:00:00+02:00'): Veille
    {
        return new Veille($this->fonds, new DepotSepare($this->garantie), new HorlogeFigee($instant));
    }

    private function service(): Restauration
    {
        return new Restauration($this->fonds, new DepotSepare($this->garantie), new JournalAudit($this->audit));
    }

    /** @return array<string, array<string,mixed>> entrées indexées par empreinte */
    private function parEmpreinte(): array
    {
        $parEmpreinte = [];
        foreach ($this->service()->inventaire()['entrees'] as $entree) {
            $parEmpreinte[(string) $entree['empreinte']] = $entree;
        }

        return $parEmpreinte;
    }

    /** @return list<array<string,mixed>> entrées du journal d'audit */
    private function audit(): array
    {
        if (!is_file($this->audit)) {
            return [];
        }
        $entrees = [];
        foreach (file($this->audit, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ligne) {
            $decode = json_decode($ligne, true);
            if (is_array($decode)) {
                $entrees[] = $decode;
            }
        }

        return $entrees;
    }

    public function testLInventaireNommeLesVersionsEtLeFichierSupprimeAvecDateEtEmpreinte(): void
    {
        $fichier = $this->fonds . '/2026/facture.txt';
        SupportDepot::ecrire($fichier, 'v1');
        $this->veille()->passer();

        SupportDepot::ecrire($fichier, 'v2');
        $this->veille('2026-10-13T11:00:00+02:00')->passer();

        @unlink($fichier);
        $this->veille('2026-10-13T12:00:00+02:00')->passer();

        $inventaire = $this->service()->inventaire();
        self::assertNull($inventaire['erreur']);
        self::assertCount(2, $inventaire['entrees'], 'le contenu d’avant la modification et celui du fichier disparu');
        $parEmpreinte = $this->parEmpreinte();
        $v1 = hash('sha256', 'v1');
        $v2 = hash('sha256', 'v2');

        self::assertSame('modifie', $parEmpreinte[$v1]['motif'], 'l’ancien contenu d’une modification hors GED');
        self::assertSame('Modifié hors application', $parEmpreinte[$v1]['libelle']);
        self::assertSame('2026-10-13T11:00:00+02:00', $parEmpreinte[$v1]['date']);
        self::assertSame('supprime', $parEmpreinte[$v2]['motif'], 'le contenu d’un fichier disparu du serveur');
        self::assertSame('2026-10-13T12:00:00+02:00', $parEmpreinte[$v2]['date']);
        self::assertSame('2026/facture.txt', $parEmpreinte[$v2]['chemin']);
        self::assertSame(substr($v2, 0, 12), $parEmpreinte[$v2]['empreinte_courte']);
        self::assertNotSame('—', $parEmpreinte[$v2]['date_affichage']);
        self::assertTrue($parEmpreinte[$v2]['restaurable']);
        self::assertSame($v2, $inventaire['entrees'][0]['empreinte'], 'le plus récent d’abord');
    }

    public function testLInventaireSeFiltreParCheminExactOuParDossierEtNEcartePasLeContenuEnPlace(): void
    {
        SupportDepot::ecrire($this->fonds . '/2026/facture.txt', 'v1');
        SupportDepot::ecrire($this->fonds . '/divers/notes.txt', 'n1');
        $this->veille()->passer();
        SupportDepot::ecrire($this->fonds . '/2026/facture.txt', 'v2');
        $this->veille('2026-10-13T11:00:00+02:00')->passer();

        self::assertCount(1, $this->service()->inventaire('', '2026')['entrees']);
        self::assertCount(1, $this->service()->inventaire('2026/facture.txt')['entrees']);
        self::assertSame([], $this->service()->inventaire('', '2025')['entrees']);
        // Un fichier intact a bien un contenu garanti, mais ce n'est pas un état à retrouver :
        // l'onglet « Revenir » ne propose que des versions antérieures ou des fichiers disparus.
        self::assertSame([], $this->service()->inventaire('', 'divers')['entrees'], 'le contenu en place n’est pas une version à restaurer');
        self::assertSame([], $this->service()->inventaire('divers/notes.txt')['entrees']);
    }

    public function testRestaurerUneVersionModifieeCopieLeFichierVivantPuisVerifieLEmpreinte(): void
    {
        $fichier = $this->fonds . '/2026/facture.txt';
        SupportDepot::ecrire($fichier, 'v1');
        $this->veille()->passer();
        SupportDepot::ecrire($fichier, 'v2');
        $this->veille('2026-10-13T11:00:00+02:00')->passer();
        $v1 = hash('sha256', 'v1');

        $bilan = $this->service()->restaurer($v1, '2026/facture.txt', 'testeur');

        self::assertSame('v1', (string) file_get_contents($fichier), 'le contenu conservé est revenu');
        self::assertSame($v1, Arborescence::empreinte($fichier));
        self::assertFalse($bilan['cote']);
        self::assertStringContainsString('restauré à son emplacement d’origine', $bilan['message']);
        self::assertStringContainsString('Empreinte sha256 vérifiée', $bilan['message']);

        // Jamais d'écrasement sans copie : la version qui était en place est dans le dossier interne.
        self::assertNotNull($bilan['copie']);
        self::assertFileExists($bilan['copie']);
        self::assertSame(hash('sha256', 'v2'), Arborescence::empreinte($bilan['copie']));
        self::assertStringContainsString('.depot-fileserver/restaurations/', (string) $bilan['copie']);
        self::assertSame([], glob($this->fonds . '/2026/*.part') ?: [], 'aucun temporaire laissé');

        $audit = $this->audit();
        self::assertCount(1, $audit);
        self::assertSame(Restauration::ACTION_AUDIT, $audit[0]['action']);
        self::assertSame('testeur', $audit[0]['utilisateur']);
        self::assertSame('2026/facture.txt', $audit[0]['contexte']['chemin']);
        self::assertSame($v1, $audit[0]['contexte']['empreinte']);
        self::assertStringEndsWith('/2026/facture.txt', (string) $audit[0]['contexte']['copie']);
        self::assertNotEmpty($audit[0]['horodatage']);
    }

    public function testUnFichierSupprimeRevientALEmplacementDOrigine(): void
    {
        $fichier = $this->fonds . '/contrat.txt';
        SupportDepot::ecrire($fichier, 'important');
        $this->veille()->passer();
        @unlink($fichier);
        $this->veille('2026-10-13T11:00:00+02:00')->passer();

        $bilan = $this->service()->restaurer(hash('sha256', 'important'), 'contrat.txt', 'testeur');

        self::assertFileExists($fichier);
        self::assertSame('important', (string) file_get_contents($fichier));
        self::assertFalse($bilan['cote']);
        self::assertNull($bilan['copie'], 'aucun fichier vivant : aucune copie préalable nécessaire');
        self::assertSame('contrat.txt', $bilan['destination']);
    }

    public function testUnePlaceOccupeeNeRecouvreJamaisLeFichierQuiLEst(): void
    {
        $fichier = $this->fonds . '/contrat.txt';
        SupportDepot::ecrire($fichier, 'original');
        $this->veille()->passer();
        @unlink($fichier);
        $this->veille('2026-10-13T11:00:00+02:00')->passer();
        SupportDepot::ecrire($fichier, 'occupe');

        $bilan = $this->service()->restaurer(hash('sha256', 'original'), 'contrat.txt', 'testeur');

        self::assertTrue($bilan['cote']);
        self::assertSame('occupe', (string) file_get_contents($fichier), 'jamais par-dessus');
        self::assertSame('contrat (restauré).txt', basename($bilan['destination']));
        self::assertSame('original', (string) file_get_contents($this->fonds . '/contrat (restauré).txt'));
        self::assertStringContainsString('à côté', $bilan['message']);

        $second = $this->service()->restaurer(hash('sha256', 'original'), 'contrat.txt', 'testeur');
        self::assertSame('contrat (restauré 2).txt', basename($second['destination']));
        self::assertCount(2, $this->audit());
    }

    public function testUnContenuAltereDansLeDepotSepareEstRefuseSansRienEcrire(): void
    {
        $fichier = $this->fonds . '/facture.txt';
        SupportDepot::ecrire($fichier, 'v1');
        $this->veille()->passer();
        $empreinte = hash('sha256', 'v1');
        file_put_contents((new DepotSepare($this->garantie))->cheminObjet($empreinte), 'falsifie');

        try {
            $this->service()->restaurer($empreinte, 'facture.txt', 'testeur');
            self::fail('un contenu altéré ne doit jamais être publié');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('altéré', $e->getMessage());
        }

        self::assertSame('v1', (string) file_get_contents($fichier), 'le fichier en place reste intact');
        self::assertSame([], glob($this->fonds . '/*.part') ?: [], 'aucun temporaire laissé');
        self::assertSame([], $this->audit(), 'aucune entrée d’audit pour une restauration qui n’a pas eu lieu');
    }

    public function testUnContenuManquantDuDepotSepareNEstPasRestaurableEtLeDit(): void
    {
        $fichier = $this->fonds . '/facture.txt';
        SupportDepot::ecrire($fichier, 'v1');
        $this->veille()->passer();
        SupportDepot::ecrire($fichier, 'v2');
        $this->veille('2026-10-13T11:00:00+02:00')->passer();
        $empreinte = hash('sha256', 'v1');
        @unlink((new DepotSepare($this->garantie))->cheminObjet($empreinte));

        $entree = $this->parEmpreinte()[$empreinte];
        self::assertFalse($entree['objet_present']);
        self::assertFalse($entree['restaurable']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('contenu absent du dépôt séparé');
        $this->service()->restaurer($empreinte, 'facture.txt', 'testeur');
    }

    public function testUneRestaurationHorsDuFondsEstRefuseeAvantTouteEcriture(): void
    {
        SupportDepot::ecrire($this->fonds . '/facture.txt', 'v1');
        $this->veille()->passer();
        $empreinte = hash('sha256', 'v1');

        foreach (['../evasion.txt', '/etc/passwd', 'C:/Windows/evasion.txt', '.depot-fileserver/empreintes.json'] as $chemin) {
            try {
                $this->service()->restaurer($empreinte, $chemin, 'testeur');
                self::fail('chemin accepté alors qu’il sort du fonds : ' . $chemin);
            } catch (\RuntimeException $e) {
                self::assertMatchesRegularExpression('/(hors du fonds|interne du dépôt)/', $e->getMessage());
            }
        }

        self::assertFileDoesNotExist(dirname($this->fonds) . '/evasion.txt');
        self::assertSame([], $this->audit());
    }
}
