<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Base;
use Ged\Config;

/**
 * Fusionne le disque (relevés comparatifs + audit système) et le journal applicatif. Une action faite
 * dans l'application prime sur l'événement disque équivalent : la colonne « Par » dit application,
 * scanner ou corbeille, et l'auteur reste nommé.
 */
final class Fusion
{
    private readonly string $securite;
    /** @var array<int, string> */
    private array $cheminsDocuments = [];

    public function __construct(
        private readonly Config $config,
        private readonly ?Surveillance $surveillance = null,
        private readonly ?DepotInstantanes $depot = null,
    ) {
        $this->securite = $config->chemin('SECURITE_DOSSIER', 'var/securite');
    }

    /**
     * @param array{actions?:list<string>|string,qui?:string,par?:string,texte?:string,debut?:string,fin?:string} $filtres
     * @return list<array<string,mixed>>
     */
    public function evenements(array $filtres = [], int $limite = 500): array
    {
        $disque = $this->surveillance?->evenements() ?? [];
        $application = $this->journalApplications();
        $appIndex = [];
        foreach ($application as $e) {
            $appIndex[(string) ($e['chemin'] ?? '') . '|' . (string) ($e['action'] ?? '')][] = $this->horodatage($e);
        }
        $evenements = [];
        foreach ($application as $e) {
            $evenements[(string) $e['id']] = $e;
        }
        foreach ($disque as $e) {
            $cle = (string) ($e['chemin'] ?? '') . '|' . (string) ($e['action'] ?? '');
            $proche = false;
            foreach ($appIndex[$cle] ?? [] as $ts) {
                if (abs($ts - $this->horodatage($e)) <= 300) {
                    $proche = true;
                    break;
                }
            }
            if ($proche) {
                continue;
            }
            $evenements[(string) ($e['id'] ?? hash('sha256', json_encode($e) ?: ''))] = $e;
        }
        $filtres = $this->normaliserFiltres($filtres);
        $retenus = [];
        foreach ($evenements as $e) {
            if ($this->garde($e, $filtres)) {
                $retenus[] = $e;
            }
        }
        usort($retenus, static fn (array $a, array $b): int => strcmp((string) ($b['quand_iso'] ?? ''), (string) ($a['quand_iso'] ?? '')));

        return array_slice($retenus, 0, max(1, $limite));
    }

    /**
     * @param array{actions?:list<string>|string,qui?:string,par?:string,texte?:string,debut?:string,fin?:string} $filtres
     * @return array{total:int,suppressions:int,modifications:int,ajouts:int}
     */
    public function resume(array $filtres = []): array
    {
        $tous = $this->evenements($filtres, 10_000);
        $suppressions = 0;
        $modifications = 0;
        $ajouts = 0;
        foreach ($tous as $e) {
            match ($e['action'] ?? '') {
                'Supprimé' => ++$suppressions,
                'Ajouté' => ++$ajouts,
                default => ++$modifications,
            };
        }

        return ['total' => count($tous), 'suppressions' => $suppressions, 'modifications' => $modifications, 'ajouts' => $ajouts];
    }

    /** @return list<array<string,mixed>> */
    public function journalApplications(): array
    {
        $fichier = $this->securite . '/audit.ndjson';
        if (!is_file($fichier)) {
            return [];
        }
        $lignes = file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $evenements = [];
        foreach (array_slice($lignes, -5000) as $ligne) {
            $decode = json_decode($ligne, true);
            if (!is_array($decode)) {
                continue;
            }
            $actionSource = (string) ($decode['action'] ?? '');
            $mappe = $this->mapperAction($actionSource);
            if ($mappe === null) {
                continue;
            }
            $contexte = is_array($decode['contexte'] ?? null) ? $decode['contexte'] : [];
            $chemin = (string) ($contexte['chemin'] ?? $contexte['chemin_relatif'] ?? $contexte['nouveau_chemin'] ?? $contexte['ancien_chemin'] ?? '');
            if ($chemin === '' && isset($contexte['document'])) {
                $chemin = $this->cheminDocument((int) $contexte['document']);
            }
            if ($chemin === '' && isset($contexte['document'])) {
                $chemin = 'document #' . (int) $contexte['document'];
            }
            if ($chemin === '') {
                continue;
            }
            $qui = trim((string) ($decode['utilisateur'] ?? ''));
            if ($qui === '' || $qui === 'anonyme') {
                $qui = 'compte inconnu';
            }
            $source = (string) ($contexte['source'] ?? '');
            $par = $mappe['par'];
            if ($mappe['action'] === 'Ajouté' && (stripos($source, 'scan') !== false || stripos($qui, 'scan') !== false)) {
                $par = 'scanner';
            }
            $iso = $this->iso($decode['horodatage'] ?? null);
            if ($iso === '') {
                continue;
            }
            $evenements[] = [
                'id' => substr(hash('sha256', 'app|' . $iso . '|' . $chemin . '|' . $mappe['action'] . '|' . $qui), 0, 24),
                'quand' => Dates::afficher($iso),
                'quand_court' => Dates::afficherCourt($iso),
                'quand_iso' => $iso,
                'chemin' => $chemin,
                'dossier' => str_contains($chemin, '/') ? dirname($chemin) : '',
                'action' => $mappe['action'],
                'ancien' => null,
                'qui' => $qui,
                'qui_complet' => $qui,
                'par' => $par,
                'par_complet' => $par,
                'source' => $mappe['source'],
                'action_source' => $actionSource,
            ];
        }
        usort($evenements, static fn (array $a, array $b): int => strcmp((string) $b['quand_iso'], (string) $a['quand_iso']));

        return $evenements;
    }

    /**
     * Copies disponibles pour un événement : instantanés antérieurs qui contiennent le fichier, puis
     * versions de la GED pour un document indexé. Aucun effacement.
     *
     * @param array<string,mixed> $evenement
     * @return list<array<string,mixed>>
     */
    public function copies(array $evenement): array
    {
        $chemin = (string) ($evenement['chemin'] ?? '');
        if ($chemin === '' || str_starts_with($chemin, 'document #') || $this->depot === null) {
            return $this->versions($chemin);
        }
        $copies = [];
        $tsEvenement = $this->horodatage($evenement);
        $derniere = false;
        foreach ($this->depot->registre() as $entree) {
            $ts = (int) strtotime((string) ($entree['date'] ?? ''));
            if ($ts > 0 && $ts > $tsEvenement + 60) {
                continue;
            }
            try {
                $present = $this->depot->cheminFichier((string) ($entree['id'] ?? ''), $chemin) !== null;
            } catch (\Throwable $e) {
                error_log('[GEDv2 instantanes] copie indisponible pour ' . (string) ($entree['id'] ?? '') . ' : ' . $e->getMessage());
                continue;
            }
            if ($present) {
                $marque = !$derniere && (string) ($evenement['action'] ?? '') === 'Supprimé';
                $copies[] = [
                    'type' => 'instantane',
                    'instantane' => (string) ($entree['id'] ?? ''),
                    'libelle' => 'Instantané ' . (string) ($entree['date_affichage'] ?? Dates::afficher((string) ($entree['date'] ?? ''))),
                    'date' => (string) ($entree['date'] ?? ''),
                    'date_affichage' => (string) ($entree['date_affichage'] ?? ''),
                    'derniere_avant_suppression' => $marque,
                ];
                $derniere = true;
            }
        }

        return array_merge($copies, $this->versions($chemin));
    }

    /** @param list<array<string,mixed>> $evenements */
    public function exportCsv(array $evenements): string
    {
        $flux = fopen('php://temp', 'w+');
        if ($flux === false) {
            throw new ErreurInstantane('export CSV impossible');
        }
        fputcsv($flux, ['Quand', 'Quoi', 'Dossier', 'Action', 'Qui', 'Par'], ';', '"', '\\');
        foreach ($evenements as $e) {
            fputcsv($flux, [
                (string) ($e['quand'] ?? ''),
                (string) ($e['chemin'] ?? ''),
                (string) ($e['dossier'] ?? ''),
                (string) ($e['action'] ?? ''),
                (string) ($e['qui_complet'] ?? $e['qui'] ?? ''),
                (string) ($e['par'] ?? ''),
            ], ';', '"', '\\');
        }
        rewind($flux);
        $csv = stream_get_contents($flux);
        fclose($flux);
        if (!is_string($csv)) {
            throw new ErreurInstantane('export CSV illisible');
        }

        return "\xEF\xBB\xBF" . $csv;
    }

    private function cheminDocument(int $document): string
    {
        if (array_key_exists($document, $this->cheminsDocuments)) {
            return $this->cheminsDocuments[$document];
        }
        try {
            $requete = Base::pdo($this->config)->prepare('SELECT chemin_relatif FROM documents WHERE id = ?');
            $requete->execute([$document]);
            $chemin = (string) ($requete->fetchColumn() ?: '');
        } catch (\Throwable $e) {
            error_log('[GEDv2 instantanes] chemin du document #' . $document . ' indisponible : ' . $e->getMessage());
            $chemin = '';
        }

        return $this->cheminsDocuments[$document] = $chemin;
    }

    /** @param array<string,mixed> $e */
    private function horodatage(array $e): int
    {
        return (int) strtotime((string) ($e['quand_iso'] ?? '')) ?: 0;
    }

    /** @return array{action:string,par:string,source:string}|null */
    private function mapperAction(string $action): ?array
    {
        return match ($action) {
            'depot_document' => ['action' => 'Ajouté', 'par' => 'application', 'source' => 'application'],
            'classement_document' => ['action' => 'Déplacé', 'par' => 'application', 'source' => 'application'],
            'version_creee', 'version_restauree', 'restauration_instantane' => ['action' => 'Modifié', 'par' => 'application', 'source' => 'application'],
            'mise_a_la_corbeille', 'corbeille', 'document_supprime' => ['action' => 'Supprimé', 'par' => 'application → corbeille', 'source' => 'corbeille'],
            'restauration', 'restauration_document' => ['action' => 'Ajouté', 'par' => 'application', 'source' => 'application'],
            default => null,
        };
    }

    private function iso(mixed $valeur): string
    {
        $texte = trim((string) $valeur);
        if ($texte === '') {
            return '';
        }
        $ts = strtotime($texte);

        return $ts === false ? '' : Dates::iso($ts);
    }

    /**
     * @param array<string,mixed> $e
     * @param array{actions:list<string>,qui:string,par:string,texte:string,debut:string,fin:string} $filtres
     */
    private function garde(array $e, array $filtres): bool
    {
        if ($filtres['actions'] !== [] && !in_array((string) ($e['action'] ?? ''), $filtres['actions'], true)) {
            return false;
        }
        if ($filtres['qui'] !== '') {
            $texte = (string) ($e['qui_complet'] ?? $e['qui'] ?? '');
            if (mb_stripos($texte, $filtres['qui']) === false) {
                return false;
            }
        }
        if ($filtres['par'] !== '') {
            $texte = (string) ($e['par'] ?? '') . ' ' . (string) ($e['source'] ?? '');
            if (mb_stripos($texte, $filtres['par']) === false) {
                return false;
            }
        }
        if ($filtres['texte'] !== '') {
            $texte = (string) ($e['chemin'] ?? '') . ' ' . (string) ($e['dossier'] ?? '') . ' ' . (string) ($e['qui_complet'] ?? '');
            if (mb_stripos($texte, $filtres['texte']) === false) {
                return false;
            }
        }
        $jour = Dates::jour((string) ($e['quand_iso'] ?? ''));
        if ($filtres['debut'] !== '' && $jour < $filtres['debut']) {
            return false;
        }
        if ($filtres['fin'] !== '' && $jour > $filtres['fin']) {
            return false;
        }

        return true;
    }

    /**
     * @param array{actions?:list<string>|string,qui?:string,par?:string,texte?:string,debut?:string,fin?:string} $filtres
     * @return array{actions:list<string>,qui:string,par:string,texte:string,debut:string,fin:string}
     */
    private function normaliserFiltres(array $filtres): array
    {
        $actions = $filtres['actions'] ?? [];
        $actions = is_array($actions) ? $actions : [$actions];
        $connues = ['Supprimé', 'Modifié', 'Renommé', 'Déplacé', 'Ajouté'];

        return [
            'actions' => array_values(array_intersect($connues, array_map('strval', $actions))),
            'qui' => trim((string) ($filtres['qui'] ?? '')),
            'par' => trim((string) ($filtres['par'] ?? '')),
            'texte' => trim((string) ($filtres['texte'] ?? '')),
            'debut' => $this->jourValide((string) ($filtres['debut'] ?? '')),
            'fin' => $this->jourValide((string) ($filtres['fin'] ?? '')),
        ];
    }

    private function jourValide(string $jour): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $jour) === 1 ? $jour : '';
    }

    /** @return list<array<string,mixed>> */
    private function versions(string $chemin): array
    {
        if ($chemin === '' || str_starts_with($chemin, 'document #')) {
            return [];
        }
        try {
            $requete = Base::pdo($this->config)->prepare('SELECT d.id AS document_id, d.titre, v.numero, v.cree_le, v.taille
                FROM documents d JOIN document_versions v ON v.document_id = d.id
                WHERE d.chemin_relatif = ? ORDER BY v.numero DESC LIMIT 10');
            $requete->execute([$chemin]);
            $lignes = $requete->fetchAll();
        } catch (\Throwable $e) {
            error_log('[GEDv2 instantanes] versions GED indisponibles pour ' . $chemin . ' : ' . $e->getMessage());

            return [];
        }
        $versions = [];
        foreach ($lignes as $ligne) {
            $versions[] = [
                'type' => 'version',
                'document' => (int) ($ligne['document_id'] ?? 0),
                'numero' => (int) ($ligne['numero'] ?? 0),
                'libelle' => 'Version ' . (int) ($ligne['numero'] ?? 0) . ' dans la GED — ' . Dates::afficherBase((string) ($ligne['cree_le'] ?? '')),
                'date' => (string) ($ligne['cree_le'] ?? ''),
                'date_affichage' => Dates::afficherBase((string) ($ligne['cree_le'] ?? '')),
                'taille' => (int) ($ligne['taille'] ?? 0),
                'titre' => (string) ($ligne['titre'] ?? ''),
            ];
        }

        return $versions;
    }
}
