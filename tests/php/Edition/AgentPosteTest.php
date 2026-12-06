<?php

declare(strict_types=1);

namespace Ged\Tests\Edition;

use Ged\Config;
use Ged\Edition\AgentPoste;
use Ged\Edition\CodeAppairage;
use Ged\Jonctions\Jetons;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du service « Appareils reliés » (lot v5-edition-poste) : artefact publié hors git, appareils
 * réellement appairés du compte, commande d'installation qui ne porte jamais de jeton.
 */
final class AgentPosteTest extends TestCase
{
    use SupportEdition;

    private string $distribution;
    private string|false $distAvant;

    protected function setUp(): void
    {
        $this->setUpEdition();
        $this->distribution = $this->racine . '/dist';
        if (!is_dir($this->distribution)) {
            mkdir($this->distribution, 0775, true);
        }
        $this->distAvant = getenv('AGENT_DIST');
        putenv('AGENT_DIST=' . $this->distribution);
    }

    protected function tearDown(): void
    {
        $this->distAvant === false ? putenv('AGENT_DIST') : putenv('AGENT_DIST=' . $this->distAvant);
        $this->tearDownEdition();
    }

    public function testLArtefactAbsentNEstJamaisUnLienMort(): void
    {
        $agent = $this->agent();
        self::assertNull($agent->archive(), 'aucune archive publiée : l’écran doit nommer la cause');
        self::assertSame($this->distribution, $agent->dossierDistribution());
    }

    public function testLArtefactPublieEstDecritParSaTailleEtSaDate(): void
    {
        $chemin = $this->distribution . '/' . AgentPoste::NOM_ARCHIVE;
        file_put_contents($chemin, str_repeat('PK', 1024));

        $archive = $this->agent()->archive();
        self::assertNotNull($archive);
        self::assertSame($chemin, $archive['chemin']);
        self::assertSame(2048, $archive['taille']);
        self::assertMatchesRegularExpression('/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}$/', $archive['modifie_le']);
    }

    public function testLesAppareilsViennentDesJetonsKdocsActifsDuCompte(): void
    {
        $agent = $this->agent();
        $appareils = $agent->appareils($this->compteId, $this->identifiant);
        self::assertCount(1, $appareils, 'seul le jeton kdocs du compte est un appareil de l’agent');
        self::assertSame($this->poste, $appareils[0]['appareil']);
        self::assertTrue($appareils[0]['actif']);
        self::assertTrue($agent->appaire($this->compteId, $this->identifiant));

        (new Jetons($this->pdo))->revoquerAppareil($appareils[0]['id'], $this->compteId, $this->identifiant);
        self::assertFalse($agent->appaire($this->compteId, $this->identifiant), 'un appareil révoqué ne répond plus');
    }

    public function testLaCommandeDInstallationNePorteJamaisLeJeton(): void
    {
        $commande = $this->agent()->commande('https://ged.exemple.test/', 'CODE-UNIQUE', 'K7M-4QX', 'POSTE-03');
        self::assertStringContainsString('-Serveur "https://ged.exemple.test"', $commande);
        self::assertStringContainsString('-Code "CODE-UNIQUE"', $commande);
        self::assertStringContainsString('-Verification "K7M-4QX"', $commande);
        self::assertStringContainsString('-Poste "POSTE-03"', $commande);
        self::assertStringNotContainsString($this->jeton, $commande, 'le jeton d’appareil ne sort jamais de la base');
    }

    public function testLeCodeDAppairageNEstAfficheQuUneFois(): void
    {
        $cacheAvant = getenv('EDITION_CACHE');
        $cache = $this->racine . '/edition-cache';
        putenv('EDITION_CACHE=' . $cache);
        try {
            $codes = new CodeAppairage(new Config(dirname(__DIR__, 3)));
            $codes->poser('session-1', [
                'code' => str_repeat('a', 64),
                'verification' => 'K7M-4QX',
                'expire_le' => '2026-12-07 10:00:00',
                'adresse' => 'utilisateur@exemple.test',
            ]);
            $lu = $codes->consommer('session-1');
            self::assertNotNull($lu);
            self::assertSame(str_repeat('a', 64), $lu['code']);
            self::assertNull($codes->consommer('session-1'), 'le code est effacé au premier affichage');
            self::assertNull($codes->consommer('session-2'), 'le code est lié à SA session');
        } finally {
            $cacheAvant === false ? putenv('EDITION_CACHE') : putenv('EDITION_CACHE=' . $cacheAvant);
        }
    }

    private function agent(): AgentPoste
    {
        return new AgentPoste(new Config(dirname(__DIR__, 3)), new Jetons($this->pdo));
    }
}
