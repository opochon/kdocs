<?php

declare(strict_types=1);

namespace Ged\Classement\ApprentissageRegles;

use Ged\Base;
use Ged\Classement\EnteteDocument;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\DepotFileserver\DossiersReception;
use Ged\Socle\Fichiers;
use Ged\Sources\Sources;
use PDO;
use RuntimeException;

/**
 * Analyseur EN LECTURE SEULE d'une arborescence existante (dossiers bricolés d'une PME, par exemple
 * « 01 », « 09 », « Fournisseurs/Hornbach/2024 »).
 *
 * Il parcourt le dossier demandé, lit les `.meta.json` posés à côté des pièces déjà indexées, puis
 * déduit des règles candidates :
 * - `émetteur = X → dossier Fournisseurs/X/{année}` ;
 * - `type = Facture ET émetteur = Y → dossier …` ;
 * - `type = T → dossier …` quand plusieurs émetteurs partagent le même dossier.
 *
 * Chaque candidate porte le nombre de pièces qui la confirment et ses contre-exemples (pièces qui
 * réunissent les conditions mais sont rangées ailleurs, et pièces présentes dans le dossier cible
 * qui ne réunissent pas les conditions). L'analyseur n'écrit rien, ne déplace rien et n'appelle
 * aucun service : il rend un tableau que le service décide de publier.
 */
final class Analyseur
{
    public const MIN_CONFIRMATIONS = 2;
    public const MIN_PRECISION = 0.60;

    private const MAX_PIECES = 5000;
    private const MAX_CONTRE_EXEMPLES = 8;
    private const MAX_EXEMPLES = 3;
    private const MAX_GROUPES = 12;

    public function __construct(private readonly Config $config, private readonly ?PDO $pdo = null)
    {
    }

    /**
     * @return array{dossier:string, le:string, pieces:int, pieces_ignorees:int, tronque:bool,
     *               regles:list<array<string, mixed>>, groupements:list<array<string, mixed>>}
     */
    public function analyser(string $dossier, ?int $sourceId = null): array
    {
        if ($sourceId !== null && $sourceId > 1) {
            return $this->analyserSource($dossier, $sourceId);
        }
        $racine = rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
        $relatif = trim(str_replace('\\', '/', $dossier), '/');
        if ($relatif === '.') {
            $relatif = '';
        }
        $absolu = $relatif === '' ? $racine : Fichiers::cheminConfine($racine, $relatif);
        if ($absolu === null) {
            throw new RuntimeException("dossier d’analyse hors du fonds : « " . $dossier . " »");
        }
        if (!is_dir($absolu)) {
            throw new RuntimeException('dossier d’analyse introuvable : '
                . ($relatif === '' ? 'racine du fonds' : '« ' . $relatif . ' »'));
        }

        [$observations, $ignorees, $tronque] = $this->lire($racine, $absolu);
        $regles = $this->deduire($observations);
        $groupements = $this->groupements($observations, $regles);

        return [
            'dossier' => $relatif,
            'le' => gmdate(DATE_ATOM),
            'pieces' => count($observations),
            'pieces_ignorees' => $ignorees,
            'tronque' => $tronque,
            'regles' => $regles,
            'groupements' => $groupements,
        ];
    }

    /**
     * Analyse d'une source documentaire montée (partage PME) : les pièces n'ont pas de
     * `.meta.json` (la source reste en lecture seule), leurs type, émetteur et date sont donc
     * lus dans l'index et le texte déjà extraits par l'indexation sur place.
     *
     * @return array{dossier:string, le:string, pieces:int, pieces_ignorees:int, tronque:bool,
     *               regles:list<array<string, mixed>>, groupements:list<array<string, mixed>>}
     */
    private function analyserSource(string $dossier, int $sourceId): array
    {
        $pdo = $this->pdo ?? Base::pdo($this->config);
        $source = (new Sources($this->config, $pdo))->parId($sourceId);
        if ($source === null) {
            throw new RuntimeException('source documentaire introuvable : ' . $sourceId);
        }
        $racine = rtrim(str_replace('\\', '/', (string) $source['racine']), '/');
        $relatif = trim(str_replace('\\', '/', $dossier), '/');
        if ($relatif === '.') {
            $relatif = '';
        }
        $absolu = $relatif === '' ? $racine : Fichiers::cheminConfine($racine, $relatif);
        if ($absolu === null) {
            throw new RuntimeException("dossier d’analyse hors de la source : « " . $dossier . " »");
        }
        if (!is_dir($absolu)) {
            throw new RuntimeException('dossier d’analyse introuvable : '
                . ($relatif === '' ? 'racine de la source' : '« ' . $relatif . ' »'));
        }

        $requete = $pdo->prepare(
            'SELECT d.id, d.chemin_relatif, d.nom, d.type, d.emetteur, d.date_document, d.meta,'
            . ' (SELECT t.contenu FROM recherche_textes t WHERE t.document_id = d.id AND t.absent_le IS NULL'
            . '  ORDER BY t.maj_le DESC LIMIT 1) AS texte'
            . ' FROM documents d WHERE d.source_id = ? AND d.supprime_le IS NULL AND d.absent_depuis IS NULL'
            . ' ORDER BY d.chemin_relatif ASC LIMIT ?'
        );
        // LIMIT lié en entier : les préparés émulés citeraient un entier passé par execute() comme une
        // chaîne (« LIMIT '5001' »), refusé par MariaDB.
        $requete->bindValue(1, $sourceId, PDO::PARAM_INT);
        $requete->bindValue(2, self::MAX_PIECES + 1, PDO::PARAM_INT);
        $requete->execute();
        $lignes = $requete->fetchAll(PDO::FETCH_ASSOC);
        $tronque = count($lignes) > self::MAX_PIECES;
        if ($tronque) {
            array_pop($lignes);
        }

        $observations = [];
        $ignorees = 0;
        $entete = new EnteteDocument();
        $proprietaire = $this->proprietaire();
        $reception = new DossiersReception($this->config);
        foreach ($lignes as $ligne) {
            $chemin = trim(str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? '')), '/');
            if ($chemin === '' || $reception->estMasque($chemin)) {
                continue;
            }
            if ($relatif !== '' && $chemin !== $relatif && !str_starts_with($chemin, $relatif . '/')) {
                continue;
            }
            $meta = json_decode((string) ($ligne['meta'] ?? '{}'), true);
            $meta = is_array($meta) ? $meta : [];
            $texte = trim((string) ($ligne['texte'] ?? ''));
            $type = trim((string) ($meta['type'] ?? $ligne['type'] ?? ''));
            $emetteur = trim((string) ($meta['emetteur'] ?? $ligne['emetteur'] ?? ''));
            $date = trim((string) ($meta['date'] ?? $ligne['date_document'] ?? ''));
            if ($texte !== '' && ($type === '' || $emetteur === '' || $date === '')) {
                $lu = $entete->lire($texte, (string) ($ligne['nom'] ?? basename($chemin)), $proprietaire);
                if ($type === '' && is_string($lu['type'] ?? null)) {
                    $type = trim((string) $lu['type']);
                }
                if ($emetteur === '' && is_string($lu['emetteur'] ?? null)) {
                    $emetteur = trim((string) $lu['emetteur']);
                }
                if ($date === '' && is_string($lu['date'] ?? null)) {
                    $date = trim((string) $lu['date']);
                }
            }
            if ($type === '' && $emetteur === '' && $date === '') {
                ++$ignorees;
                continue;
            }
            $observations[] = self::observationDepuisValeurs($chemin, $type, $emetteur, $date, $texte);
        }

        $regles = $this->deduire($observations);
        $groupements = $this->groupements($observations, $regles);

        return [
            'dossier' => $relatif,
            'le' => gmdate(DATE_ATOM),
            'pieces' => count($observations),
            'pieces_ignorees' => $ignorees,
            'tronque' => $tronque,
            'regles' => $regles,
            'groupements' => $groupements,
        ];
    }

    /**
     * @return array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}
     */
    private static function observationDepuisValeurs(string $chemin, string $type, string $emetteur, string $date, string $texte): array
    {
        $dossier = dirname($chemin);
        if ($dossier === '.' || $dossier === '/') {
            $dossier = '';
        }
        $annee = preg_match('/^(\d{4})/', $date, $trouve) === 1 ? $trouve[1] : '';

        return [
            'chemin' => $chemin,
            'dossier' => $dossier,
            'dossier_modele' => self::motifDossier($dossier, $annee),
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $date,
            'annee' => $annee,
            'texte' => $texte,
        ];
    }

    /** Identités du propriétaire de la GED, pour ne jamais prendre le client pour l'émetteur. */
    private function proprietaire(): string
    {
        $identites = [];
        foreach (['GED_ORGANISATION', 'GED_NOM', 'GED_MAIL_EXPEDITEUR_NOM', 'GED_ORGANISATION_ADRESSE',
            'GED_ADRESSE', 'GED_ADRESSE_LIGNE', 'GED_ADRESSE_LIGNE1', 'GED_ADRESSE_LIGNE2'] as $cle) {
            $valeur = trim((string) $this->config->get($cle, ''));
            if ($valeur !== '') {
                $identites[] = $valeur;
            }
        }

        return implode('; ', array_values(array_unique($identites)));
    }

    /**
     * Parcours itératif, ordonné et borné. Les dossiers techniques (`.ged`, `.versions`, …) et les
     * fichiers internes ne sont jamais lus.
     *
     * @return array{0:list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}>, 1:int, 2:bool}
     */
    private function lire(string $racine, string $absolu): array
    {
        $observations = [];
        $ignorees = 0;
        $tronque = false;
        $prefixe = rtrim(str_replace('\\', '/', $racine), '/');
        $absolu = rtrim(str_replace('\\', '/', $absolu), '/');
        $relatifRacine = $absolu === $prefixe ? '' : ltrim(substr($absolu, strlen($prefixe)), '/');
        $pile = [$relatifRacine => $absolu];

        while ($pile !== [] && !$tronque) {
            $relDossier = (string) array_key_first($pile);
            $chemin = (string) $pile[$relDossier];
            unset($pile[$relDossier]);
            $entrees = @scandir($chemin);
            if (!is_array($entrees)) {
                continue;
            }
            sort($entrees);
            foreach ($entrees as $nom) {
                if ($nom === '.' || $nom === '..' || Fichiers::estInterne($nom)) {
                    continue;
                }
                $abs = $chemin . '/' . $nom;
                $rel = $relDossier === '' ? $nom : $relDossier . '/' . $nom;
                if (is_link($abs)) {
                    continue;
                }
                if (is_dir($abs)) {
                    $pile[$rel] = $abs;
                    continue;
                }
                if (!is_file($abs) || str_ends_with(strtolower($nom), '.meta.json')) {
                    continue;
                }
                if (count($observations) >= self::MAX_PIECES) {
                    $tronque = true;
                    break;
                }
                $fichierMeta = $abs . '.meta.json';
                if (!is_file($fichierMeta)) {
                    $ignorees++;
                    continue;
                }
                $meta = json_decode((string) @file_get_contents($fichierMeta), true);
                if (!is_array($meta)) {
                    $ignorees++;
                    continue;
                }
                $observations[] = $this->observation($rel, $meta);
            }
        }

        return [$observations, $ignorees, $tronque];
    }

    /**
     * @param array<string, mixed> $meta
     * @return array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}
     */
    private function observation(string $chemin, array $meta): array
    {
        $dossier = dirname($chemin);
        if ($dossier === '.' || $dossier === '/') {
            $dossier = '';
        }
        $type = trim((string) ($meta['type'] ?? ''));
        $emetteur = trim((string) ($meta['emetteur'] ?? ''));
        $date = trim((string) ($meta['date'] ?? ''));
        $annee = preg_match('/^(\d{4})/', $date, $trouve) === 1 ? $trouve[1] : '';
        $texte = $meta['texte'] ?? '';
        if (is_array($texte)) {
            $texte = implode("\n", array_map('strval', $texte));
        }
        $texte = is_string($texte) ? trim($texte) : '';

        return [
            'chemin' => $chemin,
            'dossier' => $dossier,
            'dossier_modele' => self::motifDossier($dossier, $annee),
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $date,
            'annee' => $annee,
            'texte' => $texte,
        ];
    }

    /**
     * Motif de dossier appris : chaque segment d'année (l'année de la pièce, ou toute année à quatre
     * chiffres quand la date manque) devient `{année}`, ce qui fait converger 2024 et 2025 vers la
     * même règle « Fournisseurs/X/{année} ».
     */
    public static function motifDossier(string $dossier, string $annee): string
    {
        $dossier = trim(str_replace('\\', '/', $dossier), '/');
        if ($dossier === '') {
            return '';
        }
        $segments = explode('/', $dossier);
        foreach ($segments as $index => $segment) {
            $estAnnee = preg_match('/^(?:19|20)\d{2}$/', $segment) === 1;
            if ($estAnnee && ($annee === '' || $segment === $annee)) {
                $segments[$index] = '{année}';
            } elseif ($annee !== '' && str_contains($segment, $annee)) {
                $segments[$index] = str_replace($annee, '{année}', $segment);
            }
        }

        return implode('/', $segments);
    }

    /**
     * @param list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}> $observations
     * @return list<array<string, mixed>>
     */
    private function deduire(array $observations): array
    {
        $candidats = [];
        $ajouter = function (array $conditions, string $cible) use (&$candidats, $observations): void {
            $candidat = $this->candidat($conditions, $cible, $observations);
            if ($candidat === null) {
                return;
            }
            $signature = RegleApprise::signature($candidat);
            $candidats[$signature] ??= $candidat;
        };

        $parEmetteur = [];
        foreach ($observations as $observation) {
            if ($observation['emetteur'] === '') {
                continue;
            }
            $cle = Regles::normaliser($observation['emetteur']);
            if ($cle === '') {
                continue;
            }
            $parEmetteur[$cle]['emetteur'] ??= $observation['emetteur'];
            $parEmetteur[$cle]['docs'][] = $observation;
        }

        foreach ($parEmetteur as $groupe) {
            $emetteur = (string) $groupe['emetteur'];
            /** @var list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
             *   emetteur:string, date:string, annee:string, texte:string}> $docs */
            $docs = $groupe['docs'];
            $cible = $this->cibleDominante($docs);
            $cibles = $this->valeursDistinctes($docs, 'dossier_modele');
            $conditionEmetteur = [['champ' => 'emetteur', 'operateur' => 'egal', 'valeur' => $emetteur]];

            if (count($cibles) <= 1) {
                $ajouter($conditionEmetteur, $cible);
                continue;
            }

            $parType = [];
            foreach ($docs as $doc) {
                $type = trim($doc['type']);
                if ($type === '') {
                    continue;
                }
                $cleType = Regles::normaliser($type);
                if ($cleType === '') {
                    continue;
                }
                $parType[$cleType]['type'] ??= $type;
                $parType[$cleType]['docs'][] = $doc;
            }
            $specifiqueAjoute = false;
            foreach ($parType as $sousGroupe) {
                $type = (string) $sousGroupe['type'];
                /** @var list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
                 *   emetteur:string, date:string, annee:string, texte:string}> $docsType */
                $docsType = $sousGroupe['docs'];
                $cibleType = $this->cibleDominante($docsType);
                $conditions = [
                    ['champ' => 'type', 'operateur' => 'egal', 'valeur' => $type],
                    ['champ' => 'emetteur', 'operateur' => 'egal', 'valeur' => $emetteur],
                ];
                if ($this->candidat($conditions, $cibleType, $observations) !== null) {
                    $ajouter($conditions, $cibleType);
                    $specifiqueAjoute = true;
                }
            }
            if (!$specifiqueAjoute) {
                $ajouter($conditionEmetteur, $cible);
            }
        }

        // Règle par type seul : uniquement quand plusieurs émetteurs partagent une même destination
        // (sinon la règle par émetteur, plus précise, couvre déjà le cas).
        $parType = [];
        foreach ($observations as $observation) {
            $type = trim($observation['type']);
            if ($type === '') {
                continue;
            }
            $cle = Regles::normaliser($type);
            if ($cle === '') {
                continue;
            }
            $parType[$cle]['type'] ??= $type;
            $parType[$cle]['docs'][] = $observation;
        }
        foreach ($parType as $groupe) {
            /** @var list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
             *   emetteur:string, date:string, annee:string, texte:string}> $docs */
            $docs = $groupe['docs'];
            if (count($this->valeursDistinctes($docs, 'emetteur')) < 2) {
                continue;
            }
            $type = (string) $groupe['type'];
            $ajouter([['champ' => 'type', 'operateur' => 'egal', 'valeur' => $type]], $this->cibleDominante($docs));
        }

        $liste = array_values($candidats);
        usort($liste, static function (array $a, array $b): int {
            $confiance = (int) ($b['confirmations'] ?? 0) <=> (int) ($a['confirmations'] ?? 0);

            return $confiance !== 0 ? $confiance
                : strcmp((string) ($a['nom'] ?? ''), (string) ($b['nom'] ?? ''));
        });

        return $liste;
    }

    /**
     * @param list<array{champ:string, operateur:string, valeur:string}> $conditions
     * @param list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}> $observations
     * @return array<string, mixed>|null
     */
    private function candidat(array $conditions, string $cible, array $observations): ?array
    {
        $cible = trim($cible, '/');
        if ($cible === '' || $conditions === []) {
            return null;
        }
        $confirmations = 0;
        $manques = 0;
        $intrus = 0;
        $contre = [];
        $exemples = [];
        foreach ($observations as $observation) {
            $correspond = $this->correspond($conditions, $observation);
            $dansCible = $observation['dossier_modele'] === $cible;
            if ($correspond && $dansCible) {
                $confirmations++;
                if (count($exemples) < self::MAX_EXEMPLES) {
                    $exemples[] = $observation['chemin'];
                }
                continue;
            }
            if ($correspond) {
                $manques++;
                if (count($contre) < self::MAX_CONTRE_EXEMPLES) {
                    $contre[] = [
                        'chemin' => $observation['chemin'],
                        'motif' => 'conditions réunies mais rangé dans « '
                            . ($observation['dossier'] !== '' ? $observation['dossier'] : 'la racine') . ' »',
                    ];
                }
                continue;
            }
            if ($dansCible) {
                $intrus++;
                if (count($contre) < self::MAX_CONTRE_EXEMPLES) {
                    $contre[] = [
                        'chemin' => $observation['chemin'],
                        'motif' => 'dans le dossier cible mais conditions non réunies (type « '
                            . $observation['type'] . ' », émetteur « ' . $observation['emetteur'] . ' »)',
                    ];
                }
            }
        }
        if ($confirmations < self::MIN_CONFIRMATIONS) {
            return null;
        }
        $precision = $confirmations / max(1, $confirmations + $manques);
        if ($precision < self::MIN_PRECISION) {
            return null;
        }
        $totalContre = $manques + $intrus;
        $fiabilite = $confirmations / max(1, $confirmations + $totalContre);
        $actions = [['champ' => 'dossier', 'valeur' => $cible]];
        $nom = RegleApprise::nomParDefaut($conditions, $actions);

        return [
            'nom' => $nom,
            'etat' => 'proposee',
            'declencheur' => RegleApprise::DECLENCHEUR,
            'conditions' => $conditions,
            'actions' => $actions,
            'confirmations' => $confirmations,
            'contre_exemples' => $contre,
            'contre_exemples_nombre' => $totalContre,
            'exemples_confirmations' => $exemples,
            'fiabilite' => round($fiabilite, 2),
            'source' => 'statistique',
        ];
    }

    /**
     * @param list<array{champ:string, operateur:string, valeur:string}> $conditions
     * @param array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string} $observation
     */
    private function correspond(array $conditions, array $observation): bool
    {
        return RegleApprise::correspond(['conditions' => $conditions], [
            'type' => $observation['type'],
            'emetteur' => $observation['emetteur'],
            'texte' => $observation['texte'],
        ]);
    }

    /**
     * @param list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}> $docs
     */
    private function cibleDominante(array $docs): string
    {
        $compte = [];
        foreach ($docs as $doc) {
            if ($doc['dossier_modele'] !== '') {
                $compte[$doc['dossier_modele']] = ($compte[$doc['dossier_modele']] ?? 0) + 1;
            }
        }
        if ($compte === []) {
            return '';
        }
        arsort($compte);
        $premier = array_key_first($compte);
        $meilleur = (int) $compte[$premier];
        foreach ($compte as $cible => $nombre) {
            if ((int) $nombre === $meilleur && strcmp((string) $cible, (string) $premier) < 0) {
                $premier = $cible;
            }
        }

        return (string) $premier;
    }

    /**
     * @param list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}> $docs
     * @return list<string>
     */
    private function valeursDistinctes(array $docs, string $champ): array
    {
        $valeurs = [];
        foreach ($docs as $doc) {
            $valeur = Regles::normaliser(trim((string) ($doc[$champ] ?? '')));
            if ($valeur !== '' && !in_array($valeur, $valeurs, true)) {
                $valeurs[] = $valeur;
            }
        }

        return $valeurs;
    }

    /**
     * Groupes que l'analyse statistique ne tranche pas : un émetteur réparti sur plusieurs dossiers
     * sans règle majoritaire, ou un dossier dont les pièces manquent de type ou d'émetteur. C'est
     * le SEUL objet envoyé à l'IA facultative, qui ne fait que les nommer ; aucune règle n'en sort.
     *
     * @param list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}> $observations
     * @param list<array<string, mixed>> $regles
     * @return list<array<string, mixed>>
     */
    private function groupements(array $observations, array $regles): array
    {
        $emetteursRegles = [];
        foreach ($regles as $regle) {
            $emetteur = RegleApprise::condition($regle, 'emetteur');
            if ($emetteur !== '') {
                $emetteursRegles[Regles::normaliser($emetteur)] = true;
            }
        }
        $groupes = [];
        $parEmetteur = [];
        foreach ($observations as $observation) {
            if ($observation['emetteur'] === '') {
                continue;
            }
            $cle = Regles::normaliser($observation['emetteur']);
            if ($cle === '') {
                continue;
            }
            $parEmetteur[$cle]['emetteur'] ??= $observation['emetteur'];
            $parEmetteur[$cle]['docs'][] = $observation;
        }
        foreach ($parEmetteur as $cle => $groupe) {
            if (isset($emetteursRegles[$cle])) {
                continue;
            }
            /** @var list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
             *   emetteur:string, date:string, annee:string, texte:string}> $docs */
            $docs = $groupe['docs'];
            $dossiers = [];
            foreach ($docs as $doc) {
                $nom = $doc['dossier'] !== '' ? $doc['dossier'] : 'racine';
                $dossiers[$nom] = ($dossiers[$nom] ?? 0) + 1;
            }
            arsort($dossiers);
            $groupes[] = [
                'cle' => 'emetteur:' . $cle,
                'type' => 'emetteur',
                'description' => 'Émetteur « ' . (string) $groupe['emetteur'] . ' » réparti sur '
                    . count($dossiers) . ' dossier(s), sans règle majoritaire',
                'pieces' => count($docs),
                'dossiers' => array_keys($dossiers),
                'exemples' => $this->exemplesTextes($docs),
                'libelle' => '',
                'source' => 'statistique',
            ];
        }

        $parDossier = [];
        foreach ($observations as $observation) {
            if ($observation['dossier_modele'] === '' || ($observation['type'] !== '' && $observation['emetteur'] !== '')) {
                continue;
            }
            $parDossier[$observation['dossier_modele']]['dossier'] ??= $observation['dossier'];
            $parDossier[$observation['dossier_modele']]['docs'][] = $observation;
        }
        foreach ($parDossier as $motif => $groupe) {
            /** @var list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
             *   emetteur:string, date:string, annee:string, texte:string}> $docs */
            $docs = $groupe['docs'];
            $groupes[] = [
                'cle' => 'dossier:' . sha1((string) $motif),
                'type' => 'dossier',
                'description' => 'Dossier « ' . (string) $groupe['dossier'] . ' » : ' . count($docs)
                    . ' pièce(s) sans type ou sans émetteur exploitable',
                'pieces' => count($docs),
                'dossiers' => [(string) $groupe['dossier']],
                'exemples' => $this->exemplesTextes($docs),
                'libelle' => '',
                'source' => 'statistique',
            ];
        }

        usort($groupes, static fn (array $a, array $b): int => (int) $b['pieces'] <=> (int) $a['pieces']);

        return array_slice($groupes, 0, self::MAX_GROUPES);
    }

    /**
     * @param list<array{chemin:string, dossier:string, dossier_modele:string, type:string,
     *               emetteur:string, date:string, annee:string, texte:string}> $docs
     * @return list<string>
     */
    private function exemplesTextes(array $docs): array
    {
        $exemples = [];
        foreach ($docs as $doc) {
            if (count($exemples) >= 2) {
                break;
            }
            $extrait = trim((string) preg_replace('/\s+/u', ' ', $doc['texte']));
            $exemples[] = $doc['chemin'] . ($extrait !== '' ? ' — ' . mb_substr($extrait, 0, 100) : '');
        }

        return $exemples;
    }
}
