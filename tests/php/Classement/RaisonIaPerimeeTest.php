<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIa;
use Ged\Classement\ClientIaTemoin;
use Ged\Classement\Habitudes;
use Ged\Classement\Reclassement;
use Ged\Classement\ReponseIa;
use PHPUnit\Framework\TestCase;

/**
 * La raison « IA indisponible » enregistrée au classement disparaît quand l'IA répond de nouveau
 * (reclasser.php --ia). Sans réponse de l'IA, ou pour un choix humain, la raison stockée reste.
 * Aucune donnée réelle : client IA factice.
 */
final class RaisonIaPerimeeTest extends TestCase
{
    use SupportClassement;

    private const TEXTE = "Papeterie des Sapins Fictive SA\nRue du Marche 12\n2300 La Chaux-de-Fonds\n"
        . "FACTURE N° PS-2026-101\nDate : 05.01.2026\nTotal TTC CHF 700.38\n";

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    /** Rejoue le classement comme reclasser.php --ia, avec un client factice : [raison proposée, l'IA a répondu]. */
    private function rejouer(?ReponseIa $reponse, bool $panne = false): array
    {
        $temoin = new ClientIaTemoin(new ClientIaFactice($reponse, $panne));
        $classeur = new ClasseurGed($this->config, $this->pdo, $temoin, new Habitudes($this->pdo), forcerIa: true);
        $proposition = $classeur->proposer(self::TEXTE, [], 'facture.pdf');

        return [$proposition['raison'], $temoin->aRepondu()];
    }

    public function testLIaQuiRepondRemplaceLaRaisonIndisponible(): void
    {
        [$raison, $repondu] = $this->rejouer(new ReponseIa('Contrat', 'Papeterie des Sapins Fictive SA', null,
            '2026-01-05', 700.38, [], 0.95, 'factice'));

        self::assertTrue($repondu);
        $retenue = Reclassement::raisonRetenue('IA indisponible', $raison, $repondu);
        self::assertNotSame('IA indisponible', $retenue);
        self::assertStringNotContainsString('IA indisponible', (string) $retenue);
        self::assertSame($raison !== null && trim($raison) !== '' ? trim($raison) : null, $retenue);
    }

    public function testUneReponseSansRaisonVideLeChamp(): void
    {
        self::assertNull(Reclassement::raisonRetenue('IA indisponible', null, true));
        self::assertNull(Reclassement::raisonRetenue('IA indisponible : à contrôler', '  ', true));
    }

    public function testIaEnPanneConserveLaRaison(): void
    {
        [$raison, $repondu] = $this->rejouer(null, panne: true);

        self::assertFalse($repondu);
        self::assertSame('IA indisponible', Reclassement::raisonRetenue('IA indisponible', $raison, $repondu));
        self::assertSame('IA indisponible', Reclassement::raisonRetenue('IA indisponible', 'autre chose', false));
    }

    public function testUnChoixHumainNEstJamaisTouche(): void
    {
        self::assertSame('IA indisponible',
            Reclassement::raisonRetenue('IA indisponible', 'nouvelle raison', true, validationHumaine: true));
    }

    public function testUneAutreRaisonStockeeNEstPasTouchee(): void
    {
        self::assertSame('confiance IA insuffisante', Reclassement::raisonRetenue('confiance IA insuffisante', 'x', true));
        self::assertNull(Reclassement::raisonRetenue(null, 'x', true));
    }
}

/** Client IA factice : réponse figée ou panne. */
final class ClientIaFactice implements ClientIa
{
    public function __construct(private readonly ?ReponseIa $reponse, private readonly bool $panne = false)
    {
    }

    public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
    {
        if ($this->panne) {
            throw new \RuntimeException('service IA injoignable');
        }

        return $this->reponse;
    }

    public function aExpire(): bool
    {
        return false;
    }

    public function disponible(): bool
    {
        return true;
    }

    public function modele(): string
    {
        return 'factice';
    }
}
