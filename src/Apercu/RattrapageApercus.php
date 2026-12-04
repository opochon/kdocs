<?php

declare(strict_types=1);

namespace Ged\Apercu;

use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Socle\DepotFichiers;
use Throwable;

/**
 * Rattrapage des aperçus PDF des documents bureautiques déjà rangés (lot v5-texte-office).
 *
 * Le PDF de prévisualisation est un ARTEFACT de cache : `.apercu/<id>.apercu.pdf`, fabriqué hors
 * requête par LibreOffice sans interface, puis seulement servi. Cette commande comble les pièces
 * déposées avant le lot ; elle est idempotente (un cache présent n'est jamais reconverti) et bornée.
 * Aucun document n'est modifié ni supprimé : seul le dossier caché `.apercu/` reçoit un fichier.
 */
final class RattrapageApercus
{
    private readonly Depot $depot;
    private readonly string $cache;

    public function __construct(Config $config, ?Depot $depot = null)
    {
        $this->depot = $depot ?? new DepotFichiers($config);
        $this->cache = Miniature::dossierDepuisRacine($config->chemin('STORAGE_ROOT', 'storage/documents'));
    }

    /**
     * @return array{documents:int, manquants:int, deja:int, generes:int, sans_outil:int, erreurs:int,
     *               restant:int, simulation:bool, raisons:list<string>}
     */
    public function executer(int $limite = 20, bool $simuler = false): array
    {
        $limite = max(1, min(200, $limite));
        $aFaire = [];
        $deja = 0;
        $documents = 0;
        foreach ($this->depot->lister() as $ligne) {
            if (($ligne['supprime_le'] ?? null) !== null || ($ligne['absent_depuis'] ?? null) !== null) {
                continue;
            }
            $chemin = (string) ($ligne['chemin_relatif'] ?? '');
            if (!Source::estBureautique(pathinfo($chemin, PATHINFO_EXTENSION))) {
                continue;
            }
            $documents++;
            $id = (int) ($ligne['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            if (is_file($this->cache . '/' . $id . '.apercu.pdf')) {
                $deja++;
                continue;
            }
            $aFaire[] = ['id' => $id, 'chemin' => $chemin, 'meta' => $this->meta($ligne)];
        }

        $bilan = ['documents' => $documents, 'manquants' => count($aFaire), 'deja' => $deja,
            'generes' => 0, 'sans_outil' => 0, 'erreurs' => 0,
            'restant' => max(0, count($aFaire) - $limite), 'simulation' => $simuler, 'raisons' => []];
        if ($simuler) {
            return $bilan;
        }

        $generateur = new Miniature();
        foreach (array_slice($aFaire, 0, $limite) as $candidat) {
            try {
                $absolu = $this->depot->cheminAbsolu($candidat['chemin']);
            } catch (Throwable $e) {
                $bilan['erreurs']++;
                $bilan['raisons'][] = sprintf('document %d : chemin refusé (%s)', $candidat['id'], $e->getMessage());
                continue;
            }
            $extension = strtolower(pathinfo($candidat['chemin'], PATHINFO_EXTENSION));
            $piece = new Piece($candidat['id'], $absolu, (string) ($candidat['meta']['titre'] ?? ''),
                'bureautique', $extension, 1);
            $raison = $generateur->genererApercuPdf($piece, Miniature::cheminApercuPdf($piece, $this->cache));
            if ($raison === null) {
                $bilan['generes']++;
            } elseif ($raison === Outils::MSG_LIBREOFFICE) {
                $bilan['sans_outil']++;
                $bilan['raisons'][] = sprintf('document %d : %s', $candidat['id'], $raison);
            } else {
                $bilan['erreurs']++;
                $bilan['raisons'][] = sprintf('document %d : %s', $candidat['id'], $raison);
            }
        }

        return $bilan;
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function meta(array $ligne): array
    {
        if (is_array($ligne['meta'] ?? null)) {
            return $ligne['meta'];
        }
        $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);

        return is_array($meta) ? $meta : [];
    }
}
