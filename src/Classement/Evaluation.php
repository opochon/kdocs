<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Contrats\Classeur;
use RuntimeException;

/**
 * Banc d'évaluation du classement : lit `attendu.json`, extrait le texte de chaque PDF par le lecteur
 * injecté (en production, `pdftotext -layout`, le même que l'ingestion), fait proposer une fiche par le
 * classeur, puis mesure champ par champ.
 *
 * Le banc est FICTIF : le corpus vit dans `tests/corpus/classement-eval/`, aucune donnée réelle.
 * La même classe sert au banc CLI (`tools/classement/evaluer.php`) et au test PHPUnit qui fige les cibles.
 */
final class Evaluation
{
    private \Closure $lecteur;

    /**
     * @param callable(string):string $lecteur chemin du PDF → texte (pages séparées par \f)
     */
    public function __construct(
        private readonly string $corpus,
        private readonly Classeur $classeur,
        callable $lecteur,
    ) {
        $this->lecteur = \Closure::fromCallable($lecteur);
    }

    /**
     * Charge et valide le fichier attendu : au moins 40 pièces synthétiques, champs obligatoires.
     *
     * @return array{version:string, cibles:array<string, float|int>, pieces:list<array<string, mixed>>}
     */
    public function attendu(): array
    {
        $fichier = rtrim($this->corpus, '/\\') . '/attendu.json';
        if (!is_file($fichier)) {
            throw new RuntimeException('banc de classement : attendu.json absent dans ' . $this->corpus);
        }
        $doc = json_decode((string) file_get_contents($fichier), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($doc) || !is_array($doc['pieces'] ?? null)) {
            throw new RuntimeException('banc de classement : attendu.json illisible');
        }
        if (count($doc['pieces']) < 40) {
            throw new RuntimeException('banc de classement : au moins 40 pièces sont exigées, ' . count($doc['pieces']) . ' trouvées');
        }

        return $doc;
    }

    /**
     * Mesure une passe du classeur. L'IA (réelle, simulée ou nulle) est déjà branchée dans le classeur.
     *
     * @return array{
     *   documents:int, type:array{ok:int,total:int,taux:float}, emetteur:array{ok:int,total:int,taux:float},
     *   date:array{ok:int,total:int,taux:float},
     *   titre:array{non_numeriques:int,non_numeriques_strict:int,total:int,taux:float,taux_strict:float},
     *   titre_exact:int, valides:int, taux_valide:float, erreurs_parmi_valides:int,
     *   taux_erreurs_parmi_valides:float,
     *   confusion:array<string, array<string, int>>, detail:list<array<string, mixed>>
     * }
     */
    public function mesurer(): array
    {
        $doc = $this->attendu();
        $mes = [
            'documents' => 0,
            'type' => ['ok' => 0, 'total' => 0, 'taux' => 0.0],
            'emetteur' => ['ok' => 0, 'total' => 0, 'taux' => 0.0],
            'date' => ['ok' => 0, 'total' => 0, 'taux' => 0.0],
            'titre' => ['non_numeriques' => 0, 'non_numeriques_strict' => 0, 'total' => 0, 'taux' => 0.0, 'taux_strict' => 0.0],
            'titre_exact' => 0,
            'valides' => 0,
            'taux_valide' => 0.0,
            'erreurs_parmi_valides' => 0,
            'taux_erreurs_parmi_valides' => 0.0,
            'confusion' => [],
            'detail' => [],
        ];

        foreach ($doc['pieces'] as $piece) {
            $fichier = (string) $piece['fichier'];
            $chemin = rtrim($this->corpus, '/\\') . '/pdf/' . $fichier;
            if (!is_file($chemin)) {
                throw new RuntimeException('banc de classement : PDF absent ' . $chemin . ' (lancer tools/classement/generer-corpus.php)');
            }
            $texte = ($this->lecteur)($chemin);
            if (trim($texte) === '') {
                throw new RuntimeException('banc de classement : texte vide pour ' . $fichier);
            }
            $r = $this->classeur->proposer($texte, [], $fichier);
            $mes['documents']++;

            $typeAttendu = $piece['type'] !== null ? (string) $piece['type'] : null;
            $emetteurAttendu = isset($piece['emetteur']) ? (string) $piece['emetteur'] : null;
            $dateAttendue = isset($piece['date']) ? (string) $piece['date'] : null;

            $typeOk = Regles::memeType($r['type'] ?? null, $typeAttendu);
            $emetteurOk = self::emetteurOk($r['emetteur'] ?? null, $emetteurAttendu);
            $dateOk = self::dateOk($r['date'] ?? null, $dateAttendue);
            $titreNonNumerique = self::titreNonNumerique((string) ($r['titre'] ?? ''), $fichier);
            $titreNonNumeriqueStrict = $titreNonNumerique && !self::titreEgaleNomFichier((string) ($r['titre'] ?? ''), $fichier);

            $mes['type']['total']++;
            $mes['type']['ok'] += (int) $typeOk;
            $mes['emetteur']['total']++;
            $mes['emetteur']['ok'] += (int) $emetteurOk;
            $mes['date']['total']++;
            $mes['date']['ok'] += (int) $dateOk;
            $mes['titre']['total']++;
            $mes['titre']['non_numeriques'] += (int) $titreNonNumerique;
            $mes['titre']['non_numeriques_strict'] += (int) $titreNonNumeriqueStrict;
            $mes['titre_exact'] += (int) self::titreExact((string) ($r['titre'] ?? ''), (string) ($piece['titre'] ?? ''));
            $mes['valides'] += (int) $r['valide'];
            // Une validation seule n'est juste que si TOUS les champs publiés sont justes, titre compris :
            // un titre purement numérique (« 005 », « 003 ») reste une erreur, même avec type/émetteur/date bons.
            $erreur = (bool) $r['valide'] && (!$typeOk || !$emetteurOk || !$dateOk || !$titreNonNumerique);
            $mes['erreurs_parmi_valides'] += (int) $erreur;

            $cleType = $typeAttendu ?? '(aucun)';
            $clePropose = $r['type'] !== null && $r['type'] !== '' ? (string) $r['type'] : '(aucun)';
            $mes['confusion'][$cleType][$clePropose] = ($mes['confusion'][$cleType][$clePropose] ?? 0) + 1;

            $mes['detail'][] = [
                'id' => (string) ($piece['id'] ?? ''),
                'fichier' => $fichier,
                'type_attendu' => $typeAttendu,
                'type_propose' => $r['type'] ?? null,
                'emetteur_attendu' => $emetteurAttendu,
                'emetteur_propose' => $r['emetteur'] ?? null,
                'date_attendue' => $dateAttendue,
                'date_proposee' => $r['date'] ?? null,
                'titre_attendu' => $piece['titre'] ?? null,
                'titre_propose' => $r['titre'] ?? null,
                'titre_non_numerique' => $titreNonNumerique,
                'valide' => (bool) $r['valide'],
                'source' => $r['source'],
                'preuve' => $r['preuve'] ?? null,
                'raison' => $r['raison'] ?? null,
            ];
        }

        foreach (['type', 'emetteur', 'date'] as $champ) {
            $mes[$champ]['taux'] = $mes[$champ]['total'] > 0 ? round($mes[$champ]['ok'] / $mes[$champ]['total'], 4) : 0.0;
        }
        $mes['titre']['taux'] = $mes['titre']['total'] > 0 ? round($mes['titre']['non_numeriques'] / $mes['titre']['total'], 4) : 0.0;
        $mes['titre']['taux_strict'] = $mes['titre']['total'] > 0 ? round($mes['titre']['non_numeriques_strict'] / $mes['titre']['total'], 4) : 0.0;
        $mes['taux_valide'] = $mes['documents'] > 0 ? round($mes['valides'] / $mes['documents'], 4) : 0.0;
        $mes['taux_erreurs_parmi_valides'] = $mes['valides'] > 0
            ? round($mes['erreurs_parmi_valides'] / $mes['valides'], 4)
            : 0.0;

        return $mes;
    }

    /**
     * Porte de qualité du banc : cibles de type, émetteur, date, titres non numériques ET titres
     * exacts, plus zéro erreur parmi les documents classés sans contrôle. Une porte qui ne regarde
     * que « non numérique » laisse passer un titre réduit à sa référence (« NET-2026-0087 »).
     *
     * @param array<string, mixed> $mesure
     * @param array<string, float|int> $cibles
     */
    public static function porte(array $mesure, array $cibles): bool
    {
        $titreTotal = (int) ($mesure['titre']['total'] ?? 0);
        $titreExact = (int) ($mesure['titre_exact'] ?? 0);
        $tauxTitreExact = $titreTotal > 0 ? $titreExact / $titreTotal : 0.0;

        return (float) ($mesure['type']['taux'] ?? 0.0) >= (float) $cibles['type']
            && (float) ($mesure['emetteur']['taux'] ?? 0.0) >= (float) $cibles['emetteur']
            && (float) ($mesure['date']['taux'] ?? 0.0) >= (float) $cibles['date']
            && (int) ($mesure['titre']['non_numeriques'] ?? 0) >= $titreTotal - (int) ($cibles['titres_numeriques'] ?? 0)
            && $tauxTitreExact >= (float) ($cibles['titre'] ?? 0.9)
            && (int) ($mesure['erreurs_parmi_valides'] ?? 0) === 0;
    }

    /**
     * Client IA déterministe pour le banc : chaque pièce reçoit la vérité du corpus. Par défaut, le
     * titre proposé est le nom de fichier sans extension quand il est numérique — c'est exactement le
     * défaut observé sur une instance réelle (« 005 », « 003 »), et le classeur doit le refuser.
     *
     * @param list<array<string, mixed>> $pieces
     */
    public static function clientSimule(array $pieces, bool $titreFichierNumerique = true): ClientIa
    {
        $reponses = [];
        foreach ($pieces as $piece) {
            $fichier = (string) ($piece['fichier'] ?? '');
            $stem = pathinfo($fichier, PATHINFO_FILENAME);
            $titre = $titreFichierNumerique && preg_match('/^\d+$/', $stem) === 1
                ? $stem
                : (isset($piece['titre']) ? (string) $piece['titre'] : null);
            $reponses[$stem] = new ReponseIa(
                type: isset($piece['type']) ? (string) $piece['type'] : null,
                emetteur: isset($piece['emetteur']) ? (string) $piece['emetteur'] : null,
                titre: $titre,
                date: isset($piece['date']) ? (string) $piece['date'] : null,
                montant: null,
                etiquettes: [],
                confiance: 0.99,
                modele: 'simule-classement-eval',
            );
        }

        return new class ($reponses) implements ClientIa {
            /** @param array<string, ReponseIa> $reponses */
            public function __construct(private readonly array $reponses)
            {
            }

            public function classer(string $texte, string $nomFichier, array $typesConnus): ?ReponseIa
            {
                return $this->reponses[pathinfo($nomFichier, PATHINFO_FILENAME)] ?? null;
            }

            public function aExpire(): bool
            {
                return false;
            }

            public function disponible(): bool
            {
                return true;
            }

            public function modele(): string
            {
                return 'simule-classement-eval';
            }
        };
    }

    private static function emetteurOk(?string $propose, ?string $attendu): bool
    {
        if ($attendu === null) {
            return $propose === null || trim($propose) === '';
        }
        if ($propose === null || trim($propose) === '') {
            return false;
        }

        return Regles::emetteursCorrespondent($propose, $attendu)
            || Regles::normaliser($propose) === Regles::normaliser($attendu);
    }

    private static function dateOk(?string $propose, ?string $attendu): bool
    {
        if ($attendu === null) {
            return $propose === null || $propose === '';
        }

        return $propose === $attendu;
    }

    /** Un titre purement numérique (ou vide) n'est pas un titre de pièce. */
    private static function titreNonNumerique(string $titre, string $fichier): bool
    {
        $titre = trim($titre);
        if ($titre === '') {
            return false;
        }
        if (preg_match('/^[\d\s.,\-\/]+$/', $titre) === 1) {
            return false;
        }

        return !self::titreEgaleNomFichier($titre, $fichier);
    }

    private static function titreEgaleNomFichier(string $titre, string $fichier): bool
    {
        $stem = pathinfo($fichier, PATHINFO_FILENAME);
        if ($stem === '') {
            return false;
        }

        return Regles::normaliser($titre) === Regles::normaliser($stem);
    }

    /** Comparaison stricte (casse et accents neutralisés) : un titre réduit à une référence ne passe pas. */
    private static function titreExact(string $propose, string $attendu): bool
    {
        $p = Regles::normaliser($propose);
        $a = Regles::normaliser($attendu);

        return $p !== '' && $a !== '' && $p === $a;
    }
}
