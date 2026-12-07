<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Config;
use Ged\Kernel;
use Ged\Sauvegarde\RegistreSauvegardes;
use Ged\Sauvegarde\Reglages;
use Ged\Tests\Socle\SupportCorpus;
use Ged\Ui\Application;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * L'écran Application montre l'état RÉEL des sauvegardes (dernière réussite, taille, prochaine,
 * destination, disque, échec) et la tâche planifiée « Sauvegarde » avec son bouton Lancer. On assène
 * sur le HTML rendu par la route réelle, pas sur le seul service.
 */
final class ApplicationSauvegardeTest extends TestCase
{
    use SupportCorpus;

    private string $destination;
    private string|false $destinationAvant;
    private string|false $cleAvant;
    private string|false $seuilAvant;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->destinationAvant = getenv('SAUVEGARDE_DESTINATION');
        $this->cleAvant = getenv('SAUVEGARDE_CLE');
        $this->seuilAvant = getenv('SAUVEGARDE_DISQUE_MIN_POURCENT');
        $this->destination = sys_get_temp_dir() . '/gedv2-sauvegarde-ui-' . bin2hex(random_bytes(4));
        mkdir($this->destination, 0775, true);
        putenv('SAUVEGARDE_DESTINATION=' . $this->destination);
        putenv('SAUVEGARDE_CLE');
        putenv('SAUVEGARDE_DISQUE_MIN_POURCENT=20');
        file_put_contents($this->destination . '/.env', "DB_PASS=secret-de-test\n");
    }

    protected function tearDown(): void
    {
        $this->destinationAvant === false ? putenv('SAUVEGARDE_DESTINATION') : putenv('SAUVEGARDE_DESTINATION=' . $this->destinationAvant);
        $this->cleAvant === false ? putenv('SAUVEGARDE_CLE') : putenv('SAUVEGARDE_CLE=' . $this->cleAvant);
        $this->seuilAvant === false ? putenv('SAUVEGARDE_DISQUE_MIN_POURCENT') : putenv('SAUVEGARDE_DISQUE_MIN_POURCENT=' . $this->seuilAvant);
        $this->supprimerBac($this->destination);
        $this->tearDownCorpus();
    }

    public function testApplicationExposeLEtatDesSauvegardesEtLaTachePlanifiee(): void
    {
        $registre = new RegistreSauvegardes($this->destination);
        $registre->enregistrerReussite([
            'fichier' => 'kged-gedv2_test-20261206-020000.tar.gz',
            'date' => '2026-12-06T02:00:00+01:00',
            'taille' => 4_194_304,
            'documents' => 12,
            'base' => 'gedv2_test',
            'etat' => 'reussie',
            'secrets' => 'remplaces',
        ]);
        touch($this->destination . '/kged-gedv2_test-20261206-020000.tar.gz');
        $registre->enregistrerEchec('garde-fou disque : moins de 20 % libres');

        $donnees = Application::depuisRacine(dirname(__DIR__, 3))->donnees();

        self::assertArrayHasKey('sauvegardes', $donnees);
        $sauvegardes = $donnees['sauvegardes'];
        self::assertSame($this->destination, $sauvegardes['destination']);
        self::assertSame(7, $sauvegardes['quotidiennes']);
        self::assertSame(4, $sauvegardes['hebdomadaires']);
        self::assertSame(12, $sauvegardes['mensuelles']);
        self::assertSame(20.0, $sauvegardes['seuil_disque']);
        self::assertNotSame('', (string) $sauvegardes['derniere']['date']);
        self::assertSame(4_194_304, (int) $sauvegardes['derniere']['taille']);
        self::assertSame(12, (int) $sauvegardes['derniere']['documents']);
        self::assertArrayHasKey('disque', $sauvegardes);
        self::assertArrayHasKey('planification', $sauvegardes);
        self::assertArrayHasKey('prochaine', $sauvegardes['planification']);
        self::assertNotSame('', (string) $sauvegardes['dernier_echec']['message']);

        $tache = null;
        foreach ($donnees['taches_planifiees'] as $t) {
            if (($t['nom'] ?? '') === 'Sauvegarde') {
                $tache = $t;
            }
        }
        self::assertNotNull($tache, 'la tâche Sauvegarde figure dans les tâches planifiées');
        self::assertSame('/application/sauvegarde/lancer', $tache['action']);
        self::assertSame('post', $tache['methode']);
    }

    public function testLEcranRendLaSectionSauvegardesAvecSesGestes(): void
    {
        $registre = new RegistreSauvegardes($this->destination);
        $registre->enregistrerReussite([
            'fichier' => 'kged-gedv2_test-20261206-020000.tar.gz',
            'date' => '2026-12-06T02:00:00+01:00',
            'taille' => 1024,
            'documents' => 3,
            'base' => 'gedv2_test',
            'etat' => 'reussie',
        ]);
        touch($this->destination . '/kged-gedv2_test-20261206-020000.tar.gz');

        $reponse = $this->get('/application?classique=1');
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode(), $html);
        self::assertStringContainsString('data-testid="sauvegardes"', $html);
        self::assertStringContainsString('data-testid="sauvegarde-lancer"', $html);
        self::assertStringContainsString('data-testid="sauvegarde-planifier"', $html);
        self::assertStringContainsString('data-testid="sauvegarde-enregistrer"', $html);
        self::assertStringContainsString('data-testid="sauvegarde-restaurer"', $html);
        self::assertStringContainsString('data-testid="sauvegarde-restaurer-document"', $html);
        self::assertStringContainsString('Dernière sauvegarde', $html);
        self::assertStringContainsString('kged-gedv2_test-20261206-020000.tar.gz', $html);
        // La prochaine exécution n'est pas une date figée : la règle est « la prochaine fois
        // qu'il est l'heure réglée (02:00 par défaut) à Zurich », reportée au lendemain si elle
        // est passée. Écrire « 07.12.2026 » figeait l'oracle sur le lendemain de sa rédaction :
        // il virait au rouge le 07.12 à 02:01 sans qu'aucun code ne change. Symétriquement, un
        // « 02:00 » codé en dur ignorerait `SAUVEGARDE_HEURE` (ou var/sauvegarde.json). On
        // recalcule donc l'attendu avec la même règle métier que le service (prochain passage à
        // l'heure réglée, Europe/Zurich, lendemain s'il est passé), l'heure réelle de
        // l'installation, et on vérifie qu'il s'affiche bien, au format JJ.MM.AAAA HH:MM.
        $attendu = self::prochaineExecutionAttendue();
        self::assertStringContainsString(
            $attendu,
            $html,
            'la prochaine exécution affichée est la valeur calculée à l\'heure réglée',
        );
        self::assertMatchesRegularExpression(
            '/data-testid="sauvegarde-prochaine">\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}</',
            $html,
            'la prochaine exécution porte bien une date JJ.MM.AAAA HH:MM',
        );
        self::assertMatchesRegularExpression(
            '/data-testid="sauvegarde-prochaine">' . preg_quote($attendu, '/') . '</',
            $html,
            'la prochaine exécution est datée JJ.MM.AAAA HH:MM, sur la grille de la sauvegarde quotidienne',
        );
    }

    /**
     * Prochaine exécution de la sauvegarde automatique, telle que l'écran doit l'afficher
     * (JJ.MM.AAAA HH:MM) : à l'heure réglée dans `Sauvegarde\Reglages` (source de l'écran),
     * reportée au lendemain si elle est déjà passée — `Sauvegarde\Planification::prochaineExecution()`.
     */
    private static function prochaineExecutionAttendue(): string
    {
        $config = new Config(dirname(__DIR__, 3));
        $heure = (new Reglages($config))->lire()['heure'];
        $fuseau = new \DateTimeZone('Europe/Zurich');
        $maintenant = new \DateTimeImmutable('now', $fuseau);
        $prochaine = $maintenant->setTime($heure, 0, 0);
        if ($prochaine <= $maintenant) {
            $prochaine = $prochaine->modify('+1 day');
        }

        return $prochaine->format('d.m.Y H:i');
    }

    public function testLEcranParDefautPorteLeLancerDeLaSauvegardeEtLAlerteDEchec(): void
    {
        (new RegistreSauvegardes($this->destination))->enregistrerEchec('garde-fou disque : moins de 20 % libres');

        $reponse = $this->get('/application');
        $html = (string) $reponse->getBody();

        self::assertSame(200, $reponse->getStatusCode(), $html);
        self::assertStringContainsString('action="/application/sauvegarde/lancer"', $html,
            'le bouton Lancer de la ligne Sauvegarde soumet vraiment la route');
        self::assertStringContainsString('data-testid="tache-lancer-sauvegarde"', $html);
        self::assertStringContainsString('data-testid="sauvegarde-alerte"', $html,
            'un échec de sauvegarde est visible sur l’écran par défaut');
        self::assertStringContainsString('garde-fou disque', $html);
    }

    private function get(string $chemin): ResponseInterface
    {
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin);

        return Kernel::creer(dirname(__DIR__, 3))->handle($requete);
    }

    private function supprimerBac(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($chemin);
    }
}
