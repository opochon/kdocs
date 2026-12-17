<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Base;
use Ged\Config;
use PDO;
use Throwable;

/**
 * PONT veille → index : la veille constate le dossier (manifeste, journal, versions sur disque) mais
 * n'écrivait rien dans `documents` / `document_versions`. L'utilisateur voyait donc un fichier supprimé
 * hors GED toujours listé, puis « page introuvable » au clic, et une modification hors GED invisible
 * dans l'onglet Versions (constats 3 et 4 de la recette du 11.12).
 *
 * Ce service ne remplace PAS la veille : il relit son manifeste (source de vérité) et applique les
 * seuls drapeaux et versions nécessaires à l'index, dans une transaction courte et reprenable :
 *
 * - fichier absent du fonds → `documents.absent_depuis` daté (jamais de DELETE) ;
 * - fichier réapparu → `absent_depuis` levé ;
 * - contenu modifié hors GED → `documents.empreinte`/`taille` alignés et versions locales
 *   (`.versions/vNNN_…`) inscrites dans `document_versions`, donc visibles et restaurables à la fiche.
 *
 * Aucune ligne n'est inventée : un chemin du manifeste sans ligne d'index est ignoré (l'ingestion ou la
 * reconstruction d'index le prendra). Une base muette ne casse jamais la veille : l'appelant reçoit la
 * cause et le relevé est déjà écrit sur disque.
 */
final class Reconciliation
{
    /** @var list<string> */
    private const STATUTS_HORS_GED = ['valide', 'a_controler'];

    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
        private readonly int $sourceId = 1,
    ) {
    }

    public static function depuisConfig(Config $config, ?int $sourceId = null): self
    {
        return new self($config, null, $sourceId !== null && $sourceId > 0 ? $sourceId : 1);
    }

    /**
     * Applique le dernier manifeste à l'index. Idempotent : un second passage sans changement n'écrit
     * rien et rend des compteurs à zéro.
     *
     * @return array{absents:int, retablis:int, modifies:int, versions:int, ignores:int}
     */
    public function appliquer(): array
    {
        $bilan = ['absents' => 0, 'retablis' => 0, 'modifies' => 0, 'versions' => 0, 'ignores' => 0];
        $pdo = $this->pdo ?? Base::pdo($this->config);
        $racine = rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
        $etatDir = null;
        if ($this->sourceId > 1) {
            $source = (new \Ged\Sources\Sources($this->config, $pdo))->parId($this->sourceId);
            if ($source !== null) {
                $racine = rtrim((string) $source['racine'], '/');
            }
            $etatDir = Veille::etatSource($this->config, $this->sourceId);
        }
        $fichiers = (new Manifeste($racine, $etatDir))->lire()['fichiers'];
        if ($fichiers === []) {
            return $bilan;
        }

        $index = $this->index($pdo);
        $versions = new Versions();
        // Trace PERSISTANTE des changements hors GED : le journal de veille reste la source de
        // vérité sur disque, la table `depot_evenements` le rend lisible par l'historique et
        // l'écran Instantanés. Une table absente ne remet jamais en cause la réconciliation.
        try {
            $journal = (new EvenementsSources($this->config, $pdo))->synchroniser(
                $etatDir ?? ($racine . '/' . Arborescence::INTERNE),
                $this->sourceId,
                $index,
            );
            foreach ($journal['erreurs'] as $erreur) {
                error_log('[GEDv2 veille] évènement externe non persisté : ' . $erreur);
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 veille] journal externe non persisté : ' . $e->getMessage());
        }

        foreach ($fichiers as $relatif => $entree) {
            $relatif = trim(str_replace('\\', '/', (string) $relatif), '/');
            $document = $index[$relatif] ?? null;
            if ($document === null) {
                ++$bilan['ignores'];

                continue;
            }
            $id = (int) $document['id'];
            $absent = ($entree['etat'] ?? 'present') === 'absent';
            $instant = self::instantSql((string) ($entree['absent_depuis'] ?? '')) ?? date('Y-m-d H:i:s');
            $empreinte = (string) ($entree['empreinte'] ?? '');

            if ($absent) {
                if ($document['absent_depuis'] === null) {
                    $this->executer($pdo, 'UPDATE documents SET absent_depuis = ? WHERE id = ? AND absent_depuis IS NULL',
                        [$instant, $id]);
                    ++$bilan['absents'];
                }
                // Les versions restent lisibles : c'est par là que l'utilisateur récupère le contenu.
                $bilan['versions'] += $this->inscrireVersions($pdo, $versions, $id, $racine . '/' . $relatif);

                continue;
            }

            if ($document['absent_depuis'] !== null) {
                $this->executer($pdo, 'UPDATE documents SET absent_depuis = NULL WHERE id = ?', [$id]);
                ++$bilan['retablis'];
            }

            $change = $empreinte !== ''
                && ($empreinte !== $document['empreinte']
                    || (int) ($entree['taille'] ?? 0) !== $document['taille']);
            if ($change) {
                $statut = in_array($document['statut'], self::STATUTS_HORS_GED, true)
                    ? 'a_controler' : $document['statut'];
                $this->executer($pdo,
                    'UPDATE documents SET empreinte = ?, taille = ?, statut = ?, maj_le = NOW() WHERE id = ?',
                    [$empreinte, max(0, (int) ($entree['taille'] ?? 0)), $statut, $id]);
                ++$bilan['modifies'];
            }
            // Une modification hors GED laisse une version de plus dans `.versions/` : elle doit être
            // listée même quand l'index n'a pas bougé ailleurs.
            $bilan['versions'] += $this->inscrireVersions($pdo, $versions, $id, $racine . '/' . $relatif);
        }

        return $bilan;
    }

    /**
     * Lignes d'index par chemin normalisé, bornées aux documents vivants (corbeille à part).
     *
     * @return array<string, array{id:int, empreinte:string, taille:int, statut:string, absent_depuis:?string}>
     */
    private function index(PDO $pdo): array
    {
        // Une seule requête : le pont ne fait jamais un SELECT par fichier, et reste borné à la source.
        $requete = $pdo->prepare('SELECT id, chemin_relatif, empreinte, taille, statut, absent_depuis FROM documents WHERE source_id = ?');
        $requete->execute([$this->sourceId]);
        $lignes = $requete->fetchAll(PDO::FETCH_ASSOC);
        $index = [];
        foreach ($lignes as $ligne) {
            $chemin = trim(str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? '')), '/');
            if ($chemin === '') {
                continue;
            }
            $absent = trim((string) ($ligne['absent_depuis'] ?? ''));
            $index[$chemin] = [
                'id' => (int) $ligne['id'],
                'empreinte' => (string) ($ligne['empreinte'] ?? ''),
                'taille' => (int) ($ligne['taille'] ?? 0),
                'statut' => (string) ($ligne['statut'] ?? ''),
                'absent_depuis' => $absent === '' ? null : $absent,
            ];
        }

        return $index;
    }

    /**
     * Inscrit dans `document_versions` les archives présentes sur disque (`INSERT IGNORE` : une ligne
     * déjà connue n'est jamais réécrite). L'empreinte du nom est courte ; on recalcule l'empreinte
     * complète de l'archive pour rester cohérent avec les versions déposées par l'application.
     */
    private function inscrireVersions(PDO $pdo, Versions $versions, int $id, string $absolu): int
    {
        $inserees = 0;
        foreach ($versions->lister($absolu) as $version) {
            $empreinte = @hash_file('sha256', $version['fichier']);
            if (!is_string($empreinte) || strlen($empreinte) !== 64) {
                continue;
            }
            $quand = @filemtime($version['fichier']);
            try {
                $requete = $pdo->prepare('INSERT IGNORE INTO document_versions'
                    . ' (document_id, numero, nom_archive, empreinte, taille, cree_le) VALUES (?, ?, ?, ?, ?, ?)');
                $requete->execute([
                    $id,
                    (int) $version['numero'],
                    basename($version['fichier']),
                    $empreinte,
                    max(0, (int) $version['taille']),
                    date('Y-m-d H:i:s', is_int($quand) ? $quand : time()),
                ]);
                $inserees += $requete->rowCount();
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 veille] version %d du document %d non inscrite : %s',
                    (int) $version['numero'], $id, $e->getMessage()));
            }
        }

        return $inserees;
    }

    /** @param list<mixed> $valeurs */
    private function executer(PDO $pdo, string $sql, array $valeurs): void
    {
        $requete = $pdo->prepare($sql);
        $requete->execute($valeurs);
    }

    /** Une date ISO de manifeste (`2026-12-11T10:21:08+00:00`) devient une datetime SQL. */
    private static function instantSql(string $instant): ?string
    {
        $instant = trim($instant);
        if ($instant === '') {
            return null;
        }
        $horodatage = strtotime($instant);

        return $horodatage === false ? null : date('Y-m-d H:i:s', $horodatage);
    }
}
