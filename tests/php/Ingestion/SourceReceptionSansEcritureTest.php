<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\DepotFileserver\Sources as SourcesDepot;
use Ged\Ingestion\Decoupeur;
use Ged\Ingestion\Pilote;
use Ged\Ingestion\Schema as SchemaIngestion;
use Ged\Ingestion\SourceReception;
use Ged\Ingestion\Travaux;
use Ged\Socle\DepotFichiers;
use Ged\Sources\Montages;
use Ged\Tests\Explorateur\SupportExplorateur;
use PHPUnit\Framework\TestCase;

/**
 * INGESTION D'UN PARTAGE DE RÉCEPTION MONTÉ EN LECTURE SEULE : la source de réception ne doit
 * jamais déplacer, renommer ni écrire dans les originaux — elle en copie une pièce stable dans la
 * zone de travail locale. Preuve : l'arborescence complète du dossier de réception (chemins,
 * tailles, SHA-256, fichiers cachés compris) est identique avant et après ingestion, et la garde de
 * montage (table synthétique ro) laisse le pilote tourner.
 */
final class SourceReceptionSansEcritureTest extends TestCase
{
    use SupportExplorateur;

    private string $zone;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
        $this->zone = sys_get_temp_dir() . '/gedv2-reception-ro-' . bin2hex(random_bytes(5));
        mkdir($this->zone . '/travail/recus', 0775, true);
        SchemaIngestion::installer($this->pdo());
    }

    protected function tearDown(): void
    {
        try {
            $ids = $this->pdo()->prepare('SELECT id FROM documents WHERE titre LIKE ?');
            $ids->execute(['Scan RO ' . $this->prefixe() . '%']);
            foreach ($ids->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                foreach (['recherche_textes', 'document_versions', 'document_deplacements'] as $table) {
                    $this->pdo()->prepare('DELETE FROM ' . $table . ' WHERE document_id = ?')->execute([(int) $id]);
                }
                $this->pdo()->prepare('DELETE FROM documents WHERE id = ?')->execute([(int) $id]);
            }
            $this->pdo()->exec("DELETE FROM ingestion_travaux WHERE nom_origine LIKE 'scan-ro-%'");
        } catch (\Throwable) {
            // Nettoyage best-effort.
        }
        self::supprimer($this->zone);
        $this->tearDownExplorateur();
    }

    public function testLIngestionLIeEtCopieLesScansSansJamaisEcrireDansLePartage(): void
    {
        $p = $this->prefixe();
        $scanDossier = $this->fonds() . '/' . $p . '/Scans';
        mkdir($scanDossier . '/sous-dossier', 0775, true);
        $scan1 = $scanDossier . '/scan-ro-001.txt';
        $scan2 = $scanDossier . '/sous-dossier/scan-ro-002.txt';
        $cache = $scanDossier . '/.cache-scanner';
        file_put_contents($scan1, 'contenu brut du scanner un');
        file_put_contents($scan2, 'contenu brut du scanner deux');
        file_put_contents($cache, 'mémoire cachée du scanner');
        (new SourcesDepot($this->config()))->enregistrer([
            'id' => 'scans-ro',
            'nom' => 'Scans lecture seule',
            'chemin' => $scanDossier,
            'reception' => true,
            'lecture_seule' => true,
            'actif' => true,
        ]);
        $avant = $this->releveComplet($scanDossier);

        $mounts = $this->zone . '/mounts-ro';
        file_put_contents($mounts, implode("\n", [
            '/dev/sda2 / ext4 rw,relatime 0 0',
            '//samba/scans ' . $scanDossier . ' cifs ro,relatime,vers=3.0 0 0',
            '',
        ]));

        $source = new SourceReception($scanDossier, $this->zone . '/travail/recus', $this->zone . '/etat-reception.json');
        $decoupeur = new class implements Decoupeur {
            public function decouper(string $fichier, string $sortie): array
            {
                if (!is_dir($sortie)) {
                    mkdir($sortie, 0775, true);
                }
                $piece = $sortie . '/' . basename($fichier);
                copy($fichier, $piece);

                return [['fichier' => $piece, 'pages' => [1], 'texte' => 'contenu brut', 'analyse' => []]];
            }
        };
        $classeur = new class($p) implements \Ged\Contrats\Classeur {
            public function __construct(private readonly string $prefixe)
            {
            }

            public function proposer(string $texte, array $analyse, string $nomFichier): array
            {
                return [
                    'titre' => 'Scan RO ' . $this->prefixe, 'type' => 'Divers', 'emetteur' => 'Fournisseur Fictif',
                    'date' => '2026-03-01', 'montant' => null, 'etiquettes' => [], 'dossier' => $this->prefixe . '/Classe',
                    'suggestions' => [], 'confiance' => 0.4, 'source' => 'regles', 'preuve' => 'test',
                    'justifications' => [], 'valide' => false, 'raison' => 'à contrôler',
                ];
            }
        };
        $pilote = new Pilote(
            new Travaux($this->pdo()), [$source], $decoupeur,
            new DepotFichiers($this->config()), $classeur, $this->zone . '/travail',
            $this->config(), null, null, null, new Montages($mounts),
        );

        $pilote->tic(5);                 // premier relevé : stabilité
        $recu = $pilote->tic(5);         // reçu, découpé
        self::assertSame(2, $recu['recus'], 'les deux scans sont relevés');
        $pilote->tic(5);                 // rangé dans le fonds

        self::assertSame($avant, $this->releveComplet($scanDossier),
            'aucune écriture, aucun déplacement, aucun fichier caché dans le partage de réception');
        self::assertSame('contenu brut du scanner un', (string) file_get_contents($scan1));
        self::assertSame('contenu brut du scanner deux', (string) file_get_contents($scan2));
        self::assertSame('mémoire cachée du scanner', (string) file_get_contents($cache));
        self::assertNotFalse(strpos((string) json_encode($this->releveComplet($this->zone . '/travail/recus')),
            'scan-ro-001'), 'la copie stable vit dans la zone de travail locale');
    }

    /** @return array<string, string> chemin relatif => type et empreinte SHA-256 */
    private function releveComplet(string $racine): array
    {
        $releve = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            $relatif = str_replace('\\', '/', substr($element->getPathname(), strlen($racine) + 1));
            if ($element->isDir()) {
                $releve[$relatif] = 'dossier';
            } elseif ($element->isFile()) {
                $releve[$relatif] = 'fichier:' . $element->getSize() . ':' . (string) hash_file('sha256', $element->getPathname());
            } else {
                $releve[$relatif] = 'autre';
            }
        }
        ksort($releve);

        return $releve;
    }

    private static function supprimer(string $dossier): void
    {
        if (!is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            $element->isDir() ? @rmdir($element->getPathname()) : @unlink($element->getPathname());
        }
        @rmdir($dossier);
    }
}
