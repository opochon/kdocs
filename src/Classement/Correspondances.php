<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;
use Ged\Socle\Registre;
use RuntimeException;
use Throwable;

/**
 * Correspondances EXPLICITES configurables dans les métadonnées du fonds
 * (`.ged/correspondances.json`, que l'écran des métadonnées enregistre par `enregistrer()`)
 * — l'équivalent des règles de `matching.py` de Paperless-ngx : un motif par champ, un algorithme,
 * une valeur.
 *
 * Depuis le lot v5-suggestion-regles, une règle peut porter :
 * - une CONDITION ÉMETTEUR facultative (`emetteur`) : la règle ne s'applique qu'à cet émetteur ;
 * - une ACTION pour les étiquettes (`ajouter` par défaut, ou `retirer`) ;
 * - une trace d'utilisateur (`id`, `auteur`, `cree_le`, `desactive_le`). Une règle n'est jamais
 *   supprimée : la désactivation est datée, la règle reste lisible et réactivable.
 *
 * Un fichier absent ou illisible ne bloque jamais le classement : il n'y a simplement aucune règle
 * explicite, et le classifieur appris + les règles ordinaires continuent de travailler.
 * Les règles antérieures, qui n'ont ni émetteur ni action, restent lues et appliquées à l'identique.
 *
 * Format :
 * {
 *   "regles": [
 *     {"champ":"type","algorithme":"MATCH_ANY","motif":"carte grise","valeur":"Vehicule"},
 *     {"champ":"type","algorithme":"MATCH_LITERAL","motif":"tribunal","valeur":"Tribunal",
 *      "emetteur":"Tartampion SA","action":"ajouter","id":"…","auteur":"OPO","cree_le":"…"},
 *     {"champ":"etiquettes","algorithme":"MATCH_LITERAL","motif":"tribunal","valeur":"Urgent",
 *      "emetteur":"Tartampion SA","action":"retirer","id":"…"}
 *   ]
 * }
 */
final class Correspondances
{
    /** Champs que l'écran de métadonnées et une correction peuvent configurer. */
    public const CHAMPS = ['type', 'emetteur', 'dossier', 'etiquettes'];

    /** Actions d'une règle d'étiquettes. */
    public const AJOUTER = 'ajouter';
    public const RETIRER = 'retirer';
    public const ACTIONS_ETIQUETTES = [self::AJOUTER, self::RETIRER];

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Règles valides du fonds, DANS L'ORDRE DU FICHIER. Une règle incomplète, hors champ ou portant
     * un algorithme qui ne sait pas correspondre est ignorée : elle ne peut ni casser le classement,
     * ni produire une valeur vide, ni rester « acceptée » puis ne jamais s'appliquer en silence.
     *
     * @return list<array{id:string, champ:string, algorithme:string, motif:string, valeur:string,
     *               insensible:bool, emetteur:string, condition_type:string, action:string, statut:string,
     *               auteur:string, cree_le:string, modifie_le:string, desactive_le:?string, desactive_par:string,
     *               actif:bool}>
     */
    public function regles(): array
    {
        try {
            $brut = (new Registre($this->config))->lire('correspondances');
        } catch (Throwable $e) {
            error_log('correspondances : registre illisible — ' . $e->getMessage());

            return [];
        }

        return self::normaliserListe($brut);
    }

    /**
     * Enregistre la liste complète des correspondances du fonds, sous le verrou et l'écriture
     * atomique du registre. Les règles invalides sont écartées avant écriture, sans bloquer les
     * autres : une saisie à moitié remplie ne casse ni le fichier ni le classement. Rend les règles
     * réellement écrites.
     *
     * @param array<int, array<string, mixed>> $regles
     * @return list<array<string, mixed>>
     */
    public function enregistrer(array $regles): array
    {
        $propres = self::normaliserListe(['regles' => $regles]);
        (new Registre($this->config))->modifier(
            'correspondances',
            static fn (array $etat): array => ['regles' => $propres],
        );

        return $propres;
    }

    /**
     * Ajoute UNE règle explicite issue d'une correction humaine. L'ajout est idempotent : la même
     * condition et le même résultat rendent la règle déjà existante au lieu d'en créer un doublon.
     * L'auteur et la date sont journalisés DANS la règle (le fichier du fonds fait foi).
     *
     * @param array<string, mixed> $regle
     * @return array<string, mixed>
     */
    public function ajouter(array $regle, string $auteur): array
    {
        $regle['auteur'] = trim($auteur) !== '' ? trim($auteur) : 'systeme';
        $regle['cree_le'] ??= gmdate(DATE_ATOM);
        $propre = self::normaliser($regle);
        if ($propre === null) {
            throw new RuntimeException('règle refusée : champ, motif ou valeur invalide');
        }
        $ajoutee = $propre;
        (new Registre($this->config))->modifier(
            'correspondances',
            static function (array $etat) use ($propre, &$ajoutee): array {
                $regles = self::normaliserListe($etat);
                foreach ($regles as $existante) {
                    if ($existante['id'] === $propre['id']) {
                        $ajoutee = $existante;

                        return ['regles' => $regles];
                    }
                }
                $regles[] = $propre;

                return ['regles' => $regles];
            },
        );

        return $ajoutee;
    }

    /**
     * FUSIONNE une correction humaine avec la règle existante du même émetteur et du même champ.
     * Une correction ne crée donc jamais une seconde règle pour le même émetteur : elle met à jour
     * la règle en place (identifiant et date de création conservés), y compris une règle apprise
     * validée dans l'éditeur. Les règles d'étiquettes ne fusionnent qu'à action et valeur égales
     * (une règle ne porte qu'une étiquette).
     *
     * @param array<string, mixed> $regle
     * @return array<string, mixed>
     */
    public function fusionner(array $regle, string $auteur): array
    {
        $regle['auteur'] = trim($auteur) !== '' ? trim($auteur) : 'systeme';
        $regle['cree_le'] ??= gmdate(DATE_ATOM);
        $propre = self::normaliser($regle);
        if ($propre === null) {
            throw new RuntimeException('règle refusée : champ, motif ou valeur invalide');
        }
        $fusionnee = $propre;
        (new Registre($this->config))->modifier(
            'correspondances',
            static function (array $etat) use ($propre, &$fusionnee): array {
                $regles = self::normaliserListe($etat);
                $indexCible = null;
                foreach ($regles as $index => $existante) {
                    if ($existante['id'] === $propre['id']) {
                        $indexCible = $index;
                        break;
                    }
                    if (self::memeCibleCorrection($existante, $propre)) {
                        $indexCible = $index;
                    }
                }
                if ($indexCible === null) {
                    $regles[] = $propre;
                    $fusionnee = $propre;

                    return ['regles' => $regles];
                }
                $existante = $regles[$indexCible];
                $modifiee = $existante;
                foreach (['champ', 'algorithme', 'motif', 'valeur', 'insensible', 'emetteur', 'action'] as $champ) {
                    $modifiee[$champ] = $propre[$champ];
                }
                if ($propre['condition_type'] !== '') {
                    $modifiee['condition_type'] = $propre['condition_type'];
                }
                $modifiee['id'] = $existante['id'];
                $modifiee['cree_le'] = $existante['cree_le'] !== '' ? $existante['cree_le'] : $propre['cree_le'];
                $modifiee['auteur'] = $propre['auteur'];
                $modifiee['modifie_le'] = gmdate(DATE_ATOM);
                $modifiee['desactive_le'] = null;
                $modifiee['desactive_par'] = '';
                $normalisee = self::normaliser($modifiee, $existante['id']);
                if ($normalisee !== null) {
                    $regles[$indexCible] = $normalisee;
                    $fusionnee = $normalisee;
                }

                return ['regles' => $regles];
            },
        );

        return $fusionnee;
    }

    /**
     * Deux règles de correction visent-elles le même émetteur ET le même résultat ?
     * Pour type et dossier : même champ et même émetteur (accents, casse et forme sociale ignorés).
     * Pour les étiquettes : même action et même étiquette.
     *
     * @param array<string, mixed> $existante
     * @param array<string, mixed> $propre
     */
    private static function memeCibleCorrection(array $existante, array $propre): bool
    {
        if ($existante['champ'] !== $propre['champ'] || $existante['action'] !== $propre['action']) {
            return false;
        }
        $emetteurA = trim((string) ($existante['emetteur'] ?? ''));
        $emetteurB = trim((string) ($propre['emetteur'] ?? ''));
        if ($emetteurA === '' || $emetteurB === '') {
            return false;
        }
        $memeEmetteur = Regles::normaliser($emetteurA) === Regles::normaliser($emetteurB);
        if (!$memeEmetteur) {
            $cleA = EmetteursEnDouble::cle($emetteurA);
            $cleB = EmetteursEnDouble::cle($emetteurB);
            $memeEmetteur = $cleA !== '' && $cleA === $cleB;
        }
        if (!$memeEmetteur) {
            return false;
        }

        return $propre['champ'] !== 'etiquettes' || $existante['valeur'] === $propre['valeur'];
    }

    /** Désactivation DATÉE : la règle reste dans le fichier, elle n'est plus appliquée. */
    public function desactiver(string $id, string $auteur): bool
    {
        return $this->changer($id, [
            'desactive_le' => gmdate(DATE_ATOM),
            'desactive_par' => trim($auteur) !== '' ? trim($auteur) : 'systeme',
        ]);
    }

    /** Réactivation : on efface la date de désactivation, la règle redevient active. */
    public function reactiver(string $id): bool
    {
        return $this->changer($id, ['desactive_le' => null, 'desactive_par' => '']);
    }

    /**
     * Modification d'une règle existante (motif, valeur, condition émetteur, action). L'identifiant
     * est STABLE : les documents déjà touchés gardent leur référence. Une règle n'est jamais
     * supprimée par cette voie.
     *
     * @param array<string, mixed> $changements
     */
    public function modifier(string $id, array $changements, string $auteur): bool
    {
        $changements['auteur'] = trim($auteur) !== '' ? trim($auteur) : 'systeme';
        $changements['modifie_le'] = gmdate(DATE_ATOM);
        $modifie = false;
        (new Registre($this->config))->modifier(
            'correspondances',
            static function (array $etat) use ($id, $changements, &$modifie): array {
                $regles = self::normaliserListe($etat);
                foreach ($regles as $index => $regle) {
                    if ($regle['id'] !== $id) {
                        continue;
                    }
                    $regle['id'] = $id;
                    foreach ($changements as $cle => $valeur) {
                        if ($cle === 'id') {
                            continue;
                        }
                        $regle[$cle] = $valeur;
                    }
                    $propre = self::normaliser($regle, $id);
                    if ($propre !== null) {
                        $regles[$index] = $propre;
                        $modifie = true;
                    }
                    break;
                }

                return ['regles' => $regles];
            },
        );

        return $modifie;
    }

    /**
     * Première règle ACTIVE qui correspond au texte (et à l'émetteur, et au type du document si la
     * règle le conditionne). Les règles les plus récentes passent en premier : une correction plus
     * tardive gagne sur une règle antérieure.
     *
     * @return array<string, mixed>|null
     */
    public function pourChamp(string $texte, string $champ, ?string $emetteur = null, ?string $typeDocument = null): ?array
    {
        $trouvees = $this->pourChampToutes($texte, $champ, $emetteur, $typeDocument);

        return $trouvees[0] ?? null;
    }

    /**
     * TOUTES les règles actives correspondantes, de la plus récente à la plus ancienne. Les règles
     * d'étiquettes s'appliquent dans cet ordre pour qu'un retrait récent ne soit pas annulé par un
     * ajout antérieur.
     *
     * @return list<array<string, mixed>>
     */
    public function pourChampToutes(string $texte, string $champ, ?string $emetteur = null, ?string $typeDocument = null): array
    {
        $trouvees = [];
        $regles = array_reverse($this->regles());
        foreach ($regles as $regle) {
            if ($regle['champ'] !== $champ) {
                continue;
            }
            if (!$regle['actif'] || !$this->emetteurCorrespond($regle, $emetteur)
                || !$this->typeCorrespond($regle, $typeDocument)) {
                continue;
            }
            if ($regle['motif'] !== '' && !Correspondance::correspond(
                $regle['algorithme'], $regle['motif'], $texte, $regle['insensible'],
            )) {
                continue;
            }
            $trouvees[] = [
                'id' => $regle['id'],
                'champ' => $champ,
                'valeur' => $regle['valeur'],
                'motif' => $regle['motif'],
                'algorithme' => $regle['algorithme'],
                'emetteur' => $regle['emetteur'],
                'condition_type' => $regle['condition_type'],
                'action' => $regle['action'],
                'auteur' => $regle['auteur'],
                'cree_le' => $regle['cree_le'],
                'score' => 0.99,
            ];
        }

        return $trouvees;
    }

    /**
     * Règle par identifiant, même désactivée (l'écran d'administration doit pouvoir la réactiver).
     *
     * @return array<string, mixed>|null
     */
    public function trouver(string $id): ?array
    {
        foreach ($this->regles() as $regle) {
            if ($regle['id'] === $id) {
                return $regle;
            }
        }

        return null;
    }

    /**
     * Libellé lisible et constant de la condition d'une règle. C'est la raison affichée par les
     * suggestions : « règle : type Facture + émetteur X + mot « tribunal » ».
     *
     * @param array<string, mixed> $regle
     */
    public static function raison(array $regle): string
    {
        $conditionType = trim((string) ($regle['condition_type'] ?? ''));
        $emetteur = trim((string) ($regle['emetteur'] ?? ''));
        $motif = trim((string) ($regle['motif'] ?? ''));
        $parties = [];
        if ($conditionType !== '') {
            $parties[] = 'type ' . $conditionType;
        }
        if ($emetteur !== '') {
            $parties[] = 'émetteur ' . $emetteur;
        }
        if ($motif !== '') {
            $parties[] = 'mot « ' . $motif . ' »';
        }

        return $parties !== [] ? 'règle : ' . implode(' + ', $parties) : 'règle explicite';
    }

    /**
     * La condition émetteur d'une règle est-elle satisfaite par l'émetteur de la pièce ?
     *
     * @param array<string, mixed> $regle
     */
    public function emetteurCorrespond(array $regle, ?string $emetteur): bool
    {
        $condition = trim((string) ($regle['emetteur'] ?? ''));
        if ($condition === '') {
            return true;
        }
        $emetteur = trim((string) $emetteur);
        if ($emetteur === '') {
            return false;
        }
        if (Regles::normaliser($condition) === Regles::normaliser($emetteur)) {
            return true;
        }

        return Regles::emetteursCorrespondent($condition, $emetteur);
    }

    /**
     * La condition type d'une règle est-elle satisfaite par le type du document ? Une règle sans
     * condition type passe toujours ; une règle qui en porte une ne s'applique jamais sans type connu.
     *
     * @param array<string, mixed> $regle
     */
    public function typeCorrespond(array $regle, ?string $typeDocument): bool
    {
        $condition = trim((string) ($regle['condition_type'] ?? ''));
        if ($condition === '') {
            return true;
        }
        $typeDocument = trim((string) $typeDocument);
        if ($typeDocument === '') {
            return false;
        }

        return Regles::memeType($condition, $typeDocument);
    }

    /**
     * Résout le marqueur d'année d'un dossier de rangement appris (« Fournisseurs/X/{année} ») avec
     * la date réelle de la pièce. Sans date crédible, le dossier va sous `Sans_date`, comme le dépôt.
     */
    public static function resoudreDossier(string $valeur, ?string $date): string
    {
        $annee = is_string($date) && preg_match('/^(\d{4})-\d{2}-\d{2}$/', trim($date), $m) === 1
            ? $m[1] : 'Sans_date';
        $dossier = str_replace(['{année}', '{annee}', '{ANNÉE}', '{ANNEE}'], $annee, $valeur);
        $dossier = str_replace('\\', '/', $dossier);
        $segments = [];
        foreach (explode('/', trim($dossier, '/')) as $segment) {
            $segment = trim($segment);
            if ($segment === '' || $segment === '.' || $segment === '..') {
                continue;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * Change une règle identifiée, sous verrou, en gardant son identifiant.
     *
     * @param array<string, mixed> $changements
     */
    private function changer(string $id, array $changements): bool
    {
        $change = false;
        (new Registre($this->config))->modifier(
            'correspondances',
            static function (array $etat) use ($id, $changements, &$change): array {
                $regles = self::normaliserListe($etat);
                foreach ($regles as $index => $regle) {
                    if ($regle['id'] !== $id) {
                        continue;
                    }
                    foreach ($changements as $cle => $valeur) {
                        $regle[$cle] = $valeur;
                    }
                    $propre = self::normaliser($regle, $id);
                    if ($propre !== null) {
                        $regles[$index] = $propre;
                        $change = true;
                    }
                    break;
                }

                return ['regles' => $regles];
            },
        );

        return $change;
    }

    /**
     * Normalise le contenu d'un registre, qu'il porte l'enveloppe `regles` ou une liste nue (fonds
     * antérieurs au format documenté).
     *
     * @param array<string, mixed> $brut
     * @return list<array<string, mixed>>
     */
    private static function normaliserListe(array $brut): array
    {
        $liste = $brut['regles'] ?? $brut;
        if (!is_array($liste)) {
            return [];
        }
        $regles = [];
        foreach ($liste as $regle) {
            if (!is_array($regle)) {
                continue;
            }
            $propre = self::normaliser($regle);
            if ($propre !== null) {
                $regles[] = $propre;
            }
        }

        return $regles;
    }

    /**
     * @param array<string, mixed> $regle
     * @return array<string, mixed>|null
     */
    private static function normaliser(array $regle, ?string $idImpose = null): ?array
    {
        $champ = trim((string) ($regle['champ'] ?? ''));
        $algorithme = trim((string) ($regle['algorithme'] ?? ''));
        $motif = trim((string) ($regle['motif'] ?? ''));
        $valeur = trim((string) ($regle['valeur'] ?? ''));
        $emetteur = trim((string) ($regle['emetteur'] ?? ''));
        $conditionType = trim((string) ($regle['condition_type'] ?? ''));
        $action = trim((string) ($regle['action'] ?? self::AJOUTER));
        if ($action === '') {
            $action = self::AJOUTER;
        }
        // Un motif vide n'est accepté que comme condition purement « émetteur = X » ou « type = T » :
        // une règle qui ne correspondrait à rien serait un échec silencieux.
        $motifValide = $motif !== '' || $emetteur !== '' || $conditionType !== '';
        if (!in_array($champ, self::CHAMPS, true)
            || !in_array($algorithme, Correspondance::ALGORITHMES_TEXTUELS, true)
            || !$motifValide
            || $valeur === ''
            || ($champ === 'etiquettes' && !in_array($action, self::ACTIONS_ETIQUETTES, true))) {
            return null;
        }
        if ($champ !== 'etiquettes') {
            $action = self::AJOUTER;
        }
        $desactiveLe = trim((string) ($regle['desactive_le'] ?? ''));
        $statut = trim((string) ($regle['statut'] ?? ''));
        if (!in_array($statut, ['', 'proposee', 'validee', 'refusee'], true)) {
            $statut = '';
        }
        $id = $idImpose ?? trim((string) ($regle['id'] ?? ''));
        if ($id === '') {
            // La condition type n'entre dans l'empreinte que lorsqu'elle existe : les identifiants des
            // règles antérieures (sans condition type) restent strictement les mêmes.
            $empreinte = [$champ, $algorithme, $motif, $valeur,
                $emetteur, $action, (bool) ($regle['insensible'] ?? false) ? '1' : '0'];
            if ($conditionType !== '') {
                $empreinte[] = 'type:' . $conditionType;
            }
            $id = substr(hash('sha256', implode('|', $empreinte)), 0, 16);
        }

        return [
            'id' => $id,
            'champ' => $champ,
            'algorithme' => $algorithme,
            'motif' => $motif,
            'valeur' => $valeur,
            'insensible' => (bool) ($regle['insensible'] ?? false),
            'emetteur' => $emetteur,
            'condition_type' => $conditionType,
            'action' => $action,
            'statut' => $statut,
            'auteur' => trim((string) ($regle['auteur'] ?? '')),
            'cree_le' => trim((string) ($regle['cree_le'] ?? '')),
            'modifie_le' => trim((string) ($regle['modifie_le'] ?? '')),
            'desactive_le' => $desactiveLe !== '' ? $desactiveLe : null,
            'desactive_par' => trim((string) ($regle['desactive_par'] ?? '')),
            'actif' => $desactiveLe === '' && $statut !== 'proposee' && $statut !== 'refusee',
        ];
    }
}
