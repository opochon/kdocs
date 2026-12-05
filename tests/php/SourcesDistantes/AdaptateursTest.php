<?php

declare(strict_types=1);

namespace Ged\Tests\SourcesDistantes;

use Ged\SourcesDistantes\Adaptateurs\AdaptateurGoogle;
use Ged\SourcesDistantes\Adaptateurs\AdaptateurGraph;
use Ged\SourcesDistantes\Adaptateurs\AdaptateurKDrive;
use Ged\SourcesDistantes\ErreurSource;
use Ged\SourcesDistantes\Http\ClientApi;
use Ged\SourcesDistantes\Http\ReponseHttp;
use Ged\SourcesDistantes\Http\TransportFactice;
use Ged\SourcesDistantes\JetonOAuth;
use Ged\SourcesDistantes\LimiteurDebit;
use PHPUnit\Framework\TestCase;

/**
 * Les trois adaptateurs sont exercés sur un double HTTP : pagination opaque, delta/curseur,
 * suppression, droits, flux et refus d'écrasement. Aucun appel réseau.
 */
final class AdaptateursTest extends TestCase
{
    private function client(TransportFactice $transport, string $base, string $fournisseur): ClientApi
    {
        return new ClientApi($fournisseur, $base, $transport,
            new LimiteurDebit(3, static fn (float $s): null => null, static fn (): float => 0.0),
            static fn (): JetonOAuth => new JetonOAuth('jeton-test'));
    }

    public function testGraphListeEtSuitLeLienOpaqueSuivant(): void
    {
        $transport = (new TransportFactice())
            ->programmerJson('/children', [
                'value' => [[
                    'id' => 'f1', 'name' => 'Facture.pdf', 'size' => 1200,
                    'file' => ['mimeType' => 'application/pdf', 'hashes' => ['sha256' => str_repeat('a', 64)]],
                    'parentReference' => ['id' => 'p1', 'path' => '/drive/root:/Comptabilité'],
                    'webUrl' => 'https://exemple.sharepoint.com/f1',
                    'lastModifiedDateTime' => '2026-11-30T10:00:00Z',
                ]],
                '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/drives/d/items/p1/children?$skiptoken=opaque',
            ]);
        $graph = new AdaptateurGraph($this->client($transport, 'https://graph.microsoft.com/v1.0', 'OneDrive'), 'd');
        $page = $graph->lister('p1');

        self::assertCount(1, $page->elements);
        self::assertSame('Comptabilité/Facture.pdf', $page->elements[0]->chemin);
        self::assertSame('application/pdf', $page->elements[0]->mime);
        self::assertTrue($page->aSuivante());
        self::assertStringContainsString('$skiptoken=opaque', (string) $page->jetonSuivant);
        self::assertStringContainsString('$select=', urldecode($transport->requetes[0]['url']));
    }

    public function testGraphDeltaNePersisteQueLeDeltaLinkEtMarqueLesSupprimes(): void
    {
        $transport = (new TransportFactice())->programmerJson('/delta', [
            'value' => [
                ['id' => 'f1', 'name' => 'a.txt', 'file' => ['mimeType' => 'text/plain'], 'webUrl' => 'https://x/f1'],
                ['id' => 'f2', 'deleted' => ['state' => 'deleted']],
            ],
            '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/drives/d/root/delta?$deltatoken=final',
        ]);
        $page = (new AdaptateurGraph($this->client($transport, 'https://graph.microsoft.com/v1.0', 'OneDrive'), 'd'))->delta();

        self::assertTrue($page->complet);
        self::assertSame(['f2'], $page->supprimes);
        self::assertSame('https://graph.microsoft.com/v1.0/drives/d/root/delta?$deltatoken=final', $page->jeton);
    }

    public function testGraph410DemandeUneRepriseComplete(): void
    {
        $transport = (new TransportFactice())->programmer('/delta',
            new ReponseHttp(410, ['content-type' => 'application/json'], '{"error":{"message":"expired"}}'));
        $page = (new AdaptateurGraph($this->client($transport, 'https://graph.microsoft.com/v1.0', 'OneDrive'), 'd'))
            ->delta('https://graph.microsoft.com/v1.0/drives/d/root/delta?$deltatoken=expire');

        self::assertTrue($page->repriseComplete);
        self::assertFalse($page->complet);
    }

    public function testGraphRefuseUnElementSansDroitSansExceptionNonNommee(): void
    {
        $transport = (new TransportFactice())->programmer('/items/refuse',
            new ReponseHttp(403, ['content-type' => 'application/json'], '{"error":{"message":"accessDenied token=secret"}}'));
        $droits = (new AdaptateurGraph($this->client($transport, 'https://graph.microsoft.com/v1.0', 'OneDrive'), 'd'))
            ->droits('refuse');

        self::assertFalse($droits->lisible);
        self::assertStringContainsString('403', (string) $droits->raison);
    }

    public function testGraphLitLeContenuEnFlux(): void
    {
        $transport = (new TransportFactice())->programmerFlux('/content', 'contenu distant', 'text/plain');
        $flux = (new AdaptateurGraph($this->client($transport, 'https://graph.microsoft.com/v1.0', 'OneDrive'), 'd'))
            ->contenu('f1');
        $texte = stream_get_contents($flux->ressource());
        $flux->fermer();

        self::assertSame('contenu distant', $texte);
        self::assertSame('text/plain', $flux->mime);
    }

    public function testGoogleListeAvecChampsPartielsEtPageToken(): void
    {
        $transport = (new TransportFactice())->programmerJson('/files?', [
            'nextPageToken' => 'page-2',
            'files' => [['id' => 'g1', 'name' => 'Contrat', 'mimeType' => 'application/pdf', 'size' => '42',
                'webViewLink' => 'https://drive.google.com/g1', 'md5Checksum' => 'abc']],
        ]);
        $page = (new AdaptateurGoogle($this->client($transport, 'https://www.googleapis.com/drive/v3', 'Google Drive'), 'racine'))
            ->lister('racine');

        self::assertSame('page-2', $page->jetonSuivant);
        self::assertSame('g1', $page->elements[0]->id);
        self::assertStringContainsString('fields=', $transport->requetes[0]['url']);
    }

    public function testGooglePremiereSynchronisationPoseLeStartPageToken(): void
    {
        $transport = (new TransportFactice())
            ->programmerJson('/files?', ['files' => [['id' => 'g1', 'name' => 'A', 'mimeType' => 'text/plain']]])
            ->programmerJson('/changes/getStartPageToken', ['startPageToken' => 'start-1']);
        $page = (new AdaptateurGoogle($this->client($transport, 'https://www.googleapis.com/drive/v3', 'Google Drive'), 'racine'))
            ->delta();

        self::assertTrue($page->complet);
        self::assertSame('start-1', $page->jeton);
        self::assertSame('g1', $page->elements[0]->id);
    }

    public function testGoogleDeltaListeLesSuppressionsEtNewStartPageToken(): void
    {
        $transport = (new TransportFactice())->programmerJson('/changes?', [
            'changes' => [
                ['removed' => true, 'fileId' => 'g2'],
                ['removed' => false, 'file' => ['id' => 'g3', 'name' => 'B', 'mimeType' => 'text/plain']],
            ],
            'newStartPageToken' => 'start-2',
        ]);
        $page = (new AdaptateurGoogle($this->client($transport, 'https://www.googleapis.com/drive/v3', 'Google Drive')))
            ->delta('start-1');

        self::assertSame(['g2'], $page->supprimes);
        self::assertSame('start-2', $page->jeton);
        self::assertTrue($page->complet);
    }

    public function testGoogleExporteUnGoogleDocsEnPdf(): void
    {
        $transport = (new TransportFactice())
            ->programmerJson('/files/doc-1', ['id' => 'doc-1', 'mimeType' => 'application/vnd.google-apps.document', 'name' => 'Doc'])
            ->programmerFlux('/export', '%PDF-1.4 export', 'application/pdf');
        $flux = (new AdaptateurGoogle($this->client($transport, 'https://www.googleapis.com/drive/v3', 'Google Drive')))
            ->contenu('doc-1');
        $contenu = stream_get_contents($flux->ressource());
        $flux->fermer();

        self::assertStringContainsString('export', $contenu);
        self::assertStringContainsString('mimeType=application%2Fpdf', $transport->requetes[1]['url']);
    }

    public function testKDriveListeAvecCurseurEtDeltaSupprime(): void
    {
        $transport = (new TransportFactice())
            ->programmerJson('/files?', [
                'data' => [['id' => 1, 'name' => 'Rapport.pdf', 'type' => 'file', 'size' => 10,
                    'mime_type' => 'application/pdf', 'parent_id' => 5, 'path' => '/Rapport.pdf',
                    'updated_at' => 1760000000, 'capabilities' => ['can_download' => true]]],
                'pagination' => ['cursor' => 'c2', 'has_more' => true],
            ])
            ->programmerJson('/files/delta', [
                'data' => [['id' => 2, 'name' => 'Vieux', 'type' => 'file', 'deleted_at' => 1760000000]],
                'cursor' => 'c3',
                'pagination' => ['has_more' => false],
            ]);
        $adapter = new AdaptateurKDrive($this->client($transport, 'https://api.infomaniak.com/2', 'kDrive'), '42');
        $page = $adapter->lister('5');
        $delta = $adapter->delta('c2');

        self::assertSame('c2', $page->jetonSuivant);
        self::assertSame('Rapport.pdf', $page->elements[0]->nom);
        self::assertSame(['2'], $delta->supprimes);
        self::assertSame('c3', $delta->jeton);
        self::assertTrue($delta->complet);
    }

    public function testKDriveRefuseLecrasementSilencieuxEtPublieUneNouvelleVersion(): void
    {
        $transport = (new TransportFactice())
            // trouvert() liste le dossier : le nom existe déjà.
            ->programmerJson('/files?', ['data' => [['id' => 7, 'name' => 'Rapport.pdf', 'type' => 'file',
                'mime_type' => 'application/pdf']], 'pagination' => ['has_more' => false]])
            // lien() après publication.
            ->programmerJson('/files/7', ['data' => ['id' => 7, 'share_link' => 'https://kdrive/7']])
            ->programmerJson('/upload', ['data' => ['id' => 7, 'name' => 'Rapport.pdf']]);
        $adapter = new AdaptateurKDrive($this->client($transport, 'https://api.infomaniak.com/2', 'kDrive'), '42');
        $fichier = tempnam(sys_get_temp_dir(), 'gedv2-source-test-');
        file_put_contents($fichier, 'contenu');

        try {
            try {
                $adapter->publier('5', 'Rapport.pdf', $fichier, false);
                self::fail('un écrasement silencieux devait être refusé');
            } catch (ErreurSource $erreur) {
                self::assertSame(409, $erreur->statut);
            }
            $resultat = $adapter->publier('5', 'Rapport.pdf', $fichier, true);
            self::assertTrue($resultat['nouvelle_version']);
            self::assertStringContainsString('conflict=new_version', $transport->televersements[0]['url']);
            self::assertStringContainsString('multipart/form-data; boundary=',
                $transport->televersements[0]['entetes']['Content-Type']);
        } finally {
            @unlink($fichier);
        }
    }
}
