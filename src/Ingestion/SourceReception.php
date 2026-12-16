<?php

declare(strict_types=1);

namespace Ged\Ingestion;

/**
 * Dossier de RÉCEPTION : le copieur y dépose ses scans, dans un sous-dossier du partage servi par la
 * GED. Cette source ne déplace et ne supprime JAMAIS le fichier d'origine : elle en copie une pièce
 * stable dans la zone de travail pour l'ingestion, qui la rangera et la fera apparaître dans
 * « À traiter ». Une mémoire de signatures évite de recopier indéfiniment le même original ; un
 * fichier modifié (nouvelle signature) est repris.
 */
final class SourceReception implements Source
{
    private const EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'tif', 'tiff', 'docx', 'doc', 'xlsx', 'xls', 'odt', 'ods', 'rtf', 'txt', 'eml', 'msg'];

    public function __construct(
        private readonly string $dossier,
        private readonly string $zoneTravail,
        private readonly string $fichierEtat,
    ) {
    }

    /** @return list<Entree> */
    public function relever(): array
    {
        if (!is_dir($this->dossier)) {
            return [];
        }
        $etat = $this->lireEtat();
        $entrees = [];

        // Reprise après coupure : les copies déjà posées et non confirmées sont redonnées.
        foreach ($etat['attente'] as $attente) {
            $copie = (string) ($attente['copie'] ?? '');
            if ($copie !== '' && is_file($copie)) {
                $entrees[] = new Entree($copie, 'reception', (string) ($attente['nom'] ?? basename($copie)));
            }
        }
        if ($entrees !== []) {
            return $entrees;
        }

        $maintenant = [];
        foreach ($this->fichiers() as $chemin => $signature) {
            $maintenant[$chemin] = $signature;
            if (($etat['traites'][$chemin] ?? '') === $signature) {
                continue;
            }
            if (($etat['signatures'][$chemin] ?? '') !== $signature) {
                continue;   // vu pour la première fois ou encore en écriture : stable au prochain relevé
            }
            $cible = $this->copierDansTravail($chemin);
            $etat['attente'][] = ['original' => $chemin, 'signature' => $signature, 'copie' => $cible, 'nom' => basename($chemin)];
            $entrees[] = new Entree($cible, 'reception', basename($chemin));
        }
        $etat['signatures'] = $maintenant;
        // Un original disparu ou renommé ne garde pas une vieille signature.
        $etat['traites'] = array_intersect_key($etat['traites'], $maintenant);
        $this->ecrireEtat($etat);

        return $entrees;
    }

    /** Après une interruption : les copies en attente seront redonnées au prochain relevé. */
    public function reprendre(): void
    {
        // L'état « attente » est conservé tel quel : rien n'est perdu.
    }

    /** Le relevé a été accepté par le pilote : les originaux sont marqués traités pour cette signature. */
    public function confirmerReleve(): void
    {
        $etat = $this->lireEtat();
        foreach ($etat['attente'] as $attente) {
            $original = (string) ($attente['original'] ?? '');
            $signature = (string) ($attente['signature'] ?? '');
            if ($original !== '' && $signature !== '') {
                $etat['traites'][$original] = $signature;
            }
        }
        $etat['attente'] = [];
        $this->ecrireEtat($etat);
    }

    /** @return array<string, string> chemin absolu => signature taille:date */
    private function fichiers(): array
    {
        $fichiers = [];
        $dossier = rtrim(str_replace('\\', '/', $this->dossier), '/');
        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $f): bool => !str_starts_with($f->getFilename(), '.'),
            ),
        );
        foreach ($it as $fichier) {
            /** @var \SplFileInfo $fichier */
            if (!$fichier->isFile() || !in_array(strtolower($fichier->getExtension()), self::EXTENSIONS, true)) {
                continue;
            }
            $chemin = str_replace('\\', '/', $fichier->getPathname());
            $fichiers[$chemin] = $fichier->getSize() . ':' . $fichier->getMTime();
        }
        ksort($fichiers);

        return $fichiers;
    }

    private function copierDansTravail(string $original): string
    {
        $dossier = rtrim(str_replace('\\', '/', $this->zoneTravail), '/') . '/recus';
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new \RuntimeException('réception : zone de travail impossible à créer');
        }
        $nomSur = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', basename($original)) ?? 'fichier';
        $nomSur = mb_substr(trim($nomSur, '._') ?: 'fichier', 0, 100);
        $cible = $dossier . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '-' . $nomSur;
        if (!@copy($original, $cible) || !is_file($cible)) {
            throw new \RuntimeException('réception : copie de travail impossible pour ' . basename($original));
        }

        return $cible;
    }

    /** @return array{signatures:array<string,string>, traites:array<string,string>, attente:list<array<string,string>>} */
    private function lireEtat(): array
    {
        $defaut = ['signatures' => [], 'traites' => [], 'attente' => []];
        if (!is_file($this->fichierEtat)) {
            return $defaut;
        }
        $decode = json_decode((string) @file_get_contents($this->fichierEtat), true);
        if (!is_array($decode)) {
            return $defaut;
        }
        $signatures = [];
        foreach (is_array($decode['signatures'] ?? null) ? $decode['signatures'] : [] as $chemin => $signature) {
            if (is_string($chemin) && is_string($signature)) {
                $signatures[$chemin] = $signature;
            }
        }
        $traites = [];
        foreach (is_array($decode['traites'] ?? null) ? $decode['traites'] : [] as $chemin => $signature) {
            if (is_string($chemin) && is_string($signature)) {
                $traites[$chemin] = $signature;
            }
        }
        $attente = [];
        foreach (is_array($decode['attente'] ?? null) ? $decode['attente'] : [] as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            $propre = [];
            foreach (['original', 'signature', 'copie', 'nom'] as $cle) {
                $propre[$cle] = (string) ($ligne[$cle] ?? '');
            }
            if ($propre['copie'] !== '') {
                $attente[] = $propre;
            }
        }

        return ['signatures' => $signatures, 'traites' => $traites, 'attente' => $attente];
    }

    /**
     * @param array{signatures:array<string,string>, traites:array<string,string>, attente:list<array<string,string>>} $etat
     */
    private function ecrireEtat(array $etat): void
    {
        $dossier = dirname($this->fichierEtat);
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new \RuntimeException('réception : état impossible à écrire');
        }
        $json = json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('réception : état non encodable');
        }
        $temporaire = $this->fichierEtat . '.tmp';
        if (file_put_contents($temporaire, $json, LOCK_EX) === false || !rename($temporaire, $this->fichierEtat)) {
            @unlink($temporaire);
            throw new \RuntimeException('réception : publication de l’état impossible');
        }
    }
}
