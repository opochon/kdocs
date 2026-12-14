<?php

declare(strict_types=1);

namespace Ged\Ingestion;

/**
 * Dossier d'ingestion. Un fichier n'est pris que lorsqu'il est STABLE (même taille et même date à deux relevés
 * successifs : un scanner qui écrit encore n'est jamais lu à moitié), puis il est DÉPLACÉ dans la zone de
 * travail (renommage atomique) : il ne peut pas être pris deux fois.
 * Les dossiers et fichiers cachés (point initial) sont ignorés.
 */
final class SourceDossier implements Source
{
    private const EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'tif', 'tiff', 'docx', 'doc', 'xlsx', 'xls', 'odt', 'ods', 'rtf', 'txt', 'eml', 'msg'];

    public function __construct(
        private readonly string $dossier,
        private readonly string $zoneTravail,
        private readonly string $fichierEtat,   // mémoire des tailles vues au relevé précédent
    ) {
    }

    /** @return list<Entree> */
    public function relever(): array
    {
        $entrees = $this->enAttente();
        if (!is_dir($this->dossier)) {
            return $entrees;
        }
        $vus = is_file($this->fichierEtat) ? (json_decode((string) file_get_contents($this->fichierEtat), true) ?: []) : [];
        $maintenant = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($this->dossier, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $f) => !str_starts_with($f->getFilename(), '.'),
        ));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (!$f->isFile() || !in_array(strtolower($f->getExtension()), self::EXTENSIONS, true)) {
                continue;
            }
            $cle = $f->getPathname();
            $signature = $f->getSize() . ':' . $f->getMTime();
            $maintenant[$cle] = $signature;
            if (($vus[$cle] ?? null) !== $signature) {
                continue;   // vu pour la première fois ou encore en écriture : on attend le relevé suivant
            }
            $cible = $this->zoneTravail . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '-' . self::nomSur($f->getFilename());
            if (!is_dir($this->zoneTravail)) {
                mkdir($this->zoneTravail, 0775, true);
            }
            // Le déplacement et l'INSERT ne sont pas atomiques. Garder le nom original
            // et la cible jusqu'à la confirmation de tout le relevé par le pilote.
            $ligne = "\n" . json_encode([basename($cible), $f->getFilename()], JSON_THROW_ON_ERROR) . "\n";
            if (file_put_contents($this->journal(), $ligne, FILE_APPEND | LOCK_EX) !== strlen($ligne)) {
                throw new \RuntimeException('ingestion : déplacement non journalisé');
            }
            if (@rename($cle, $cible)) {
                unset($maintenant[$cle]);
                $this->rendus[$cible] = true;
                $entrees[] = new Entree($cible, 'dossier', $f->getFilename());
            }
        }
        // Sans cette mémoire, aucun fichier ne serait jamais « stable » : son dossier doit exister (trouvé par le banc F1).
        if (!is_dir(dirname($this->fichierEtat))) {
            mkdir(dirname($this->fichierEtat), 0775, true);
        }
        file_put_contents($this->fichierEtat, json_encode($maintenant, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $entrees;
    }

    /** @var array<string, true> pièces déjà rendues par cette instance (idempotence du relevé) */
    private array $rendus = [];

    private function journal(): string
    {
        return $this->zoneTravail . '/.dossier-en-attente.ndjson';
    }

    /** @return list<Entree> */
    private function enAttente(): array
    {
        if (!is_file($this->journal())) {
            return [];
        }
        $lignes = file($this->journal(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lignes === false) {
            throw new \RuntimeException('ingestion : journal des déplacements illisible');
        }
        $entrees = [];
        foreach ($lignes as $ligne) {
            $paire = json_decode($ligne, true);
            // Une ligne interrompue précède forcément le renommage.
            if (!is_array($paire) || !is_string($paire[0] ?? null) || !is_string($paire[1] ?? null)
                || basename($paire[0]) !== $paire[0]) {
                continue;
            }
            $chemin = $this->zoneTravail . '/' . $paire[0];
            // Reprise après coupure seulement : dans un même passage, une pièce déjà rendue
            // ne l'est pas une seconde fois (le relevé reste idempotent).
            if (is_file($chemin) && !is_link($chemin) && !isset($this->rendus[$chemin])) {
                $this->rendus[$chemin] = true;
                $entrees[] = new Entree($chemin, 'dossier', $paire[1]);
            }
        }

        return $entrees;
    }

    /** Après un passage interrompu : les pièces en attente redeviennent livrables. */
    public function reprendre(): void
    {
        $this->rendus = [];
    }

    public function confirmerReleve(): void
    {
        if (is_file($this->journal()) && file_put_contents($this->journal(), '', LOCK_EX) === false) {
            throw new \RuntimeException('ingestion : confirmation du relevé impossible');
        }
    }

    public static function nomSur(string $nom): string
    {
        $nom = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $nom) ?? 'fichier';

        return mb_substr(trim($nom, '._') ?: 'fichier', 0, 120);
    }
}
