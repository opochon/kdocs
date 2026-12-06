<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use Ged\Config;
use Ged\Instantanes\Executeur;
use Ged\Instantanes\ExecuteurSysteme;

/**
 * Localisation des binaires officiels de sauvegarde. L'ordre est : chemin explicitement configuré,
 * PATH du système, emplacements d'installation usuels des piles WAMP/XAMPP. `mariadb-dump` est
 * préféré à `mysqldump` (le dump MariaDB porte le mode bac à sable que le client MariaDB rejoue).
 */
final class Binaires
{
    private ?string $dump = null;
    private ?string $client = null;
    private bool $dumpCherche = false;
    private bool $clientCherche = false;

    public function __construct(
        private readonly Config $config,
        private readonly ?Executeur $executeur = null,
    ) {
    }

    public function mariadbDump(): ?string
    {
        if (!$this->dumpCherche) {
            $this->dumpCherche = true;
            $this->dump = $this->trouver(
                'SAUVEGARDE_MARIADB_DUMP',
                ['mariadb-dump', 'mysqldump'],
                ['mariadb-dump', 'mysqldump'],
            );
        }

        return $this->dump;
    }

    public function client(): ?string
    {
        if (!$this->clientCherche) {
            $this->clientCherche = true;
            $this->client = $this->trouver(
                'SAUVEGARDE_MARIADB_CLIENT',
                ['mariadb', 'mysql'],
                ['mariadb', 'mysql'],
            );
        }

        return $this->client;
    }

    /** @return array{dump:?string, client:?string} */
    public function diagnostic(): array
    {
        return ['dump' => $this->mariadbDump(), 'client' => $this->client()];
    }

    /**
     * @param list<string> $noms
     * @param list<string> $motifsSansExtension
     */
    private function trouver(string $cleConfig, array $noms, array $motifsSansExtension): ?string
    {
        $configure = trim($this->config->get($cleConfig));
        if ($configure !== '' && self::executable($configure)) {
            return $configure;
        }
        $executeur = $this->executeur ?? new ExecuteurSysteme();
        // `mariadb-dump` d'abord : PATH, puis installation usuelle ; `mysqldump` seulement ensuite.
        foreach ($noms as $rang => $nom) {
            if ($executeur->disponible($nom)) {
                return $nom;
            }
            foreach ($this->candidatsInstallation($motifsSansExtension[$rang] ?? $nom) as $candidat) {
                if (self::executable($candidat)) {
                    return $candidat;
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private function candidatsInstallation(string $nom): array
    {
        $candidats = [];
        if (PHP_OS_FAMILY === 'Windows') {
            foreach ([
                'C:/wamp64/bin/mariadb/*/bin/' . $nom . '.exe',
                'C:/wamp64/bin/mysql/*/bin/' . $nom . '.exe',
                'C:/xampp/mysql/bin/' . $nom . '.exe',
                'C:/Program Files/MariaDB*/bin/' . $nom . '.exe',
            ] as $motif) {
                foreach (glob($motif) ?: [] as $trouve) {
                    $candidats[] = str_replace('\\', '/', $trouve);
                }
            }
        } else {
            foreach (['/usr/bin/', '/usr/local/bin/', '/bin/', '/usr/local/mariadb/bin/'] as $dossier) {
                $candidats[] = $dossier . $nom;
            }
        }

        return $candidats;
    }

    private static function executable(string $chemin): bool
    {
        if (is_file($chemin)) {
            return true;
        }

        return false;
    }
}
