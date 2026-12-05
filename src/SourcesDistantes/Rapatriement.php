<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Contrats\SourceDistante;
use Ged\Socle\DepotFichiers;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Geste « Rapatrier » : copie EXPLICITE d'un dossier ou d'une sélection vers le fonds local.
 * Avant toute copie : total annoncé, quota et espace libre vérifiés (refus nommé). Le contenu est
 * lu en flux dans un fichier temporaire, déposé par le vrai `DepotFichiers` (document local,
 * versionné), puis le temporaire est supprimé. Le lien vers l'origine est écrit dans le `.meta.json`.
 * Aucune écriture vers le drive.
 */
final class Rapatriement
{
    private readonly EspaceDisque $espace;
    private readonly Depot $depot;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Sources $sources,
        private readonly SourceDistante $source,
        private readonly int $sourceId,
        ?EspaceDisque $espace = null,
        ?Depot $depot = null,
    ) {
        $this->espace = $espace ?? new EspaceDisque($config);
        $this->depot = $depot ?? new DepotFichiers($config);
    }

    /**
     * Estimation AVANT confirmation : « X Go à rapatrier, Y Go libres ».
     *
     * @param list<string> $elementIds
     * @return array{ok:bool, cause:?string, requis:int, libre:int, total:int, quota:int, marge:float,
     *               apres:int, pourcentage_libre:float, elements:list<array<string,mixed>>, ignores:list<array<string,string>>}
     */
    public function estimer(array $elementIds): array
    {
        $lignes = $this->lignes($elementIds);
        $octets = 0;
        $ignores = [];
        foreach ($lignes as $ligne) {
            if ((int) $ligne['est_dossier'] === 1) {
                $ignores[] = ['element' => (string) $ligne['element_id'], 'cause' => 'un dossier ne se copie pas directement'];
                continue;
            }
            if ((int) $ligne['lisible'] !== 1 || (int) $ligne['telechargeable'] !== 1) {
                $ignores[] = ['element' => (string) $ligne['element_id'], 'cause' => 'élément non lisible ou non téléchargeable'];
                continue;
            }
            $octets += max(0, (int) $ligne['taille']);
        }
        $verification = $this->espace->verifier($octets) + ['elements' => $lignes, 'ignores' => $ignores];

        return $verification;
    }

    /**
     * @param list<string> $elementIds
     * @return array{ok:bool, cause:?string, rapatries:list<array<string,mixed>>, refuses:list<array<string,string>>,
     *               octets:int, duree_ms:float}
     */
    public function rapatrier(array $elementIds, string $auteur, ?int $compte = null): array
    {
        $debut = microtime(true);
        $estimation = $this->estimer($elementIds);
        if (!$estimation['ok']) {
            throw new ErreurRapatriement((string) $estimation['cause'], $estimation);
        }
        $rapatries = [];
        $refuses = $estimation['ignores'];
        $octets = 0;
        foreach ($estimation['elements'] as $ligne) {
            if ((int) $ligne['est_dossier'] === 1 || (int) $ligne['lisible'] !== 1 || (int) $ligne['telechargeable'] !== 1) {
                continue;
            }
            $temporaire = null;
            try {
                $flux = $this->source->contenu((string) $ligne['element_id']);
                $temporaire = tempnam(sys_get_temp_dir(), 'gedv2-rapatriement-');
                if ($temporaire === false) {
                    throw new RuntimeException('fichier temporaire de rapatriement indisponible');
                }
                $sortie = fopen($temporaire, 'wb');
                if ($sortie === false) {
                    throw new RuntimeException('fichier temporaire de rapatriement illisible');
                }
                $entree = $flux->ressource();
                $copies = 0;
                while (!feof($entree)) {
                    $bloc = fread($entree, 65536);
                    if ($bloc === false || $bloc === '') {
                        break;
                    }
                    fwrite($sortie, $bloc);
                    $copies += strlen($bloc);
                }
                fclose($sortie);
                $flux->fermer();
                $octets += $copies;
                $meta = $this->meta($ligne);
                $documentId = $this->depot->deposer($temporaire, $meta);
                $this->pdo->prepare('UPDATE sources_elements SET statut = \'rapatrie\', document_id = ?'
                    . ' WHERE source_id = ? AND element_id = ?')
                    ->execute([$documentId, $this->sourceId, (string) $ligne['element_id']]);
                $this->sources->journaliser($this->sourceId, 'rapatriement', (string) $ligne['element_id'],
                    sprintf('document local %d créé (%d octets), origine conservée', $documentId, $copies), $auteur);
                $rapatries[] = ['element' => (string) $ligne['element_id'], 'document' => $documentId, 'octets' => $copies];
            } catch (Throwable $erreur) {
                $refuses[] = ['element' => (string) $ligne['element_id'], 'cause' => $erreur->getMessage()];
                $this->sources->journaliser($this->sourceId, 'rapatriement_refus', (string) $ligne['element_id'],
                    $erreur->getMessage(), $auteur);
            } finally {
                if (is_string($temporaire) && is_file($temporaire)) {
                    @unlink($temporaire);
                }
            }
        }
        $this->sources->rafraichirCompteurs($this->sourceId);

        return ['ok' => $refuses === [], 'cause' => $refuses === [] ? null : 'certains éléments ont été refusés',
            'rapatries' => $rapatries, 'refuses' => $refuses, 'octets' => $octets,
            'duree_ms' => round((microtime(true) - $debut) * 1000, 2)];
    }

    /**
     * @param list<string> $elementIds
     * @return list<array<string, mixed>>
     */
    private function lignes(array $elementIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $elementIds), static fn (string $id): bool => $id !== '')));
        if ($ids === []) {
            return [];
        }
        $marques = implode(',', array_fill(0, count($ids), '?'));
        $requete = $this->pdo->prepare('SELECT * FROM sources_elements WHERE source_id = ? AND absent_le IS NULL'
            . ' AND element_id IN (' . $marques . ')');
        $requete->execute(array_merge([$this->sourceId], $ids));

        return $requete->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function meta(array $ligne): array
    {
        $nom = (string) $ligne['nom'];
        $meta = [
            'titre' => pathinfo($nom, PATHINFO_FILENAME) ?: $nom,
            'source' => 'ecran',
            'origine' => [
                'type' => 'source_distante',
                'fournisseur' => $this->source->type(),
                'source_id' => $this->sourceId,
                'element' => (string) $ligne['element_id'],
                'lien' => (string) $ligne['lien'],
                'chemin_distant' => (string) $ligne['chemin'],
                'rapatrie' => true,
            ],
        ];
        foreach (['classe_type' => 'type', 'classe_emetteur' => 'emetteur'] as $colonne => $cle) {
            if (!empty($ligne[$colonne])) {
                $meta[$cle] = (string) $ligne[$colonne];
            }
        }

        return $meta;
    }
}
