<?php

declare(strict_types=1);

namespace Ged\Classement\ApprentissageRegles;

use Ged\Classement\Correspondances;
use Ged\Classement\Reproposition;
use Ged\Config;
use Ged\Socle\Emetteurs;
use Ged\Ui\Horodatage;
use PDO;
use RuntimeException;

/**
 * Orchestrateur de l'apprentissage du classement depuis l'arborescence :
 * 1. lance l'analyse en lecture seule et range les candidates dans `.ged/apprentissage.json` ;
 * 2. fait nommer par l'IA FACULTATIVE les seuls groupes non tranchés (aucun appel sans configuration) ;
 * 3. Valider / Modifier / Refuser une règle apprise (jamais de suppression) ;
 * 4. une règle validée devient une `Correspondances` réelle, puis les pièces encore dans « À traiter »
 *    sont ré-proposées SANS être déplacées.
 */
final class Service
{
    private readonly Analyseur $analyseur;
    private readonly AssistantIa $ia;
    private readonly DepotRegles $depot;
    private readonly Correspondances $correspondances;
    private readonly ?Reproposition $reproposition;

    public function __construct(
        private readonly Config $config,
        ?PDO $pdo = null,
        ?Analyseur $analyseur = null,
        ?AssistantIa $ia = null,
        ?DepotRegles $depot = null,
        ?Correspondances $correspondances = null,
        ?Reproposition $reproposition = null,
    ) {
        $this->analyseur = $analyseur ?? new Analyseur($config, $pdo);
        $this->ia = $ia ?? AssistantIa::depuisConfig($config);
        $this->depot = $depot ?? new DepotRegles($config);
        $this->correspondances = $correspondances ?? new Correspondances($config);
        $this->reproposition = $reproposition ?? ($pdo !== null ? new Reproposition($config, $pdo) : null);
    }

    /**
     * @return array{regles:list<array<string, mixed>>, derniere_analyse:array<string, mixed>,
     *               groupements:list<array<string, mixed>>, ia:array{configuree:bool, modele:string}}
     */
    public function donnees(): array
    {
        $etat = $this->depot->lire();
        $derniere = $etat['derniere_analyse'];
        if (isset($derniere['le']) && is_string($derniere['le'])) {
            $derniere['le_affiche'] = Horodatage::afficherCourt($derniere['le']);
        }

        return [
            'regles' => $this->reglesLisibles($etat['regles']),
            'derniere_analyse' => $derniere,
            'groupements' => $this->groupementsLisibles($etat['groupements']),
            'ia' => ['configuree' => $this->ia->disponible(), 'modele' => $this->ia->disponible() ? $this->ia->modele() : ''],
        ];
    }

    /**
     * Lance l'analyse d'un dossier du fonds (relatif ; vide = racine) et fusionne les candidates.
     *
     * @return array{analyse:array<string, mixed>, regles:list<array<string, mixed>>,
     *               derniere_analyse:array<string, mixed>, groupements:list<array<string, mixed>>,
     *               ia:array{configuree:bool, utilisee:bool, modele:string}}
     */
    public function analyser(string $dossier, string $auteur, ?int $sourceId = null): array
    {
        $resultat = $this->analyseur->analyser($dossier, $sourceId);
        $groupements = $resultat['groupements'];
        $libelles = [];
        if ($groupements !== [] && $this->ia->disponible()) {
            $libelles = $this->ia->nommerGroupes($groupements);
            foreach ($groupements as $index => $groupe) {
                $cle = trim((string) ($groupe['cle'] ?? ''));
                if ($cle !== '' && isset($libelles[$cle])) {
                    $groupements[$index]['libelle'] = $libelles[$cle];
                    $groupements[$index]['source'] = 'ia';
                }
            }
        }
        $ia = [
            'configuree' => $this->ia->disponible(),
            'utilisee' => $this->ia->appels() > 0,
            'modele' => $this->ia->disponible() ? $this->ia->modele() : '',
        ];
        $meta = [
            'dossier' => (string) $resultat['dossier'],
            'source_id' => $sourceId !== null && $sourceId > 1 ? $sourceId : 1,
            'le' => (string) $resultat['le'],
            'pieces' => (int) $resultat['pieces'],
            'pieces_ignorees' => (int) $resultat['pieces_ignorees'],
            'tronque' => (bool) $resultat['tronque'],
            'candidates' => count($resultat['regles']),
            'ia' => $ia,
        ];
        $regles = $this->depot->enregistrerAnalyse($resultat['regles'], $meta, $groupements);
        $analyse = $resultat;
        $analyse['groupements'] = $groupements;
        $analyse['ia'] = $ia;

        return [
            'analyse' => $analyse,
            'regles' => $this->reglesLisibles($regles),
            'derniere_analyse' => $meta + ['le_affiche' => Horodatage::afficherCourt((string) $resultat['le'])],
            'groupements' => $this->groupementsLisibles($groupements),
            'ia' => $ia,
        ];
    }

    /**
     * Valide une règle apprise : elle devient une (ou plusieurs) correspondance(s) réelle(s) et les
     * pièces « À traiter » sont ré-proposées sans être déplacées.
     *
     * @return array{regle:array<string, mixed>, reproposees:int}
     */
    public function valider(string $id, string $auteur): array
    {
        $regle = $this->depot->trouver($id);
        if ($regle === null) {
            throw new RuntimeException("règle apprise $id introuvable");
        }
        $auteur = self::auteur($auteur);
        $regle['etat'] = 'validee';
        $regle['auteur'] = $auteur;
        $regle['validee_le'] = gmdate(DATE_ATOM);
        $regle['refusee_le'] = '';
        $regle['correspondances_ids'] = $this->synchroniserCorrespondances($regle, $auteur);
        $this->memoriserEmetteurs($regle);
        $enregistree = $this->depot->enregistrer($regle);
        $reproposees = $this->reproposer($auteur);

        return ['regle' => $enregistree, 'reproposees' => $reproposees];
    }

    /**
     * Une règle apprise nomme un émetteur : son canon est mémorisé tel quel (forme sociale comprise)
     * pour que les pièces suivantes convergent vers le même dossier quel que soit l'OCR/IA.
     *
     * @param array<string, mixed> $regle
     */
    private function memoriserEmetteurs(array $regle): void
    {
        $emetteurs = new Emetteurs($this->config);
        foreach ((array) ($regle['conditions'] ?? []) as $condition) {
            if (!is_array($condition) || (string) ($condition['champ'] ?? '') !== 'emetteur') {
                continue;
            }
            $nom = trim((string) ($condition['valeur'] ?? ''));
            if ($nom === '') {
                continue;
            }
            try {
                $emetteurs->memoriser($nom);
            } catch (\Throwable $e) {
                error_log('apprentissage : émetteur non mémorisé — ' . $e->getMessage());
            }
        }
    }

    /**
     * Modifie une règle apprise (nom, conditions type/émetteur, dossier cible). Une règle déjà
     * validée met à jour sa correspondance réelle ; une règle proposée reste proposée.
     *
     * @param array<string, mixed> $changements
     * @return array{regle:array<string, mixed>, reproposees:int}
     */
    public function modifier(string $id, array $changements, string $auteur): array
    {
        $regle = $this->depot->trouver($id);
        if ($regle === null) {
            throw new RuntimeException("règle apprise $id introuvable");
        }
        $auteur = self::auteur($auteur);
        $conditions = $this->conditionsModifiees($regle, $changements);
        $actions = $this->actionsModifiees($regle, $changements);
        if ($conditions === []) {
            throw new RuntimeException('règle refusée : au moins une condition (type ou émetteur) est requise');
        }
        if ($actions === []) {
            throw new RuntimeException('règle refusée : au moins une action de rangement est requise');
        }
        if (array_key_exists('action_dossier', $changements)) {
            $dossier = trim((string) $changements['action_dossier']);
            if ($dossier !== '' && !RegleApprise::dossierValide($dossier)) {
                throw new RuntimeException('règle refusée : dossier invalide (chemin relatif sans « .. » attendu)');
            }
        }
        $modifiee = $regle;
        $modifiee['conditions'] = $conditions;
        $modifiee['actions'] = $actions;
        if (array_key_exists('nom', $changements)) {
            $modifiee['nom'] = trim((string) $changements['nom']);
        }
        $modifiee['modifiee'] = true;
        $modifiee['modifiee_le'] = gmdate(DATE_ATOM);
        $modifiee['auteur'] = $auteur;
        $propre = RegleApprise::normaliser($modifiee, $id);
        if ($propre === null) {
            throw new RuntimeException('règle refusée : conditions ou actions invalides');
        }
        $reproposees = 0;
        if ($propre['etat'] === 'validee') {
            $propre['correspondances_ids'] = $this->synchroniserCorrespondances($propre, $auteur);
            $this->memoriserEmetteurs($propre);
        }
        $enregistree = $this->depot->enregistrer($propre);
        if ($propre['etat'] === 'validee') {
            $reproposees = $this->reproposer($auteur);
        }

        return ['regle' => $enregistree, 'reproposees' => $reproposees];
    }

    /**
     * Refuse une règle apprise. Elle n'est jamais supprimée ; si elle était validée, ses
     * correspondances sont désactivées avec date et auteur.
     *
     * @return array<string, mixed>
     */
    public function refuser(string $id, string $auteur): array
    {
        $regle = $this->depot->trouver($id);
        if ($regle === null) {
            throw new RuntimeException("règle apprise $id introuvable");
        }
        $auteur = self::auteur($auteur);
        if ($regle['etat'] === 'validee') {
            foreach ((array) $regle['correspondances_ids'] as $correspondanceId) {
                $correspondanceId = trim((string) $correspondanceId);
                if ($correspondanceId !== '' && $this->correspondances->trouver($correspondanceId) !== null) {
                    $this->correspondances->desactiver($correspondanceId, $auteur);
                }
            }
        }
        $regle['etat'] = 'refusee';
        $regle['auteur'] = $auteur;
        $regle['refusee_le'] = gmdate(DATE_ATOM);

        return $this->depot->enregistrer($regle);
    }

    /**
     * @param array<string, mixed> $regle
     * @param array<string, mixed> $changements
     * @return list<array{champ:string, operateur:string, valeur:string}>
     */
    private function conditionsModifiees(array $regle, array $changements): array
    {
        if (isset($changements['conditions']) && is_array($changements['conditions'])) {
            $brutes = $changements['conditions'];
        } else {
            $parChamp = [];
            foreach ((array) $regle['conditions'] as $condition) {
                if (is_array($condition)) {
                    $parChamp[(string) ($condition['champ'] ?? '')] = (string) ($condition['valeur'] ?? '');
                }
            }
            foreach (['condition_type' => 'type', 'condition_emetteur' => 'emetteur'] as $cle => $champ) {
                if (array_key_exists($cle, $changements)) {
                    $valeur = trim((string) $changements[$cle]);
                    if ($valeur === '') {
                        unset($parChamp[$champ]);
                    } else {
                        $parChamp[$champ] = $valeur;
                    }
                }
            }
            $brutes = [];
            foreach ($parChamp as $champ => $valeur) {
                $brutes[] = ['champ' => $champ, 'operateur' => 'egal', 'valeur' => $valeur];
            }
        }
        $propres = [];
        foreach ($brutes as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $champ = trim((string) ($condition['champ'] ?? ''));
            $valeur = trim((string) ($condition['valeur'] ?? ''));
            if (in_array($champ, RegleApprise::CHAMPS_CONDITION, true) && $valeur !== '') {
                $propres[] = ['champ' => $champ, 'operateur' => 'egal', 'valeur' => $valeur];
            }
        }

        return $propres;
    }

    /**
     * @param array<string, mixed> $regle
     * @param array<string, mixed> $changements
     * @return list<array{champ:string, valeur:string}>
     */
    private function actionsModifiees(array $regle, array $changements): array
    {
        $actions = [];
        foreach ((array) $regle['actions'] as $action) {
            if (is_array($action)) {
                $actions[] = [
                    'champ' => trim((string) ($action['champ'] ?? '')),
                    'valeur' => trim((string) ($action['valeur'] ?? '')),
                ];
            }
        }
        if (isset($changements['actions']) && is_array($changements['actions'])) {
            $actions = [];
            foreach ($changements['actions'] as $action) {
                if (is_array($action)) {
                    $actions[] = [
                        'champ' => trim((string) ($action['champ'] ?? '')),
                        'valeur' => trim((string) ($action['valeur'] ?? '')),
                    ];
                }
            }
        } elseif (array_key_exists('action_dossier', $changements)) {
            $dossier = trim((string) $changements['action_dossier']);
            $trouve = false;
            foreach ($actions as $index => $action) {
                if ($action['champ'] === 'dossier') {
                    if ($dossier === '') {
                        unset($actions[$index]);
                    } else {
                        $actions[$index]['valeur'] = $dossier;
                    }
                    $trouve = true;
                    break;
                }
            }
            if (!$trouve && $dossier !== '') {
                $actions[] = ['champ' => 'dossier', 'valeur' => $dossier];
            }
        }

        return array_values($actions);
    }

    /**
     * Crée, met à jour ou réactive les correspondances d'une règle validée. Toute ancienne
     * correspondance devenue inutile est DÉSACTIVÉE (datée), jamais supprimée.
     *
     * @param array<string, mixed> $regle
     * @return list<string>
     */
    private function synchroniserCorrespondances(array $regle, string $auteur): array
    {
        $voulues = RegleApprise::correspondances($regle, $auteur);
        $anciennes = [];
        foreach ((array) ($regle['correspondances_ids'] ?? []) as $ancienId) {
            $ancienId = trim((string) $ancienId);
            if ($ancienId !== '' && !in_array($ancienId, $anciennes, true)) {
                $anciennes[] = $ancienId;
            }
        }
        $ids = [];
        foreach ($voulues as $index => $correspondance) {
            $ancienId = $anciennes[$index] ?? '';
            if ($ancienId !== '' && $this->correspondances->trouver($ancienId) !== null) {
                $this->correspondances->modifier($ancienId, [
                    'champ' => $correspondance['champ'],
                    'algorithme' => $correspondance['algorithme'],
                    'motif' => $correspondance['motif'],
                    'valeur' => $correspondance['valeur'],
                    'insensible' => $correspondance['insensible'],
                    'emetteur' => $correspondance['emetteur'],
                    'condition_type' => $correspondance['condition_type'],
                    'action' => $correspondance['action'],
                ], $auteur);
                $this->correspondances->reactiver($ancienId);
                $ids[] = $ancienId;
                continue;
            }
            $ajoutee = $this->correspondances->ajouter($correspondance, $auteur);
            $id = (string) ($ajoutee['id'] ?? '');
            if ($id !== '') {
                if (($ajoutee['actif'] ?? true) !== true) {
                    $this->correspondances->reactiver($id);
                }
                $ids[] = $id;
            }
        }
        foreach ($anciennes as $ancienId) {
            if (!in_array($ancienId, $ids, true) && $this->correspondances->trouver($ancienId) !== null) {
                $this->correspondances->desactiver($ancienId, $auteur);
            }
        }

        return array_values(array_unique($ids));
    }

    private function reproposer(string $auteur): int
    {
        if ($this->reproposition === null) {
            return 0;
        }

        return $this->reproposition->appliquerAuxAControler($auteur);
    }

    /**
     * @param list<array<string, mixed>> $regles
     * @return list<array<string, mixed>>
     */
    private function reglesLisibles(array $regles): array
    {
        $etats = ['proposee' => 'proposée', 'validee' => 'validée', 'refusee' => 'refusée'];
        $sortie = [];
        foreach ($regles as $regle) {
            $regle['conditions_lisible'] = RegleApprise::libelleConditions((array) $regle['conditions']);
            $regle['actions_lisible'] = RegleApprise::libelleActions((array) $regle['actions']);
            $regle['etat_libelle'] = $etats[(string) $regle['etat']] ?? (string) $regle['etat'];
            $regle['condition_type'] = RegleApprise::condition($regle, 'type');
            $regle['condition_emetteur'] = RegleApprise::condition($regle, 'emetteur');
            $regle['action_dossier'] = RegleApprise::actionDossier($regle);
            $regle['cree_le_affiche'] = Horodatage::afficherCourt((string) $regle['cree_le']);
            $sortie[] = $regle;
        }

        return $sortie;
    }

    /**
     * @param list<array<string, mixed>> $groupements
     * @return list<array<string, mixed>>
     */
    private function groupementsLisibles(array $groupements): array
    {
        $sortie = [];
        foreach ($groupements as $groupe) {
            $groupe['source_libelle'] = ($groupe['source'] ?? 'statistique') === 'ia'
                ? 'nommé par l’IA' : 'à nommer';
            $sortie[] = $groupe;
        }

        return $sortie;
    }

    private static function auteur(string $auteur): string
    {
        return trim($auteur) !== '' ? trim($auteur) : 'systeme';
    }
}
