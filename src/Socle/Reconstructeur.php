<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Config;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Reconstruit l'index documentaire DEPUIS le dossier (porte F12) : le fonds est vidé de l'index puis
 * relu intégralement — documents vivants, corbeille, versions dans `.versions/`. Le dossier fait foi :
 * ce qui n'est pas dans le dossier n'existe pas dans l'index reconstruit.
 *
 * Refuse de tourner tant qu'un document vivant est absent du fonds sans être à la corbeille :
 * reconstruire le ferait disparaître de l'index (zéro perte ; `--forcer` assume, en connaissance de cause).
 * Le journal des déplacements n'est pas reconstruisable depuis le dossier : il est remis à neuf —
 * c'est une trace d'histoire, pas une donnée du fonds.
 */
final class Reconstructeur
{
    private readonly DepotFichiers $depot;
    private readonly ConnectionInterface $db;
    private readonly string $racine;
    /** @var list<string> dossiers de réception : jamais parcourus par l'indexation */
    private readonly array $reception;

    public function __construct(private readonly Config $config)
    {
        $this->depot = new DepotFichiers($config);
        $this->db = BaseYii::connexion($config);
        $this->racine = $this->depot->racine();
        $this->reception = (new \Ged\DepotFileserver\DossiersReception($config))->chemins();
    }

    /** @return array{documents:int, corbeille:int, versions:int} */
    public function reconstruire(bool $forcer = false): array
    {
        // Un fonds qui a existé puis disparu (montage perdu) n'est pas un fonds vide : le relire viderait
        // l'index et le journal des déplacements. Même avec `--forcer`, rien n'est touché tant que le
        // dossier n'est pas revenu.
        $sources = new \Ged\Sources\Sources($this->config);
        $sources->noterFondsPresent($this->depot->sourceId(), $this->racine);
        if (!$sources->disponible($this->depot->sourceId())) {
            throw new \RuntimeException('reconstruction : fonds indisponible (' . $this->racine . ' est introuvable), l\'index n\'est pas touché');
        }
        $absents = $this->db->createCommand('SELECT chemin_relatif FROM documents WHERE supprime_le IS NULL'
            . ' AND absent_depuis IS NOT NULL LIMIT 3')->queryColumn();
        if ($absents !== [] && !$forcer) {
            throw new \RuntimeException('reconstruction : ' . count($absents) . ' document(s) vivant(s) absent(s) du fonds'
                . ' (ex. ' . $absents[0] . ') ; les retrouver ou forcer la reconstruction au prix de leurs lignes');
        }

        // Réserver les numéros du fonds ET de la corbeille avant toute attribution automatique.
        $numerotes = $autres = [];
        foreach (['documents' => $this->racine, 'corbeille' => $this->racine . '/.corbeille'] as $zone => $racine) {
            if (is_dir($racine)) {
                $this->reprendreTemporaires($racine);
            }
            foreach ($this->lireFonds($racine) as $relatif => $absolu) {
                $numero = is_file($absolu) ? (Fichiers::lireMeta($absolu)['_ged_id'] ?? null) : null;
                if (is_int($numero) && $numero > 0) {
                    if (isset($numerotes[$numero])) {
                        throw new \RuntimeException("reconstruction : identifiant $numero en double pour $absolu");
                    }
                    $numerotes[$numero] = [$zone, $relatif, $absolu, $numero];
                } else {
                    $autres[] = [$zone, $relatif, $absolu, null];
                }
            }
        }

        foreach (Schema::TABLES_INDEX as $table) {
            // $table vient de la constante Schema::TABLES_INDEX, jamais d'une saisie : identifiant, pas valeur.
            $this->db->createCommand("TRUNCATE TABLE $table")->execute();   // index uniquement : jamais comptes ni installation
        }

        $stats = ['documents' => 0, 'corbeille' => 0, 'versions' => 0];
        foreach (array_merge($numerotes, $autres) as [$zone, $relatif, $absolu, $numero]) {
            $stats[$zone]++;
            [$id, $versions] = $this->indexer($relatif, $absolu, $numero);
            $stats['versions'] += $versions;
            if ($zone === 'corbeille') {
                $this->db->createCommand('UPDATE documents SET supprime_le = NOW() WHERE id = ?', [1 => $id])->execute();
            }
        }

        return $stats;
    }

    /**
     * Un document relu du dossier : ligne d'index depuis son `.meta.json` (ou son nom), lignes de versions
     * depuis les archives `.versions/<fichier>/vNNN_*`. Rend [identifiant posé, versions posées].
     *
     * @return array{0:int, 1:int}
     */
    private function indexer(string $relatif, string $absolu, ?int $numero): array
    {
        // Objet MULTI-FICHIERS : le document est le dossier, l'index porte la pièce principale, la
        // liste des pièces et la signature du dossier. Les versions vivent PAR PIÈCE dans
        // `.versions/<pièce>/` (fichiers) : rien à poser dans `document_versions`, donc rien à
        // reconstruire — et la reconstruction rend exactement le même index.
        if (MultiFichiers::estDossier($absolu)) {
            $meta = MultiFichiers::metaIndex(
                MultiFichiers::lireMeta($absolu) ?? MultiFichiers::metaMinimale($absolu),
                $absolu,
            );

            return [$this->depot->enregistrer($relatif, $meta, $absolu), 0];
        }

        $meta = is_file("$absolu.meta.json") ? (json_decode((string) file_get_contents("$absolu.meta.json"), true) ?: [])
            : Fichiers::metaMinimale(basename($relatif));
        $id = $this->depot->enregistrer($relatif, $meta, $absolu, $numero);

        $dossierVersions = dirname($absolu) . '/.versions/' . basename($relatif);
        $archives = glob($dossierVersions . '/v*_*') ?: [];
        sort($archives);
        $posees = 0;
        foreach ($archives as $archive) {
            if (preg_match('#/v(\d{3})_[0-9a-f]#', $archive, $m) !== 1) {
                continue;
            }
            $this->depot->poserVersion($id, (int) $m[1], basename($archive), $archive);
            $posees++;
        }

        return [$id, $posees];
    }

    /** Une copie interrompue peut être partielle. La conserver hors index sans deviner son document. */
    private function reprendreTemporaires(string $dossier): void
    {
        foreach (scandir($dossier) ?: [] as $nom) {
            $chemin = "$dossier/$nom";
            if (is_link($chemin)) {
                continue;
            }
            if (!Fichiers::estInterne($nom) && is_dir($chemin)) {
                $this->reprendreTemporaires($chemin);
                continue;
            }
            if (!preg_match('/^\.v-[a-f0-9]{24}\.tmp(?:\.ancien\.tmp)?$/D', $nom) || !is_file($chemin)) {
                continue;
            }
            $verrou = @fopen("$dossier/.verrou-versions", 'c');
            if (!$verrou || !flock($verrou, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException("reconstruction : verrou de version indisponible dans $dossier");
            }
            try {
                $abri = $chemin . '.recupere';
                if (file_exists($abri) || is_link($abri)) {
                    $abri .= '.' . bin2hex(random_bytes(12));
                }
                if (!@rename($chemin, $abri)) {
                    throw new \RuntimeException("reconstruction : reprise impossible de $chemin");
                }
                error_log("reconstruction : temporaire orphelin conservé dans $abri");
            } finally {
                fclose($verrou);
            }
        }
    }

    /**
     * Les documents d'une racine (règles de l'indexeur : internes et `.meta.json` exclus). Un dossier
     * `multi.*` est UN document, et ses pièces ne sont jamais rendues séparément.
     *
     * @return array<string, string> chemin relatif => chemin absolu
     */
    private function lireFonds(string $racine): array
    {
        $exclus = $racine === $this->racine ? $this->reception : [];

        return MultiFichiers::parcourir($racine, $exclus);
    }
}
