<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Config;
use PDO;

/**
 * Trace de l'exécutant de l'ingestion : chaque passage (tâche planifiée ou relais web) écrit l'heure, sa
 * source et son bilan dans `<zone de travail>/executant.json`. Le produit en tire une alerte quand des
 * documents attendent et que personne n'est passé depuis le seuil — un dépôt ne reste plus jamais
 * « en attente » en silence (recette rc1 du 02-12).
 */
final class Executant
{
    public const FICHIER = 'executant.json';

    public function __construct(private readonly string $dossier, private readonly int $seuilMinutes = 10)
    {
    }

    public static function depuisConfig(Config $config): self
    {
        return new self(Fabrique::zoneTravail($config), max(1, (int) $config->get('INGESTION_ALERTE_MINUTES', '10')));
    }

    /** @param array<string, mixed> $bilan */
    public function noter(string $source, array $bilan, ?\DateTimeImmutable $quand = null): void
    {
        $quand ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if (!is_dir($this->dossier)) {
            @mkdir($this->dossier, 0775, true);
        }
        $chemin = $this->dossier . '/' . self::FICHIER;
        $provisoire = $chemin . '.' . bin2hex(random_bytes(3)) . '.tmp';
        $json = json_encode([
            'dernier_passage' => $quand->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),
            'source' => $source,
            'bilan' => $bilan,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (@file_put_contents($provisoire, (string) $json) !== false) {
            @rename($provisoire, $chemin);   // atomique : un lecteur ne voit jamais une trace à moitié écrite
        }
    }

    /**
     * Trace du tour d'amélioration OCR, conservée À CÔTÉ du dernier passage d'ingestion : l'un
     * n'efface jamais l'autre.
     *
     * @param array<string, mixed> $bilan
     */
    public function noterOcr(array $bilan): void
    {
        if (!is_dir($this->dossier)) {
            @mkdir($this->dossier, 0775, true);
        }
        $chemin = $this->dossier . '/' . self::FICHIER;
        $etat = [];
        if (is_file($chemin)) {
            $brut = json_decode((string) @file_get_contents($chemin), true);
            $etat = is_array($brut) ? $brut : [];
        }
        $etat['ocr'] = ['le' => gmdate(DATE_ATOM), 'bilan' => $bilan];
        $provisoire = $chemin . '.' . bin2hex(random_bytes(3)) . '.tmp';
        $json = json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (is_string($json) && @file_put_contents($provisoire, $json) !== false) {
            @rename($provisoire, $chemin);
        }
    }

    /** @return array<string, mixed>|null */
    public function dernierOcr(): ?array
    {
        $chemin = $this->dossier . '/' . self::FICHIER;
        if (!is_file($chemin)) {
            return null;
        }
        $brut = json_decode((string) @file_get_contents($chemin), true);

        return is_array($brut) && is_array($brut['ocr'] ?? null) ? $brut['ocr'] : null;
    }

    /** @return array{quand: \DateTimeImmutable, source: string}|null */
    public function dernierPassage(): ?array
    {
        $chemin = $this->dossier . '/' . self::FICHIER;
        if (!is_file($chemin)) {
            return null;
        }
        $donnees = json_decode((string) @file_get_contents($chemin), true);
        if (!is_array($donnees) || !is_string($donnees['dernier_passage'] ?? null)) {
            return null;
        }
        try {
            $quand = new \DateTimeImmutable($donnees['dernier_passage']);
        } catch (\Exception) {
            return null;
        }

        return ['quand' => $quand, 'source' => is_string($donnees['source'] ?? null) ? $donnees['source'] : 'inconnue'];
    }

    /**
     * @return array{niveau: 'ok'|'alerte', depuis_minutes: ?int, source: ?string, en_attente: int, message: string}
     */
    public function etat(int $enAttente, ?\DateTimeImmutable $maintenant = null): array
    {
        $maintenant ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $dernier = $this->dernierPassage();
        $minutes = $dernier !== null ? max(0, intdiv($maintenant->getTimestamp() - $dernier['quand']->getTimestamp(), 60)) : null;
        $attente = $enAttente . ' document' . ($enAttente > 1 ? 's' : '') . ' attend' . ($enAttente > 1 ? 'ent' : '');
        // Message HUMAIN : aucun chemin de commande technique à l'écran (recette rc2). Le geste est
        // nommé (« Suivi des traitements ») et le bandeau porte le lien.
        $remede = 'Demandez à un administrateur de vérifier le service d’ingestion, puis ouvrez « Suivi des traitements ».';

        if ($enAttente > 0 && $minutes === null) {
            $niveau = 'alerte';
            $message = "L’ingestion n’est jamais passée : $attente. $remede";
        } elseif ($enAttente > 0 && $minutes >= $this->seuilMinutes) {
            $niveau = 'alerte';
            $message = "Aucun passage de l’ingestion depuis $minutes min : $attente. $remede";
        } else {
            $niveau = 'ok';
            $message = $dernier === null
                ? 'Aucun passage enregistré ; rien n’attend.'
                : "Dernier passage de l’ingestion il y a $minutes min (" . $dernier['source'] . ').';
        }

        return ['niveau' => $niveau, 'depuis_minutes' => $minutes, 'source' => $dernier['source'] ?? null,
            'en_attente' => $enAttente, 'message' => $message];
    }

    /** Le relais web ne passe que si aucun exécutant n'est passé depuis `$minutes`. */
    public function doitRelayer(int $minutes, ?\DateTimeImmutable $maintenant = null): bool
    {
        $maintenant ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $dernier = $this->dernierPassage();

        return $dernier === null || $maintenant->getTimestamp() - $dernier['quand']->getTimestamp() >= $minutes * 60;
    }

    /** Documents reçus et pas encore rangés (ni en erreur). */
    public static function enAttente(PDO $pdo): int
    {
        try {
            return (int) $pdo->query("SELECT COUNT(*) FROM ingestion_travaux WHERE etat IN ('recu', 'decoupe', 'pret')")->fetchColumn();
        } catch (\PDOException|\Yiisoft\Db\Exception\Exception) {
            return 0;
        }
    }
}
