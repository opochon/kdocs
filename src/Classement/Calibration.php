<?php

declare(strict_types=1);

namespace Ged\Classement;

/**
 * Calibration de la confiance du classifieur appris (point 3 de la mission v5).
 *
 * Un modèle de Bayes rend une probabilité saturée à 1,00 alors que son exactitude réelle est plus
 * basse : la mesure du banc l'a montré (122 pièces sur 131 à 1,00 pour 87,7 % de types justes).
 * La confiance publiée doit donc être ramenée à ce qu'un humain observe.
 *
 * La table de fiabilité est apprise sur des pièces VALIDÉES tenues hors de l'entraînement
 * (`Apprentissage::calibrer()`). Chaque tranche de score porte son nombre d'observations et son
 * exactitude, lissée par un prior de quatre observations pour qu'une petite tranche ne fasse pas
 * varier la confiance sur un seul cas. Un algorithme isotonique (pool adjacent violators) garantit
 * qu'une confiance calibrée ne recule jamais quand le score brut monte.
 *
 * Aucune donnée de pièce n'est publiée : la table ne contient que des bornes et des taux.
 */
final class Calibration
{
    /** Bornes des tranches de score brut ; la dernière tranche ferme 1,00. */
    private const BORNES = [0.0, 0.50, 0.70, 0.85, 0.95, 1.0];

    /** Prior (en observations) ramené au milieu de chaque tranche : stabilise les petits effectifs. */
    private const FORCE_PRIOR = 4.0;

    /** En dessous, la validation hors échantillon n'apprend rien de fiable. */
    public const MIN_OBSERVATIONS = 8;

    /** @param list<array{min:float,max:float,n:int,justes:int,brut:float,calibre:float}> $tranches */
    private function __construct(
        private readonly array $tranches,
        private readonly int $n,
        private readonly float $exactitude,
        private readonly bool $insuffisant,
    ) {
    }

    /**
     * Construit la table de fiabilité depuis des observations hors échantillon.
     *
     * @param list<array{score:float, juste:bool}> $observations
     * @return array{tranches:list<array{min:float,max:float,n:int,justes:int,brut:float,calibre:float}>, n:int, exactitude:float, insuffisant:bool, log_loss_avant:float, log_loss_apres:float}
     */
    public static function ajuster(array $observations): array
    {
        $propres = [];
        foreach ($observations as $observation) {
            $propres[] = ['score' => max(0.0, min(1.0, (float) $observation['score'])),
                'juste' => (bool) $observation['juste']];
        }
        $n = count($propres);
        $nbTranches = count(self::BORNES) - 1;

        $comptes = [];
        for ($i = 0; $i < $nbTranches; $i++) {
            $comptes[$i] = ['n' => 0, 'justes' => 0, 'somme' => 0.0];
        }
        foreach ($propres as $observation) {
            $i = self::tranche($observation['score']);
            $comptes[$i]['n']++;
            $comptes[$i]['justes'] += $observation['juste'] ? 1 : 0;
            $comptes[$i]['somme'] += $observation['score'];
        }

        // Taux lissé de chaque tranche, puis isotonie : la fiabilité ne décroît jamais avec le score.
        $bruts = [];
        $taux = [];
        $poids = [];
        for ($i = 0; $i < $nbTranches; $i++) {
            $min = self::BORNES[$i];
            $max = self::BORNES[$i + 1];
            $centre = ($min + $max) / 2.0;
            $c = $comptes[$i];
            $bruts[$i] = $c['n'] > 0 ? $c['somme'] / $c['n'] : $centre;
            $taux[$i] = ($c['justes'] + self::FORCE_PRIOR * $centre) / ($c['n'] + self::FORCE_PRIOR);
            $poids[$i] = $c['n'] + self::FORCE_PRIOR;
        }
        $calibres = self::isotone($taux, $poids);

        $tranches = [];
        for ($i = 0; $i < $nbTranches; $i++) {
            $tranches[] = ['min' => self::BORNES[$i], 'max' => self::BORNES[$i + 1],
                'n' => $comptes[$i]['n'], 'justes' => $comptes[$i]['justes'],
                'brut' => round($bruts[$i], 4), 'calibre' => round($calibres[$i], 4)];
        }

        $justes = 0;
        foreach ($propres as $observation) {
            $justes += $observation['juste'] ? 1 : 0;
        }
        $calibration = new self($tranches, $n, $n > 0 ? round($justes / $n, 2) : 0.0,
            $n < self::MIN_OBSERVATIONS);

        return [
            'tranches' => $tranches,
            'n' => $n,
            'exactitude' => $calibration->exactitude,
            'insuffisant' => $calibration->insuffisant,
            'log_loss_avant' => $calibration->logLoss($propres, false),
            'log_loss_apres' => $calibration->logLoss($propres, true),
        ];
    }

    /**
     * @param array<string, mixed> $table ce que `ajuster()` a rendu (ou ce que `modele()` a relu)
     */
    public static function depuisTable(array $table): self
    {
        $tranches = [];
        foreach (($table['tranches'] ?? []) as $tranche) {
            if (is_array($tranche) && is_numeric($tranche['min'] ?? null) && is_numeric($tranche['max'] ?? null)
                && is_numeric($tranche['calibre'] ?? null)) {
                $tranches[] = ['min' => (float) $tranche['min'], 'max' => (float) $tranche['max'],
                    'n' => (int) ($tranche['n'] ?? 0), 'justes' => (int) ($tranche['justes'] ?? 0),
                    'brut' => (float) ($tranche['brut'] ?? 0.0), 'calibre' => (float) $tranche['calibre']];
            }
        }

        return new self($tranches, (int) ($table['n'] ?? 0), (float) ($table['exactitude'] ?? 0.0),
            (bool) ($table['insuffisant'] ?? ($tranches === [])));
    }

    /** Confiance calibrée d'un score brut. Sans table utilisable, le score est rendu tel quel. */
    public function calibrer(float $score): float
    {
        $score = max(0.0, min(1.0, $score));
        if ($this->insuffisant || $this->tranches === []) {
            return $score;
        }
        $i = self::tranche($score);
        if (!isset($this->tranches[$i])) {
            // Table relue partielle : on retombe sur la dernière tranche connue plutôt que d'inventer.
            $i = count($this->tranches) - 1;
        }

        return max(0.0, min(1.0, $this->tranches[$i]['calibre']));
    }

    public function n(): int
    {
        return $this->n;
    }

    public function exactitude(): float
    {
        return $this->exactitude;
    }

    private static function tranche(float $score): int
    {
        $derniere = count(self::BORNES) - 2;
        for ($i = 0; $i < $derniere; $i++) {
            if ($score < self::BORNES[$i + 1]) {
                return $i;
            }
        }

        return $derniere;
    }

    /**
     * Isotonic regression (pool adjacent violators) : rend une suite non décroissante qui respecte
     * au mieux les taux observés, pondérée par le nombre d'observations.
     *
     * @param list<float> $valeurs
     * @param list<float> $poids
     * @return list<float>
     */
    private static function isotone(array $valeurs, array $poids): array
    {
        /** @var list<array{somme:float, poids:float, debut:int, fin:int}> $blocs */
        $blocs = [];
        foreach ($valeurs as $i => $valeur) {
            $poidsBloc = max(1e-9, (float) ($poids[$i] ?? 1.0));
            $blocs[] = ['somme' => $valeur * $poidsBloc, 'poids' => $poidsBloc, 'debut' => $i, 'fin' => $i];
            while (count($blocs) > 1) {
                $dernier = $blocs[count($blocs) - 1];
                $avant = $blocs[count($blocs) - 2];
                if ($avant['somme'] / $avant['poids'] <= $dernier['somme'] / $dernier['poids']) {
                    break;
                }
                array_pop($blocs);
                $blocs[count($blocs) - 1]['somme'] += $dernier['somme'];
                $blocs[count($blocs) - 1]['poids'] += $dernier['poids'];
                $blocs[count($blocs) - 1]['fin'] = $dernier['fin'];
            }
        }
        $resultat = array_fill(0, count($valeurs), 0.0);
        foreach ($blocs as $bloc) {
            $valeur = $bloc['somme'] / $bloc['poids'];
            for ($i = $bloc['debut']; $i <= $bloc['fin']; $i++) {
                $resultat[$i] = $valeur;
            }
        }

        return $resultat;
    }

    /**
     * @param list<array{score:float, juste:bool}> $observations
     */
    private function logLoss(array $observations, bool $apres): float
    {
        if ($observations === []) {
            return 0.0;
        }
        $somme = 0.0;
        foreach ($observations as $observation) {
            $p = $apres ? $this->calibrer($observation['score']) : $observation['score'];
            $p = max(1e-6, min(1.0 - 1e-6, $p));
            $somme += -log($observation['juste'] ? $p : 1.0 - $p);
        }

        return round($somme / count($observations), 3);
    }
}
