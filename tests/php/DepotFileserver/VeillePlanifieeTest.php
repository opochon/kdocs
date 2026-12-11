<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\DepotSepare;
use Ged\DepotFileserver\EtatVeille;
use Ged\DepotFileserver\HorlogeSysteme;
use Ged\DepotFileserver\Installation;
use Ged\DepotFileserver\Manifeste;
use Ged\DepotFileserver\OrdonnanceurLinux;
use Ged\DepotFileserver\Planification;
use Ged\DepotFileserver\Veille;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot v3-depot-veille : la veille du serveur de fichiers tourne TOUTE SEULE après
 * installation. Le test rejoue le geste réel sur un fonds FICTIF de 2 000 fichiers :
 *
 *   installation (manifeste + premier relevé avec progression + planification)
 *   → modification hors GED = nouvelle version
 *   → suppression hors GED = « disparu », contenu toujours garanti
 *   → second relevé sans changement en moins de 10 s (empreintes et dates réutilisées).
 *
 * Aucune donnée réelle, aucun planificateur système : l'ordonnanceur est un espion mémoire.
 */
#[Group('lent')]
final class VeillePlanifieeTest extends TestCase
{
    private string $fonds;
    private string $garantie;
    private OrdonnanceurEspion $ordonnanceur;

    protected function setUp(): void
    {
        $this->fonds = SupportDepot::dossier('veille-planifiee-fonds');
        $this->garantie = SupportDepot::dossier('veille-planifiee-garantie');
        $this->ordonnanceur = new OrdonnanceurEspion();
    }

    protected function tearDown(): void
    {
        SupportDepot::supprimer($this->fonds);
        SupportDepot::supprimer($this->garantie);
    }

    private function veille(): Veille
    {
        return new Veille($this->fonds, new DepotSepare($this->garantie), new HorlogeSysteme());
    }

    private function planification(): Planification
    {
        return new Planification(
            $this->fonds,
            'GED-veille-gedv2_test',
            'gedv2_test',
            '(php) (tools/tache.php) veille --base=gedv2_test',
            $this->ordonnanceur,
            'Linux',
        );
    }

    /** 2 000 fichiers FICTIFS, datés d'il y a deux minutes : le cache d'empreintes est utilisable. */
    private function genererDeuxMilleFichiers(): void
    {
        $ancien = time() - 120;
        for ($dossier = 0; $dossier < 20; $dossier++) {
            $chemin = sprintf('%s/2026/%02d', $this->fonds, $dossier);
            if (!is_dir($chemin) && !mkdir($chemin, 0775, true) && !is_dir($chemin)) {
                self::fail('dossier de test impossible : ' . $chemin);
            }
            for ($numero = 0; $numero < 100; $numero++) {
                $fichier = sprintf('%s/f%04d.txt', $chemin, $dossier * 100 + $numero);
                file_put_contents($fichier, 'contenu synthétique ' . $dossier . '-' . $numero);
                touch($fichier, $ancien);
            }
        }
    }

    public function testLInstallationReleveLesDeuxMilleFichiersAvecProgressionEtPlanifieLaVeille(): void
    {
        $this->genererDeuxMilleFichiers();
        $derniere = null;
        $progression = static function (int $vus, int $total) use (&$derniere): void {
            $derniere = [$vus, $total];
        };

        $bilan = (new Installation($this->veille(), $this->planification()))->poser($progression);

        self::assertTrue($bilan['manifeste'], 'le manifeste de départ est bâti par l’installation');
        self::assertIsArray($bilan['releve']);
        self::assertSame(2000, $bilan['releve']['fichiers']);
        self::assertSame(2000, $bilan['releve']['garantis']);
        self::assertSame(2000, $bilan['releve']['versions']);
        self::assertSame(0, $bilan['releve']['evenements'], 'un fonds photographié à l’installation n’est pas « nouveau »');
        self::assertSame([2000, 2000], $derniere, 'la progression va jusqu’au dernier fichier');
        self::assertTrue($bilan['planification']['ok'], (string) $bilan['planification']['message']);
        self::assertSame(1, $this->ordonnanceur->nombre(), 'la tâche est posée une fois');
        self::assertSame(5, $this->ordonnanceur->tache('GED-veille-gedv2_test')['intervalle'] ?? 0);

        // Réinstaller ne duplique pas la planification (idempotence).
        $encore = $this->planification()->poser();
        self::assertTrue($encore['ok']);
        self::assertSame(1, $this->ordonnanceur->nombre(), 'la tâche reste unique après réinstallation');

        $etat = $this->planification()->etat(new \DateTimeImmutable('2026-12-04T10:02:30+01:00'));
        self::assertTrue($etat['posee']);
        self::assertSame('2026-12-04T10:05:00+01:00', $etat['prochaine']);
        self::assertSame(2000, count((new Manifeste($this->fonds))->lire()['fichiers']));
    }

    public function testUneModificationHorsGedCreeUneNouvelleVersionPuisUneSuppressionDevientDisparu(): void
    {
        $this->genererDeuxMilleFichiers();
        (new Installation($this->veille(), $this->planification()))->poser();
        $veille = $this->veille();

        $modifie = $this->fonds . '/2026/00/f0000.txt';
        $avant = (string) file_get_contents($modifie);
        SupportDepot::ecrire($modifie, $avant . ' — retouche hors GED');
        $stats = $veille->passer();

        self::assertSame(1, $stats['modifies'], 'une modification hors GED est détectée');
        self::assertFileExists(
            $this->fonds . '/2026/00/.f0000.txt/v002_' . substr(hash('sha256', $avant . ' — retouche hors GED'), 0, 8) . '.txt',
            'le nouveau contenu devient la version v002',
        );

        $supprime = '2026/01/f0100.txt';
        unlink($this->fonds . '/' . $supprime);
        $stats = $veille->passer();

        self::assertSame(1, $stats['supprimes']);
        $entree = (new Manifeste($this->fonds))->lire()['fichiers'][$supprime] ?? null;
        self::assertIsArray($entree);
        self::assertSame('absent', $entree['etat'], 'un fichier supprimé hors GED passe en « disparu », jamais effacé');
        self::assertNotSame('', (string) ($entree['absent_depuis'] ?? ''));
        self::assertTrue(
            (new DepotSepare($this->garantie))->aCopie((string) $entree['empreinte']),
            'le contenu du fichier disparu reste garanti dans le dépôt séparé',
        );

        // Second relevé sans changement : aucun nouvel écart, et moins de 10 secondes.
        $debut = microtime(true);
        $stats = $veille->passer();
        $duree = microtime(true) - $debut;

        self::assertSame(0, $stats['nouveaux']);
        self::assertSame(0, $stats['modifies']);
        self::assertSame(0, $stats['deplaces']);
        self::assertSame(0, $stats['supprimes']);
        self::assertSame(0, $stats['versions'], 'les empreintes et dates inchangées ne sont pas relues');
        self::assertLessThan(10.0, $duree, 'le second relevé sans changement tient en moins de 10 s');
    }

    public function testLEtatDeLaVeilleDonneDerniereExecutionDureeFichiersVusErreursEtProchaineExecution(): void
    {
        $this->genererDeuxMilleFichiers();
        $planification = $this->planification();
        $installation = new Installation($this->veille(), $planification);
        $installation->poser();

        $etat = (new EtatVeille($this->veille(), $planification))->resume(new \DateTimeImmutable('2026-12-04T10:02:30+01:00'));

        self::assertSame(2000, $etat['fichiers']);
        self::assertSame(2000, $etat['presents']);
        self::assertSame(2000, $etat['garantis']);
        self::assertNotNull($etat['dernier_releve']['duree_ms']);
        self::assertGreaterThanOrEqual(0, (int) $etat['dernier_releve']['duree_ms']);
        self::assertSame(2000, $etat['dernier_releve']['fichiers']);
        self::assertSame([], $etat['erreurs']);
        self::assertTrue($etat['planification']['posee']);
        self::assertSame('2026-12-04T10:05:00+01:00', $etat['planification']['prochaine']);

        // Désinstallation : la tâche est retirée et l'état le dit, sans erreur.
        $retrait = $planification->retirer();
        self::assertTrue($retrait['ok']);
        self::assertSame(0, $this->ordonnanceur->nombre());
        self::assertFalse($planification->etat()['posee']);
        self::assertNull($planification->etat()['prochaine']);
    }

    public function testLaLigneCronEstIdempotenteEtRetirableSansToucherAuxAutresTaches(): void
    {
        $origine = ['MAILTO=ops@exemple.test', '0 3 * * * /usr/bin/sauvegarde', '17 4 * * 1 /usr/bin/rapport'];
        $nom = 'GED-veille-kged_local';
        $commande = '"/usr/bin/php" "/srv/ged/tools/tache.php" veille --base=kged_local';

        $une = OrdonnanceurLinux::fusionner($origine, $nom, $commande, 5);
        $deux = OrdonnanceurLinux::fusionner($une, $nom, $commande, 5);

        self::assertCount(count($origine) + 1, $deux, 'réinstaller ne duplique pas la ligne');
        self::assertSame(1, count(array_filter($deux, static fn (string $l): bool => str_contains($l, 'GEDv2 veille ' . $nom))));
        self::assertStringContainsString('*/5 * * * *', $deux[count($deux) - 1]);
        self::assertSame($origine, OrdonnanceurLinux::sans($deux, $nom), 'le retrait ne touche qu’à notre ligne');
    }

    public function testLaTacheHoraireDonneUneExpressionCronValide(): void
    {
        // `*/60` est refusé par cron : la tâche horaire des instantanés ne partait jamais sous Linux.
        $ligne = OrdonnanceurLinux::fusionner([], 'GED-instantanes', '"/usr/bin/php" prendre.php', 60);
        self::assertStringStartsWith('0 * * * * ', $ligne[0]);
        self::assertSame('*/59 * * * *', OrdonnanceurLinux::expression(59));
        self::assertSame('0 */2 * * *', OrdonnanceurLinux::expression(120));
        self::assertSame('0 */2 * * *', OrdonnanceurLinux::expression(150), 'arrondi à l’heure inférieure');
        self::assertSame('0 0 * * *', OrdonnanceurLinux::expression(1440));
        self::assertSame('*/1 * * * *', OrdonnanceurLinux::expression(0), 'au moins une minute');
        foreach ([1, 5, 59, 60, 90, 120, 360, 1440, 10080] as $minutes) {
            [$minute, $heure] = explode(' ', OrdonnanceurLinux::expression($minutes));
            foreach (['minute' => [$minute, 59], 'heure' => [$heure, 23]] as $champ => [$valeur, $max]) {
                if (preg_match('#^\*/(\d+)$#', $valeur, $m) === 1) {
                    self::assertLessThanOrEqual($max, (int) $m[1], "pas du champ $champ valide pour $minutes min");
                }
            }
        }
    }

    public function testLInstallationEnEnvironnementDeTestNePoseAucuneTacheSysteme(): void
    {
        SupportDepot::ecrire($this->fonds . '/2026/lis-moi.txt', 'fictif');
        $avantApp = getenv('APP_ENV');
        $avantFonds = getenv('STORAGE_ROOT');
        $avantGarantie = getenv('DEPOT_SEPARE');
        putenv('APP_ENV=test');
        putenv('STORAGE_ROOT=' . $this->fonds);
        putenv('DEPOT_SEPARE=' . $this->garantie);
        try {
            $bilan = \Ged\DepotFileserver\Installation::depuisConfig(
                new \Ged\Config(dirname(__DIR__, 3)),
                $this->ordonnanceur,
            )->poser();
        } finally {
            $avantApp === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $avantApp);
            $avantFonds === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $avantFonds);
            $avantGarantie === false ? putenv('DEPOT_SEPARE') : putenv('DEPOT_SEPARE=' . $avantGarantie);
        }

        self::assertTrue($bilan['manifeste'], 'le manifeste de test est quand même bâti');
        self::assertNull($bilan['releve'], 'aucun relevé complet sur le corpus partagé');
        self::assertSame([], $this->ordonnanceur->appels, 'aucune tâche système n’est posée en test');
        self::assertFileExists($this->fonds . '/.depot-fileserver/empreintes.json');
        self::assertFileDoesNotExist($this->fonds . '/2026/.lis-moi.txt', 'aucune version créée en test');
    }
}
