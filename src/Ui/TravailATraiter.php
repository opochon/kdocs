<?php

declare(strict_types=1);

namespace Ged\Ui;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Classement\Seuil;
use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Ui\Maquette\FournisseurWorkflows;
use Ged\Workflows\RepriseDeclenchements;
use PDO;
use Throwable;

/**
 * LISTE UNIQUE « À traiter » : une seule corbeille de travail, une ligne par pièce, jamais deux.
 *
 * Elle réunit ce qui attend une action de l'utilisateur :
 *  - le classement d'une pièce encore `a_controler` : « À valider » (proposition complète : type,
 *    émetteur, date, dossier) ou « À corriger » (date absente, émetteur inconnu, type incertain) ;
 *  - l'étape d'un workflow ouvert : « À approuver » (étape, montant, émetteur, raison lisible).
 *
 * La même vérité sert l'accueil, la page `/a-traiter` et le badge du menu : les compteurs des
 * filtres viennent des lignes elles-mêmes. Une pièce à la fois `a_controler` et porteuse d'une
 * instance ouverte n'apparaît qu'UNE fois (le classement prime, l'étape est rappelée sur la ligne).
 */
final class TravailATraiter
{
    public const TOUT = 'Tout';
    public const A_CLASSER = 'À classer';
    public const A_APPROUVER = 'À approuver';

    /**
     * @param array<string, mixed> $session session du lecteur (utilisateur, compte, permissions)
     * @param list<array<string, mixed>>|null $fichier lignes déjà lues de `ATraiter::resumeFile()`
     * @param list<array<string, mixed>>|null $taches tâches déjà lues (mode enrichi)
     */
    public function __construct(
        private readonly Config $config,
        private readonly array $session,
        private readonly ?PDO $pdo = null,
        private readonly ?array $fichier = null,
        private readonly ?array $taches = null,
    ) {
    }

    /**
     * @param array<string, mixed> $session
     * @param list<array<string, mixed>>|null $fichier
     * @param list<array<string, mixed>>|null $taches
     */
    public static function depuisRacine(
        ?string $racine,
        array $session,
        ?PDO $pdo = null,
        ?array $fichier = null,
        ?array $taches = null,
    ): self {
        $config = new Config($racine ?? dirname(__DIR__, 2));
        if ($pdo === null) {
            try {
                $pdo = \Ged\Base::pdo($config);
            } catch (Throwable) {
                $pdo = null;
            }
        }

        return new self($config, $session, $pdo, $fichier, $taches);
    }

    /**
     * Lignes unifiées et compteurs exacts des filtres. Une seule lecture de chaque source.
     *
     * @return array{
     *   lignes:list<array<string, mixed>>,
     *   comptes:array<string, int>,
     *   total:int,
     *   classer:array<int, array{attente:string, libelle:string, detail:string}>,
     *   approbations:list<array<string, mixed>>
     * }
     */
    public function donnees(): array
    {
        $compte = is_int($this->session['compte'] ?? null) ? (int) $this->session['compte'] : null;
        $administrateur = in_array('*', (array) ($this->session['permissions'] ?? []), true);
        $fichier = $this->fichier ?? $this->lireFichier($compte, $administrateur);
        $taches = $this->taches ?? $this->lireTaches();

        $seuil = Seuil::depuis($this->config);
        $lignes = [];
        $classer = [];
        $indexParDocument = [];
        foreach ($fichier as $ligne) {
            $id = (int) ($ligne['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $unifiee = $this->ligneClassement($ligne, $seuil);
            $indexParDocument[$id] = count($lignes);
            $lignes[] = $unifiee;
            $classer[$id] = [
                'attente' => (string) $unifiee['attente'],
                'libelle' => (string) $unifiee['libelle_attente'],
                'detail' => (string) $unifiee['detail_attente'],
            ];
        }

        $approbations = [];
        $dejaVus = [];
        foreach ($taches as $tache) {
            $documentId = (int) ($tache['document_id'] ?? 0);
            if ($documentId <= 0) {
                continue;
            }
            if (isset($indexParDocument[$documentId])) {
                // Même pièce à classer ET à approuver : UNE seule ligne, le classement prime.
                $index = $indexParDocument[$documentId];
                $etape = trim((string) ($tache['etape_libelle'] ?? ($tache['etape'] ?? '')));
                if ($etape !== '') {
                    $lignes[$index]['aussi_approuver'] = 'Aussi à approuver : ' . $etape;
                }
                continue;
            }
            if (isset($dejaVus[$documentId])) {
                continue; // une ligne par pièce, même avec plusieurs étapes ouvertes
            }
            $dejaVus[$documentId] = true;
            $row = $this->ligneApprobation($tache);
            $lignes[] = $row;
            $approbations[] = $row;
        }

        usort($lignes, static function (array $a, array $b): int {
            $dateA = (string) ($a['date_iso'] ?? '');
            $dateB = (string) ($b['date_iso'] ?? '');
            if ($dateA !== $dateB) {
                if ($dateA === '') {
                    return 1;
                }
                if ($dateB === '') {
                    return -1;
                }

                return $dateA <=> $dateB;
            }
            $famille = ['classer' => 0, 'approuver' => 1];

            return [$famille[(string) ($a['famille'] ?? 'classer')] ?? 2, (int) $a['id']]
                <=> [$famille[(string) ($b['famille'] ?? 'classer')] ?? 2, (int) $b['id']];
        });

        $aClasser = count(array_filter($lignes, static fn (array $l): bool => ($l['famille'] ?? '') === 'classer'));
        $aApprouver = count($lignes) - $aClasser;

        return [
            'lignes' => $lignes,
            'comptes' => [
                self::TOUT => count($lignes),
                self::A_CLASSER => $aClasser,
                self::A_APPROUVER => $aApprouver,
            ],
            'total' => count($lignes),
            'classer' => $classer,
            'approbations' => $approbations,
        ];
    }

    /** Vrai nombre de lignes de la liste unifiée (badge du menu, même valeur que le titre). */
    public function compter(): int
    {
        return $this->donnees()['total'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lireFichier(?int $compte, bool $administrateur): array
    {
        try {
            $service = $this->pdo !== null
                ? new ATraiter($this->config, $this->pdo, new DepotFichiers($this->config), null, $compte, $administrateur)
                : ATraiter::depuisRacine($this->config->racine(), $compte, $administrateur);

            return $service->resumeFile()['lignes'];
        } catch (Throwable $e) {
            error_log('[GEDv2 travail à traiter] file de classement indisponible : ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lireTaches(): array
    {
        try {
            // Reprise additive et idempotente des instances héritées (sans migration numérotée).
            if ($this->pdo !== null) {
                RepriseDeclenchements::appliquer($this->pdo);
            }
            $taches = (new FournisseurWorkflows($this->config->racine()))
                ->tachesDuCompte($this->session, $this->pdo, true);

            return $taches ?? [];
        } catch (Throwable $e) {
            error_log('[GEDv2 travail à traiter] tâches de workflow indisponibles : ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<string, mixed> $ligne ligne de `ATraiter::resumeFile()['lignes']`
     * @return array<string, mixed>
     */
    private function ligneClassement(array $ligne, float $seuil): array
    {
        $id = (int) $ligne['id'];
        $type = trim((string) ($ligne['type'] ?? ''));
        $emetteur = trim((string) ($ligne['emetteur'] ?? ''));
        $dateIso = trim((string) ($ligne['date'] ?? ''));
        $dossier = trim((string) ($ligne['dossier'] ?? ''));
        $titre = (string) ($ligne['titre'] ?? ('Document #' . $id));
        $manques = array_values(array_map('strval', (array) ($ligne['manques'] ?? [])));
        $score = $ligne['score'] ?? null;
        $typeIncertain = $type === '' || (is_numeric($score) && (float) $score < $seuil);

        $raisons = [];
        if (in_array('date', $manques, true)) {
            $raisons[] = 'date absente';
        }
        if (in_array('emetteur', $manques, true)) {
            $raisons[] = 'émetteur inconnu';
        }
        if ($typeIncertain) {
            $raisons[] = 'type incertain';
        }
        $attente = $raisons === [] ? 'a_valider' : 'a_corriger';
        $libelle = $attente === 'a_valider' ? 'À valider' : 'À corriger';
        if ($attente === 'a_valider') {
            $proposes = array_values(array_filter([
                $type,
                $emetteur,
                self::dateCourte($dateIso),
                $dossier,
            ], static fn (string $v): bool => $v !== '' && $v !== '—'));
            $detail = implode(' · ', $proposes);
        } else {
            $detail = 'Ce qui manque : ' . implode(', ', $raisons);
        }

        $montant = isset($ligne['montant']) && is_numeric($ligne['montant']) ? (float) $ligne['montant'] : null;
        $icone = is_array($ligne['icone'] ?? null) ? $ligne['icone'] : IconeType::depuisNom((string) ($ligne['nom'] ?? ''));
        $rendu = is_array($ligne['rendu'] ?? null) ? $ligne['rendu'] : [];

        return [
            'id' => $id,
            'famille' => 'classer',
            'attente' => $attente,
            'libelle_attente' => $libelle,
            'titre' => $titre,
            'icone' => $icone,
            'type' => $type,
            'type_affiche' => $type !== '' ? $type : 'type incertain',
            'emetteur' => $emetteur,
            'emetteur_affiche' => $emetteur !== '' ? $emetteur : 'émetteur inconnu',
            'date' => self::dateCourte($dateIso),
            'date_iso' => preg_match('#^\d{4}-\d{2}-\d{2}$#', $dateIso) === 1 ? $dateIso : '',
            'montant' => $montant === null ? '' : Format::montant($montant) . ' CHF',
            'montant_saisie' => $montant === null ? '' : number_format($montant, 2, '.', ''),
            'dossier' => $dossier,
            'detail_attente' => $detail,
            'manques' => $raisons,
            'workflow' => null,
            'aussi_approuver' => '',
            'valider_url' => '/a-traiter/' . $id . '/valider',
            'champs' => [
                'type' => $type,
                'emetteur' => $emetteur,
                'date' => preg_match('#^\d{4}-\d{2}-\d{2}$#', $dateIso) === 1 ? $dateIso : '',
                'montant' => $montant === null ? '' : number_format($montant, 2, '.', ''),
                'dossier' => $dossier,
                'titre' => $titre,
            ],
            'apercu' => [
                'url' => (string) ($rendu['url'] ?? ''),
                'categorie' => (string) ($rendu['categorie'] ?? ''),
                'pages' => max(1, (int) ($rendu['pages'] ?? 1)),
                'message' => (string) ($rendu['message'] ?? ''),
            ],
            'ouvrir_url' => '/documents/' . $id,
        ];
    }

    /**
     * @param array<string, mixed> $tache tâche enrichie de `FournisseurWorkflows`
     * @return array<string, mixed>
     */
    private function ligneApprobation(array $tache): array
    {
        $id = (int) $tache['document_id'];
        $titre = (string) ($tache['doc'] ?? ('Document #' . $id));
        if (trim($titre) === '') {
            $titre = 'Document #' . $id;
        }
        $emetteur = trim((string) ($tache['emetteur'] ?? ''));
        $type = trim((string) ($tache['type'] ?? ''));
        $dateIso = trim((string) ($tache['date_document'] ?? ''));
        $montant = trim((string) ($tache['montant_affiche'] ?? ''));
        $dossier = trim((string) ($tache['dossier'] ?? ''));
        $circuit = trim((string) ($tache['circuit'] ?? ''));
        $etapeLibelle = trim((string) ($tache['etape_libelle'] ?? ''));
        $etapePosition = max(1, (int) ($tache['etape_position'] ?? 1));
        $etapeTotal = max(1, (int) ($tache['etape_total'] ?? 1));
        $raison = trim((string) ($tache['raison'] ?? ''));
        $etape = trim((string) ($tache['etape'] ?? ''));
        if ($etape === '') {
            $etape = 'Étape ' . $etapePosition . '/' . $etapeTotal . ($etapeLibelle !== '' ? ' : ' . $etapeLibelle : '');
        }
        $detail = $raison !== '' ? $raison : $etape;

        $apercu = ['url' => '', 'categorie' => '', 'pages' => 1, 'message' => ''];
        $relatif = trim((string) ($tache['chemin_relatif'] ?? ''));
        if ($relatif !== '') {
            try {
                $depot = new DepotFichiers($this->config);
                $absolu = $depot->cheminAbsolu($relatif);
                $rendu = Rendu::pour($id, $absolu, [
                    'titre' => $titre,
                    'pages' => 1,
                ]);
                $apercu = [
                    'url' => (string) $rendu['url'],
                    'categorie' => (string) $rendu['categorie'],
                    'pages' => max(1, (int) $rendu['pages']),
                    'message' => (string) $rendu['message'],
                ];
            } catch (Throwable) {
                // Aperçu indisponible : la ligne reste actionnable et le panneau nomme l'absence.
                $apercu['message'] = 'Aperçu indisponible pour ce document.';
            }
        }

        return [
            'id' => $id,
            'famille' => 'approuver',
            'attente' => 'a_approuver',
            'libelle_attente' => 'À approuver',
            'titre' => $titre,
            'icone' => IconeType::depuisNom((string) ($tache['nom'] ?? $relatif)),
            'type' => $type,
            'type_affiche' => $type !== '' ? $type : 'sans type',
            'emetteur' => $emetteur,
            'emetteur_affiche' => $emetteur !== '' ? $emetteur : 'émetteur inconnu',
            'date' => self::dateCourte($dateIso),
            'date_iso' => preg_match('#^\d{4}-\d{2}-\d{2}$#', $dateIso) === 1 ? $dateIso : '',
            'montant' => $montant,
            'montant_saisie' => '',
            'dossier' => $dossier,
            'detail_attente' => $detail,
            'manques' => [],
            'workflow' => [
                'circuit' => $circuit,
                'etape' => $etape,
                'etape_libelle' => $etapeLibelle,
                'etape_position' => $etapePosition,
                'etape_total' => $etapeTotal,
                'raison' => $raison,
                'vers' => (string) ($tache['vers'] ?? ''),
                'vers_refus' => (string) ($tache['vers_refus'] ?? ''),
                'demandeur' => (string) ($tache['demandeur'] ?? ''),
            ],
            'aussi_approuver' => '',
            'valider_url' => '',
            'champs' => [
                'type' => $type,
                'emetteur' => $emetteur,
                'date' => preg_match('#^\d{4}-\d{2}-\d{2}$#', $dateIso) === 1 ? $dateIso : '',
                'montant' => '',
                'dossier' => $dossier,
                'titre' => $titre,
            ],
            'apercu' => $apercu,
            'ouvrir_url' => '/documents/' . $id,
        ];
    }

    private static function dateCourte(string $date): string
    {
        if ($date === '') {
            return '—';
        }
        try {
            return (new DateTimeImmutable($date, new DateTimeZone('Europe/Zurich')))->format('d.m.Y');
        } catch (Throwable) {
            return $date;
        }
    }
}
