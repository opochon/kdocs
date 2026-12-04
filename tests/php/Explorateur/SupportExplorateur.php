<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Base;
use Ged\Config;
use Ged\Kernel;
use Ged\Recherche\Schema as SchemaRecherche;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\Schema as SchemaSecurite;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Schema as SchemaSocle;
use PDO;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Socle des oracles de l'explorateur : fonds synthétique éphémère, base gedv2_test uniquement.
 *
 * Cinq pièces suffisent à éprouver l'arbre (deux niveaux), la pagination, les cinq facettes et la
 * recherche ; aucun nom de client, aucune donnée réelle. Le nettoyage ne touche que le préfixe du test.
 */
trait SupportExplorateur
{
    private PDO $pdo;
    private Config $config;
    private string $bac;
    private string $fonds;
    private string $sel;
    private string|false $storageAvant;

    protected function setUpExplorateur(): void
    {
        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'l’explorateur ne teste que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        SchemaSocle::installer($this->pdo);
        SchemaRecherche::installer($this->pdo);
        SchemaSecurite::installer($this->pdo);

        $this->sel = bin2hex(random_bytes(5));
        $this->bac = sys_get_temp_dir() . '/gedv2-explorateur-' . $this->sel;
        $this->fonds = $this->bac . '/fonds';
        if (!is_dir($this->fonds) && !mkdir($this->fonds, 0775, true) && !is_dir($this->fonds)) {
            self::fail('fonds de test : création impossible');
        }
        $this->storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $this->fonds);
    }

    protected function tearDownExplorateur(): void
    {
        $prefixe = $this->prefixe() . '%';
        try {
            $ids = $this->pdo->prepare('SELECT id FROM documents WHERE chemin_relatif LIKE ?');
            $ids->execute([$prefixe]);
            foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $this->pdo->exec('DELETE FROM recherche_textes WHERE document_id = ' . (int) $id);
                $this->pdo->exec('DELETE FROM document_versions WHERE document_id = ' . (int) $id);
                $this->pdo->exec('DELETE FROM document_deplacements WHERE document_id = ' . (int) $id);
            }
            $this->pdo->prepare('DELETE FROM recherche_textes WHERE chemin LIKE ?')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM documents WHERE chemin_relatif LIKE ?')->execute([$prefixe]);
            $this->pdo->prepare('DELETE FROM securite_dossiers_droits WHERE dossier_id IN (SELECT id FROM securite_dossiers WHERE chemin_relatif LIKE ?)')
                ->execute([$prefixe]);
        } catch (\Throwable) {
            // Schéma absent (test lancé seul avant installation) : rien à nettoyer.
        }
        try {
            $this->pdo->prepare('DELETE FROM securite_groupes_comptes WHERE groupe_id IN (SELECT id FROM securite_groupes WHERE nom LIKE ?)')
                ->execute(['explorateur-' . $this->sel . '%']);
            $this->pdo->prepare('DELETE FROM securite_groupes WHERE nom LIKE ?')->execute(['explorateur-' . $this->sel . '%']);
            $this->pdo->prepare('DELETE FROM comptes WHERE identifiant LIKE ?')->execute(['explorateur-' . $this->sel . '%']);
            $this->pdo->prepare('DELETE FROM securite_dossiers WHERE chemin_relatif LIKE ?')->execute([$prefixe]);
        } catch (\Throwable) {
            // Idem : le nettoyage ne peut jamais masquer l'échec du test lui-même.
        }

        $this->storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        self::supprimerDossier($this->bac);
    }

    protected function config(): Config
    {
        return $this->config;
    }

    protected function pdo(): PDO
    {
        return $this->pdo;
    }

    protected function prefixe(): string
    {
        return 'Explorateur-' . $this->sel;
    }

    /** Le fonds du test, pour les preuves « le disque n'est pas lu » ou la fiche `.meta.json`. */
    protected function fonds(): string
    {
        return $this->fonds;
    }

    /**
     * Corpus de base : cinq pièces, deux niveaux de dossiers, cinq valeurs de facettes.
     *
     * @return array{facture1:int, facture2:int, contrat1:int, recu1:int, profond:int}
     */
    protected function semerCorpusDeBase(): array
    {
        $p = $this->prefixe();

        return [
            'facture1' => $this->deposer('Facture F-001', $p . '/2026/Facture/Atelier A', [
                'type' => 'Facture', 'emetteur' => 'Atelier A', 'date' => '2026-01-10', 'montant' => 120.50,
                'etiquettes' => ['urgent', 'comptable'], 'statut' => 'valide', 'texte' => 'maintenance contrat facture',
                'champs' => ['reference' => 'F-001'],
            ]),
            'facture2' => $this->deposer('Facture F-002', $p . '/2026/Facture/Atelier A', [
                'type' => 'Facture', 'emetteur' => 'Atelier A', 'date' => '2025-03-02', 'montant' => 80,
                'etiquettes' => ['comptable'], 'statut' => 'a_controler', 'texte' => 'devis fourniture',
            ]),
            'contrat1' => $this->deposer('Contrat C-001', $p . '/2026/Contrat/Beta SA', [
                'type' => 'Contrat', 'emetteur' => 'Beta SA', 'date' => '2026-06-15', 'montant' => 5000,
                'etiquettes' => ['urgent'], 'statut' => 'valide', 'texte' => 'maintenance annuelle',
            ]),
            'recu1' => $this->deposer('Recu R-001', $p . '/2025/Recu/Gamma', [
                'type' => 'Recu', 'emetteur' => 'Gamma', 'date' => '2025-12-31', 'montant' => 12,
                'etiquettes' => [], 'statut' => 'valide', 'texte' => 'paiement recu',
            ]),
            'profond' => $this->deposer('Archive A-001', $p . '/2026/Facture/Atelier A/Archive', [
                'type' => 'Facture', 'emetteur' => 'Atelier A', 'date' => '2026-02-01', 'montant' => 10,
                'etiquettes' => ['comptable'], 'statut' => 'valide', 'texte' => 'archive comptable',
            ]),
        ];
    }

    /** @param array<string, mixed> $meta */
    protected function deposer(string $titre, string $dossier, array $meta = []): int
    {
        $source = $this->bac . '/source-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($source, "Pièce synthétique de l'explorateur\n" . ($meta['texte'] ?? ''));

        return (new DepotFichiers($this->config))->deposer($source, ['titre' => $titre, 'dossier' => $dossier] + $meta);
    }

    /**
     * Un compte réel avec un groupe qui LIT le préfixe du test, et un refus explicite sur le sous-dossier
     * `2026/Contrat`. Le prédicat ACL doit alors retirer le contrat de la liste, de l'arbre et des facettes.
     *
     * @return array{compte:int, identifiant:string, groupe:int}
     */
    protected function compteAvecRefusContrat(): array
    {
        $identifiant = 'explorateur-' . $this->sel . '@exemple.test';
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$identifiant, password_hash('secret-' . $this->sel, PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $this->pdo->lastInsertId();

        $droits = new DroitsDossiers($this->pdo);
        $groupe = $droits->creerGroupe('explorateur-' . $this->sel, 'utilisateur');
        $droits->ajouterCompteAuGroupe($compte, $groupe);
        $racine = $this->prefixe();
        $contrat = $racine . '/2026/Contrat';
        // Le dépôt a déjà rattaché les dossiers à la volée (clé unique sur le chemin) : les règles se
        // posent sur les identifiants RÉELS, jamais sur des identifiants fabriqués par le test.
        $racineId = $droits->dossierPourChemin($racine);
        $contratId = $droits->dossierPourChemin($contrat);
        self::assertNotNull($racineId, 'le dossier racine du test doit être rattaché');
        self::assertNotNull($contratId, 'le sous-dossier Contrat doit être rattaché');
        $droits->poserRegle($racineId, $groupe, 'lire', true);
        $droits->poserRegle($contratId, $groupe, 'lire', false);

        return ['compte' => $compte, 'identifiant' => $identifiant, 'groupe' => $groupe];
    }

    /**
     * Joue une requête GET par le vrai Kernel (routes, JSON, erreurs nommées) et rend [statut, corps].
     *
     * @return array{0:int, 1:string}
     */
    protected function get(string $chemin): array
    {
        $app = Kernel::creer(dirname(__DIR__, 3));
        $reponse = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $chemin));

        return [$reponse->getStatusCode(), (string) $reponse->getBody()];
    }

    /** @return array<string, mixed> */
    protected function getJson(string $chemin): array
    {
        [$code, $corps] = $this->get($chemin);
        $donnees = json_decode($corps, true);
        self::assertIsArray($donnees, "réponse JSON attendue pour $chemin (statut $code) : $corps");

        return $donnees;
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
