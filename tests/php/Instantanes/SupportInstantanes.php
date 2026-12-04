<?php

declare(strict_types=1);

namespace Ged\Tests\Instantanes;

use Ged\Config;
use Ged\Instantanes\Executeur;
use Ged\Instantanes\Horloge;
use Ged\Instantanes\Resultat;
use PHPUnit\Framework\Assert;

/**
 * Doubles et bac à sable du secteur Instantanes : aucun accès réel au système dans les oracles
 * d'adaptateur (sauf le test d'intégration Linux dédié), aucune écriture dans le corpus de tests.
 */
trait SupportInstantanes
{
    private string $bac;
    private Config $config;
    private string|false $storageRootAvant;
    private string|false $instantanesRootAvant;

    protected function setUpInstantanes(): void
    {
        $this->storageRootAvant = getenv('STORAGE_ROOT');
        $this->instantanesRootAvant = getenv('INSTANTANES_ROOT');
        $this->bac = sys_get_temp_dir() . '/gedv2-instantanes-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/fonds', 0775, true);
        mkdir($this->bac . '/instantanes', 0775, true);
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');
        putenv('INSTANTANES_ROOT=' . $this->bac . '/instantanes');
        $this->config = new Config(dirname(__DIR__, 3));
    }

    protected function tearDownInstantanes(): void
    {
        $this->storageRootAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageRootAvant);
        $this->instantanesRootAvant === false ? putenv('INSTANTANES_ROOT') : putenv('INSTANTANES_ROOT=' . $this->instantanesRootAvant);
        $this->supprimer($this->bac);
    }

    protected function config(): Config
    {
        return $this->config;
    }

    protected function racine(): string
    {
        return $this->bac . '/fonds';
    }

    protected function depotRoot(): string
    {
        return $this->bac . '/instantanes';
    }

    protected function ecrire(string $relatif, string $contenu): string
    {
        $absolu = $this->racine() . '/' . ltrim($relatif, '/');
        if (!is_dir(dirname($absolu)) && !mkdir(dirname($absolu), 0775, true) && !is_dir(dirname($absolu))) {
            throw new \RuntimeException('dossier de test impossible : ' . dirname($absolu));
        }
        file_put_contents($absolu, $contenu);
        touch($absolu, 1_700_000_000 + (int) (microtime(true) * 1000) % 100000);

        return $absolu;
    }

    protected function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($chemin);
    }

    protected function assertTableauContientMotif(array $tableau, string $motif): void
    {
        foreach ($tableau as $valeur) {
            if (is_string($valeur) && str_contains($valeur, $motif)) {
                Assert::assertTrue(true);

                return;
            }
        }
        Assert::fail("motif « $motif » absent de " . json_encode($tableau, JSON_UNESCAPED_UNICODE));
    }
}

/** Exécuteur factice : répond selon le début de la commande, journalise toutes les commandes. */
final class ExecuteurFactice implements Executeur
{
    /** @var list<array{commande:list<string>,entree:?string}> */
    public array $journal = [];
    /** @var array<string, Resultat> */
    private array $reponses = [];
    /** @var array<string, bool> */
    private array $disponibles = [];
    /** @var array<string, callable(list<string>, ?string): Resultat> */
    private array $callbacks = [];

    public function __construct(private readonly string $os = 'Linux')
    {
    }

    public function os(): string
    {
        return $this->os;
    }

    public function disponible(string $outil): bool
    {
        return $this->disponibles[$outil] ?? true;
    }

    public function surDisponible(string $outil, bool $disponible): self
    {
        $this->disponibles[$outil] = $disponible;

        return $this;
    }

    /** @param list<string> $commande */
    public function repondre(array $commande, Resultat|callable $reponse): self
    {
        $cle = implode("\x1f", $commande);
        if ($reponse instanceof Resultat) {
            $this->reponses[$cle] = $reponse;
        } else {
            $this->callbacks[$cle] = $reponse;
        }

        return $this;
    }

    public function repondreMotif(string $motif, Resultat|callable $reponse): self
    {
        if ($reponse instanceof Resultat) {
            $this->reponses['motif:' . $motif] = $reponse;
        } else {
            $this->callbacks['motif:' . $motif] = $reponse;
        }

        return $this;
    }

    public function executer(array $commande, ?string $entree = null, int $timeoutS = 30): Resultat
    {
        unset($timeoutS);
        $this->journal[] = ['commande' => $commande, 'entree' => $entree];
        $cle = implode("\x1f", $commande);
        if (isset($this->callbacks[$cle])) {
            return ($this->callbacks[$cle])($commande, $entree);
        }
        if (isset($this->reponses[$cle])) {
            return $this->reponses[$cle];
        }
        $espace = implode(' ', $commande);
        foreach ($this->callbacks as $motif => $callback) {
            if (str_starts_with($motif, 'motif:') && str_contains($espace, substr($motif, 6))) {
                return $callback($commande, $entree);
            }
        }
        foreach ($this->reponses as $motif => $reponse) {
            if (str_starts_with($motif, 'motif:') && str_contains($espace, substr($motif, 6))) {
                return $reponse;
            }
        }

        return new Resultat(0, '');
    }

    /** @return list<list<string>> */
    public function commandes(): array
    {
        return array_map(static fn (array $l): array => $l['commande'], $this->journal);
    }
}

final class HorlogeFigee implements Horloge
{
    public function __construct(private int $maintenant = 1_765_000_000)
    {
    }

    public function maintenant(): int
    {
        return $this->maintenant;
    }

    public function regler(int $maintenant): void
    {
        $this->maintenant = $maintenant;
    }

    public function avancer(int $secondes): void
    {
        $this->maintenant += $secondes;
    }
}
