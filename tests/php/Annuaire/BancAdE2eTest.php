<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\Annuaire;
use Ged\Annuaire\Configuration;
use Ged\Base;
use Ged\Config;
use Ged\Securite\Authentification;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\RbacSchema;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\BaseYii;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * E2E R7 contre le VRAI banc Samba AD (`tools/banc-ad.sh start`), sur gedv2_test.
 *
 * Parcours complet : bind LDAPS d'un utilisateur AD → groupes lus (dont un groupe imbriqué) →
 * compte miroir et appartenances K-GED → décision de droit sur un dossier. Le compte désactivé
 * carol est refusé. Ce test est `lent` (il exige le banc) et se saute proprement s'il n'est pas là.
 */
#[Group('lent')]
final class BancAdE2eTest extends TestCase
{
    private Config $config;
    private PDO $pdo;
    private string $dossier;
    private string $suffixe;

    protected function setUp(): void
    {
        if (getenv('BANC_AD_URL') === false || getenv('BANC_AD_URL') === '') {
            self::markTestSkipped('Banc AD absent : lancer tools/banc-ad.sh start puis eval "$(tools/banc-ad.sh env)".');
        }
        $this->config = new Config(dirname(__DIR__, 3));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);
        RbacSchema::installer(BaseYii::connexion($this->config));
        $this->dossier = sys_get_temp_dir() . '/gedv2-banc-ad-e2e-' . bin2hex(random_bytes(6));
        mkdir($this->dossier, 0700, true);
        putenv('SECURITE_DOSSIER=' . $this->dossier);
        putenv('ANNUAIRE_CLE=' . base64_encode(str_repeat('d', 32)));
        $this->suffixe = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $comptes = $this->pdo->prepare("SELECT id FROM comptes WHERE identifiant = 'alice@gedtest.lan'");
        $comptes->execute();
        foreach (array_map('intval', $comptes->fetchAll(PDO::FETCH_COLUMN)) as $id) {
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE compte_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM comptes WHERE id = ?')->execute([$id]);
        }
        $this->pdo->prepare('DELETE FROM securite_dossiers_droits WHERE dossier_id IN (SELECT id FROM securite_dossiers WHERE chemin_relatif LIKE ?)')
            ->execute(['%' . $this->suffixe . '%']);
        $this->pdo->prepare('DELETE FROM securite_dossiers WHERE chemin_relatif LIKE ?')->execute(['%' . $this->suffixe . '%']);
        $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute(['ged-e2e-' . $this->suffixe . '%']);
        putenv('SECURITE_DOSSIER');
        putenv('ANNUAIRE_CLE');
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
        BaseYii::oublier();
    }

    public function testConnexionAdGroupesImbriquesEtDroitSurUnDossier(): void
    {
        $configuration = new Configuration($this->config);
        $configuration->enregistrer([
            'actif' => true,
            'serveur' => (string) getenv('BANC_AD_URL'),
            'base_dn' => (string) getenv('BANC_AD_BASE_DN'),
            'compte_service' => (string) getenv('BANC_AD_SERVICE'),
            'secret' => (string) getenv('BANC_AD_SERVICE_MDP'),
            'tls' => 'ldaps',
            'verifier_certificat' => false,
            'correspondances' => [
                ['ad' => 'GG-GED-Comptabilite', 'ged' => 'ged-e2e-' . $this->suffixe . '-comptabilite'],
                ['ad' => 'GG-GED-Direction', 'ged' => 'ged-e2e-' . $this->suffixe . '-direction'],
            ],
        ]);
        $annuaire = new Annuaire($configuration);
        $test = $annuaire->testerConnexion();
        self::assertTrue($test['ok'], $test['message']);
        self::assertContains('GG-GED-Comptabilite', $test['groupes']);

        $droits = new DroitsDossiers($this->pdo);
        $groupe = $droits->creerGroupe('ged-e2e-' . $this->suffixe . '-comptabilite', 'utilisateur');
        $dossier = 900000 + random_int(1, 99999);
        $droits->poserDossier($dossier, null, 'ged-e2e-' . $this->suffixe . '/comptabilite');
        $droits->poserRegle($dossier, $groupe, 'lire', true);

        $authentification = new Authentification($this->config, $this->pdo, null, $annuaire);
        $utilisateur = $authentification->verifier('alice@GEDTEST.LAN', (string) getenv('BANC_AD_ALICE_MDP'));
        self::assertNotNull($utilisateur, 'alice doit se connecter par le banc AD');
        self::assertSame('annuaire', $utilisateur['source']);
        self::assertTrue($droits->autorise((int) $utilisateur['id'], $dossier, 'lire'),
            'le groupe AD mappé donne le droit de lire le dossier');

        self::assertNull($authentification->verifier('carol@GEDTEST.LAN', (string) getenv('BANC_AD_CAROL_MDP')),
            'le compte désactivé est refusé');
    }
}
