<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\EvenementsSources;

/**
 * Fusionne le disque (relevés comparatifs + audit système) et le journal applicatif. Une action faite
 * dans l'application prime sur l'événement disque équivalent : la colonne « Par » dit application,
 * scanner ou corbeille, et l'auteur reste nommé.
 */
final class Fusion
{
    /**
     * Fenêtre courte d'une même opération. Un dépôt écrit trois traces à la même seconde
     * (`depot_document`, `classement_document` initial, `version_creee` v1) : elles sont lues comme
     * un seul geste. Une modification ultérieure, même à 30 s, porte une autre version et reste
     * une ligne distincte.
     */
    private const FENETRE_REGROUPEMENT = 120;

    private readonly string $securite;
    /** @var array<int, string> */
    private array $cheminsDocuments = [];
    /** @var array<string, list<array<string,mixed>>> Mémoire d'une même requête (page + bilan). */
    private array $cacheRetenus = [];

    public function __construct(
        private readonly Config $config,
        private readonly ?Surveillance $surveillance = null,
        private readonly ?DepotInstantanes $depot = null,
        private readonly ?AuditQui $audit = null,
        private readonly ?EvenementsSources $evenementsSources = null,
    ) {
        $this->securite = $config->chemin('SECURITE_DOSSIER', 'var/securite');
    }

    /**
     * @param array{actions?:list<string>|string,qui?:string,par?:string,texte?:string,debut?:string,fin?:string} $filtres
     * @return list<array<string,mixed>>
     */
    public function evenements(array $filtres = [], int $limite = 500): array
    {
        // Décoration APRÈS la coupe : une page de 300 lignes ne fabrique pas 5 000 détails.
        return $this->decorer(array_slice($this->retenus($filtres), 0, max(1, $limite)));
    }

    /**
     * @param array{actions?:list<string>|string,qui?:string,par?:string,texte?:string,debut?:string,fin?:string} $filtres
     * @return array{total:int,suppressions:int,modifications:int,ajouts:int}
     */
    public function resume(array $filtres = []): array
    {
        $tous = array_slice($this->retenus($filtres), 0, 10_000);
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

    /**
     * Événements retenus par les filtres, sans décoration d'affichage : le calcul reste ainsi
     * borné à une seule liste, réutilisée par l'écran (page + bilan) et par l'export CSV.
     *
     * @param array{actions?:list<string>|string,qui?:string,par?:string,texte?:string,debut?:string,fin?:string} $filtres
     * @return list<array<string,mixed>>
     */
    private function retenus(array $filtres): array
    {
        $filtres = $this->normaliserFiltres($filtres);
        $cleCache = json_encode($filtres) ?: '';
        if (isset($this->cacheRetenus[$cleCache])) {
            return $this->cacheRetenus[$cleCache];
        }
        // Les changements hors GED des sources montées (journal de veille persisté en base) sont
        // fusionnés avec la surveillance du fonds : « Qui a fait quoi » montre aussi le qui/certitude.
        $disque = array_merge(
            $this->surveillance?->evenements() ?? [],
            $this->evenementsSources?->pourFusion() ?? [],
        );
        $application = $this->journalApplications();
        $appIndex = [];
        $connus = [];
        $evenements = [];
        foreach ($application as $e) {
            $cle = (string) ($e['chemin'] ?? '') . '|' . (string) ($e['action'] ?? '');
            $appIndex[$cle][] = $this->horodatage($e);
            $connus[$this->cleDedup((string) ($e['chemin'] ?? ''), (string) ($e['action'] ?? ''))][] = $this->horodatage($e);
            $evenements[(string) $e['id']] = $e;
        }
        unset($application);
        foreach ($disque as $e) {
            $cle = (string) ($e['chemin'] ?? '') . '|' . (string) ($e['action'] ?? '');
            $connus[$this->cleDedup((string) ($e['chemin'] ?? ''), (string) ($e['action'] ?? ''))][] = $this->horodatage($e);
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
        unset($disque, $appIndex);
        // Les instantanés applicatifs sont la mémoire des changements faits hors journal applicatif :
        // leurs manifestes successifs produisent les ajouts, modifications, renommages et suppressions
        // que ni `audit.ndjson` ni un relevé de surveillance n'ont vus. Un changement déjà nommé par
        // l'application ou la surveillance dans le MÊME intervalle n'est pas répété.
        if ($this->depot !== null) {
            foreach ((new Differences($this->depot, $this->audit))->evenements($filtres['debut'], $filtres['fin'], 10_000) as $e) {
                if ($this->couvertPar($e, $connus)) {
                    continue;
                }
                $evenements[(string) ($e['id'] ?? hash('sha256', json_encode($e) ?: ''))] = $e;
            }
        }
        unset($connus);
        $evenements = $this->regrouper($evenements);
        $retenus = [];
        foreach ($evenements as $e) {
            if ($this->garde($e, $filtres)) {
                $retenus[] = $e;
            }
        }
        usort($retenus, static fn (array $a, array $b): int => strcmp((string) ($b['quand_iso'] ?? ''), (string) ($a['quand_iso'] ?? '')));

        return $this->cacheRetenus[$cleCache] = $retenus;
    }

    /**
     * Ajoute les champs d'affichage (détail dépliable, nombre de traces regroupées, libellé).
     *
     * @param list<array<string,mixed>> $evenements
     * @return list<array<string,mixed>>
     */
    private function decorer(array $evenements): array
    {
        foreach ($evenements as $rang => $e) {
            $e['details'] = $e['details'] ?? [$this->detail($e)];
            $e['regroupes'] = $e['regroupes'] ?? 1;
            $e['libelle'] = $e['libelle'] ?? $this->libelle($e);
            $evenements[$rang] = $e;
        }

        return $evenements;
    }

    /** @return list<array<string,mixed>> */
    public function journalApplications(): array
    {
        $fichier = $this->securite . '/audit.ndjson';
        if (!is_file($fichier)) {
            return [];
        }
        $lignes = $this->dernieresLignes($fichier, 5000);
        $evenements = [];
        $nombre = count($lignes);
        for ($rang = 0; $rang < $nombre; ++$rang) {
            $ligne = $lignes[$rang];
            unset($lignes[$rang]);   // libère chaque ligne brute au fil de la décodification
            $decode = json_decode($ligne, true);
            unset($ligne);
            if (!is_array($decode)) {
                continue;
            }
            $actionSource = (string) ($decode['action'] ?? '');
            $contexte = is_array($decode['contexte'] ?? null) ? $decode['contexte'] : [];
            $mappe = $this->mapperAction($actionSource, $contexte);
            if ($mappe === null) {
                continue;
            }
            $chemin = (string) ($contexte['chemin'] ?? $contexte['chemin_relatif'] ?? $contexte['nouveau_chemin'] ?? $contexte['ancien_chemin'] ?? '');
            $ancien = trim((string) ($contexte['ancien_chemin'] ?? ''));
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
                'ancien' => $ancien !== '' ? $ancien : null,
                'qui' => $qui,
                'qui_complet' => $qui,
                'par' => $par,
                'par_complet' => $par,
                'source' => $mappe['source'],
                'action_source' => $actionSource,
                // Champs internes au regroupement à la lecture (jamais écrits dans le journal).
                'document' => isset($contexte['document']) ? (int) $contexte['document'] : null,
                'version' => isset($contexte['version']) ? (int) $contexte['version'] : null,
                'numero' => isset($contexte['numero']) ? (int) $contexte['numero'] : null,
                'empreinte' => isset($contexte['empreinte']) ? (string) $contexte['empreinte'] : null,
                'initial' => array_key_exists('initial', $contexte) ? (bool) $contexte['initial'] : null,
                'deplace' => array_key_exists('deplace', $contexte) ? (bool) $contexte['deplace'] : null,
            ];
        }
        usort($evenements, static fn (array $a, array $b): int => strcmp((string) $b['quand_iso'], (string) $a['quand_iso']));

        return $evenements;
    }

    /**
     * Dernières lignes d'un NDJSON en lecture bornée : un journal de production volumineux ne doit
     * jamais être chargé entier en mémoire. La borne est DOUBLE : nombre de lignes ET octets
     * (4 Mo), sans quoi une seule ligne géante ferait lire tout le fichier (lot v5-phpunit-memoire).
     *
     * @return list<string>
     */
    private function dernieresLignes(string $fichier, int $maximum): array
    {
        $poignee = @fopen($fichier, 'rb');
        if ($poignee === false) {
            return [];
        }
        $borneOctets = 4_194_304;
        $position = 0;
        $donnees = '';
        $sauts = 0;
        try {
            fseek($poignee, 0, SEEK_END);
            $position = (int) ftell($poignee);
            $tailleBloc = 262_144;
            while ($position > 0 && $sauts <= $maximum && strlen($donnees) < $borneOctets) {
                $lecture = min($tailleBloc, $position, $borneOctets - strlen($donnees));
                $position -= $lecture;
                fseek($poignee, $position);
                $morceau = fread($poignee, $lecture);
                if ($morceau === false) {
                    break;
                }
                $donnees = $morceau . $donnees;
                $sauts += substr_count($morceau, "\n");
                $tailleBloc = min($tailleBloc * 2, 4_194_304);
            }
        } finally {
            fclose($poignee);
        }
        $lignes = preg_split('/\R/', $donnees) ?: [];
        unset($donnees);
        // Lecture depuis le milieu du fichier : la première ligne peut être tronquée.
        if ($position > 0 && $lignes !== []) {
            array_shift($lignes);
        }
        $lignes = array_values(array_filter($lignes, static fn (string $ligne): bool => trim($ligne) !== ''));

        return array_slice($lignes, -$maximum);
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

    /** Un renommage et un déplacement sont le même geste pour le regroupement des sources. */
    private function cleDedup(string $chemin, string $action): string
    {
        $famille = in_array($action, ['Renommé', 'Déplacé'], true) ? 'deplace' : $action;

        return $chemin . '|' . $famille;
    }

    /**
     * Vrai si un événement applicatif ou de surveillance nomme déjà ce changement dans l'intervalle
     * séparant les deux instantanés comparés.
     *
     * @param array<string,mixed> $difference
     * @param array<string,list<int>> $connus
     */
    private function couvertPar(array $difference, array $connus): bool
    {
        $debut = (int) strtotime((string) ($difference['debut_intervalle'] ?? '')) ?: 0;
        $fin = (int) strtotime((string) ($difference['fin_intervalle'] ?? '')) ?: 0;
        $cle = $this->cleDedup((string) ($difference['chemin'] ?? ''), (string) ($difference['action'] ?? ''));
        foreach ($connus[$cle] ?? [] as $ts) {
            if (($debut <= 0 || $ts >= $debut - 60) && ($fin <= 0 || $ts <= $fin + 300)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Regroupe à la LECTURE les traces d'un même geste. Le journal d'audit n'est ni réécrit ni
     * filtré sur disque : chaque ligne d'origine reste accessible dans `details`.
     *
     * Un dépôt produit `depot_document` + `classement_document` initial + `version_creee` v1, même
     * auteur, même seconde. On ne fusionne que ces conséquences d'un dépôt : une version ultérieure
     * (numero > 1, autre empreinte) reste une ligne distincte.
     *
     * @param array<string,array<string,mixed>> $evenements
     * @return list<array<string,mixed>>
     */
    private function regrouper(array $evenements): array
    {
        $liste = array_values($evenements);
        // Le document indexé est la clé stable : les traces de version n'emportent pas toujours le chemin.
        $parDocument = [];
        foreach ($liste as $rang => $e) {
            $document = (int) ($e['document'] ?? 0);
            if ($document > 0) {
                $parDocument[$document][] = $rang;
            }
        }

        $absorbes = [];
        foreach ($liste as $rang => $lead) {
            if ((string) ($lead['action_source'] ?? '') !== 'depot_document') {
                continue;
            }
            $document = (int) ($lead['document'] ?? 0);
            if ($document <= 0) {
                continue;
            }
            $versionDepot = (int) ($lead['version'] ?? 0);
            $debut = $this->horodatage($lead);
            $groupe = [$rang];
            $empreinte = null;
            foreach ($parDocument[$document] ?? [] as $candidat) {
                if ($candidat === $rang || isset($absorbes[$candidat])) {
                    continue;
                }
                $e = $liste[$candidat];
                if ((string) ($e['qui'] ?? '') !== (string) ($lead['qui'] ?? '')) {
                    continue;
                }
                if (abs($this->horodatage($e) - $debut) > self::FENETRE_REGROUPEMENT) {
                    continue;
                }
                $source = (string) ($e['action_source'] ?? '');
                if ($source === 'classement_document') {
                    if (($e['initial'] ?? false) !== true) {
                        continue;
                    }
                } elseif ($source === 'version_creee') {
                    if ($versionDepot <= 0 || (int) ($e['numero'] ?? 0) !== $versionDepot) {
                        continue;
                    }
                    $empreinteCandidate = (string) ($e['empreinte'] ?? '');
                    if ($empreinteCandidate !== '' && $empreinte !== null && $empreinteCandidate !== $empreinte) {
                        continue;
                    }
                    if ($empreinteCandidate !== '') {
                        $empreinte = $empreinteCandidate;
                    }
                } else {
                    continue;
                }
                $groupe[] = $candidat;
            }
            if (count($groupe) < 2) {
                continue;
            }
            $details = [];
            $dernier = $debut;
            foreach ($groupe as $membre) {
                $details[] = $this->detail($liste[$membre]);
                $dernier = max($dernier, $this->horodatage($liste[$membre]));
            }
            usort($details, static fn (array $a, array $b): int => strcmp((string) $a['quand_iso'], (string) $b['quand_iso']));
            $lead['quand_iso'] = Dates::iso($dernier);
            $lead['quand'] = Dates::afficher($lead['quand_iso']);
            $lead['quand_court'] = Dates::afficherCourt($lead['quand_iso']);
            $lead['details'] = $details;
            $lead['regroupes'] = count($details);
            $lead['empreinte'] = $empreinte ?? ($lead['empreinte'] ?? null);
            $lead['libelle'] = $this->libelle($lead);
            $liste[$rang] = $lead;
            foreach ($groupe as $membre) {
                if ($membre !== $rang) {
                    $absorbes[$membre] = true;
                }
            }
        }

        $sortie = [];
        foreach ($liste as $rang => $e) {
            if (isset($absorbes[$rang])) {
                unset($liste[$rang]);
                continue;
            }
            // La décoration (détail dépliable, libellé) est posée plus tard, sur la page rendue.
            $sortie[] = $e;
            unset($liste[$rang]);
        }

        return $sortie;
    }

    /**
     * @param array<string,mixed> $e
     * @return array<string,mixed>
     */
    private function detail(array $e): array
    {
        return [
            'id' => (string) ($e['id'] ?? ''),
            'quand' => (string) ($e['quand'] ?? ''),
            'quand_iso' => (string) ($e['quand_iso'] ?? ''),
            'action' => (string) ($e['action'] ?? ''),
            'action_source' => (string) ($e['action_source'] ?? ''),
            'qui' => (string) ($e['qui_complet'] ?? $e['qui'] ?? ''),
            'par' => (string) ($e['par'] ?? ''),
            'chemin' => (string) ($e['chemin'] ?? ''),
            'empreinte' => $e['empreinte'] ?? null,
            'ancienne_empreinte' => $e['ancienne_empreinte'] ?? null,
            'qui_certitude' => $e['qui_certitude'] ?? null,
            'qui_source' => $e['qui_source'] ?? null,
        ];
    }

    /**
     * Libellé de ligne : « Ajouté dans <dossier> » pour un dépôt regroupé.
     *
     * @param array<string,mixed> $e
     */
    private function libelle(array $e): string
    {
        $dossier = trim((string) ($e['dossier'] ?? ''));
        $ou = $dossier !== '' ? $dossier : 'Racine';

        return match ((string) ($e['action'] ?? '')) {
            'Ajouté' => 'Ajouté dans ' . $ou,
            'Supprimé' => 'Supprimé de ' . $ou,
            'Renommé', 'Déplacé' => (string) $e['action'] . ' dans ' . $ou,
            default => (string) ($e['action'] ?? '') . ' — ' . $ou,
        };
    }

    /**
     * @param array<string,mixed> $contexte
     * @return array{action:string,par:string,source:string}|null
     */
    private function mapperAction(string $action, array $contexte = []): ?array
    {
        return match ($action) {
            'depot_document' => ['action' => 'Ajouté', 'par' => 'application', 'source' => 'application'],
            'classement_document' => $this->mapperClassement($contexte),
            'version_creee', 'version_restauree', 'restauration_instantane' => ['action' => 'Modifié', 'par' => 'application', 'source' => 'application'],
            'mise_a_la_corbeille', 'corbeille', 'document_supprime' => ['action' => 'Supprimé', 'par' => 'application → corbeille', 'source' => 'corbeille'],
            'restauration', 'restauration_document' => ['action' => 'Ajouté', 'par' => 'application', 'source' => 'application'],
            default => null,
        };
    }

    /**
     * Le classement d'un document dit ce qui a réellement changé : dépôt initial, simple mise à jour
     * de métadonnées, renommage (même dossier) ou déplacement (dossier différent).
     *
     * @param array<string,mixed> $contexte
     * @return array{action:string,par:string,source:string}
     */
    private function mapperClassement(array $contexte): array
    {
        if (($contexte['initial'] ?? false) === true) {
            return ['action' => 'Déplacé', 'par' => 'application', 'source' => 'application'];
        }
        if (($contexte['deplace'] ?? null) === false) {
            return ['action' => 'Modifié', 'par' => 'application', 'source' => 'application'];
        }
        $ancien = trim((string) ($contexte['ancien_chemin'] ?? ''));
        $nouveau = trim((string) ($contexte['nouveau_chemin'] ?? $contexte['chemin'] ?? ''));
        $action = $ancien !== '' && $nouveau !== '' && dirname($ancien) === dirname($nouveau) ? 'Renommé' : 'Déplacé';

        return ['action' => $action, 'par' => 'application', 'source' => 'application'];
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
