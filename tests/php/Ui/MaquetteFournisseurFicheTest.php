<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\FournisseurFiche;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur FICHE (lot v5-brancher-fiche) : les clés rendues sont
 * EXACTEMENT celles de `renderVals()` de la maquette, et les versions, accès et
 * lignes d'activité viennent du fonds réel — jamais d'un texte figé.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class MaquetteFournisseurFicheTest extends TestCase
{
    use SupportArchivage;
    use ContratMaquette;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLeContratDeClefsEtDeFormesEstCeluiDeLaMaquette(): void
    {
        $id = $this->deposer('contrat-fictif.txt', [
            'titre' => 'Contrat fictif de maintenance',
            'type' => 'Contrat',
            'date' => '2026-10-03',
            'montant' => 4800,
            'devise' => 'CHF',
            'etiquettes' => ['maintenance', 'informatique'],
            'asn' => 'ARC-2026-00412',
        ]);
        $seconde = tempnam(sys_get_temp_dir(), 'gedv2-fiche-');
        self::assertIsString($seconde);
        file_put_contents($seconde, 'contenu de la deuxième version');
        $this->depot()->remplacerContenu($id, $seconde, 'testeur@gedv2.test');
        @unlink($seconde);

        $fournisseur = new FournisseurFiche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete($id, 'Versions'));

        self::assertSame($this->clesContrat('Fiche'), array_keys($valeurs));
        self::assertCount(5, $valeurs['tabs']);
        self::assertSame(['label', 'pick', 'style'], array_keys($valeurs['tabs'][0]));
        self::assertTrue($valeurs['tVersions']);
        self::assertFalse($valeurs['tProps']);
        self::assertNotEmpty($valeurs['versions'], 'la version réellement archivée est rendue');
        self::assertSame(['n', 'quoi', 'quand', 'qui', 'action'], array_keys($valeurs['versions'][0]));
        self::assertSame(['nom', 'niveau', 'ini', 'coul'], array_keys($valeurs['acces'][0] ?? [
            'nom' => '', 'niveau' => '', 'ini' => '', 'coul' => '',
        ]));
        self::assertSame(['quoi', 'quand'], array_keys($valeurs['activite'][0] ?? ['quoi' => '', 'quand' => '']));
        self::assertStringContainsString('Version', (string) $valeurs['activite'][0]['quoi']);

        // L'en-tête et l'onglet Propriétés du gabarit portent des textes figés : le fournisseur
        // expose les valeurs RÉELLES hors contrat, posées ensuite par le script de l'écran.
        self::assertSame('Contrat fictif de maintenance', $fournisseur->meta['titre']);
        self::assertSame('Contrat', $fournisseur->meta['type']);
        self::assertSame('03.10.2026', $fournisseur->meta['date']);
        // Montant suivi de SA devise (lue dans la pièce) : « 4'800.00 CHF », jamais « CHF » en dur.
        self::assertSame('4\'800.00 CHF', $fournisseur->meta['montant']);
        self::assertSame('maintenance, informatique', $fournisseur->meta['etiquettes']);
        self::assertSame('ARC-2026-00412', $fournisseur->meta['asn']);
        self::assertStringStartsWith('Émetteur Fictif', $fournisseur->meta['emetteur']);
        self::assertNotSame('—', $fournisseur->meta['dossier']);
        // HE-060 : le nom rangé garde ses espaces (plus de « Contrat_fictif_… »).
        self::assertStringContainsString('Contrat fictif', $fournisseur->meta['fichier']);
        // HE-060 : l'empreinte SHA-256 du contenu est publiée par la fiche (elle était vide à l'écran).
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $fournisseur->meta['empreinte']);
        self::assertSame(hash_file('sha256', $this->absolu($id)), $fournisseur->meta['empreinte']);
        self::assertSame([], $fournisseur->meta['liens']);
        self::assertSame([], $fournisseur->meta['notes']);
        self::assertIsBool($fournisseur->meta['miniature'], 'la présence de la vignette est un fait serveur');
    }

    public function testLExtractionEtLeVerrouAlimententLeBadgeEtLActivite(): void
    {
        $id = $this->deposer('facture-sous-extraction.txt', [
            'titre' => 'Facture sous extraction',
            'type' => 'Facture',
        ]);
        $config = $this->configArchivage();
        (new \Ged\Fiche\Extraction($config))->extraire($id, 'testeur@gedv2.test', 120, 'relecture');
        (new \Ged\Fiche\Verrou($config))->poser($id, 'testeur@gedv2.test', 30);

        $fournisseur = new FournisseurFiche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete($id, 'Activité'));

        // Le badge d'extraction vient du service réel (Ged\Fiche\Extraction), jamais d'un texte figé.
        self::assertTrue($fournisseur->meta['extraction']['active']);
        self::assertSame('testeur@gedv2.test', $fournisseur->meta['extraction']['par']);
        self::assertNotSame('', $fournisseur->meta['extraction']['jusqu_a']);

        // Le verrou (Ged\Fiche\Verrou) et l'extraction nourrissent l'onglet Activité.
        $activite = array_map(static fn (array $ligne): string => $ligne['quoi'], $valeurs['activite']);
        self::assertNotEmpty(array_filter(
            $activite,
            static fn (string $quoi): bool => str_starts_with($quoi, 'Extrait pour modification'),
        ), 'l’extraction active est nommée dans l’activité');
        self::assertNotEmpty(array_filter(
            $activite,
            static fn (string $quoi): bool => str_starts_with($quoi, 'Verrouillé (check-out)'),
        ), 'le verrou actif est nommé dans l’activité');
    }

    public function testUnIdentifiantInconnuNeRendAucuneValeurDeLaMaquette(): void
    {
        $fournisseur = new FournisseurFiche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete(999999999, 'Propriétés'));

        self::assertSame($this->clesContrat('Fiche'), array_keys($valeurs));
        self::assertTrue($valeurs['tProps']);
        self::assertSame([], $valeurs['versions'], 'aucune version inventée');
        self::assertSame([], $valeurs['acces'], 'aucun accès inventé');
        self::assertSame([], $valeurs['activite'], 'aucune activité inventée');
        self::assertSame([], $fournisseur->meta, 'un document inconnu n’a aucune métadonnée de maquette');
    }

    private function requete(int $id, string $onglet): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/documents/' . $id)
            ->withQueryParams(['onglet' => $onglet])
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test', 'compte' => null,
                'permissions' => ['*'], 'csrf' => 'jeton-test',
            ]);
    }
}
