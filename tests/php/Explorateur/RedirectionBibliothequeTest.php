<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\RedirectionBibliotheque;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot « une seule bibliothèque » : `/bibliotheque` n'est plus un écran, c'est une
 * redirection 302 vers `/documents`. Ses paramètres UTILES doivent traverser (vue enregistrée,
 * document ouvert, page, filtres, tri) et la cible reste TOUJOURS un chemin local.
 */
final class RedirectionBibliothequeTest extends TestCase
{
    public function testLaBibliothequeRedirigeVersDocumentsSansParametre(): void
    {
        self::assertSame('/documents', RedirectionBibliotheque::cible([]));
    }

    public function testLesParametresUtilesSontTraduits(): void
    {
        $cible = RedirectionBibliotheque::cible([
            'vue' => '7', 'doc' => '204', 'page' => '2',
            'type' => 'Facture', 'emetteur' => 'Atelier A', 'statut' => 'valide',
            'etiquette' => 'urgent', 'de' => '2026-01-01', 'a' => '2026-12-31',
            'champ_cle' => 'echeance', 'champ_op' => 'avant_jours', 'champ_valeur' => '90',
        ]);

        self::assertStringStartsWith('/documents?', $cible);
        parse_str((string) parse_url($cible, PHP_URL_QUERY), $parametres);
        self::assertSame([
            'vue' => '7', 'doc' => '204', 'page' => '2', 'type' => 'Facture', 'emetteur' => 'Atelier A',
            'statut' => 'valide', 'etiquette' => 'urgent', 'de' => '2026-01-01', 'a' => '2026-12-31',
            'champ_cle' => 'echeance', 'champ_op' => 'avant_jours', 'champ_valeur' => '90',
        ], $parametres);
    }

    public function testUnTriDeVueEstTraduitDansLeVocabulaireDeDocuments(): void
    {
        parse_str((string) parse_url(RedirectionBibliotheque::cible(['tri' => 'created']), PHP_URL_QUERY), $a);
        self::assertSame('date_asc', $a['tri']);

        parse_str((string) parse_url(RedirectionBibliotheque::cible(['tri' => 'correspondent']), PHP_URL_QUERY), $b);
        self::assertSame('emetteur_asc', $b['tri']);

        parse_str((string) parse_url(
            RedirectionBibliotheque::cible(['tri' => 'title', 'tri_inverse' => '1']),
            PHP_URL_QUERY,
        ), $c);
        self::assertSame('titre_desc', $c['tri'], 'le sens inverse est conservé');

        $sansTri = RedirectionBibliotheque::cible(['tri' => 'inconnu']);
        self::assertSame('/documents', $sansTri, 'un tri inconnu est omis, jamais recopié au hasard');
    }

    public function testLaCibleResteLocaleMemeAvecUneValeurHostile(): void
    {
        $cible = RedirectionBibliotheque::cible(['type' => '//evil.test/x', 'doc' => '../../etc/passwd']);
        self::assertStringStartsWith('/documents?', $cible);
        self::assertStringNotContainsString('http://', $cible);
        self::assertStringNotContainsString('//evil.test', (string) parse_url($cible, PHP_URL_PATH));
    }
}
