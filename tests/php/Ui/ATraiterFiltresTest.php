<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\ATraiter;
use Ged\Ui\Maquette\Ecran;
use Ged\Ui\Maquette\FournisseurATraiter;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle des pastilles de filtre de l'écran « À traiter ».
 *
 * Chaque pastille annonce le nombre RÉEL de pièces de la file qu'elle ouvre, calculé sur la même
 * base que la liste (ACL, import et présence déjà appliqués). Un clic filtre côté serveur : la liste
 * ne contient que les pièces correspondantes, le compteur du titre et l'aperçu suivent la première
 * pièce filtrée, la pastille porte aria-pressed, et une liste vide nomme le filtre.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class ATraiterFiltresTest extends TestCase
{
    use SupportArchivage;

    private string $racine;

    protected function setUp(): void
    {
        $this->setUpArchivage();
        $this->racine = dirname(__DIR__, 3);
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLesPastillesComptentEtFiltrentLaFileSurLeTypeClasse(): void
    {
        $ids = $this->fondsSynthetique();
        // L'index retarde : sa colonne dit « Courrier » alors que le dossier (`.meta.json`) dit
        // « Facture ». Le filtre doit suivre le type CLASSÉ, jamais la copie d'index.
        $this->pdo->prepare("UPDATE documents SET type = 'Courrier' WHERE id = ?")
            ->execute([$ids['facture_haute']]);

        $fournisseur = new FournisseurATraiter($this->racine);
        $tous = $fournisseur->valeurs($this->requete([]));
        $comptes = $this->comptes($tous);

        self::assertSame([
            'Tous' => 6,
            'Factures' => 2,
            'Relevés' => 1,
            'Courriers' => 1,
            'Confiance faible' => 2,
            'Erreurs de lecture' => 2,
            'Autres' => 2,
        ], $comptes, 'chaque pastille porte le nombre réel de la file');

        // Les catégories de TYPE couvrent toute la file : factures + relevés + courriers + autres.
        self::assertSame(
            $comptes['Tous'],
            $comptes['Factures'] + $comptes['Relevés'] + $comptes['Courriers'] + $comptes['Autres'],
            'les catégories de type couvrent chaque pièce de la file',
        );

        $attendus = [
            'Factures' => [$ids['facture_haute'], $ids['facture_basse']],
            'Relevés' => [$ids['releve']],
            'Courriers' => [$ids['courrier']],
            'Confiance faible' => [$ids['facture_basse'], $ids['courrier']],
            'Erreurs de lecture' => [$ids['scan'], $ids['bureautique']],
            'Autres' => [$ids['scan'], $ids['bureautique']],
        ];

        foreach ($attendus as $label => $idsAttendus) {
            $valeurs = $fournisseur->valeurs($this->requete(['filtre' => $label]));

            self::assertSame($idsAttendus, array_column($valeurs['docs'], 'id'),
                $label . ' : la liste ne contient que les pièces du filtre');
            self::assertSame($comptes[$label], $valeurs['bilan_a_controler'],
                $label . ' : le compteur du titre suit le filtre');
            self::assertStringStartsWith($comptes[$label] . ' document',
                (string) $valeurs['bilan_ligne'], $label . ' : la ligne de bilan suit le filtre');
            self::assertSame($idsAttendus[0], $valeurs['cur']['id'],
                $label . ' : l’aperçu est le premier élément de la liste filtrée');

            $actifs = array_values(array_filter(
                $valeurs['filtres'],
                static fn (array $filtre): bool => (bool) ($filtre['actif'] ?? false),
            ));
            self::assertCount(1, $actifs, $label . ' : une seule pastille active');
            self::assertSame($label, $actifs[0]['label']);
            self::assertNotSame('', $actifs[0]['style'], $label . ' : la pastille active est marquée');
            self::assertSame($comptes[$label], $actifs[0]['compte']);
            self::assertStringContainsString('filtre=' . rawurlencode($label), (string) $actifs[0]['url']);
        }

        // « Tous » retire le filtre de l'URL et rend toute la file.
        $tousChoisi = $fournisseur->valeurs($this->requete(['filtre' => 'Tous']));
        self::assertCount(6, $tousChoisi['docs']);
        self::assertSame($comptes['Tous'], $tousChoisi['bilan_a_controler']);
        self::assertSame('/a-traiter', $tousChoisi['filtres'][0]['url'], '« Tous » enlève le filtre de l’URL');
        self::assertTrue($tousChoisi['filtres'][0]['actif']);

        // Un filtre inconnu retombe sur « Tous », jamais sur une liste vide silencieuse.
        $inconnu = $fournisseur->valeurs($this->requete(['filtre' => 'Inexistant']));
        self::assertCount(6, $inconnu['docs']);
        self::assertTrue($inconnu['filtres'][0]['actif']);

        // Le lien vers une pièce garde le filtre pour revenir dans la même vue.
        $factures = $fournisseur->valeurs($this->requete(['filtre' => 'Factures']));
        self::assertStringContainsString('filtre=Factures', (string) $factures['docs'][0]['url']);

        // Un document hors du filtre ne remplace pas le premier élément filtré dans l'aperçu.
        $horsFiltre = $fournisseur->valeurs($this->requete([
            'filtre' => 'Factures',
            'doc' => (string) $ids['releve'],
        ]));
        self::assertSame($ids['facture_haute'], $horsFiltre['cur']['id']);

        // Le compteur du rail (hors filtre d'écran) reste le total de la file.
        self::assertSame(6, (new ATraiter($this->configArchivage(), $this->pdo))->compterAControler());
    }

    /**
     * Persona : la file s'ordonne par des boutons placés en haut (plus anciennes, plus récentes, moins sûres,
     * émetteur) ; le bouton actif est marqué, le tri se garde d'une pièce à l'autre et d'un filtre à l'autre.
     */
    public function testLesBoutonsDeTriOrdonnentLaFileEtGardentLeFiltre(): void
    {
        $ids = $this->fondsSynthetique();
        $fournisseur = new FournisseurATraiter($this->racine);

        $anciens = $fournisseur->valeurs($this->requete([]));
        $ordreBase = array_column($anciens['docs'], 'id');
        self::assertSame('anciens', $anciens['tri']);
        self::assertSame(['anciens', 'recents', 'confiance', 'emetteur'], array_column($anciens['tris'], 'cle'));
        self::assertSame(['anciens'], array_column(array_filter($anciens['tris'], static fn (array $t): bool => $t['actif']), 'cle'));

        $recents = $fournisseur->valeurs($this->requete(['tri' => 'recents']));
        self::assertSame(array_reverse($ordreBase), array_column($recents['docs'], 'id'), 'les plus récentes d’abord');
        self::assertSame(array_reverse($ordreBase)[0], $recents['cur']['id'], 'l’aperçu suit la première pièce triée');

        $confiance = array_column($fournisseur->valeurs($this->requete(['tri' => 'confiance']))['docs'], 'id');
        $position = static fn (int $id): int => (int) array_search($id, $confiance, true);
        self::assertLessThan($position($ids['courrier']), $position($ids['facture_basse']), '60 % avant 74 %');
        self::assertLessThan($position($ids['releve']), $position($ids['courrier']), '74 % avant 90 %');
        self::assertLessThan($position($ids['facture_haute']), $position($ids['releve']), '90 % avant 92 %');

        // Le tri et le filtre se cumulent : les adresses des boutons et des pièces gardent l'un et l'autre.
        $factures = $fournisseur->valeurs($this->requete(['filtre' => 'Factures', 'tri' => 'recents']));
        self::assertSame([$ids['facture_basse'], $ids['facture_haute']], array_column($factures['docs'], 'id'));
        $urlsTri = array_column($factures['tris'], 'url', 'cle');
        self::assertSame('/a-traiter?filtre=Factures', $urlsTri['anciens'], 'le tri par défaut ne s’écrit pas dans l’URL');
        self::assertSame('/a-traiter?filtre=Factures&tri=confiance', $urlsTri['confiance']);
        self::assertStringContainsString('tri=recents', (string) $factures['docs'][0]['url']);
        $urlsFiltre = array_column($factures['filtres'], 'url', 'label');
        self::assertSame('/a-traiter?tri=recents', $urlsFiltre['Tous'], 'changer de filtre garde le tri');

        // Une clé de tri inconnue retombe sur l'ordre par défaut, jamais une erreur.
        self::assertSame($ordreBase, array_column($fournisseur->valeurs($this->requete(['tri' => 'n-importe-quoi']))['docs'], 'id'));

        // L'écran rend les boutons en haut, avec le bouton actif marqué.
        $requete = $this->requete(['tri' => 'recents']);
        $html = Ecran::depuisRacine($this->racine)->html('ATraiter', $fournisseur->valeurs($requete), $requete);
        self::assertMatchesRegularExpression(
            '/<button[^>]*aria-pressed="true"[^>]*data-testid="tri-a-traiter-recents"[^>]*>Plus récentes<\/button>/u', $html);
        self::assertMatchesRegularExpression(
            '/<button[^>]*aria-pressed="false"[^>]*data-testid="tri-a-traiter-confiance"[^>]*>Moins sûres d’abord<\/button>/u', $html);
        self::assertLessThan(strpos($html, 'data-testid="file-a-traiter"'), strpos($html, 'data-testid="tri-a-traiter-recents"'),
            'les boutons de tri sont au-dessus de la file');
    }

    public function testLeFiltreDeConfianceSuitLeSeuilConfigure(): void
    {
        foreach ([
            ['a', 0.85], ['b', 0.80], ['c', 0.70],
        ] as [$suffixe, $confiance]) {
            $this->deposer('seuil-' . $suffixe . '.pdf', [
                'titre' => 'Facture seuil ' . $suffixe,
                'type' => 'Facture',
                'date' => '2026-12-0' . ($suffixe === 'a' ? '1' : ($suffixe === 'b' ? '2' : '3')),
                'statut' => 'a_controler',
                'texte' => 'texte synthétique lisible',
                'classement' => ['source' => 'regle', 'confiance' => $confiance, 'preuve' => 'seuil'],
            ]);
        }

        $fournisseur = new FournisseurATraiter($this->racine);
        $defaut = $fournisseur->valeurs($this->requete(['filtre' => 'Confiance faible']));
        self::assertCount(2, $defaut['docs'], 'seuil par défaut 85 % : 80 % et 70 % sont sous le seuil');
        self::assertSame(2, $this->comptes($fournisseur->valeurs($this->requete([])))['Confiance faible']
            ?? null);

        $avant = getenv('CLASSEMENT_SEUIL');
        putenv('CLASSEMENT_SEUIL=0.75');
        try {
            $abaisse = $fournisseur->valeurs($this->requete(['filtre' => 'Confiance faible']));
            self::assertCount(1, $abaisse['docs'], 'seuil 75 % : seule la pièce à 70 % reste sous le seuil');
            self::assertSame('Facture seuil c', $abaisse['cur']['titre']);
            self::assertSame(1, $this->comptes($fournisseur->valeurs($this->requete([])))['Confiance faible']
                ?? null);
        } finally {
            $avant === false ? putenv('CLASSEMENT_SEUIL') : putenv('CLASSEMENT_SEUIL=' . $avant);
        }
    }

    public function testUneListeVideNommeLeFiltreEtMarqueLaPastille(): void
    {
        $this->deposer('seule-facture.pdf', [
            'titre' => 'Seule facture à contrôler',
            'type' => 'Facture',
            'date' => '2026-11-10',
            'statut' => 'a_controler',
            'texte' => 'texte synthétique lisible',
        ]);

        $fournisseur = new FournisseurATraiter($this->racine);
        $requete = $this->requete(['filtre' => 'Relevés']);
        $valeurs = $fournisseur->valeurs($requete);

        self::assertSame([], $valeurs['docs']);
        self::assertSame(0, $valeurs['cur']['id']);
        self::assertSame(0, $valeurs['bilan_a_controler']);
        self::assertSame(0, $this->comptes($valeurs)['Relevés']);

        $html = Ecran::depuisRacine($this->racine)->html('ATraiter', $valeurs, $requete);
        self::assertStringContainsString('data-testid="file-vide"', $html);
        self::assertStringContainsString('Aucun document ne correspond au filtre « Relevés »', $html);
        self::assertMatchesRegularExpression(
            '/<button[^>]*aria-pressed="true"[^>]*data-testid="filtre-a-traiter-3"[^>]*>Relevés 0<\/button>/u',
            $html,
            'la pastille Relevés est active et annonce 0',
        );
        self::assertMatchesRegularExpression(
            '/<button[^>]*aria-pressed="false"[^>]*data-testid="filtre-a-traiter-1"[^>]*>Tous 1<\/button>/u',
            $html,
            'la pastille Tous annonce le total de la file sans être active',
        );
        self::assertMatchesRegularExpression(
            '/<button[^>]*aria-pressed="false"[^>]*data-testid="filtre-a-traiter-2"[^>]*>Factures 1<\/button>/u',
            $html,
            'la pastille Factures reste comptée sur la même file',
        );
    }

    public function testUnTexteEnregistreVideEstUneErreurDeLecture(): void
    {
        $id = $this->deposer('scan-sans-texte.pdf', [
            'titre' => 'Scan sans texte enregistré',
            'type' => 'Autre',
            'date' => '2026-11-12',
            'statut' => 'a_controler',
            'texte' => '',
        ]);

        $fournisseur = new FournisseurATraiter($this->racine);
        $valeurs = $fournisseur->valeurs($this->requete(['filtre' => 'Erreurs de lecture']));

        self::assertSame([$id], array_column($valeurs['docs'], 'id'));
        self::assertSame(1, $this->comptes($fournisseur->valeurs($this->requete([])))['Erreurs de lecture'] ?? null);
    }

    public function testUnDocumentDUneSourceMonteeResteVivantDansATraiter(): void
    {
        \Ged\Sources\Schema::installer($this->pdo);
        $sourceDir = dirname($this->racineArchivage()) . '/source-a-traiter-' . bin2hex(random_bytes(3));
        @mkdir($sourceDir . '/01 Fournisseurs', 0775, true);
        file_put_contents($sourceDir . '/01 Fournisseurs/facture-source.pdf', '%PDF-1.4 contenu synthétique');
        $sources = new \Ged\Sources\Sources($this->configArchivage(), $this->pdo);
        $sourceId = $sources->enregistrer([
            'nom' => 'Source à traiter ' . bin2hex(random_bytes(3)),
            'chemin' => $sourceDir,
            'lecture_seule' => true,
        ]);
        $this->pdo->prepare('INSERT INTO documents (source_id, chemin_relatif, nom, titre, type, statut, empreinte, taille, mime, meta, cree_le, maj_le)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())')->execute([
            $sourceId, '01 Fournisseurs/facture-source.pdf', 'facture-source.pdf', 'Facture source montée', 'Facture',
            'a_controler', hash('sha256', 'facture-source'), 34, 'application/pdf', '{}',
        ]);
        $documentId = (int) $this->pdo->lastInsertId();
        try {
            $atraiter = new ATraiter($this->configArchivage(), $this->pdo);
            $donnees = $atraiter->donnees([], 'jeton-test');
            $ids = array_map('intval', array_column($donnees['file'], 'id'));
            self::assertContains($documentId, $ids, 'un document d’une source montée reste proposé dans « À traiter »');
            $absent = $this->pdo->prepare('SELECT absent_depuis FROM documents WHERE id = ?');
            $absent->execute([$documentId]);
            self::assertNull($absent->fetchColumn(),
                'la présence se vérifie dans la racine de la source du document, pas dans le fonds Documents');
        } finally {
            $this->pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$documentId]);
            $this->pdo->prepare('DELETE FROM sources_dossiers WHERE id = ?')->execute([$sourceId]);
            @unlink($sourceDir . '/01 Fournisseurs/facture-source.pdf');
            @rmdir($sourceDir . '/01 Fournisseurs');
            @rmdir($sourceDir);
        }
    }

    /**
     * @return array{facture_haute:int, facture_basse:int, releve:int, courrier:int, scan:int, bureautique:int}
     */
    private function fondsSynthetique(): array
    {
        return [
            'facture_haute' => $this->deposer('facture-haute.pdf', [
                'titre' => 'Facture haute', 'type' => 'Facture', 'date' => '2026-11-01',
                'statut' => 'a_controler', 'texte' => 'texte synthétique lisible',
                'classement' => ['source' => 'regle', 'confiance' => 0.92, 'preuve' => 'facture'],
            ]),
            'facture_basse' => $this->deposer('facture-basse.pdf', [
                'titre' => 'Facture basse', 'type' => 'Facture', 'date' => '2026-11-02',
                'statut' => 'a_controler', 'texte' => 'texte synthétique lisible',
                'classement' => ['source' => 'regle', 'confiance' => 0.60, 'preuve' => 'facture'],
            ]),
            'releve' => $this->deposer('releve.pdf', [
                'titre' => 'Relevé de compte', 'type' => 'Relevé', 'date' => '2026-11-03',
                'statut' => 'a_controler', 'texte' => 'texte synthétique lisible',
                'classement' => ['source' => 'regle', 'confiance' => 0.90, 'preuve' => 'relevé'],
            ]),
            'courrier' => $this->deposer('courrier.pdf', [
                'titre' => 'Courrier administratif', 'type' => 'Courrier', 'date' => '2026-11-04',
                'statut' => 'a_controler', 'texte' => 'texte synthétique lisible',
                'classement' => ['source' => 'regle', 'confiance' => 0.74, 'preuve' => 'courrier'],
            ]),
            'scan' => $this->deposer('scan-illisible.pdf', [
                'titre' => 'Scan illisible', 'type' => 'Autre', 'date' => '2026-11-05',
                'statut' => 'a_controler', 'texte' => '',
                'ocr' => ['moteur' => 'aucun', 'pages' => 0],
            ]),
            'bureautique' => $this->deposer('bureautique-illisible.docx', [
                'titre' => 'Bureautique illisible', 'type' => 'Contrat', 'date' => '2026-11-06',
                'statut' => 'a_controler', 'texte' => '',
                'texte_lecture' => ['moteur' => 'aucun', 'caracteres' => 0, 'raison' => 'format bureautique non lisible : docx'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $valeurs
     * @return array<string, int>
     */
    private function comptes(array $valeurs): array
    {
        $comptes = [];
        foreach ((array) ($valeurs['filtres'] ?? []) as $filtre) {
            if (is_array($filtre) && isset($filtre['label'])) {
                $comptes[(string) $filtre['label']] = (int) ($filtre['compte'] ?? -1);
            }
        }

        return $comptes;
    }

    /** @param array<string, string> $parametres */
    private function requete(array $parametres): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/a-traiter')
            ->withQueryParams($parametres)
            ->withCookieParams(['gedv2_csrf' => 'jeton-test']);
    }
}
