<?php

declare(strict_types=1);

namespace Ged\Apercu;

use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Socle\DepotFichiers;
use Throwable;

/**
 * Rattrapage des aperçus PDF des documents bureautiques déjà rangés (lots v5-texte-office et
 * v5-apercu-office).
 *
 * Le PDF de prévisualisation est un ARTEFACT de cache clé par l'EMPREINTE du contenu, fabriqué hors
 * requête par LibreOffice sans interface, puis seulement servi. Cette commande comble les pièces
 * déposées avant le lot et les nouvelles versions : elle est idempotente (un cache de la même empreinte
 * n'est jamais reconverti) et bornée. Aucun document n'est modifié ni supprimé : seul le dossier caché
 * `.apercu/` reçoit des fichiers.
 *
 * Deux modes :
 * - `executer()` : un passage autonome, utilisé par `php tools/tache.php apercus` ;
 * - `lancer()` / `avancer()` : une tâche persistante, utilisée par le bouton « Lancer » de l'écran
 *   Application, qui progresse par tranches et se reprend après une coupure.
 */
final class RattrapageApercus
{
    private const ETAT_FICHIER = '.rattrapage.json';

    private readonly Depot $depot;
    private readonly string $cache;

    public function __construct(private readonly Config $config, ?Depot $depot = null)
    {
        $this->depot = $depot ?? new DepotFichiers($config);
        $this->cache = Miniature::dossierDepuisRacine($config->chemin('STORAGE_ROOT', 'storage/documents'));
        Outils::depuisConfig($config);
        ConvertisseurMsg::depuisConfig($config);
    }

    /**
     * Passage autonome, borné et idempotent. La file de nouvelles versions passe EN PREMIER, puis le
     * balayage du fonds comble ce qui manque encore.
     *
     * @return array{documents:int, manquants:int, deja:int, generes:int, sans_outil:int, en_cours:int,
     *               en_file:int, erreurs:int, restant:int, simulation:bool, raisons:list<string>}
     */
    public function executer(int $limite = 20, bool $simuler = false): array
    {
        $limite = max(1, min(200, $limite));
        $file = FileApercus::enAttente($this->config);
        $aFaire = [];
        $deja = 0;
        $documents = 0;
        $vus = [];
        $candidats = $this->candidats();
        // Les demandes explicites (nouvelle version) d'abord ; le reste du fonds ensuite.
        $ordonnes = [];
        foreach ($file as $id) {
            if (isset($candidats[$id])) {
                $ordonnes[$id] = $candidats[$id];
                $vus[$id] = true;
            }
        }
        foreach ($candidats as $id => $candidat) {
            if (!isset($vus[$id])) {
                $ordonnes[$id] = $candidat;
            }
        }
        $documents = count($candidats);
        foreach ($ordonnes as $id => $candidat) {
            if ($candidat['deja']) {
                $deja++;
                if (!$simuler) {
                    FileApercus::retirer($this->config, $id);
                }
                continue;
            }
            $aFaire[] = $candidat;
        }

        $bilan = ['documents' => $documents, 'manquants' => count($aFaire), 'deja' => $deja,
            'generes' => 0, 'sans_outil' => 0, 'en_cours' => 0, 'en_file' => count($file), 'erreurs' => 0,
            'restant' => max(0, count($aFaire) - $limite), 'simulation' => $simuler, 'raisons' => []];
        if ($simuler) {
            return $bilan;
        }

        $generateur = new Miniature();
        foreach (array_slice($aFaire, 0, $limite) as $candidat) {
            $raison = $generateur->genererApercuPdf($candidat['piece'],
                Miniature::cheminApercuPdf($candidat['piece'], $this->cache));
            if ($raison === null) {
                $bilan['generes']++;
                FileApercus::retirer($this->config, (int) $candidat['piece']->id);
            } elseif ($raison === Outils::MSG_LIBREOFFICE) {
                $bilan['sans_outil']++;
                $bilan['raisons'][] = sprintf('document %d : %s', $candidat['piece']->id, $raison);
            } elseif ($raison === Outils::MSG_CONVERSION_EN_COURS) {
                // Une autre conversion tient le verrou : la pièce reste en file, le passage suivant la reprend.
                $bilan['en_cours']++;
                $bilan['raisons'][] = sprintf('document %d : %s', $candidat['piece']->id, $raison);
            } else {
                $bilan['erreurs']++;
                FileApercus::noterEchec($this->config, (int) $candidat['piece']->id);
                $bilan['raisons'][] = sprintf('document %d : %s', $candidat['piece']->id, $raison);
            }
        }

        return $bilan;
    }

    /**
     * Ouvre une tâche persistante : le périmètre est figé au lancement, puis `avancer()` traite des
     * tranches bornées. Une pièce disparue en cours de route est comptée dans `ecart`, jamais inventée.
     *
     * @return array<string, mixed>
     */
    public function lancer(string $auteur): array
    {
        $ids = [];
        foreach ($this->candidats() as $id => $candidat) {
            if (!$candidat['deja']) {
                $ids[] = $id;
            }
        }
        $etat = [
            'id' => time(),
            'etat' => $ids === [] ? 'termine' : 'en_cours',
            'lance_par' => $auteur,
            'lance_le' => gmdate(DATE_ATOM),
            'perimetre' => $ids,
            'total' => count($ids),
            'traite' => 0,
            'generes' => 0,
            'deja' => 0,
            'sans_outil' => 0,
            'en_cours' => 0,
            'erreurs' => 0,
            'ecart' => 0,
            'raisons' => [],
        ];
        $this->ecrireEtat($etat);

        return $this->avecRestant($etat);
    }

    /**
     * Avance la tâche d'au plus `$limite` pièces. Rend l'état mis à jour, ou lève une cause nommée si
     * la tâche n'existe pas.
     *
     * @return array<string, mixed>
     */
    public function avancer(int $id, int $limite = 5): array
    {
        $etat = $this->etat();
        if ($etat === null || (int) $etat['id'] !== $id) {
            throw new \RuntimeException('rattrapage des aperçus : tâche ' . $id . ' introuvable');
        }
        if ($etat['etat'] !== 'en_cours') {
            return $etat;
        }
        $limite = max(1, min(50, $limite));
        $perimetre = array_values(array_map('intval', (array) ($etat['perimetre'] ?? [])));
        $debut = (int) $etat['traite'];
        $generateur = new Miniature();
        for ($index = $debut; $index < min($debut + $limite, count($perimetre)); $index++) {
            $document = $perimetre[$index];
            $etat['traite'] = $index + 1;
            $ligne = $this->depot->fiche($document);
            $candidat = $ligne === null ? null : $this->candidat($ligne);
            if ($candidat === null) {
                // Le document a disparu ou n'est plus bureautique : écart, pas une erreur de conversion.
                $etat['ecart']++;
                FileApercus::retirer($this->config, $document);
                continue;
            }
            if ($candidat['deja']) {
                $etat['deja']++;
                FileApercus::retirer($this->config, $document);
                continue;
            }
            $raison = $generateur->genererApercuPdf($candidat['piece'],
                Miniature::cheminApercuPdf($candidat['piece'], $this->cache));
            if ($raison === null) {
                $etat['generes']++;
                FileApercus::retirer($this->config, $document);
            } elseif ($raison === Outils::MSG_LIBREOFFICE) {
                $etat['sans_outil']++;
                $etat['raisons'][] = sprintf('document %d : %s', $document, $raison);
            } elseif ($raison === Outils::MSG_CONVERSION_EN_COURS) {
                $etat['en_cours']++;
                $etat['raisons'][] = sprintf('document %d : %s', $document, $raison);
            } else {
                $etat['erreurs']++;
                FileApercus::noterEchec($this->config, $document);
                $etat['raisons'][] = sprintf('document %d : %s', $document, $raison);
            }
            if (count($etat['raisons']) > 30) {
                $etat['raisons'] = array_slice($etat['raisons'], -30);
            }
        }
        if ((int) $etat['traite'] >= (int) $etat['total']) {
            $etat['etat'] = 'termine';
        }
        $this->ecrireEtat($etat);

        return $this->avecRestant($etat);
    }

    /** @return array<string, mixed>|null la dernière tâche, ou null si aucun lancement */
    public function etat(): ?array
    {
        $fichier = $this->cache . '/' . self::ETAT_FICHIER;
        if (!is_file($fichier)) {
            return null;
        }
        $donnees = json_decode((string) @file_get_contents($fichier), true);
        if (!is_array($donnees)) {
            error_log('[GEDv2 apercu] état de rattrapage illisible : ' . $fichier);

            return null;
        }

        return $this->avecRestant($donnees);
    }

    /**
     * Documents bureautiques vivants, avec leur cache courant ou la pièce prête à convertir.
     *
     * @return array<int, array{deja:bool, piece:Piece}>
     */
    private function candidats(): array
    {
        $candidats = [];
        foreach ($this->depot->lister() as $ligne) {
            if (($ligne['supprime_le'] ?? null) !== null || ($ligne['absent_depuis'] ?? null) !== null) {
                continue;
            }
            $candidat = $this->candidat($ligne);
            if ($candidat !== null) {
                $candidats[(int) $ligne['id']] = $candidat;
            }
        }

        return $candidats;
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array{deja:bool, piece:Piece}|null
     */
    private function candidat(array $ligne): ?array
    {
        $id = (int) ($ligne['id'] ?? 0);
        $chemin = (string) ($ligne['chemin_relatif'] ?? '');
        if ($id < 1 || $chemin === '') {
            return null;
        }
        try {
            $absolu = \Ged\Socle\MultiFichiers::contenu($this->depot->cheminAbsolu($chemin));
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 apercu] document %d : chemin refusé — %s', $id, $e->getMessage()));

            return null;
        }
        $extension = strtolower(pathinfo($absolu, PATHINFO_EXTENSION));
        if (!Source::estBureautique($extension)) {
            return null;
        }
        $meta = $this->meta($ligne);
        $piece = new Piece($id, $absolu, (string) ($meta['titre'] ?? $ligne['titre'] ?? ''),
            'bureautique', $extension, 1, (string) ($ligne['empreinte'] ?? ''));

        return ['deja' => Miniature::apercuPdfExistant($piece, $this->cache) !== null, 'piece' => $piece];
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

    /** @param array<string, mixed> $etat */
    private function ecrireEtat(array $etat): void
    {
        if (!is_dir($this->cache) && !mkdir($this->cache, 0777, true) && !is_dir($this->cache)) {
            throw new \RuntimeException('rattrapage des aperçus : dossier de cache impossible à créer');
        }
        \Ged\Socle\Fichiers::cacher($this->cache);
        $fichier = $this->cache . '/' . self::ETAT_FICHIER;
        $temporaire = $fichier . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporaire, (string) json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false
            || !@rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new \RuntimeException('rattrapage des aperçus : état impossible à enregistrer');
        }
    }

    /**
     * @param array<string, mixed> $etat
     * @return array<string, mixed>
     */
    private function avecRestant(array $etat): array
    {
        $etat['restant'] = max(0, (int) ($etat['total'] ?? 0) - (int) ($etat['traite'] ?? 0));
        $etat['en_file'] = FileApercus::nombre($this->config);

        return $etat;
    }
}
