<?php

declare(strict_types=1);

namespace Ged\Tests\Securite;

use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;

/**
 * Constat de recette (point 1) : l'écran 403 ne proposait que « Se connecter » à une personne DÉJÀ
 * connectée. L'anonyme garde le lien de connexion ; l'utilisateur connecté reçoit un retour utile et son
 * identité, sans jamais lire « Se connecter ».
 */
final class RefusEcranTest extends TestCase
{
    public function testUnUtilisateurConnecteNeVoitPasSeConnecter(): void
    {
        $html = $this->rendre(true);

        self::assertStringContainsString('data-testid="retour-documents"', $html);
        self::assertStringContainsString('collaborateur@exemple.test', $html);
        self::assertStringNotContainsString('data-testid="retour-connexion"', $html,
            'une session ouverte ne doit pas proposer de se reconnecter');
    }

    public function testUnAnonymeGardeLeLienDeConnexion(): void
    {
        $html = $this->rendre(false);

        self::assertStringContainsString('data-testid="retour-connexion"', $html);
        self::assertStringNotContainsString('data-testid="retour-documents"', $html,
            'sans session, le retour aux documents mènerait à un second refus');
    }

    private function rendre(bool $connecte): string
    {
        $vue = new Vue(dirname(__DIR__, 3) . '/templates', null, true);

        return $vue->html('connexion/refus.twig', [
            'etape' => 'GET /documents',
            'cause' => 'permission insuffisante',
            'connecte' => $connecte,
            'utilisateur' => $connecte ? 'collaborateur@exemple.test' : '',
        ]);
    }
}
