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
 * les `.meta.json` du fonds (`reconstruire()`), appelé par `php tools/tache.php apprentissage`.
 */
final class Apprentissage
{
    private const CLE = 'bayes';
    private const MIN_MOTS = 4;
    private const LONGUEUR_MAX = 120_000;

    public function __construct(private readonly Config $config, private readonly PDO $pdo)
    {
    }

    /**
     * Reconstruit le modèle depuis les `.meta.json` validés du fonds. Idempotent : le modèle est
     * remplacé, jamais additionné deux fois.
     *
     * @return array{documents:int, types:int}
     */
    public function reconstruire(): array
    {
        /** @var array{types: array<string, array{documents:int, mots:array<string,int>}>, maj_le:string} $modele */
        $modele = ['types' => [], 'maj_le' => gmdate(DATE_ATOM)];
        $documents = 0;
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
            $modele['types'][$type] ??= ['documents' => 0, 'mots' => []];
            $modele['types'][$type]['documents']++;
            foreach ($mots as $mot => $occurrences) {
                $modele['types'][$type]['mots'][$mot] = (int) ($modele['types'][$type]['mots'][$mot] ?? 0) + $occurrences;
            }
            $documents++;
        }
        // Le modèle est remplacé d'un seul coup, sans suppression : le dossier reste la source de vérité.
        $this->ecrire($modele);

        return ['documents' => $documents, 'types' => count($modele['types'])];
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
        $modele['types'][$type] ??= ['documents' => 0, 'mots' => []];
        $modele['types'][$type]['documents']++;
        foreach ($mots as $mot => $occurrences) {
            $modele['types'][$type]['mots'][$mot] = (int) ($modele['types'][$type]['mots'][$mot] ?? 0) + $occurrences;
        }
        $modele['maj_le'] = gmdate(DATE_ATOM);
        $this->ecrire($modele);
    }

    /**
     * @param list<string> $typesConnus
     * @return array{type:string, score:float, documents:int, preuve:string}|null
     */
    public function classer(string $texte, array $typesConnus): ?array
    {
        $modele = $this->modele();
        $connus = array_values(array_intersect($typesConnus, array_keys($modele['types'])));
        if (count($connus) < 2) {
            return null;   // sans comparaison possible, aucune confiance
        }
        $mots = array_keys(self::mots($texte));
        if ($mots === []) {
            return null;
        }
        $totalDocuments = 0;
        $vocabulaire = 0;
        foreach ($modele['types'] as $type => $donnees) {
            $totalDocuments += $donnees['documents'];
            $vocabulaire += count($donnees['mots']);
        }
        if ($totalDocuments < 3) {
            return null;
        }
        $scores = [];
        foreach ($modele['types'] as $type => $donnees) {
            $score = log(max(1, $donnees['documents']) / $totalDocuments);
            $totalMots = array_sum($donnees['mots']);
            foreach ($mots as $mot) {
                $score += log(((int) ($donnees['mots'][$mot] ?? 0) + 1) / ($totalMots + $vocabulaire + 1));
            }
            $scores[$type] = $score;
        }
        arsort($scores);
        $types = array_keys($scores);
        $meilleur = $types[0];
        $second = $types[1];
        $probabilites = self::softmax($scores);
        $score = $probabilites[$meilleur] ?? 0.0;
        if (!in_array($meilleur, $connus, true) || $score < 0.60 || $modele['types'][$meilleur]['documents'] < 2) {
            return null;
        }

        return [
            'type' => $meilleur,
            'score' => round($score, 2),
            'documents' => $modele['types'][$meilleur]['documents'],
            'preuve' => 'appris de ' . $modele['types'][$meilleur]['documents'] . ' validations (texte)',
        ];
    }

    /** @return array{types:array<string, array{documents:int, mots:array<string,int>}>, maj_le:string} */
    public function modele(): array
    {
        try {
            $st = $this->pdo->prepare('SELECT valeur FROM classement_modele WHERE cle = ?');
            $st->execute([self::CLE]);
            $brut = $st->fetchColumn();
        } catch (Throwable $e) {
            error_log('apprentissage : modèle illisible — ' . $e->getMessage());

            return ['types' => [], 'maj_le' => ''];
        }
        $decode = is_string($brut) ? json_decode($brut, true) : null;
        if (!is_array($decode) || !is_array($decode['types'] ?? null)) {
            return ['types' => [], 'maj_le' => ''];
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

        return ['types' => $types, 'maj_le' => is_string($decode['maj_le'] ?? null) ? $decode['maj_le'] : ''];
    }

    /** @param array<string, mixed> $modele */
    private function ecrire(array $modele): void
    {
        $this->pdo->prepare('INSERT INTO classement_modele (cle, valeur) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), maj_le = NOW()')
            ->execute([self::CLE, (string) json_encode($modele, JSON_UNESCAPED_UNICODE)]);
    }

    /** @return array<string, int> mot => occurrences */
    private static function mots(string $texte): array
    {
        $normalise = Regles::normaliser(mb_substr($texte, 0, self::LONGUEUR_MAX));
        $bruts = preg_split('/[^a-z0-9]+/', $normalise) ?: [];
        $mots = [];
        foreach ($bruts as $mot) {
            if (mb_strlen($mot) >= self::MIN_MOTS && !is_numeric($mot)) {
                $mots[$mot] = (int) ($mots[$mot] ?? 0) + 1;
            }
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
