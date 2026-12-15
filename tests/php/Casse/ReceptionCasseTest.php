<?php

declare(strict_types=1);

namespace Ged\Tests\Casse;

use Ged\Ingestion\Decoupeur;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema as SchemaIngestion;
use Ged\Ingestion\SourceReception;
use Ged\Ingestion\Travaux;
use Ged\DepotFileserver\Reception;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;

/**
 * Atelier de casse, cas 6 : le même PDF déposé deux fois dans le dossier de réception (le partage du copieur,
 * puis l'écran « Dépôt fichier »). Détecté comme doublon, aucun original touché, rien d'effacé.
 */
#[Group('casse')]
final class ReceptionCasseTest extends TestCase
{
    use SupportCasse;

    protected function setUp(): void
    {
        $this->setUpCasse();
        $this->pdo->exec('DROP TABLE IF EXISTS ingestion_travaux, ingestion_messages');   // base de TEST uniquement
        SchemaIngestion::installer($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->tearDownCasse();
    }

    /** Écran « Dépôt fichier » : un second envoi du même contenu est refusé comme doublon, le premier reste intact. */
    public function testLEcranRefuseLeMemeContenuDeuxFoisSansRienEffacer(): void
    {
        $depot = $this->racine . '/surveille';
        mkdir($depot, 0775, true);
        $contenu = '%PDF-1.4 facture ' . str_repeat('z', 3000);

        $premier = (new Reception())->deposer([$this->envoi('facture.pdf', $contenu)], $depot);
        self::assertTrue($premier[0]['ok']);
        $second = (new Reception())->deposer([$this->envoi('facture.pdf', $contenu)], $depot);
        $troisieme = (new Reception())->deposer([$this->envoi('copie-de-facture.pdf', $contenu)], $depot);

        foreach ([$second[0], $troisieme[0]] as $refus) {
            self::assertFalse($refus['ok'], 'le même contenu n\'entre pas deux fois');
            self::assertStringContainsString('doublon', (string) $refus['cause'], 'le refus est NOMMÉ');
        }
        self::assertSame(['facture.pdf'], array_values(array_diff(scandir($depot) ?: [], ['.', '..', '.reception.lock'])), 'un seul fichier, aucun écrasé ni supprimé');
        self::assertSame($contenu, file_get_contents($depot . '/facture.pdf'));

        // Même nom mais contenu DIFFÉRENT : ce n'est pas un doublon, rien n'est écrasé non plus.
        $autre = (new Reception())->deposer([$this->envoi('facture.pdf', $contenu . ' révisée')], $depot);
        self::assertTrue($autre[0]['ok']);
        self::assertSame('facture (2).pdf', $autre[0]['nom']);
        self::assertSame($contenu, file_get_contents($depot . '/facture.pdf'), 'l\'original reste intact');
    }

    /** Dossier de réception du copieur : deux scans identiques → un document, un doublon mis de côté, les deux originaux intacts. */
    public function testDeuxScansIdentiquesDuCopieurDonnentUnDocumentEtUnDoublonSansToucherAuxOriginaux(): void
    {
        $reception = $this->racine . '/reception';
        mkdir($reception, 0775, true);
        $contenu = '%PDF-1.4 scan identique ' . str_repeat('s', 2000);
        file_put_contents($reception . '/scan-001.pdf', $contenu);
        file_put_contents($reception . '/scan-001-recopie.pdf', $contenu);
        $avant = $this->empreintes($reception);

        $source = new SourceReception($reception, $this->racine . '/travail/recus', $this->racine . '/travail/etat.json');
        $pilote = new Pilote(new Travaux($this->pdo), [$source], $this->decoupeurUnePiece(), $this->depot, null, $this->racine . '/travail');
        $pilote->tic(5);                    // premier relevé : signatures vues
        $bilan = $pilote->tic(5);           // stables : copiées, dédoublonnées
        $pilote->tic(5);
        $pilote->tic(5);

        self::assertSame(1, $bilan['recus'], 'un seul scan est reçu');
        self::assertSame(1, $bilan['doublons'], 'l\'autre est détecté comme doublon');
        self::assertSame($avant, $this->empreintes($reception), 'les DEUX originaux du copieur sont intacts, aucun déplacé ni supprimé');
        self::assertCount(1, glob($this->racine . '/travail/doublons/*') ?: [], 'le doublon est mis de côté, jamais supprimé');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(), 'un seul document à l\'index');

        // Le copieur redépose le MÊME contenu plus tard, sous un troisième nom : toujours un doublon, toujours rien d'effacé.
        file_put_contents($reception . '/scan-001-plus-tard.pdf', $contenu);
        $avant = $this->empreintes($reception);
        $pilote->tic(5);
        $plusTard = $pilote->tic(5);
        $pilote->tic(5);

        self::assertSame(1, $plusTard['doublons'], 'le redépôt tardif est lui aussi un doublon');
        self::assertSame($avant, $this->empreintes($reception), 'les originaux restent intacts');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(), 'toujours un seul document');
        self::assertCount(2, glob($this->racine . '/travail/doublons/*') ?: [], 'les deux doublons sont conservés');
    }

    private function envoi(string $nom, string $contenu): UploadedFile
    {
        $f = $this->racine . '/depots/envoi-' . bin2hex(random_bytes(3)) . '.bin';
        file_put_contents($f, $contenu);

        return new UploadedFile($f, $nom, 'application/pdf', strlen($contenu), UPLOAD_ERR_OK);
    }

    private function decoupeurUnePiece(): Decoupeur
    {
        return new class implements Decoupeur {
            public function decouper(string $fichier, string $dossierSortie): array
            {
                @mkdir($dossierSortie, 0775, true);
                $piece = $dossierSortie . '/piece1.pdf';
                copy($fichier, $piece);

                return [['fichier' => $piece, 'pages' => [1], 'texte' => 'texte', 'analyse' => ['origine' => null]]];
            }
        };
    }
}
