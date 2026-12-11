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

        // Langage courant, jamais de code interne (`mise_a_jour`, `rejeu-ia`…), de chemin brut
        // (`2024/Facture/…`) ni de nom d'archive : « Déplacé de « 2024 › Facture » vers « … » par
        // Alice ». Le constat 5 de la recette lisait du jargon et des chemins techniques.
        return array_map(function (array $d): array {
            $auteur = self::auteurLisible((string) ($d['auteur'] ?? ''));
            $quoi = (string) ($d['cause'] ?? '') === 'restauration'
                ? 'Version restaurée' . ($auteur === '' ? '' : ' par ' . $auteur)
                : 'Déplacé de « ' . self::dossierLisible((string) $d['chemin_avant']) . ' » vers « '
                    . self::dossierLisible((string) $d['chemin_apres']) . ' »'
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

    /** @var list<string> Comptes de service : ils n'apprennent rien à l'utilisateur, on ne les affiche pas. */
    private const AUTEURS_TECHNIQUES = ['systeme', 'système', 'system', 'inconnu', 'inconnue',
        'ingestion', 'lecture-bureautique', 'reclassement', 'rattrapage', 'tache', 'tâche', 'batch',
        'cron', 'worker', 'scheduler', 'migration', 'veille', 'installateur', 'api', 'webhook',
        'serveur', 'agent', 'automate', 'noreply', 'no-reply'];

    /**
     * Nom de PERSONNE affiché dans l'activité : un identifiant de compte devient un nom lisible
     * (« alice@exemple.test » → « Alice »), un compte technique n'est jamais montré (la ligne dit
     * simplement le geste, sans « par reclassement-12h15 »).
     */
    private static function auteurLisible(string $auteur): string
    {
        $auteur = trim($auteur);
        $plie = mb_strtolower($auteur, 'UTF-8');
        if ($auteur === '' || in_array($plie, self::AUTEURS_TECHNIQUES, true)
            || str_starts_with($plie, 'reclassement-') || str_starts_with($plie, 'tache-')
            || preg_match('/^(?:svc|service|compte|bot)[-_.:]/u', $plie) === 1) {
            return '';
        }
        if (str_contains($auteur, '@')) {
            $local = trim((string) strstr($auteur, '@', true));
            $local = trim((string) preg_replace('/[._-]+/u', ' ', $local));
            if ($local === '') {
                return '';
            }

            return mb_convert_case($local, MB_CASE_TITLE, 'UTF-8');
        }

        return $auteur;
    }

    /**
     * Dossier lisible depuis un chemin de fichier : « 2024/Facture/Acme/facture.pdf » devient
     * « 2024 › Facture › Acme ». Le nom du fichier n'est jamais montré et aucun chemin brut ne sort.
     */
    private static function dossierLisible(string $chemin): string
    {
        $morceaux = array_values(array_filter(
            array_map('trim', explode('/', str_replace('\\', '/', trim($chemin)))),
            static fn (string $morceau): bool => $morceau !== '',
        ));
        if ($morceaux === []) {
            return '—';
        }
        if (count($morceaux) > 1) {
            array_pop($morceaux);   // le dernier segment est le fichier, pas le dossier
        } elseif (str_contains($morceaux[0], '.')) {
            return '—';             // fichier à la racine : il n'y a aucun dossier à nommer
        }
        foreach ($morceaux as $index => $morceau) {
            $morceaux[$index] = trim(str_replace('_', ' ', rawurldecode($morceau)));
        }

        return implode(' › ', $morceaux);
    }
}
