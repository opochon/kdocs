<?php

declare(strict_types=1);

namespace Ged\Tests\Perf;

use Ged\Explorateur\Arbre;
use Ged\Explorateur\Liste;
use Ged\Securite\DroitsDossiers;
use Ged\Tests\Explorateur\SupportExplorateur;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Plafond de REQUÊTES de l'explorateur sur un fonds synthétique de 10 000 documents et 2 000 dossiers.
 *
 * Trois exigences du CADRE §3 :
 *  - le contenu d'un dossier (total + page) tient en UNE requête ;
 *  - l'arbre complet tient en un nombre BORNÉ de requêtes, quel que soit le nombre de dossiers — les
 *    droits ne sont plus lus dossier par dossier ;
 *  - le cache de l'arbre est invalidé par un changement de l'index, puis reconstruit au même plafond.
 *
 * Le compteur est celui du serveur MariaDB (`Questions`, qui compte chaque instruction de la session).
 * Le relevé qui le lit compte lui-même pour une unité : elle est retranchée.
 */
final class PlafondRequetesTest extends TestCase
{
    use SupportExplorateur;

    private const DOCUMENTS = 10_000;
    private const DOSSIERS = 2_000;
    private const PAR_DOSSIER = 5;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
        $this->semerVolumineux();
    }

    protected function tearDown(): void
    {
        Arbre::viderCache($this->config());
        $this->tearDownExplorateur();
    }

    public function testLeContenuDUnDossierTientEnUneRequete(): void
    {
        $dossier = $this->prefixe() . '/d0001';
        $liste = new Liste($this->config(), null, false);

        [$page, $requetes] = $this->compter(static fn (): array => $liste->donnees([
            'dossier' => $dossier, 'direct' => '1', 'limite' => '50', 'facettes' => '0',
        ]));

        self::assertSame(self::PAR_DOSSIER, $page['total'], 'le total du dossier est rendu avec la page');
        self::assertCount(self::PAR_DOSSIER, $page['documents'], 'la page porte les pièces du dossier');
        self::assertLessThanOrEqual(1, $requetes,
            "le contenu d'un dossier doit tenir en une requête (mesuré : $requetes)");
    }

    public function testUnDossierVideTientAussiEnUneRequete(): void
    {
        $vide = $this->prefixe() . '/d0001/vide';
        $absolu = $this->fonds() . '/' . $vide;
        if (!is_dir($absolu) && !mkdir($absolu, 0775, true) && !is_dir($absolu)) {
            self::fail('dossier vide synthétique non créé : ' . $absolu);
        }
        $liste = new Liste($this->config(), null, false);

        [$page, $requetes] = $this->compter(static fn (): array => $liste->donnees([
            'dossier' => $vide, 'direct' => '1', 'limite' => '50', 'facettes' => '0',
        ]));

        self::assertSame(0, $page['total'], 'un dossier vide rend un total nul');
        self::assertSame([], $page['documents']);
        self::assertLessThanOrEqual(1, $requetes,
            "le contenu d'un dossier VIDE doit tenir en une requête (mesuré : $requetes)");
    }

    public function testLArbreCompletTientUnPlafondConstantPuisVientDuCache(): void
    {
        $droits = new DroitsDossiers($this->pdo());
        $groupe = $droits->creerGroupe('explorateur-' . $this->sel . '-perf', 'utilisateur');
        $this->pdo()->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute(['explorateur-' . $this->sel . '@exemple.test', password_hash('secret', PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $this->pdo()->lastInsertId();
        $droits->ajouterCompteAuGroupe($compte, $groupe);
        $this->pdo()->prepare('INSERT INTO securite_dossiers (parent_id, chemin_relatif) VALUES (NULL, ?)')
            ->execute([$this->prefixe()]);
        $racine = (int) $this->pdo()->lastInsertId();
        $droits->poserRegle($racine, $groupe, 'lire', true);

        Arbre::viderCache($this->config());
        $arbre = new Arbre($this->config(), $compte, false);

        [$froid, $requetesFroid] = $this->compter(static fn (): array => $arbre->complet());
        self::assertFalse($froid['cache'], 'la première lecture construit l’arbre');
        self::assertSame(self::DOSSIERS + 1, $froid['total'], 'le préfixe et ses 2 000 dossiers sont dans l’arbre');
        $racineNoeud = null;
        foreach ((array) $froid['dossiers'] as $noeud) {
            if (is_array($noeud) && ($noeud['chemin'] ?? '') === $this->prefixe()) {
                $racineNoeud = $noeud;
                break;
            }
        }
        self::assertIsArray($racineNoeud, 'le nœud racine du fonds est présent');
        self::assertSame(self::DOCUMENTS, (int) $racineNoeud['compte'], 'les 10 000 documents sont comptés');
        self::assertLessThanOrEqual(8, $requetesFroid,
            "l'arbre complet doit rester sous un plafond fixe, pas une requête par dossier (mesuré : $requetesFroid)");

        [$chaud, $requetesChaud] = $this->compter(fn (): array => (new Arbre($this->config(), $compte, false))->complet());
        self::assertTrue($chaud['cache'], 'la seconde lecture vient du cache');
        self::assertLessThanOrEqual(1, $requetesChaud,
            "l'arbre en cache ne relit que sa signature d'invalidation (mesuré : $requetesChaud)");

        // Un changement d'index (dépôt, veille, corbeille) invalide le cache et le reconstruit.
        $this->pdo()->prepare('UPDATE documents SET maj_le = DATE_ADD(NOW(), INTERVAL 2 SECOND) WHERE chemin_relatif = ?')
            ->execute([$this->prefixe() . '/d0001/doc-00001.txt']);
        [$invalide, $requetesInvalide] = $this->compter(static fn (): array => $arbre->complet());
        self::assertFalse($invalide['cache'], 'le cache est invalidé par un changement d’index');
        self::assertLessThanOrEqual(8, $requetesInvalide, 'la reconstruction tient le même plafond');
    }

    private function semerVolumineux(): void
    {
        $racine = $this->prefixe();
        $insertion = $this->pdo()->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, emetteur,'
            . ' date_document, statut, empreinte, taille, mime, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $this->pdo()->beginTransaction();
        try {
            $numero = 0;
            for ($d = 1; $d <= self::DOSSIERS; $d++) {
                $dossier = $racine . '/d' . sprintf('%04d', $d);
                $absolu = $this->fonds() . '/' . $dossier;
                if (!is_dir($absolu) && !mkdir($absolu, 0775, true) && !is_dir($absolu)) {
                    self::fail('dossier synthétique non créé : ' . $absolu);
                }
                for ($i = 0; $i < self::PAR_DOSSIER; $i++) {
                    $numero++;
                    $nom = sprintf('doc-%05d.txt', $numero);
                    $insertion->execute([$dossier . '/' . $nom, $nom, 'Pièce synthétique ' . $numero,
                        'Facture', 'Émetteur synthétique', '2026-01-15', 'valide',
                        hash('sha256', 'plafond-' . $numero), 100 + $numero, 'text/plain', '{}']);
                }
            }
            $this->pdo()->commit();
        } catch (\Throwable $e) {
            $this->pdo()->rollBack();

            throw $e;
        }
    }

    /** @return array{0:mixed, 1:int} résultat, nombre d'instructions exécutées */
    private function compter(callable $action): array
    {
        $avant = $this->questions();
        $resultat = $action();
        $apres = $this->questions();

        return [$resultat, max(0, $apres - $avant - 1)];
    }

    private function questions(): int
    {
        $ligne = $this->pdo()->query('SHOW SESSION STATUS LIKE ' . $this->pdo()->quote('Questions'))->fetch(PDO::FETCH_ASSOC);

        return (int) ($ligne['Value'] ?? 0);
    }
}
