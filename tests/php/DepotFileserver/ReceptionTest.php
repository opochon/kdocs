<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\Reception;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;

/**
 * Oracle de la réception des fichiers de l'écran « Dépôt fichier » : le fichier arrive dans le
 * dossier surveillé, un nom déjà présent n'est JAMAIS écrasé, et chaque refus est nommé.
 */
final class ReceptionTest extends TestCase
{
    private string $fonds;
    private string $depot;
    private string $sources;

    protected function setUp(): void
    {
        $this->fonds = SupportDepot::dossier('reception');
        $this->depot = $this->fonds . '/depot';
        $this->sources = $this->fonds . '/sources';
        SupportDepot::ecrire($this->depot . '/.gardien', '');
        SupportDepot::ecrire($this->sources . '/.gardien', '');
    }

    protected function tearDown(): void
    {
        SupportDepot::supprimer($this->fonds);
    }

    public function testUnFichierEntreDansLeDepotSurveilleSansEcraserLExistant(): void
    {
        $premier = $this->envoi('facture.txt', 'première version');
        $resultat = (new Reception())->deposer([$premier], $this->depot);

        self::assertTrue($resultat[0]['ok']);
        self::assertSame('facture.txt', $resultat[0]['nom']);
        self::assertSame('première version', file_get_contents($this->depot . '/facture.txt'));

        $second = $this->envoi('facture.txt', 'seconde version');
        $resultat = (new Reception())->deposer([$second], $this->depot);

        self::assertTrue($resultat[0]['ok']);
        self::assertSame('facture (2).txt', $resultat[0]['nom'], 'aucun écrasement : le nom reçoit un suffixe');
        self::assertSame('première version', file_get_contents($this->depot . '/facture.txt'));
        self::assertSame('seconde version', file_get_contents($this->depot . '/facture (2).txt'));
    }

    public function testUnNomMasqueOuVideEstRefuseEtNomme(): void
    {
        $resultat = (new Reception())->deposer([$this->envoi('.secret', 'masqué')], $this->depot);

        self::assertFalse($resultat[0]['ok']);
        self::assertStringContainsString('nom de fichier', (string) $resultat[0]['cause']);
        self::assertFileDoesNotExist($this->depot . '/.secret');
    }

    public function testUnCheminRelatifEstReduitAuNomDeBase(): void
    {
        self::assertSame('evil.txt', Reception::nomSur('../../evil.txt'));
        self::assertSame('evil.txt', Reception::nomSur('C:\\temp\\evil.txt'));

        $resultat = (new Reception())->deposer([$this->envoi('../../evil.txt', 'piège')], $this->depot);

        self::assertTrue($resultat[0]['ok']);
        self::assertSame('evil.txt', $resultat[0]['nom']);
        self::assertFileExists($this->depot . '/evil.txt');
        self::assertFileDoesNotExist(dirname($this->depot) . '/evil.txt');
    }

    public function testUnEnvoiInterrompuEstRefuseSansEcriture(): void
    {
        $fichier = new UploadedFile($this->sources . '/interrompu.txt', 'interrompu.txt', 'text/plain', 3, UPLOAD_ERR_PARTIAL);
        $resultat = (new Reception())->deposer([$fichier], $this->depot);

        self::assertFalse($resultat[0]['ok']);
        self::assertStringContainsString('envoi interrompu', (string) $resultat[0]['cause']);
        self::assertFileDoesNotExist($this->depot . '/interrompu.txt');
    }

    public function testUnFichierTropVolumineuxEstRefuseEtNomme(): void
    {
        $fichier = new UploadedFile($this->sources . '/gros.txt', 'gros.txt', 'text/plain', Reception::TAILLE_MAX + 1);
        $resultat = (new Reception())->deposer([$fichier], $this->depot);

        self::assertFalse($resultat[0]['ok']);
        self::assertStringContainsString('taille supérieure', (string) $resultat[0]['cause']);
        self::assertFileDoesNotExist($this->depot . '/gros.txt');
    }

    public function testUnDepotAbsentEstRefuseAvecLaCause(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dépôt surveillé introuvable');
        (new Reception())->deposer([$this->envoi('facture.txt', 'x')], $this->fonds . '/nulle-part');
    }

    private function envoi(string $nom, string $contenu): UploadedFile
    {
        $source = $this->sources . '/' . bin2hex(random_bytes(6)) . '-' . basename(str_replace('\\', '/', $nom));
        SupportDepot::ecrire($source, $contenu);

        return new UploadedFile($source, $nom, 'application/octet-stream', strlen($contenu), UPLOAD_ERR_OK, false);
    }
}
