<?php

declare(strict_types=1);

namespace Ged\Tests\Casse;

use Ged\Socle\DepotFichiers;
use Ged\Tests\Socle\SupportCorpus;

/**
 * Socle de la suite « Casse » (atelier de casse RC1) : « aucun fichier ne doit jamais être perdu,
 * détérioré ou écrasé à cause de la GED ». Base gedv2_test, racine éphémère, aucune donnée réelle.
 */
trait SupportCasse
{
    use SupportCorpus;

    private DepotFichiers $depot;

    protected function setUpCasse(): void
    {
        $this->setUpCorpus();
        $this->depot = new DepotFichiers($this->config);
    }

    protected function tearDownCasse(): void
    {
        $this->tearDownCorpus();
    }

    /** Chemin absolu d'un document du fonds. */
    private function absolu(string $rel): string
    {
        return $this->racine . '/fonds/' . $rel;
    }

    /** @return array<string, mixed> */
    private function ligne(int $id): array
    {
        $ligne = $this->pdo->query('SELECT * FROM documents WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($ligne, "document $id absent de l'index");

        return $ligne;
    }

    /**
     * Tous les fichiers sous un dossier, relatif => sha256 (archives et fichiers techniques compris :
     * « rien n'a disparu » se prouve sur l'ensemble, pas seulement sur ce qui est visible).
     *
     * @return array<string, string>
     */
    private function empreintes(string $dossier): array
    {
        $resultat = [];
        if (!is_dir($dossier)) {
            return $resultat;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $resultat[substr($f->getPathname(), strlen($dossier) + 1)] = hash_file('sha256', $f->getPathname());
            }
        }
        ksort($resultat);

        return $resultat;
    }

    /** Lance un processus `agir.php` ; rend [processus, tubes]. @return array{0:resource, 1:array<int, resource>} */
    private function lancer(string $barriere, string ...$args): array
    {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/Support/agir.php', $barriere, ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes);
        self::assertIsResource($proc);

        return [$proc, $tubes];
    }

    /** @return array<string, mixed> */
    private function resultat(array $lance): array
    {
        [$proc, $tubes] = $lance;
        $sortie = stream_get_contents($tubes[1]);
        $erreur = stream_get_contents($tubes[2]);
        proc_close($proc);
        $ligne = trim((string) $sortie);
        $json = json_decode(substr($ligne, (int) strrpos($ligne, "\n")), true);
        self::assertIsArray($json, "sortie inexploitable : « $sortie » / $erreur");

        return $json;
    }

    /** Un déclencheur de TEST qui ralentit toute mise à jour de l'index : fenêtre de course (ou de coupure). */
    private function ralentirIndex(int $secondes): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS casse_ralentir');
        $this->pdo->exec("CREATE TRIGGER casse_ralentir BEFORE UPDATE ON documents FOR EACH ROW DO SLEEP($secondes)");
    }

    private function rendreIndexRapide(): void
    {
        $this->pdo->exec('DROP TRIGGER IF EXISTS casse_ralentir');
    }
}
