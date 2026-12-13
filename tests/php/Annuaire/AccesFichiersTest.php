<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Base;
use Ged\Config;
use Ged\Explorateur\Arbre;
use Ged\Explorateur\Dossiers;
use Ged\Explorateur\ErreurExplorateur;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\AccesFichiers;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PHPUnit\Framework\TestCase;

/**
 * R7 : un dossier que le COMPTE DU SERVICE ne peut pas lire est affiché verrouillé
 * (« Accès réservé »), ne s'ouvre pas, et ne fait jamais planter un écran.
 *
 * Le test est exécuté en root sur le banc : `chmod 000` ne suffit pas, root contourne les permissions.
 * `AccesFichiers::simuler()` reproduit donc la décision du système, sans changer les données du disque.
 */
final class AccesFichiersTest extends TestCase
{
    private string $racine;
    private string $ancienStockage;
    private Config $config;

    protected function setUp(): void
    {
        $this->racine = sys_get_temp_dir() . '/gedv2-acces-' . bin2hex(random_bytes(6));
        mkdir($this->racine . '/visible', 0775, true);
        mkdir($this->racine . '/interdit', 0775, true);
        file_put_contents($this->racine . '/interdit/secret.txt', 'ne doit pas être listé');
        $this->ancienStockage = (string) (getenv('STORAGE_ROOT') ?: '');
        putenv('STORAGE_ROOT=' . $this->racine);
        $this->config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($this->config);
        SchemaSocle::installer(Base::pdo($this->config));
        SchemaSecurite::installer(Base::pdo($this->config));
        AccesFichiers::oublier();
        AccesFichiers::simuler($this->racine . '/interdit', false);
    }

    protected function tearDown(): void
    {
        AccesFichiers::oublier();
        putenv('STORAGE_ROOT' . ($this->ancienStockage !== '' ? '=' . $this->ancienStockage : ''));
        $this->supprimer($this->racine);
        BaseYii::oublier();
    }

    public function testLeDossierIllisibleEstClasseVerrouilleAvecLeLibelleAccesReserve(): void
    {
        $etat = AccesFichiers::etat($this->racine . '/interdit');
        self::assertFalse($etat['accessible']);
        self::assertSame('acces_reserve', $etat['motif']);
        self::assertStringContainsString('Accès réservé', $etat['message']);

        $liste = AccesFichiers::sousDossiers($this->racine);
        self::assertContains('visible', $liste['accessibles']);
        self::assertContains('interdit', $liste['verrouilles']);
    }

    public function testLArbreMarqueLeNoeudVerrouilleSansLeSupprimer(): void
    {
        $dossiers = (new Dossiers($this->config))->dossiersDisque('');
        self::assertContains('visible', $dossiers);
        self::assertContains('interdit', $dossiers, 'le dossier verrouillé reste visible');

        $arbre = (new Arbre($this->config, null, true))->enfants('');
        $noeuds = [];
        foreach ($arbre['enfants'] as $enfant) {
            $noeuds[(string) $enfant['chemin']] = $enfant;
        }
        self::assertArrayHasKey('interdit', $noeuds);
        self::assertTrue($noeuds['interdit']['verrouille'], 'le noeud porte le marqueur « Accès réservé »');
        self::assertFalse($noeuds['visible']['verrouille']);
    }

    public function testOuvrirUnDossierVerrouilleEstUnRefusNommePasUneErreur500(): void
    {
        $this->expectException(ErreurExplorateur::class);
        $this->expectExceptionMessage('Accès réservé');
        (new Arbre($this->config, null, true))->enfants('interdit');
    }

    private function supprimer(string $dossier): void
    {
        foreach (glob($dossier . '/*') ?: [] as $element) {
            if (is_dir($element)) {
                $this->supprimer($element);
            } else {
                @unlink($element);
            }
        }
        @rmdir($dossier);
    }
}
