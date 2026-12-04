<?php

declare(strict_types=1);

namespace Ged\Ui;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Numéro de build affiché dans l'en-tête (format `rc2_AAMMJJ_HHMM`).
 *
 * La date et l'heure sont celles du COMMIT DÉPLOYÉ, exprimées en Europe/Zurich. Le calcul est fait
 * au déploiement / à l'installation et écrit dans `var/build.txt` : une requête HTTP ne recalcule
 * jamais le numéro, elle lit le fichier. Si le fichier manque (dépôt de développement), le repli est
 * `git log -1` ; en dernier recours la date du `produit.json`, jamais un écran muet.
 *
 * La version complète (« 0.7.0-rc2 ») reste disponible pour le `title=` du libellé.
 */
final class Build
{
    public const FICHIER = 'var/build.txt';

    /** Motif d'un libellé valide : préfixe (rcN, dev…) + date + heure. */
    public const MOTIF = '/^[a-z0-9]+_\d{6}_\d{4}$/';

    private function __construct(
        public readonly string $libelle,
        public readonly string $titre,
    ) {
    }

    /** Libellé court affiché dans l'en-tête (`rc2_261204_0952`). */
    public function libelle(): string
    {
        return $this->libelle;
    }

    /** Version complète, conservée dans le `title=` du libellé. */
    public function titre(): string
    {
        return $this->titre;
    }

    /** Instant du commit déployé, ou l'instant courant si git est absent (hébergement mutualisé). */
    public static function horodatageDeploiement(string $racine): int
    {
        return self::horodatageCommit($racine) ?? time();
    }

    /** Calcule le libellé à partir de la version et de l'instant du commit. */
    public static function calculer(string $version, int $horodatage): string
    {
        $prefixe = 'dev';
        if (preg_match('/-(rc\d+)$/i', trim($version), $trouve) === 1) {
            $prefixe = strtolower($trouve[1]);
        }
        $instant = (new DateTimeImmutable('@' . $horodatage))->setTimezone(new DateTimeZone('Europe/Zurich'));

        return $prefixe . '_' . $instant->format('ymd_Hi');
    }

    /**
     * Écrit le fichier de build (déploiement / installation). Rejouable : le dernier build déployé gagne.
     *
     * @return string chemin absolu du fichier écrit
     */
    public static function enregistrer(string $racine, string $version, ?int $horodatage = null): string
    {
        $dossier = rtrim($racine, '/\\') . '/var';
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new \RuntimeException("build : impossible de créer $dossier");
        }
        $fichier = $dossier . '/build.txt';
        $libelle = self::calculer($version, $horodatage ?? time());
        if (file_put_contents($fichier, $libelle . "\n", LOCK_EX) === false) {
            throw new \RuntimeException("build : impossible d’écrire $fichier");
        }

        return $fichier;
    }

    /** Lit `var/build.txt`, sinon replie sur le dernier commit, puis sur la date du produit. */
    public static function depuisRacine(string $racine): self
    {
        $version = 'dev';
        $titre = 'K-GED';
        try {
            $produit = Produit::depuisRacine($racine);
            $version = $produit->version;
            $titre = $produit->libelle();
        } catch (Throwable) {
            // produit.json absent ou illisible : le build reste un libellé de développement lisible.
        }

        $fichier = rtrim($racine, '/\\') . '/' . self::FICHIER;
        if (is_file($fichier)) {
            $lu = trim((string) file_get_contents($fichier));
            if (preg_match(self::MOTIF, $lu) === 1) {
                return new self($lu, $titre);
            }
        }

        // Hors développement, une requête HTTP ne lance JAMAIS de processus : `git log -1` coûtait
        // ~100 ms par requête (bootstrap, une requête par widget : ~1 s de pics au navigateur, lot
        // v3-perf). En production le fichier est écrit au déploiement (`tools/build.php`,
        // `tools/installer.php`) ; s'il manque, la date de `produit.json` reste un repli valide et
        // gratuit. Le repli git n'est gardé que pour le développement, où l'instant du commit est utile.
        $horodatage = getenv('APP_ENV') === 'dev' ? self::horodatageCommit($racine) : null;
        if ($horodatage === null) {
            $produitJson = rtrim($racine, '/\\') . '/produit.json';
            $horodatage = is_file($produitJson) ? (int) filemtime($produitJson) : time();
        }

        return new self(self::calculer($version, $horodatage), $titre);
    }

    /** @return array{libelle:string, titre:string} */
    public function enTableau(): array
    {
        return ['libelle' => $this->libelle, 'titre' => $this->titre];
    }

    /** Instant du dernier commit (`%ct`), ou null si git n'est pas disponible (hébergement mutualisé). */
    private static function horodatageCommit(string $racine): ?int
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $descripteurs = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $processus = @proc_open(['git', '-C', $racine, 'log', '-1', '--format=%ct'], $descripteurs, $tuyaux);
        if (!is_resource($processus)) {
            return null;
        }
        $sortie = trim((string) stream_get_contents($tuyaux[1]));
        stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);
        $code = proc_close($processus);
        if ($code !== 0 || preg_match('/^\d{9,}$/', $sortie) !== 1) {
            return null;
        }

        return (int) $sortie;
    }
}
