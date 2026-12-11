<?php

declare(strict_types=1);

namespace Ged\Fiche;

use Ged\Base;
use Ged\Config;
use PDO;
use Throwable;

/**
 * Historique d'un objet : versions archivées et déplacements, lus du FONDS via l'index (le dossier fait
 * foi). Équivalent GEDv2 de `GET /objects/{type}/{objectid}/history` : le plus récent d'abord, chaque
 * entrée venant d'une ligne réelle de `document_versions` ou `document_deplacements` — aucune date ni
 * aucun geste inventé.
 *
 * Une base muette rend une liste vide et TRACE la panne : la fiche dit « aucun déplacement », elle ne
 * tombe jamais en 500.
 */
final class Historique
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param PDO|null $pdo connexion partagée déjà ouverte par l'appelant (`Base::pdo`), ou null pour l'ouvrir.
     *
     * @return list<array{quand:string, quoi:string, nature:string}>
     */
    public function pour(int $idDocument, ?PDO $pdo = null): array
    {
        if ($idDocument < 1) {
            return [];
        }
        if ($pdo === null) {
            try {
                $pdo = Base::pdo($this->config);
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 fiche] historique indisponible (base) pour le document %d : %s', $idDocument, $e->getMessage()));

                return [];
            }
        }

        try {
            $lignes = [];
            foreach ($this->deplacements($pdo, $idDocument) as $deplacement) {
                $lignes[] = $deplacement;
            }
            foreach ($this->versions($pdo, $idDocument) as $version) {
                $lignes[] = $version;
            }
            usort($lignes, static fn (array $a, array $b): int => strcmp($b['quand'], $a['quand']));
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 fiche] historique illisible pour le document %d : %s', $idDocument, $e->getMessage()));

            return [];
        }

        return $lignes;
    }

    /**
     * @return list<array{quand:string, quoi:string, nature:string}>
     */
    private function deplacements(PDO $pdo, int $idDocument): array
    {
        $requete = $pdo->prepare('SELECT chemin_avant, chemin_apres, cause, auteur, date_deplacement'
            . ' FROM document_deplacements WHERE document_id = ?');
        $requete->execute([$idDocument]);

        // Langage courant, jamais de code interne (`mise_a_jour`, `rejeu-ia`…) ni de nom d'archive :
        // « Déplacé de « X » vers « Y » par Marie ». Le constat 5 de la recette lisait du jargon.
        return array_map(static function (array $d): array {
            $auteur = self::auteurLisible((string) ($d['auteur'] ?? ''));
            $quoi = (string) ($d['cause'] ?? '') === 'restauration'
                ? 'Version restaurée' . ($auteur === '' ? '' : ' par ' . $auteur)
                : 'Déplacé de « ' . (string) $d['chemin_avant'] . ' » vers « ' . (string) $d['chemin_apres'] . ' »'
                    . ($auteur === '' ? '' : ' par ' . $auteur);

            return [
                'quand' => (string) $d['date_deplacement'],
                'quoi' => $quoi,
                'nature' => 'deplacement',
            ];
        }, $requete->fetchAll());
    }

    /**
     * @return list<array{quand:string, quoi:string, nature:string}>
     */
    private function versions(PDO $pdo, int $idDocument): array
    {
        $requete = $pdo->prepare('SELECT numero, nom_archive, cree_le FROM document_versions WHERE document_id = ?');
        $requete->execute([$idDocument]);
        $dossier = $this->dossierDuDocument($idDocument);

        return array_map(static function (array $v) use ($dossier): array {
            $archive = $dossier === '' ? '' : VersionMeta::cheminArchive($dossier, (string) $v['nom_archive']);
            $meta = $archive === '' ? [] : VersionMeta::lire($archive);
            $auteur = self::auteurLisible((string) ($meta['auteur'] ?? ''));
            $commentaire = trim((string) ($meta['commentaire'] ?? ''));
            $quoi = 'Version ' . (int) $v['numero'] . ' enregistrée' . ($auteur === '' ? '' : ' par ' . $auteur);
            if ($commentaire !== '') {
                $quoi .= ' — ' . $commentaire;
            }

            return [
                'quand' => (string) $v['cree_le'],
                'quoi' => $quoi,
                'nature' => 'version',
            ];
        }, $requete->fetchAll());
    }

    /** Contenu absolu du document (objet multi-fichiers : sa pièce principale), ou '' si introuvable. */
    private function dossierDuDocument(int $idDocument): string
    {
        try {
            $fiche = (new \Ged\Socle\DepotFichiers($this->config))->fiche($idDocument);
            if ($fiche === null) {
                return '';
            }
            $absolu = (new \Ged\Socle\DepotFichiers($this->config))->cheminAbsolu((string) $fiche['chemin_relatif']);

            return \Ged\Socle\MultiFichiers::contenu($absolu);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 fiche] auteur de version illisible pour le document %d : %s', $idDocument, $e->getMessage()));

            return '';
        }
    }

    /** Un auteur « système » ou vide n'apprend rien à l'utilisateur : on ne l'affiche pas. */
    private static function auteurLisible(string $auteur): string
    {
        $auteur = trim($auteur);
        if ($auteur === '' || in_array(mb_strtolower($auteur), ['systeme', 'système', 'inconnu'], true)) {
            return '';
        }

        return $auteur;
    }
}
