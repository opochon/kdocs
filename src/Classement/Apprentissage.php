<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Apprentissage du texte (à la Paperless) : un classifieur naïf de Bayes, en PHP, entraîné sur les
 * documents déjà validés. Il est consulté AVANT l'IA : trois validations concordantes doivent suffire
 * à classer la quatrième sans réseau.
 *
 * Le modèle vit en base (`classement_modele`, une ligne JSON) mais se reconstruit intégralement depuis
 * les `.meta.json` du fonds (`reconstruire()`). Chaque validation humaine pose une DEMANDE dans la
 * même table ; le job de fond la consomme une seule fois par lot (`reconstruireSiDemande()`), sans
 * DELETE : la ligne est vidée, jamais supprimée.
 */
final class Apprentissage
{
    private const CLE = 'bayes';

    /** Clé de la ligne qui porte la demande de réentraînement (vidée par la reconstruction). */
    public const CLE_DEMANDE = 'a_reconstruire';
    private const MIN_MOTS = 3;
    private const LONGUEUR_MAX = 120_000;
    private const ALPHA = 2.0;
    /** En dessous, une validation croisée n'apprend rien : la confiance reste brute. */
    public const MIN_CALIBRATION_DOCUMENTS = 20;
    /** Au-delà, un échantillon stable suffit : la table de fiabilité ne bouge plus et le job reste court. */
    private const MAX_CALIBRATION_DOCUMENTS = 2000;

    public const CHAMP_EMETTEUR = 'emetteur';
    public const CHAMP_DOSSIER = 'dossier';
    public const CHAMP_ETIQUETTES = 'etiquettes';

    /**
     * Mots de liaison trop fréquents pour porter un type de pièce. La liste reste générique (FR/DE/IT/EN) :
     * elle ne contient aucun nom d'émetteur ni aucun libellé du banc.
     */
    private const MOTS_VIDES = [
        'le', 'la', 'les', 'des', 'du', 'de', 'un', 'une', 'et', 'ou', 'au', 'aux', 'en', 'par', 'pour', 'sur',
        'sous', 'dans', 'avec', 'sans', 'ce', 'cet', 'cette', 'ces', 'son', 'sa', 'ses', 'leur', 'leurs',
        'notre', 'nos', 'votre', 'vos', 'mon', 'ma', 'mes', 'ton', 'ta', 'tes', 'que', 'qui', 'quoi', 'dont',
        'est', 'sont', 'etre', 'avoir', 'a', 'ai', 'as', 'ont', 'ete', 'etait', 'sera', 'plus', 'moins', 'tres',
        'tout', 'tous', 'toute', 'toutes', 'comme', 'mais', 'donc', 'or', 'ni', 'car', 'si', 'ne', 'pas', 'se',
        'me', 'te', 'nous', 'vous', 'ils', 'elles', 'il', 'elle', 'on', 'y', 'der', 'die', 'das', 'und', 'oder',
        'mit', 'fur', 'auf', 'von', 'zu', 'im', 'in', 'den', 'dem', 'ein', 'eine', 'einer', 'eines', 'ist',
        'sind', 'werden', 'wurde', 'the', 'and', 'or', 'with', 'from', 'for', 'this', 'that', 'these', 'those',
        'is', 'are', 'was', 'were', 'be', 'been', 'to', 'of', 'at', 'by', 'as', 'it', 'its',
    ];

    public function __construct(private readonly Config $config, private readonly PDO $pdo)
    {
    }

    /**
     * Reconstruit le modèle depuis les `.meta.json` validés du fonds. Idempotent : le modèle est
     * remplacé, jamais additionné deux fois. Le TYPE et les champs appris (émetteur, dossier de
     * rangement, étiquettes) sont entraînés sur les mêmes pièces validées par l'utilisateur.
     *
     * @return array{documents:int, types:int, champs:int, calibration:array<string, mixed>|null}
     */
    public function reconstruire(): array
    {
        // Instantané de la demande AVANT le parcours : une validation qui arrive pendant la
        // reconstruction laisse sa propre demande, qui sera traitée au lot suivant.
        $demande = $this->valeurDemande();
        /** @var array{types: array<string, array{documents:int, mots:array<string,int>}>, champs: array<string, array{valeurs: array<string, array{documents:int, mots:array<string,int>}>}>, identifiants: array<string, array<string,int>>, calibration: array<string, mixed>, maj_le:string} $modele */
        $modele = ['types' => [], 'champs' => [], 'identifiants' => [], 'calibration' => [], 'maj_le' => gmdate(DATE_ATOM)];
        $documents = 0;
        /** @var list<array{texte:string, type:string}> $echantillons */
        $echantillons = [];
        foreach ($this->fichiersMeta() as $fichier) {
            $meta = json_decode((string) @file_get_contents($fichier), true);
            if (!is_array($meta) || !$this->enseignable($meta)) {
                continue;
            }
            $texte = trim((string) ($meta['texte'] ?? ''));
            $type = trim((string) ($meta['type'] ?? ''));
            if ($texte === '' || $type === '') {
                continue;
            }
            $mots = self::mots($texte);
            if ($mots === []) {
                continue;
            }
            self::ajouterType($modele, $mots, $type);
            $echantillons[] = ['texte' => $texte, 'type' => $type];
            self::ajouterChamp($modele, self::CHAMP_EMETTEUR, $texte, trim((string) ($meta['emetteur'] ?? '')));
            self::ajouterChamp($modele, self::CHAMP_DOSSIER, $texte, trim((string) ($meta['dossier'] ?? '')));
            // Signature de l'émetteur : seulement un identifiant imprimé dans le même bloc que son nom.
            $emetteurValide = trim((string) ($meta['emetteur'] ?? ''));
            if ($emetteurValide !== '') {
                self::ajouterIdentifiants($modele, $texte, $emetteurValide);
            }
            $etiquettes = $meta['etiquettes'] ?? [];
            if (is_array($etiquettes)) {
                foreach ($etiquettes as $etiquette) {
                    if (is_string($etiquette)) {
                        self::ajouterChamp($modele, self::CHAMP_ETIQUETTES, $texte, trim($etiquette));
                    }
                }
            }
            $documents++;
        }
        // Le modèle est remplacé d'un seul coup, sans suppression : le dossier reste la source de vérité.
        $this->ecrire($modele);
        // La confiance se calibre sur des pièces VALIDÉES tenues hors de l'entraînement. En dessous
        // du minimum, calibrer() rend null et la confiance reste brute (jamais une fausse précision).
        $calibration = $this->calibrer($echantillons);
        $this->consommerDemande($demande);

        return ['documents' => $documents, 'types' => count($modele['types']), 'champs' => count($modele['champs']),
            'calibration' => $calibration];
    }

    /** Pose la demande de réentraînement ; un lot de validations laisse une seule marque. */
    public function demanderReconstruction(): void
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO classement_modele (cle, valeur) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), maj_le = NOW()'
            )->execute([self::CLE_DEMANDE, gmdate(DATE_ATOM)]);
        } catch (Throwable $e) {
            // Le classement continue : la prochaine validation reposera la demande.
            error_log('apprentissage : demande de reconstruction non enregistrée — ' . $e->getMessage());
        }
    }

    /** Vrai si des validations humaines attendent un réentraînement. */
    public function reconstructionDemandee(): bool
    {
        return $this->valeurDemande() !== '';
    }

    /**
     * Traite la demande en attente, une seule fois. Appelé hors requête par le job de fond.
     *
     * @return array{documents:int, types:int, champs:int}|null
     */
    public function reconstruireSiDemande(): ?array
    {
        return $this->reconstructionDemandee() ? $this->reconstruire() : null;
    }

    /**
     * Calibre la confiance du classifieur de type par VALIDATION CROISÉE (5 plis) sur les pièces
     * VALIDÉES : chaque pièce est prédite par un modèle entraîné sans elle, puis la table de fiabilité
     * ramène un score saturé (1,00) à l'exactitude réellement observée. Cinq plis, et non un seul
     * cinquième, parce qu'un unique tirage de vingt pièces a fait varier la confiance de 0,80 à 0,95
     * sur le banc du 04.12 : trop peu pour trancher un seuil de production.
     *
     * Le coût reste hors requête (job de fond) : un seul sac de mots par pièce, cinq notations.
     * Aucune pièce n'est publiée : seuls des taux sortent d'ici.
     *
     * @param list<array{texte:string, type:string}> $echantillons pièces validées (texte + type humain)
     * @return array{tranches:list<array{min:float,max:float,n:int,justes:int,brut:float,calibre:float}>, n:int, exactitude:float, insuffisant:bool, log_loss_avant:float, log_loss_apres:float}|null null quand il n'y a pas assez de pièces pour apprendre
     */
    public function calibrer(array $echantillons): ?array
    {
        $propres = [];
        foreach ($echantillons as $echantillon) {
            $texte = trim($echantillon['texte']);
            $type = trim($echantillon['type']);
            if ($texte === '' || $type === '') {
                continue;
            }
            $mots = self::mots($texte);
            if ($mots === []) {
                continue;
            }
            // Clé stable : le même fonds donne toujours les mêmes plis.
            $propres[] = ['type' => $type, 'mots' => $mots, 'nombre_mots' => count($mots),
                'cle' => (string) sprintf('%010u', crc32($texte . "\0" . $type))];
        }
        $n = count($propres);
        if ($n < self::MIN_CALIBRATION_DOCUMENTS) {
            return null;
        }
        usort($propres, static fn (array $a, array $b): int => $a['cle'] <=> $b['cle']
            ?: strcmp($a['type'], $b['type'])
            ?: $a['nombre_mots'] <=> $b['nombre_mots']);
        if ($n > self::MAX_CALIBRATION_DOCUMENTS) {
            // Échantillon régulier dans l'ordre stable : la table est déjà convergée bien avant 2000
            // pièces, et le job de fond reste court sur un très gros fonds.
            $pas = (int) ceil($n / self::MAX_CALIBRATION_DOCUMENTS);
            $echantillon = [];
            foreach ($propres as $i => $propre) {
                if ($i % $pas === 0) {
                    $echantillon[] = $propre;
                }
            }
            $propres = $echantillon;
        }

        $observations = [];
        $nbPlis = 5;
        for ($pli = 0; $pli < $nbPlis; $pli++) {
            /** @var array{types: array<string, array{documents:int, mots:array<string,int>}>} $modeleTemp */
            $modeleTemp = ['types' => []];
            foreach ($propres as $i => $echantillon) {
                if ($i % $nbPlis !== $pli) {
                    self::ajouterType($modeleTemp, $echantillon['mots'], $echantillon['type']);
                }
            }
            if (count($modeleTemp['types']) < 2) {
                continue;
            }
            foreach ($propres as $i => $echantillon) {
                if ($i % $nbPlis !== $pli) {
                    continue;
                }
                $probabilites = self::probabilites($modeleTemp['types'], $echantillon['mots']);
                if ($probabilites === null) {
                    continue;
                }
                $propose = (string) array_key_first($probabilites);
                $observations[] = ['score' => (float) $probabilites[$propose],
                    'juste' => Regles::memeType($propose, $echantillon['type'])
                        || Regles::normaliser($propose) === Regles::normaliser($echantillon['type'])];
            }
        }
        if (count($observations) < Calibration::MIN_OBSERVATIONS) {
            return null;
        }

        $table = Calibration::ajuster($observations);
        if ($table['insuffisant']) {
            return null;
        }
        $modele = $this->modele();
        $modele['calibration'] = $table;
        $this->ecrire($modele);

        return $table;
    }

    /** La demande EST la valeur de la ligne : vide = consommée, absente = jamais posée. */
    private function valeurDemande(): string
    {
        try {
            $st = $this->pdo->prepare('SELECT valeur FROM classement_modele WHERE cle = ?');
            $st->execute([self::CLE_DEMANDE]);
            $valeur = $st->fetchColumn();
        } catch (Throwable $e) {
            error_log('apprentissage : demande illisible — ' . $e->getMessage());

            return '';
        }

        return is_string($valeur) ? trim($valeur) : '';
    }

    /** Vide la demande consommée sans supprimer sa ligne ; une demande plus récente est conservée. */
    private function consommerDemande(string $vue): void
    {
        if ($vue === '') {
            return;
        }
        try {
            $this->pdo->prepare('UPDATE classement_modele SET valeur = \'\' WHERE cle = ? AND valeur = ?')
                ->execute([self::CLE_DEMANDE, $vue]);
        } catch (Throwable $e) {
            error_log('apprentissage : demande non consommée — ' . $e->getMessage());
        }
    }

    /** Ajoute un document étiqueté au modèle (entraînement incrémental). */
    public function enregistrer(string $texte, string $type): void
    {
        $type = trim($type);
        if ($type === '') {
            return;
        }
        $modele = $this->modele();
        $mots = self::mots($texte);
        if ($mots === []) {
            return;
        }
        self::ajouterType($modele, $mots, $type);
        $modele['maj_le'] = gmdate(DATE_ATOM);
        $this->ecrire($modele);
    }

    /** Ajoute un document étiqueté à un CHAMP appris (émetteur, dossier, étiquette). */
    public function enregistrerChamp(string $champ, string $texte, string $valeur): void
    {
        $valeur = trim($valeur);
        if ($champ === '' || $valeur === '') {
            return;
        }
        $modele = $this->modele();
        $mots = self::mots($texte);
        if ($mots === []) {
            return;
        }
        $modele['champs'][$champ] ??= ['valeurs' => []];
        $modele['champs'][$champ]['valeurs'][$valeur] ??= ['documents' => 0, 'mots' => []];
        $modele['champs'][$champ]['valeurs'][$valeur]['documents']++;
        foreach ($mots as $mot => $occurrences) {
            $modele['champs'][$champ]['valeurs'][$valeur]['mots'][$mot] =
                (int) ($modele['champs'][$champ]['valeurs'][$valeur]['mots'][$mot] ?? 0) + $occurrences;
        }
        // L'entraînement incrémental de l'émetteur alimente aussi sa signature (IBAN/CHE/TVA).
        if ($champ === self::CHAMP_EMETTEUR) {
            self::ajouterIdentifiants($modele, $texte, $valeur);
        }
        $modele['maj_le'] = gmdate(DATE_ATOM);
        $this->ecrire($modele);
    }

    /**
     * Classe un texte pour un CHAMP (émetteur, dossier, étiquette) par le même modèle de Bayes que le
     * type. Les valeurs du modèle sont rapprochées des valeurs connues sans sensibilité aux accents.
     * Le seuil par défaut est plus haut que pour le type : un champ appris ne remplace pas une lecture.
     *
     * @param list<string> $valeursConnues
     * @return array{valeur:string, score:float, documents:int, preuve:string}|null
     */
    public function classerChamp(string $champ, string $texte, array $valeursConnues = [], float $seuil = 0.60): ?array
    {
        $modele = $this->modele();
        /** @var array<string, array{documents:int, mots:array<string,int>}> $brutes */
        $brutes = $modele['champs'][$champ]['valeurs'] ?? [];
        if ($brutes === []) {
            return null;
        }
        $canoniques = [];
        foreach ($valeursConnues as $connue) {
            $cle = Regles::normaliser((string) $connue);
            if ($cle !== '') {
                $canoniques[$cle] = true;
            }
        }
        $valeurs = [];
        foreach ($brutes as $valeurModele => $donnees) {
            $valeurModele = (string) $valeurModele;
            if ($canoniques !== [] && !isset($canoniques[Regles::normaliser($valeurModele)])) {
                continue;
            }
            $valeurs[$valeurModele] ??= ['documents' => 0, 'mots' => []];
            $valeurs[$valeurModele]['documents'] += $donnees['documents'];
            foreach ($donnees['mots'] as $mot => $compte) {
                $valeurs[$valeurModele]['mots'][$mot] = (int) ($valeurs[$valeurModele]['mots'][$mot] ?? 0) + $compte;
            }
        }
        if (count($valeurs) < 2) {
            return null;
        }
        $mots = self::mots($texte);
        if ($mots === []) {
            return null;
        }
        $totalDocuments = 0;
        $vocabulaire = 0;
        foreach ($valeurs as $donnees) {
            $totalDocuments += $donnees['documents'];
            $vocabulaire += count($donnees['mots']);
        }
        if ($totalDocuments < 2) {
            return null;
        }
        $scores = [];
        foreach ($valeurs as $valeur => $donnees) {
            $score = log(max(1, $donnees['documents']) / $totalDocuments);
            $totalMots = array_sum($donnees['mots']);
            $denominateur = $totalMots + self::ALPHA * max(1, $vocabulaire);
            foreach ($mots as $mot => $occurrences) {
                $p = ((int) ($donnees['mots'][$mot] ?? 0) + self::ALPHA) / $denominateur;
                $score += (1.0 + log((float) $occurrences)) * log($p);
            }
            $scores[$valeur] = $score;
        }
        arsort($scores);
        $classement = array_keys($scores);
        $meilleure = (string) $classement[0];
        $probabilites = self::softmax($scores);
        $score = $probabilites[$meilleure] ?? 0.0;
        if ($score < $seuil) {
            return null;
        }

        return [
            'valeur' => $meilleure,
            'score' => round($score, 2),
            'documents' => $valeurs[$meilleure]['documents'],
            'preuve' => 'appris de ' . $valeurs[$meilleure]['documents'] . ' validations (' . $champ . ')',
        ];
    }

    /**
     * Classe un texte par le modèle de Bayes appris sur les validations humaines. Les étiquettes du
     * modèle sont rapprochées des types ACTIFS de la nomenclature sans sensibilité aux accents : un
     * modèle entraîné avec « Releve » reconnaît « Relevé ». La confiance rendue croît avec le nombre de
     * documents du type ; le score et la marge permettent au classeur de ne pas valider seul à tort.
     *
     * @param list<string> $typesConnus
     * @return array{type:string, score:float, score_brut:float, documents:int, marge:float, proba_autre:float, preuve:string}|null
     */
    public function classer(string $texte, array $typesConnus): ?array
    {
        $modele = $this->modele();
        if ($modele['types'] === []) {
            return null;
        }

        $canoniques = [];
        foreach ($typesConnus as $connu) {
            $cle = Regles::normaliser((string) $connu);
            if ($cle !== '') {
                $canoniques[$cle] = (string) $connu;
            }
        }

        /** @var array<string, array{documents:int, mots:array<string,int>}> $types */
        $types = [];
        foreach ($modele['types'] as $typeModele => $donnees) {
            $canonique = $canoniques[Regles::normaliser((string) $typeModele)] ?? null;
            if ($canonique === null) {
                continue;   // un type absent de la nomenclature active ne peut pas être proposé
            }
            $types[$canonique] ??= ['documents' => 0, 'mots' => []];
            $types[$canonique]['documents'] += $donnees['documents'];
            foreach ($donnees['mots'] as $mot => $compte) {
                $types[$canonique]['mots'][$mot] = (int) ($types[$canonique]['mots'][$mot] ?? 0) + $compte;
            }
        }
        if (count($types) < 2) {
            return null;   // sans comparaison possible, aucune confiance
        }

        $mots = self::mots($texte);
        if ($mots === []) {
            return null;
        }
        $totalDocuments = 0;
        foreach ($types as $donnees) {
            $totalDocuments += $donnees['documents'];
        }
        if ($totalDocuments < 2) {
            return null;
        }

        $probabilites = self::probabilites($types, $mots);
        if ($probabilites === null) {
            return null;
        }
        $classement = array_keys($probabilites);
        $meilleur = $classement[0];
        $brut = (float) $probabilites[$meilleur];
        $second = (float) ($probabilites[$classement[1]] ?? 0.0);
        // La confiance publiée est CALIBRÉE quand le modèle a appris une table de fiabilité : un score
        // saturé à 1,00 devient l'exactitude observée hors échantillon. Le score brut reste rendu pour
        // l'audit ; sans table (peu de validations), la confiance reste brute.
        $calibration = $modele['calibration'];
        $score = $calibration === []
            ? $brut
            : Calibration::depuisTable($calibration)->calibrer($brut);
        if ($score < 0.45) {
            return null;   // trop incertain pour seulement proposer un type
        }
        $documents = $types[$meilleur]['documents'];
        $probaAutre = 0.0;
        foreach ($probabilites as $type => $probabilite) {
            if (Regles::estAutre((string) $type)) {
                $probaAutre = (float) $probabilite;
                break;
            }
        }

        return [
            'type' => $meilleur,
            'score' => round($score, 2),
            'score_brut' => round($brut, 2),
            'documents' => $documents,
            'marge' => round($brut - $second, 2),
            'proba_autre' => round($probaAutre, 2),
            'preuve' => 'appris de ' . $documents . ' validations (texte)',
        ];
    }

    /** @return list<string> Valeurs apprises pour un champ (pour proposer des étiquettes). */
    public function valeursChamp(string $champ): array
    {
        $modele = $this->modele();
        $valeurs = $modele['champs'][$champ]['valeurs'] ?? [];

        return array_map('strval', array_keys($valeurs));
    }

    /**
     * Émetteur rappelé par un identifiant stable (IBAN/CHE/TVA) que des pièces validées ont imprimé
     * près de son nom. Une égalité entre deux émetteurs ne tranche pas : mieux vaut « à contrôler »
     * qu'un mauvais dossier.
     *
     * @return array{valeur:string, documents:int, identifiant:string, preuve:string}|null
     */
    public function emetteurParIdentifiant(string $texte): ?array
    {
        $ids = Identifiants::extraire($texte);
        if ($ids === []) {
            return null;
        }
        $modele = $this->modele();
        /** @var array<string, int> $scores */
        $scores = [];
        /** @var array<string, list<string>> $preuves */
        $preuves = [];
        foreach ($ids as $id) {
            foreach ($modele['identifiants'][$id] ?? [] as $emetteur => $documents) {
                $emetteur = trim((string) $emetteur);
                if ($emetteur === '' || $documents <= 0) {
                    continue;
                }
                $scores[$emetteur] = (int) ($scores[$emetteur] ?? 0) + (int) $documents;
                $preuves[$emetteur][] = $id;
            }
        }
        if ($scores === []) {
            return null;
        }
        arsort($scores);
        $noms = array_keys($scores);
        $premier = (string) $noms[0];
        $points = (int) $scores[$premier];
        if (count($noms) > 1 && (int) $scores[$noms[1]] === $points) {
            return null;
        }

        return [
            'valeur' => $premier,
            'documents' => $points,
            'identifiant' => (string) ($preuves[$premier][0] ?? ''),
            'preuve' => 'identifiant ' . (string) ($preuves[$premier][0] ?? '') . ' appris de '
                . $points . ' validation(s)',
        ];
    }

    /**
     * @return array{types:array<string, array{documents:int, mots:array<string,int>}>, champs:array<string, array{valeurs:array<string, array{documents:int, mots:array<string,int>}>}>, identifiants:array<string, array<string,int>>, calibration:array<string, mixed>, maj_le:string}
     */
    public function modele(): array
    {
        try {
            $st = $this->pdo->prepare('SELECT valeur FROM classement_modele WHERE cle = ?');
            $st->execute([self::CLE]);
            $brut = $st->fetchColumn();
        } catch (Throwable $e) {
            error_log('apprentissage : modèle illisible — ' . $e->getMessage());

            return ['types' => [], 'champs' => [], 'identifiants' => [], 'calibration' => [], 'maj_le' => ''];
        }
        $decode = is_string($brut) ? json_decode($brut, true) : null;
        if (!is_array($decode) || !is_array($decode['types'] ?? null)) {
            return ['types' => [], 'champs' => [], 'identifiants' => [], 'calibration' => [], 'maj_le' => ''];
        }
        $types = [];
        foreach ($decode['types'] as $type => $donnees) {
            if (is_string($type) && is_array($donnees) && is_array($donnees['mots'] ?? null)) {
                $mots = [];
                foreach ($donnees['mots'] as $mot => $compte) {
                    if (is_string($mot)) {
                        $mots[$mot] = (int) $compte;
                    }
                }
                $types[$type] = ['documents' => (int) ($donnees['documents'] ?? 0), 'mots' => $mots];
            }
        }

        $champs = [];
        foreach (($decode['champs'] ?? []) as $champ => $donneesChamp) {
            if (!is_string($champ) || !is_array($donneesChamp) || !is_array($donneesChamp['valeurs'] ?? null)) {
                continue;
            }
            foreach ($donneesChamp['valeurs'] as $valeur => $donnees) {
                if (!is_string($valeur) || !is_array($donnees) || !is_array($donnees['mots'] ?? null)) {
                    continue;
                }
                $mots = [];
                foreach ($donnees['mots'] as $mot => $compte) {
                    if (is_string($mot)) {
                        $mots[$mot] = (int) $compte;
                    }
                }
                $champs[$champ]['valeurs'][$valeur] = ['documents' => (int) ($donnees['documents'] ?? 0), 'mots' => $mots];
            }
        }

        $identifiants = [];
        foreach (($decode['identifiants'] ?? []) as $cle => $emetteurs) {
            if (!is_string($cle) || !is_array($emetteurs)) {
                continue;
            }
            foreach ($emetteurs as $emetteur => $documents) {
                if (is_string($emetteur) && trim($emetteur) !== '') {
                    $identifiants[$cle][$emetteur] = (int) $documents;
                }
            }
        }

        $calibration = [];
        if (is_array($decode['calibration'] ?? null) && is_array($decode['calibration']['tranches'] ?? null)) {
            $tranches = [];
            foreach ($decode['calibration']['tranches'] as $tranche) {
                if (is_array($tranche) && is_numeric($tranche['min'] ?? null) && is_numeric($tranche['max'] ?? null)
                    && is_numeric($tranche['calibre'] ?? null)) {
                    $tranches[] = ['min' => (float) $tranche['min'], 'max' => (float) $tranche['max'],
                        'n' => (int) ($tranche['n'] ?? 0), 'justes' => (int) ($tranche['justes'] ?? 0),
                        'brut' => (float) ($tranche['brut'] ?? 0.0), 'calibre' => (float) $tranche['calibre']];
                }
            }
            if ($tranches !== []) {
                $calibration = ['tranches' => $tranches, 'n' => (int) ($decode['calibration']['n'] ?? 0),
                    'exactitude' => (float) ($decode['calibration']['exactitude'] ?? 0.0),
                    'insuffisant' => false];
            }
        }

        return ['types' => $types, 'champs' => $champs, 'identifiants' => $identifiants,
            'calibration' => $calibration,
            'maj_le' => is_string($decode['maj_le'] ?? null) ? $decode['maj_le'] : ''];
    }

    /**
     * Ajoute les identifiants imprimés dans le bloc du nom validé (signature de l'émetteur).
     *
     * @param array<string, mixed> $modele
     */
    private static function ajouterIdentifiants(array &$modele, string $texte, string $emetteur): void
    {
        $emetteur = trim($emetteur);
        if ($emetteur === '') {
            return;
        }
        $modele['identifiants'] ??= [];
        foreach (Identifiants::extrairePresDe($texte, $emetteur) as $id) {
            $modele['identifiants'][$id] ??= [];
            $modele['identifiants'][$id][$emetteur] = (int) ($modele['identifiants'][$id][$emetteur] ?? 0) + 1;
        }
    }

    /**
     * Entraînement incrémental de la SEULE signature d'émetteur (IBAN/CHE/TVA), sans toucher au
     * classifieur de texte. Utilisé par le banc pour mesurer ce signal isolément.
     */
    public function enregistrerIdentifiants(string $texte, string $emetteur): void
    {
        $emetteur = trim($emetteur);
        if ($emetteur === '') {
            return;
        }
        $modele = $this->modele();
        self::ajouterIdentifiants($modele, $texte, $emetteur);
        $modele['maj_le'] = gmdate(DATE_ATOM);
        $this->ecrire($modele);
    }

    /** @param array<string, mixed> $modele */
    private static function ajouterChamp(array &$modele, string $champ, string $texte, string $valeur): void
    {
        $valeur = trim($valeur);
        if ($valeur === '') {
            return;
        }
        $mots = self::mots($texte);
        if ($mots === []) {
            return;
        }
        $modele['champs'] ??= [];
        $modele['champs'][$champ] ??= ['valeurs' => []];
        $modele['champs'][$champ]['valeurs'][$valeur] ??= ['documents' => 0, 'mots' => []];
        $modele['champs'][$champ]['valeurs'][$valeur]['documents']++;
        foreach ($mots as $mot => $occurrences) {
            $modele['champs'][$champ]['valeurs'][$valeur]['mots'][$mot] =
                (int) ($modele['champs'][$champ]['valeurs'][$valeur]['mots'][$mot] ?? 0) + $occurrences;
        }
    }

    /** @param array<string, mixed> $modele */
    private function ecrire(array $modele): void
    {
        $this->pdo->prepare('INSERT INTO classement_modele (cle, valeur) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), maj_le = NOW()')
            ->execute([self::CLE, (string) json_encode($modele, JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * Probabilités du modèle de Bayes pour un sac de mots (softmax sur les log-vraisemblances).
     * Extrait du classeur pour que la calibration hors échantillon note EXACTEMENT le même modèle.
     *
     * @param array<string, array{documents:int, mots:array<string,int>}> $types
     * @param array<string, int> $mots
     * @return array<string, float>|null probabilités triées, meilleure d'abord
     */
    private static function probabilites(array $types, array $mots): ?array
    {
        if ($types === [] || $mots === []) {
            return null;
        }
        $totalDocuments = 0;
        $vocabulaire = 0;
        foreach ($types as $donnees) {
            $totalDocuments += $donnees['documents'];
            $vocabulaire += count($donnees['mots']);
        }
        if ($totalDocuments < 2) {
            return null;
        }
        $scores = [];
        foreach ($types as $type => $donnees) {
            $score = log(max(1, $donnees['documents']) / $totalDocuments);
            $totalMots = array_sum($donnees['mots']);
            $denominateur = $totalMots + self::ALPHA * max(1, $vocabulaire);
            foreach ($mots as $mot => $occurrences) {
                $p = ((int) ($donnees['mots'][$mot] ?? 0) + self::ALPHA) / $denominateur;
                // Fréquence sous-linéaire : un mot répété 20 fois n'écrase pas la distribution.
                $score += (1.0 + log((float) $occurrences)) * log($p);
            }
            $scores[$type] = $score;
        }
        arsort($scores);

        return self::softmax($scores);
    }

    /**
     * Ajoute un document étiqueté au modèle de TYPE (entraînement complet ou incrémental).
     *
     * @param array<string, mixed> $modele
     * @param array<string, int> $mots
     */
    private static function ajouterType(array &$modele, array $mots, string $type): void
    {
        $type = trim($type);
        if ($type === '' || $mots === []) {
            return;
        }
        /** @var array<string, array{documents:int, mots:array<string,int>}> $types */
        $types = is_array($modele['types'] ?? null) ? $modele['types'] : [];
        $types[$type] ??= ['documents' => 0, 'mots' => []];
        $types[$type]['documents']++;
        foreach ($mots as $mot => $occurrences) {
            $types[$type]['mots'][$mot] = (int) ($types[$type]['mots'][$mot] ?? 0) + $occurrences;
        }
        $modele['types'] = $types;
    }

    /**
     * Sac de mots du modèle : unigrammes utiles et bigrammes adjacents (« releve compte », « bon
     * commande », « decision dispositif »). Les nombres et les mots de liaison sont écartés ; un mot
     * de trois lettres reste utile pour les sigles (TVA, IBAN n'est pas un sigle mais « che » l'est).
     *
     * @return array<string, int> mot => occurrences
     */
    private static function mots(string $texte): array
    {
        $normalise = Regles::normaliser(mb_substr($texte, 0, self::LONGUEUR_MAX));
        $bruts = preg_split('/[^a-z0-9]+/', $normalise) ?: [];
        $mots = [];
        $precedent = '';
        foreach ($bruts as $mot) {
            if (mb_strlen($mot) < self::MIN_MOTS || is_numeric($mot) || in_array($mot, self::MOTS_VIDES, true)) {
                continue;
            }
            $mots[$mot] = (int) ($mots[$mot] ?? 0) + 1;
            if ($precedent !== '') {
                $bigramme = $precedent . ' ' . $mot;
                $mots[$bigramme] = (int) ($mots[$bigramme] ?? 0) + 1;
            }
            $precedent = $mot;
        }

        return $mots;
    }

    /**
     * @param array<string, float> $scores
     * @return array<string, float>
     */
    private static function softmax(array $scores): array
    {
        if ($scores === []) {
            return [];
        }
        $max = max($scores);
        $somme = 0.0;
        $exp = [];
        foreach ($scores as $type => $score) {
            $exp[$type] = exp($score - $max);
            $somme += $exp[$type];
        }

        return array_map(static fn (float $v): float => $somme > 0 ? $v / $somme : 0.0, $exp);
    }

    /** @param array<string, mixed> $meta */
    private function enseignable(array $meta): bool
    {
        if (($meta['statut'] ?? '') === 'valide') {
            return true;
        }

        return is_array($meta['classement'] ?? null) && ($meta['classement']['source'] ?? '') === 'humain';
    }

    /** @return list<string> */
    private function fichiersMeta(): array
    {
        $racine = $this->config->chemin('STORAGE_ROOT', 'storage/documents');
        if (!is_dir($racine)) {
            return [];
        }
        $fichiers = [];
        try {
            $parcours = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($racine, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($parcours as $fichier) {
                if ($fichier instanceof \SplFileInfo && str_ends_with($fichier->getFilename(), '.meta.json')) {
                    $fichiers[] = $fichier->getPathname();
                }
            }
        } catch (Throwable $e) {
            error_log('apprentissage : parcours du fonds interrompu — ' . $e->getMessage());

            return [];
        }
        sort($fichiers);

        return $fichiers;
    }
}
