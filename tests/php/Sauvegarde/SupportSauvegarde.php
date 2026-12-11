<?php

declare(strict_types=1);

namespace Ged\Tests\Sauvegarde;

use Ged\Config;
use Ged\Sauvegarde\Dumper;
use Ged\Sauvegarde\RestaurateurBase;
use PHPUnit\Framework\Assert;

/**
 * Bac à sable du secteur Sauvegarde : racine documentaire, destination et fichiers de configuration
 * éphémères. Aucun accès réel au planificateur ni à la base dans les oracles unitaires.
 */
trait SupportSauvegarde
{
    private string $bac;
    private Config $config;
    private string|false $storageRootAvant;
    private string|false $destinationAvant;
    private string|false $cleAvant;
    private string|false $seuilAvant;
    /** @var array<string, string|false> réglages de base avant le bac à sable (restaurés au tearDown) */
    private array $baseAvant = [];

    protected function setUpSauvegarde(): void
    {
        // Le bac à sable n'a pas de `.env` : sans ces réglages, `new Config($bac)` retombait sur le port
        // par défaut 3307, absent sur certaines machines (constat M4 : 3306). La base de test est celle
        // que le PROJET déclare ; une variable déjà posée (phpunit.xml, harness) reste maîtresse.
        $projet = new Config(dirname(__DIR__, 3));
        $this->baseAvant = [];
        foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS'] as $cle) {
            $avant = getenv($cle);
            $this->baseAvant[$cle] = $avant;
            if ($avant === false || $avant === '') {
                $valeur = $projet->get($cle);
                if ($valeur !== '') {
                    putenv($cle . '=' . $valeur);
                }
            }
        }

        $this->storageRootAvant = getenv('STORAGE_ROOT');
        $this->destinationAvant = getenv('SAUVEGARDE_DESTINATION');
        $this->cleAvant = getenv('SAUVEGARDE_CLE');
        $this->seuilAvant = getenv('SAUVEGARDE_DISQUE_MIN_POURCENT');

        $this->bac = sys_get_temp_dir() . '/gedv2-sauvegarde-' . bin2hex(random_bytes(5));
        mkdir($this->bac . '/fonds', 0775, true);
        mkdir($this->bac . '/destination', 0775, true);
        mkdir($this->bac . '/securite', 0775, true);
        putenv('STORAGE_ROOT=' . $this->bac . '/fonds');
        putenv('SAUVEGARDE_DESTINATION=' . $this->bac . '/destination');
        putenv('SAUVEGARDE_CLE');
        putenv('SAUVEGARDE_DISQUE_MIN_POURCENT=1');
        $this->config = new Config($this->bac);
    }

    protected function tearDownSauvegarde(): void
    {
        $this->storageRootAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageRootAvant);
        $this->destinationAvant === false ? putenv('SAUVEGARDE_DESTINATION') : putenv('SAUVEGARDE_DESTINATION=' . $this->destinationAvant);
        $this->cleAvant === false ? putenv('SAUVEGARDE_CLE') : putenv('SAUVEGARDE_CLE=' . $this->cleAvant);
        $this->seuilAvant === false ? putenv('SAUVEGARDE_DISQUE_MIN_POURCENT') : putenv('SAUVEGARDE_DISQUE_MIN_POURCENT=' . $this->seuilAvant);
        foreach ($this->baseAvant as $cle => $avant) {
            $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
        }
        $this->supprimer($this->bac);
    }

    protected function config(): Config
    {
        return $this->config;
    }

    protected function fonds(): string
    {
        return $this->bac . '/fonds';
    }

    protected function destination(): string
    {
        return $this->bac . '/destination';
    }

    protected function bac(): string
    {
        return $this->bac;
    }

    protected function ecrireFonds(string $relatif, string $contenu): string
    {
        $absolu = $this->fonds() . '/' . ltrim($relatif, '/');
        $this->assurerDossier(dirname($absolu));
        file_put_contents($absolu, $contenu);

        return $absolu;
    }

    /** Un document factice complet : fichier + métadonnées + une version archivée. */
    protected function documentFactice(string $relatif, string $contenu = 'contenu du document'): string
    {
        $this->ecrireFonds($relatif, $contenu);
        $this->ecrireFonds($relatif . '.meta.json', (string) json_encode([
            'titre' => basename($relatif),
            'empreinte' => hash('sha256', $contenu),
            'type' => 'Facture',
        ], JSON_UNESCAPED_UNICODE));
        $this->ecrireFonds(dirname($relatif) . '/.versions/' . basename($relatif) . '/v001_' . substr(hash('sha256', $contenu), 0, 8) . '.pdf', $contenu);

        return $relatif;
    }

    protected function assurerDossier(string $dossier): void
    {
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            Assert::fail('dossier de test impossible à créer : ' . $dossier);
        }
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
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($chemin);
    }

    protected function extraire(string $archive, string $destination): void
    {
        $this->assurerDossier($destination);
        \Ged\Sauvegarde\Archive::extraire($archive, $destination);
    }
}

/** Dumper factice : écrit un SQL minimal et journalise son appel. */
final class DumperFactice implements Dumper
{
    /** @var list<string> */
    public array $appels = [];

    public function __construct(private readonly ?string $panne = null)
    {
    }

    public function produire(Config $config, string $fichier): void
    {
        $this->appels[] = $config->get('DB_NAME', '');
        if ($this->panne !== null) {
            throw new \RuntimeException($this->panne);
        }
        $this->assurer(dirname($fichier));
        file_put_contents($fichier, "-- dump factice de " . $config->get('DB_NAME', '') . "\n"
            . "CREATE TABLE IF NOT EXISTS documents (id bigint primary key, chemin_relatif varchar(255));\n"
            . "INSERT INTO documents (id, chemin_relatif) VALUES (1, '2026/Facture/Exemple.pdf');\n");
    }

    private function assurer(string $dossier): void
    {
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new \RuntimeException('dossier de dump impossible : ' . $dossier);
        }
    }
}

/** Restaurateur de base factice : garde le SQL reçu en mémoire. */
final class RestaurateurFactice implements RestaurateurBase
{
    /** @var list<string> */
    public array $sql = [];

    public function rejouer(string $fichierSql, Config $config): void
    {
        $this->sql[] = (string) file_get_contents($fichierSql);
    }
}
