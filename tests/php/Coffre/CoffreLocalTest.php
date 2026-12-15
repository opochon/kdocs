<?php

declare(strict_types=1);

namespace Ged\Tests\Coffre;

use Ged\Coffre\CoffreLocal;
use Ged\Config;
use Ged\Kernel;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du COFFRE LOCAL (HE-059) : le mode monté secondaire de
 * `docs/connecteurs/decision-coffre-local.md`. Aucune promesse en l'air :
 * - sans Dokany, le montage est REFUSÉ avec sa cause (pas d'état « monté » fictif) ;
 * - une cible n'est acceptée que si elle désigne quelque chose (lettre `X:` ou dossier absolu) ;
 * - l'état vit dans le registre du fonds et survit à la requête ;
 * - les documents de travail sont listés avec leur taille et leur date réelles ;
 * - l'écran `/coffre` porte ses repères et ne montre rien d'inventé.
 *
 * Bac à sable temporaire, base gedv2_test seulement.
 */
final class CoffreLocalTest extends TestCase
{
    private string $bac;
    private Config $config;
    private string|false $storageAvant;
    private string|false $travailAvant;

    protected function setUp(): void
    {
        $this->storageAvant = getenv('STORAGE_ROOT');
        $this->travailAvant = getenv('COFFRE_TRAVAIL');
        $this->bac = sys_get_temp_dir() . '/gedv2-coffre-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/fonds/.ged', 0775, true);
        mkdir($this->bac . '/travail/42', 0775, true);
        file_put_contents($this->bac . '/travail/42/rapport.docx', str_repeat('x', 2048));
        file_put_contents($this->bac . '/travail/42/note.txt', 'note de travail');
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');
        putenv('COFFRE_TRAVAIL=' . $this->bac . '/travail');
        $this->config = new Config(dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        $this->travailAvant === false ? putenv('COFFRE_TRAVAIL') : putenv('COFFRE_TRAVAIL=' . $this->travailAvant);
        $this->supprimer($this->bac);
    }

    public function testSansDokanyLeMontageEstRefuseAvecSaCause(): void
    {
        $coffre = new CoffreLocal($this->config, static fn (): bool => false);
        $etat = $coffre->etat();

        self::assertFalse($etat['dokan'], 'la sonde dit la vérité du poste');
        self::assertFalse($etat['monte'], 'aucun montage sans pilote');
        self::assertStringContainsString('Dokany n’est pas installé', $etat['message']);

        $this->expectExceptionMessage('Dokany n’est pas installé');
        $coffre->monter('K:');
    }

    public function testUneCibleQuiNeDesigneRienEstRefusee(): void
    {
        $coffre = new CoffreLocal($this->config, static fn (): bool => true);

        $this->expectExceptionMessage('cible de montage invalide');
        $coffre->monter('../relatif');
    }

    public function testLeMontageEstEnregistreEtSurvitAlaRequete(): void
    {
        $coffre = new CoffreLocal($this->config, static fn (): bool => true);
        $etat = $coffre->monter('K:');

        self::assertTrue($etat['monte']);
        self::assertSame('K:', $etat['cible']);
        self::assertNotSame('', $etat['depuis'], 'la date de montage est réelle');

        // Relu par une SECONDE instance, comme le ferait la requête suivante.
        $relu = (new CoffreLocal($this->config, static fn (): bool => true))->etat();
        self::assertTrue($relu['monte']);
        self::assertSame('K:', $relu['cible']);
        self::assertFileExists($this->bac . '/fonds/.ged/coffre.json');

        $demonte = $coffre->demonter();
        self::assertFalse($demonte['monte']);
        self::assertSame('', $demonte['cible']);
    }

    public function testLesDocumentsDeTravailSontListesAvecLeurTailleReelle(): void
    {
        $documents = (new CoffreLocal($this->config, static fn (): bool => true))->documentsDeTravail();

        self::assertCount(2, $documents);
        $noms = array_column($documents, 'nom');
        sort($noms);
        self::assertSame(['42/note.txt', '42/rapport.docx'], $noms);
        $rapport = array_values(array_filter($documents, static fn (array $d): bool => $d['nom'] === '42/rapport.docx'))[0];
        self::assertSame(2048, $rapport['taille']);
        self::assertSame('2 Ko', $rapport['taille_lisible']);
    }

    public function testLaSondeDokanNEcritRienDansLeDossierCourantHorsWindows(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('la sonde interroge le service Windows');
        }
        $courant = (string) getcwd();
        $sonde = $this->bac . '/sonde';
        mkdir($sonde, 0775, true);
        chdir($sonde);
        try {
            // Même réponse qu'avant (Dokany absent), mais sans créer de fichier « NUL » au passage :
            // `sc` et `2>NUL` sont des conventions Windows.
            self::assertFalse(CoffreLocal::dokanInstalle());
            self::assertFileDoesNotExist($sonde . '/NUL', 'aucun fichier NUL créé hors Windows');
        } finally {
            chdir($courant);
        }
    }

    public function testLEcranCoffrePorteSonEtatReelEtSesDocuments(): void
    {
        [$code, $html] = $this->get('/coffre');

        self::assertSame(200, $code, substr($html, 0, 400));
        self::assertStringContainsString('data-testid="ecran-coffre"', $html);
        self::assertStringContainsString('data-testid="coffre-etat"', $html);
        self::assertStringContainsString('data-testid="coffre-cible"', $html);
        self::assertStringContainsString('data-testid="coffre-travail"', $html);
        self::assertStringContainsString('data-testid="coffre-document-1"', $html);
        self::assertStringContainsString('rapport.docx', $html);
        self::assertStringNotContainsString('Extraction non configurée', $html);
        // Sans Dokany : une seule ligne neutre, pas de bloc « non monté » ni de champ « Monter ».
        self::assertStringContainsString(
            'Lecteur virtuel : non installé (facultatif) — l’édition dans Word passe par kdocs:// sans lui',
            $html,
        );
        self::assertStringNotContainsString('data-testid="coffre-monter"', $html);
        self::assertStringNotContainsString('>non monté<', $html);
    }

    public function testLaDureeDePurgeEstEnregistreeEtPersistee(): void
    {
        $coffre = new CoffreLocal($this->config, static fn (): bool => false);
        $etat = $coffre->etat();
        self::assertSame(24, $etat['purge_heures'], 'la durée de purge par défaut est réelle');
        self::assertStringContainsString('24 h', $etat['purge_libelle']);

        $apres = $coffre->enregistrerPurge(48);
        self::assertSame(48, $apres['purge_heures']);
        self::assertStringContainsString('2 jours', $apres['purge_libelle']);
        self::assertSame(48, (new CoffreLocal($this->config, static fn (): bool => false))->etat()['purge_heures']);

        $this->expectExceptionMessage('durée de purge invalide');
        $coffre->enregistrerPurge(0);
    }

    public function testLEcranCoffreExposeLeBlocDeConfigurationEtDesLiensReels(): void
    {
        [$code, $html] = $this->get('/coffre');

        self::assertSame(200, $code);
        self::assertStringContainsString('data-testid="coffre-configuration"', $html);
        self::assertStringContainsString('État du coffre', $html);
        self::assertStringContainsString('non configuré', $html);
        self::assertStringContainsString('data-testid="coffre-emplacement"', $html);
        self::assertStringContainsString($this->bac . '/travail', $html);
        self::assertStringContainsString('data-testid="coffre-purge-duree"', $html);
        self::assertStringContainsString('24 h', $html);
        self::assertStringContainsString('data-testid="coffre-formulaire-purge"', $html);
        self::assertStringContainsString('action="/coffre/configuration"', $html);
        self::assertStringContainsString('href="/reglages/appareils"', $html);
        self::assertStringContainsString('href="/profil"', $html);
        self::assertStringContainsString('kdocs://', $html);
        self::assertStringContainsString('Dokany', $html);
    }

    public function testEnregistrerLaPurgeParPostPuisRelireLEcran(): void
    {
        $reponse = $this->poster('/coffre/configuration', ['purge_heures' => '36']);
        self::assertSame(303, $reponse->getStatusCode());
        self::assertStringContainsString('succes=', $reponse->getHeaderLine('Location'));
        $registre = json_decode((string) file_get_contents($this->bac . '/fonds/.ged/coffre.json'), true);
        self::assertSame(36, $registre['purge_heures'] ?? null);

        [, $html] = $this->get('/coffre');
        self::assertStringContainsString('36 h', $html);

        $refus = $this->poster('/coffre/configuration', ['purge_heures' => 'beaucoup']);
        self::assertSame(303, $refus->getStatusCode());
        self::assertStringContainsString('erreur=', $refus->getHeaderLine('Location'));
    }

    /** @return array{int, string} */
    private function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $requete = (new ServerRequestFactory())->createServerRequest('GET', $chemin)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]);
        $reponse = $app->handle($requete);

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    /** @param array<string, mixed> $corps */
    private function poster(string $chemin, array $corps): \Psr\Http\Message\ResponseInterface
    {
        $app = Kernel::creer(dirname(__DIR__, 3));

        return $app->handle((new ServerRequestFactory())->createServerRequest('POST', $chemin)
            ->withParsedBody($corps)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test',
                'compte' => null,
                'permissions' => ['*'],
                'csrf' => 'jeton-test',
                'cree_le' => 0,
                'expire_le' => PHP_INT_MAX,
            ]));
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($chemin);
    }
}
