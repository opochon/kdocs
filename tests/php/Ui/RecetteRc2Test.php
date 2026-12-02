<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Ingestion\Executant;
use Ged\Ui\Application;
use Ged\Ui\Reglages;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;

/**
 * Oracles des finitions de la recette K-GED 0.7.0-rc2 (02-12-2026), points 2 et suivants.
 * Chaque défaut constaté à l'écran a son test, rendu par les VRAIS gabarits ; base gedv2_test,
 * corpus synthétique, aucune donnée réelle.
 */
final class RecetteRc2Test extends TestCase
{
    private string $racine;
    private string $travailAvant;
    private string $empreinte;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
        $avant = getenv('INGESTION_TRAVAIL');
        $this->travailAvant = $avant === false ? '' : $avant;
        $travail = sys_get_temp_dir() . '/gedv2-rc2-travail-' . bin2hex(random_bytes(4));
        mkdir($travail, 0775, true);
        putenv('INGESTION_TRAVAIL=' . $travail);
        $this->travailAvant = $this->travailAvant . '|' . $travail;

        $config = new Config($this->racine);
        $pdo = Base::pdo($config);
        \Ged\Ingestion\Schema::installer($pdo);
        $this->empreinte = hash('sha256', 'rc2-' . bin2hex(random_bytes(6)));
        $pdo->prepare("INSERT INTO ingestion_travaux (empreinte, source, nom_origine, chemin, etat) VALUES (?, 'test', 'rc2-attente.txt', ?, 'recu')")
            ->execute([$this->empreinte, $travail . '/rc2-attente.txt']);
    }

    protected function tearDown(): void
    {
        $config = new Config($this->racine);
        Base::pdo($config)->prepare('DELETE FROM ingestion_travaux WHERE empreinte = ?')->execute([$this->empreinte]);
        [$ancien, $cree] = array_pad(explode('|', $this->travailAvant, 2), 2, '');
        $ancien === '' ? putenv('INGESTION_TRAVAIL') : putenv('INGESTION_TRAVAIL=' . $ancien);
        if ($cree !== '' && is_dir($cree)) {
            @rmdir($cree);
        }
    }

    private function vue(bool $administrateur): string
    {
        $vue = new Vue($this->racine . '/templates');
        $vue->definirContexteRail(null, $administrateur, $administrateur ? ['*'] : ['documents:lire']);

        return $vue->html('ecrans/corbeille.twig', ['ecran' => 'corbeille', 'documents' => [], 'csrf' => '']);
    }

    public function testLeBandeauDIngestionNEstVisibleQuePourUnAdministrateurEtSansCommandeTechnique(): void
    {
        $lecteur = $this->vue(false);
        self::assertStringNotContainsString('data-testid="alerte-ingestion"', $lecteur,
            'un lecteur ne voit pas l’état technique de l’exécutant');

        $admin = $this->vue(true);
        self::assertStringContainsString('data-testid="alerte-ingestion"', $admin,
            'l’administrateur voit l’alerte quand des documents attendent');
        self::assertStringContainsString('data-testid="alerte-ingestion-suivi"', $admin, 'le lien de suivi est présent');
        self::assertStringContainsString('Suivi des traitements', $admin);
        self::assertStringNotContainsString('tools/', $admin, 'aucune commande technique dans le bandeau');
        self::assertStringNotContainsString('php ', $admin, 'aucune commande technique dans le bandeau');
    }

    public function testApplicationEtBandeauPartagentLaMemeSourceExecutant(): void
    {
        $config = new Config($this->racine);
        $attendu = Executant::depuisConfig($config)->etat(Executant::enAttente(Base::pdo($config)));
        $donnees = Application::depuisRacine($this->racine)->donnees();

        self::assertSame($attendu['message'], $donnees['ingestion']['executant']['message'],
            'l’écran Application et le bandeau lisent la même trace d’exécutant');
        self::assertSame($attendu['niveau'], $donnees['ingestion']['executant']['niveau']);
    }

    public function testLesCasesDesColonnesAfficheesSontAligneesSurLeurLibelle(): void
    {
        $donnees = Reglages::depuisRacine($this->racine)->donnees('olivia', 'reglages-generaux', ['*']);
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/reglages.twig',
            $donnees + ['ecran' => 'reglages', 'csrf' => 'jeton']);

        self::assertStringContainsString('<div class="cases">', $html, 'les cases vivent dans une grille dédiée');
        self::assertMatchesRegularExpression(
            '/<label class="case"><input type="checkbox"[^>]*data-testid="reglage-colonne-title"><span>Titre<\/span><\/label>/',
            $html,
            'chaque case porte son libellé dans le même bloc, sans retour à la ligne',
        );

        $css = (string) file_get_contents($this->racine . '/public/assets/css/ged.css');
        self::assertMatchesRegularExpression('/\.champ label\.case\s*\{[^}]*display:\s*flex/s', $css,
            'la case et son libellé sont sur une même ligne');
        self::assertMatchesRegularExpression(
            '/\.champ label\.case input\[type="checkbox"\][^{]*\{[^}]*width:\s*16px/s',
            $css,
            'la case garde sa taille naturelle (16 px), pas la largeur d’un champ texte',
        );
    }
}
