<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClientIa;
use Ged\Classement\Reclassement;
use Ged\Classement\ReponseIa;
use Ged\Socle\Emetteurs;
use PHPUnit\Framework\TestCase;

/**
 * Qualité du classement — aucune pièce `valide` sans date crédible.
 *
 * Une date absente ou invraisemblable (30 février, année hors plage, date recopiée d'un nom de
 * fichier) laisse la pièce « À contrôler » ; un reclassement ne conserve jamais un statut validé
 * au-dessus d'une date non crédible, mais n'efface pas non plus une date existante crédible.
 */
final class DateCredibleTest extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testUnePieceSansDateDansLeTexteResteAControler(): void
    {
        (new Emetteurs($this->config))->ajouter('Atelier Fictif SA');
        $texte = "Atelier Fictif SA\nRue du Magasin 1\nFACTURE N° F-2026-77\nTotal TTC CHF 108.10\n";
        // L'IA propose bien le type et l'émetteur, mais ne lit AUCUNE date : la garde du classeur
        // doit refuser la validation seule, même si tout le reste concorde.
        $ia = new class implements ClientIa {
            public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
            {
                return new ReponseIa('Facture', 'Atelier Fictif SA', null, null, 108.10, [], 0.95, 'test');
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
                return 'test';
            }
        };
        // Le nom de fichier contient « 2016 » : ce n'est pas une date crédible de la pièce.
        $proposition = $this->classeur($ia)->proposer($texte, [], 'Facture_2016.pdf');

        self::assertNull($proposition['date'], 'aucune date n’est inventée depuis le nom de fichier');
        self::assertFalse($proposition['valide'], 'sans date crédible, la pièce n’est jamais validée seule');
        self::assertStringContainsString('date', mb_strtolower((string) $proposition['raison']));
    }

    public function testDateRetenueEtStatutRetenuNeValidentJamaisSansDateCredible(): void
    {
        // Une proposition crédible remplace l'existant ; une proposition muette n'efface pas une date
        // existante crédible ; deux dates invraisemblables ne produisent aucune date.
        self::assertSame('2026-01-05', Reclassement::dateRetenue('2025-03-12', '2026-01-05'));
        self::assertSame('2025-03-12', Reclassement::dateRetenue('2025-03-12', null));
        self::assertSame('2025-03-12', Reclassement::dateRetenue('2025-03-12', '2026-13-40'));
        self::assertNull(Reclassement::dateRetenue(null, '2026-02-30'));
        self::assertNull(Reclassement::dateRetenue('1989-12-31', '2016-00-00'));

        // Même une proposition ou un ancien statut « valide » ne tient pas sans date crédible.
        self::assertSame('a_controler', Reclassement::statutRetenu('valide', true, null));
        self::assertSame('a_controler', Reclassement::statutRetenu('valide', true, '2026-02-30'));
        self::assertSame('a_controler', Reclassement::statutRetenu('valide', true, '2035-01-01'));
        self::assertSame('a_controler', Reclassement::statutRetenu('a_controler', true, null));

        // Une pièce déjà validée avec une date crédible n'est pas rétrogradée par une passe muette.
        self::assertSame('valide', Reclassement::statutRetenu('valide', false, '2025-03-12', '2025-03-12'));
        // Mais un ancien statut validé sans date existante crédible ne protège pas une nouvelle date.
        self::assertSame('a_controler', Reclassement::statutRetenu('valide', false, '2025-03-12', null));
        // Un grand livre (état interne) ne reste jamais validé.
        self::assertSame('a_controler', Reclassement::statutRetenu('valide', true, '2025-03-12', '2025-03-12', true));
    }
}
