<?php

declare(strict_types=1);

namespace Ged\Tests\Perf;

use Ged\Base;
use Ged\Config;
use Ged\Explorateur\Arbre;
use Ged\Explorateur\Liste;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Oracle PERF de l'explorateur : 10 000 documents SEMMÉS dans l'index, fonds ÉLOIGNÉ du disque, et les
 * points d'entrée doivent répondre en moins de 200 ms chacun. C'est la preuve que :
 * - la liste, l'arbre et les facettes lisent l'index MariaDB, jamais les fichiers ;
 * - la pagination et les agrégats sont bornés côté base ;
 * - la recherche passe par l'index plein texte, pas par un parcours du fonds.
 *
 * Données synthétiques uniquement (`perf-<aléa>/…`), base gedv2_test.
 */
#[Group('lent')]
final class ExplorateurParIndexTest extends TestCase
{
    private const DOCUMENTS = 10_000;
    private const DOSSIERS = 100;
    private const SEUIL_MS = 200.0;

    private PDO $pdo;
    private Config $config;
    private string $bac;
    private string $fonds;
    private string $prefixe;
    private string|false $storageAvant;

    protected function setUp(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'));
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaRecherche::installer($this->pdo);

        $this->prefixe = 'perf-explorateur-' . bin2hex(random_bytes(4));
        $this->bac = sys_get_temp_dir() . '/gedv2-perf-explorateur-' . bin2hex(random_bytes(4));
        $this->fonds = $this->bac . '/fonds';
        if (!mkdir($this->fonds, 0775, true) && !is_dir($this->fonds)) {
            self::fail('fonds de charge : création impossible');
        }
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->fonds);

        $this->semer();
    }

    protected function tearDown(): void
    {
        try {
            $this->pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE ?')->execute([$this->prefixe . '/%']);
            $this->pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute([$this->prefixe . '/%']);
        } catch (\Throwable) {
            // base déjà nettoyée : rien à faire.
        }
        if (is_dir($this->fonds . '.absent')) {
            @rename($this->fonds . '.absent', $this->fonds);
        }
        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        self::supprimerDossier($this->bac);
    }

    public function testArbreListeFacettesEtRechercheTiennentLeSeuilSurDixMilleDocuments(): void
    {
        // Le dossier quitte le disque : toute réponse prouve que la requête ne l'a pas lu.
        self::assertTrue(rename($this->fonds, $this->fonds . '.absent'), 'le fonds de charge doit pouvoir être éloigné');

        $arbre = new Arbre($this->config, null, true);
        $liste = new Liste($this->config, null, true);

        $dureeArbre = $this->dureeMinimale(fn (): array => $arbre->enfants($this->prefixe));
        $dureeListe = $this->dureeMinimale(fn (): array => $liste->donnees([
            'dossier' => $this->prefixe, 'taille' => 50, 'page' => 3, 'tri' => 'date_desc',
        ]));
        $dureeRecherche = $this->dureeMinimale(fn (): array => $liste->donnees([
            'dossier' => $this->prefixe, 'q' => 'maintenance', 'taille' => 50, 'page' => 1,
        ]));

        $racine = $arbre->enfants($this->prefixe);
        self::assertSame(self::DOSSIERS, count($racine['enfants']), 'cent enfants directs, pas dix mille chemins');
        self::assertSame(self::DOCUMENTS, $liste->donnees(['dossier' => $this->prefixe, 'taille' => 50])['total']);
        self::assertSame(self::DOCUMENTS, $liste->donnees(['dossier' => $this->prefixe, 'q' => 'maintenance', 'taille' => 50])['total']);

        self::assertLessThan(self::SEUIL_MS, $dureeArbre, sprintf('arbre 10 000 documents : %.1f ms', $dureeArbre));
        self::assertLessThan(self::SEUIL_MS, $dureeListe, sprintf('liste + facettes 10 000 documents : %.1f ms', $dureeListe));
        self::assertLessThan(self::SEUIL_MS, $dureeRecherche, sprintf('recherche + facettes 10 000 documents : %.1f ms', $dureeRecherche));
    }

    public function testAucuneLectureDuFondsParLaListe(): void
    {
        $liste = new Liste($this->config, null, true);
        $avant = $this->compteurAcces('Handler_read_rnd_next');
        $donnees = $liste->donnees(['dossier' => $this->prefixe, 'taille' => 100, 'tri' => 'id_desc', 'facettes' => '0']);
        $apres = $this->compteurAcces('Handler_read_rnd_next');

        self::assertCount(100, $donnees['documents']);
        // Le filtre de dossier lit l'index en UNE passe (10 000 entrées), jamais une requête par
        // document ni par facette. La preuve « aucun fichier lu » est le fonds renommé plus haut ;
        // ce compteur borne seulement le nombre de passes, il ne mesure pas le disque.
        self::assertLessThanOrEqual(self::DOCUMENTS + 1_000, $apres - $avant,
            'une seule passe sur l’index, pas une requête par document');
        self::assertLessThan(self::SEUIL_MS, $this->dureeMinimale(fn (): array => $liste->donnees([
            'dossier' => $this->prefixe, 'taille' => 100, 'tri' => 'id_desc', 'facettes' => '0',
        ])), 'une page sans facettes tient le seuil de 200 ms');
    }

    private function semer(): void
    {
        $documents = $this->pdo->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, emetteur,'
            . ' date_document, montant, etiquettes, statut, empreinte, taille, mime, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $recherche = $this->pdo->prepare('INSERT INTO recherche_textes (cle, chemin, document_id, titre, type,'
            . ' emetteur, date_document, montant, contenu, signature) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $texte = 'maintenance contrat facture devis attestation ' . str_repeat('pièce synthétique ', 20);

        $this->pdo->beginTransaction();
        try {
            for ($i = 1; $i <= self::DOCUMENTS; $i++) {
                $dossier = sprintf('%s/%03d', $this->prefixe, (($i - 1) % self::DOSSIERS) + 1);
                $chemin = sprintf('%s/piece-%05d.pdf', $dossier, $i);
                $titre = sprintf('Pièce perf %05d', $i);
                $emetteur = sprintf('Émetteur %02d', (($i - 1) % 20) + 1);
                $date = sprintf('2026-%02d-%02d', (($i - 1) % 12) + 1, (($i - 1) % 28) + 1);
                $etiquettes = $i % 3 === 0 ? '["urgent","perf"]' : '["perf"]';
                $meta = json_encode(['id' => $i, 'titre' => $titre, 'type' => 'Facture', 'texte' => $texte],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $documents->execute([$chemin, basename($chemin), $titre, 'Facture', $emetteur, $date,
                    100.0 + $i, $etiquettes, $i % 5 === 0 ? 'a_controler' : 'valide',
                    hash('sha256', $chemin), 1024, 'application/pdf', $meta]);
                $id = (int) $this->pdo->lastInsertId();
                $recherche->execute([hash('sha256', $chemin), $chemin, $id, $titre, 'Facture', $emetteur,
                    $date, 100.0 + $i, $texte, hash('sha256', $chemin)]);
            }
            $this->pdo->commit();
        } catch (\Throwable $erreur) {
            $this->pdo->rollBack();

            throw $erreur;
        }
    }

    private function compteurAcces(string $nom): int
    {
        $ligne = $this->pdo->query('SHOW SESSION STATUS LIKE ' . $this->pdo->quote($nom))->fetch(PDO::FETCH_ASSOC);

        return (int) ($ligne['Value'] ?? -1);
    }

    private function dureeMinimale(callable $action, int $tours = 3): float
    {
        $meilleure = INF;
        for ($i = 0; $i < $tours; $i++) {
            $debut = microtime(true);
            $action();
            $meilleure = min($meilleure, (microtime(true) - $debut) * 1000.0);
        }

        return $meilleure;
    }

    private static function supprimerDossier(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($chemin, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($chemin);
    }
}
