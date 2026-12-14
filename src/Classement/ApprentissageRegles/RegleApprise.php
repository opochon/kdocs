<?php

declare(strict_types=1);

namespace Ged\Classement\ApprentissageRegles;

use Ged\Classement\Correspondance;
use Ged\Classement\Correspondances;
use Ged\Classement\Regles;
use Ged\Workflows\Conditions;

/**
 * Modèle d'une règle de rangement APPRISE depuis une arborescence existante.
 *
 * La forme réutilise le modèle de règles existant (Paperless : déclencheur → conditions → actions) :
 * - `declencheur` : `document_depose` (une pièce qui arrive dans « À traiter ») ;
 * - `conditions`  : liste `{champ, operateur, valeur}` évaluée par le moteur de conditions des
 *   workflows (`Ged\Workflows\Conditions`), champs `type` et `emetteur` ;
 * - `actions`     : liste `{champ, valeur}` de rangement (`dossier`, `type`, `etiquettes`).
 *
 * Une règle validée par un humain est convertie en règles `Correspondances` réelles (le fichier
 * `.ged/correspondances.json` fait foi), seules règles effectivement appliquées au classement et à
 * la ré-proposition des pièces « À traiter ». Rien n'est déplacé par ce modèle.
 */
final class RegleApprise
{
    public const DECLENCHEUR = 'document_depose';

    /** @var list<string> */
    public const CHAMPS_CONDITION = ['type', 'emetteur'];

    /** @var list<string> */
    public const CHAMPS_ACTION = ['dossier', 'type', 'etiquettes'];

    /** @var list<string> */
    public const ETATS = ['proposee', 'validee', 'refusee'];

    /** Libellés français des champs de condition/action. */
    private const LIBELLES = [
        'type' => 'type', 'emetteur' => 'émetteur', 'dossier' => 'dossier',
        'etiquettes' => 'étiquette',
    ];

    /**
     * Normalise une règle apprise, qu'elle vienne de l'analyseur, du registre ou d'une modification
     * humaine. Rend `null` si elle n'a aucune condition ou aucune action exploitable : une règle qui
     * ne correspondrait à rien serait un échec silencieux.
     *
     * @param array<string, mixed> $regle
     * @return array{id:string, nom:string, etat:string, declencheur:string,
     *               conditions:list<array{champ:string, operateur:string, valeur:string}>,
     *               actions:list<array{champ:string, valeur:string}>, confirmations:int,
     *               contre_exemples:list<array{chemin:string, motif:string}>, contre_exemples_nombre:int,
     *               exemples_confirmations:list<string>, fiabilite:float, source:string, groupe:string,
     *               dossier_analyse:string, cree_le:string, maj_le:string, auteur:string,
     *               validee_le:string, refusee_le:string, modifiee:bool, modifiee_le:string,
     *               signature_origine:string, correspondances_ids:list<string>}|null
     */
    public static function normaliser(array $regle, ?string $idImpose = null): ?array
    {
        $conditionsBrutes = is_array($regle['conditions'] ?? null) ? $regle['conditions'] : [];
        $parChamp = [];
        foreach ($conditionsBrutes as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $champ = trim((string) ($condition['champ'] ?? ''));
            $valeur = trim((string) ($condition['valeur'] ?? ''));
            if (in_array($champ, self::CHAMPS_CONDITION, true) && $valeur !== '') {
                $parChamp[$champ] = $valeur;
            }
        }
        $conditions = [];
        foreach (self::CHAMPS_CONDITION as $champ) {
            if (isset($parChamp[$champ])) {
                $conditions[] = ['champ' => $champ, 'operateur' => 'egal', 'valeur' => $parChamp[$champ]];
            }
        }

        $actionsBrutes = is_array($regle['actions'] ?? null) ? $regle['actions'] : [];
        $actions = [];
        $vues = [];
        foreach ($actionsBrutes as $action) {
            if (!is_array($action)) {
                continue;
            }
            $champ = trim((string) ($action['champ'] ?? ''));
            $valeur = trim((string) ($action['valeur'] ?? ''));
            if (!in_array($champ, self::CHAMPS_ACTION, true) || $valeur === '') {
                continue;
            }
            if ($champ === 'dossier') {
                $valeur = self::dossierPropre($valeur);
                if ($valeur === '') {
                    continue;
                }
            }
            $cle = $champ . '|' . mb_strtolower($valeur, 'UTF-8');
            if (isset($vues[$cle])) {
                continue;
            }
            $vues[$cle] = true;
            $actions[] = ['champ' => $champ, 'valeur' => $valeur];
        }
        if ($conditions === [] || $actions === []) {
            return null;
        }

        $provisoire = ['conditions' => $conditions, 'actions' => $actions];
        $signature = self::signature($provisoire);
        $id = $idImpose ?? trim((string) ($regle['id'] ?? ''));
        if ($id === '') {
            $id = substr(hash('sha256', $signature), 0, 16);
        }
        $nom = trim((string) ($regle['nom'] ?? ''));
        if ($nom === '') {
            $nom = self::nomParDefaut($conditions, $actions);
        }
        $etat = trim((string) ($regle['etat'] ?? 'proposee'));
        if (!in_array($etat, self::ETATS, true)) {
            $etat = 'proposee';
        }

        $contre = [];
        foreach ((array) ($regle['contre_exemples'] ?? []) as $exemple) {
            if (!is_array($exemple)) {
                continue;
            }
            $chemin = trim((string) ($exemple['chemin'] ?? ''));
            $motif = trim((string) ($exemple['motif'] ?? ''));
            if ($chemin !== '' || $motif !== '') {
                $contre[] = ['chemin' => $chemin, 'motif' => $motif];
            }
        }
        $confirmations = max(0, (int) ($regle['confirmations'] ?? 0));
        $contreNombre = max(count($contre), max(0, (int) ($regle['contre_exemples_nombre'] ?? 0)));
        $fiabilite = isset($regle['fiabilite']) && is_numeric($regle['fiabilite'])
            ? max(0.0, min(1.0, (float) $regle['fiabilite']))
            : ($confirmations + $contreNombre > 0 ? round($confirmations / ($confirmations + $contreNombre), 2) : 0.0);

        $exemples = [];
        foreach ((array) ($regle['exemples_confirmations'] ?? []) as $exemple) {
            $exemple = trim((string) $exemple);
            if ($exemple !== '') {
                $exemples[] = $exemple;
            }
        }
        $source = trim((string) ($regle['source'] ?? 'statistique'));
        if (!in_array($source, ['statistique', 'statistique+ia'], true)) {
            $source = 'statistique';
        }
        $signatureOrigine = trim((string) ($regle['signature_origine'] ?? ''));
        if ($signatureOrigine === '') {
            $signatureOrigine = $signature;
        }
        $idsCorrespondances = [];
        foreach ((array) ($regle['correspondances_ids'] ?? []) as $correspondanceId) {
            $correspondanceId = trim((string) $correspondanceId);
            if ($correspondanceId !== '' && !in_array($correspondanceId, $idsCorrespondances, true)) {
                $idsCorrespondances[] = $correspondanceId;
            }
        }

        return [
            'id' => $id,
            'nom' => mb_substr($nom, 0, 180),
            'etat' => $etat,
            'declencheur' => self::DECLENCHEUR,
            'conditions' => $conditions,
            'actions' => $actions,
            'confirmations' => $confirmations,
            'contre_exemples' => $contre,
            'contre_exemples_nombre' => $contreNombre,
            'exemples_confirmations' => $exemples,
            'fiabilite' => round($fiabilite, 2),
            'source' => $source,
            'groupe' => trim((string) ($regle['groupe'] ?? '')),
            'dossier_analyse' => trim(str_replace('\\', '/', (string) ($regle['dossier_analyse'] ?? ''))),
            'cree_le' => trim((string) ($regle['cree_le'] ?? '')),
            'maj_le' => trim((string) ($regle['maj_le'] ?? '')),
            'auteur' => trim((string) ($regle['auteur'] ?? '')),
            'validee_le' => trim((string) ($regle['validee_le'] ?? '')),
            'refusee_le' => trim((string) ($regle['refusee_le'] ?? '')),
            'modifiee' => (bool) ($regle['modifiee'] ?? false),
            'modifiee_le' => trim((string) ($regle['modifiee_le'] ?? '')),
            'signature_origine' => $signatureOrigine,
            'correspondances_ids' => $idsCorrespondances,
        ];
    }

    /**
     * Signature stable d'une règle : conditions et actions normalisées, dans un ordre fixe. Sert à
     * reconnaître la même règle d'une analyse à l'autre sans jamais écraser une décision humaine.
     *
     * @param array<string, mixed> $regle
     */
    public static function signature(array $regle): string
    {
        $conditions = [];
        foreach ((array) ($regle['conditions'] ?? []) as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $champ = trim((string) ($condition['champ'] ?? ''));
            $valeur = trim((string) ($condition['valeur'] ?? ''));
            if ($champ !== '' && $valeur !== '') {
                $conditions[$champ] = $champ . '=' . Regles::normaliser($valeur);
            }
        }
        ksort($conditions);
        $actions = [];
        foreach ((array) ($regle['actions'] ?? []) as $action) {
            if (!is_array($action)) {
                continue;
            }
            $champ = trim((string) ($action['champ'] ?? ''));
            $valeur = trim((string) ($action['valeur'] ?? ''));
            if ($champ !== '' && $valeur !== '') {
                $actions[] = $champ . '=' . mb_strtolower(str_replace('\\', '/', $valeur), 'UTF-8');
            }
        }
        sort($actions);

        return implode(';', array_values($conditions)) . '|' . implode(';', $actions);
    }

    /**
     * Évalue les conditions d'une règle apprise avec le moteur de conditions des workflows.
     *
     * @param array<string, mixed> $regle
     * @param array<string, mixed> $contexte type, emetteur, texte…
     */
    public static function correspond(array $regle, array $contexte): bool
    {
        return Conditions::satisfaites((array) ($regle['conditions'] ?? []), $contexte);
    }

    /**
     * @param array<string, mixed> $regle
     */
    public static function condition(array $regle, string $champ): string
    {
        foreach ((array) ($regle['conditions'] ?? []) as $condition) {
            if (is_array($condition) && (string) ($condition['champ'] ?? '') === $champ) {
                return trim((string) ($condition['valeur'] ?? ''));
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $regle
     */
    public static function actionDossier(array $regle): string
    {
        foreach ((array) ($regle['actions'] ?? []) as $action) {
            if (is_array($action) && (string) ($action['champ'] ?? '') === 'dossier') {
                return trim((string) ($action['valeur'] ?? ''));
            }
        }

        return '';
    }

    /**
     * @param list<array<string, mixed>> $conditions
     */
    public static function libelleConditions(array $conditions): string
    {
        $parties = [];
        foreach ($conditions as $condition) {
            $champ = (string) ($condition['champ'] ?? '');
            $valeur = trim((string) ($condition['valeur'] ?? ''));
            if ($valeur === '') {
                continue;
            }
            $parties[] = (self::LIBELLES[$champ] ?? $champ) . ' = ' . $valeur;
        }

        return $parties !== [] ? implode(' ET ', $parties) : 'toute pièce';
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    public static function libelleActions(array $actions): string
    {
        $parties = [];
        foreach ($actions as $action) {
            $champ = (string) ($action['champ'] ?? '');
            $valeur = trim((string) ($action['valeur'] ?? ''));
            if ($valeur === '') {
                continue;
            }
            if ($champ === 'dossier') {
                $parties[] = 'dossier ' . $valeur;
            } elseif ($champ === 'etiquettes') {
                $parties[] = 'étiquette « ' . $valeur . ' »';
            } else {
                $parties[] = $champ . ' = ' . $valeur;
            }
        }

        return $parties !== [] ? implode(' ET ', $parties) : 'aucune action';
    }

    /**
     * @param list<array<string, mixed>> $conditions
     * @param list<array<string, mixed>> $actions
     */
    public static function nomParDefaut(array $conditions, array $actions): string
    {
        $type = '';
        $emetteur = '';
        foreach ($conditions as $condition) {
            if (($condition['champ'] ?? '') === 'type') {
                $type = trim((string) ($condition['valeur'] ?? ''));
            } elseif (($condition['champ'] ?? '') === 'emetteur') {
                $emetteur = trim((string) ($condition['valeur'] ?? ''));
            }
        }
        $sujet = trim(implode(' ', array_filter([$type, $emetteur !== '' ? '— ' . $emetteur : ''])));
        if ($sujet === '') {
            $sujet = 'Règle apprise';
        }
        $cible = '';
        foreach ($actions as $action) {
            if (($action['champ'] ?? '') === 'dossier') {
                $cible = trim((string) ($action['valeur'] ?? ''));
                break;
            }
        }

        return $cible !== '' ? $sujet . ' → ' . $cible : $sujet;
    }

    /**
     * Convertit une règle apprise en règles `Correspondances` réelles (une par action). Les
     * conditions deviennent `condition_type` et `emetteur`, le motif textuel reste vide : la règle
     * s'applique dès que la pièce porte le type et l'émetteur prévus.
     *
     * @param array<string, mixed> $regle
     * @return list<array<string, mixed>>
     */
    public static function correspondances(array $regle, string $auteur): array
    {
        $conditions = is_array($regle['conditions'] ?? null) ? $regle['conditions'] : [];
        $conditionType = '';
        $conditionEmetteur = '';
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $champ = (string) ($condition['champ'] ?? '');
            $valeur = trim((string) ($condition['valeur'] ?? ''));
            if ($champ === 'type') {
                $conditionType = $valeur;
            } elseif ($champ === 'emetteur') {
                $conditionEmetteur = $valeur;
            }
        }
        $auteur = trim($auteur) !== '' ? trim($auteur) : 'systeme';
        $creeLe = trim((string) ($regle['cree_le'] ?? ''));
        if ($creeLe === '') {
            $creeLe = gmdate(DATE_ATOM);
        }
        $resultat = [];
        foreach ((array) ($regle['actions'] ?? []) as $action) {
            if (!is_array($action)) {
                continue;
            }
            $champ = trim((string) ($action['champ'] ?? ''));
            $valeur = trim((string) ($action['valeur'] ?? ''));
            if (!in_array($champ, Correspondances::CHAMPS, true) || $valeur === '') {
                continue;
            }
            $resultat[] = [
                'champ' => $champ,
                'algorithme' => Correspondance::LITTERAL,
                'motif' => '',
                'valeur' => $valeur,
                'insensible' => true,
                'emetteur' => $conditionEmetteur,
                'condition_type' => $conditionType,
                'action' => Correspondances::AJOUTER,
                'auteur' => $auteur,
                'cree_le' => $creeLe,
            ];
        }

        return $resultat;
    }

    /** Un dossier de rangement relatif, sans `..` ni chemin absolu, avec le marqueur `{année}` admis. */
    public static function dossierValide(string $dossier): bool
    {
        $dossier = trim(str_replace('\\', '/', $dossier), '/');
        if ($dossier === '' || mb_strlen($dossier) > 512 || str_contains($dossier, "\0")
            || preg_match('#^[A-Za-z]:#', $dossier) === 1) {
            return false;
        }
        foreach (explode('/', $dossier) as $segment) {
            if ($segment === '..' || $segment === '.') {
                return false;
            }
        }

        return true;
    }

    /** Nettoie un dossier saisi : séparateurs `/`, segments vides retirés. Vide si invalide. */
    public static function dossierPropre(string $dossier): string
    {
        $dossier = trim(str_replace('\\', '/', $dossier));
        if (!self::dossierValide($dossier)) {
            return '';
        }
        $segments = [];
        foreach (explode('/', trim($dossier, '/')) as $segment) {
            $segment = trim($segment);
            if ($segment !== '') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }
}
