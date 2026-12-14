<?php

declare(strict_types=1);

namespace Ged\Sauvegarde;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Base;
use Ged\Config;
use Ged\Securite\JournalAudit;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Restauration depuis une archive de sauvegarde.
 *
 * - Restauration COMPLÈTE : uniquement dans une instance VIDE (aucun document en base, aucun
 *   fichier dans le fonds) et après confirmation explicite. Le manifeste est vérifié AVANT toute
 *   écriture ; une instance en service est refusée, jamais écrasée silencieusement.
 * - Restauration d'UN document : le fichier vivant n'est jamais remplacé ; s'il existe, la copie
 *   restaurée part sous `.restaurations/<horodatage>/` et le journal le trace.
 */
final class Restauration
{
    public function __construct(
        private readonly Config $config,
        private readonly ?RestaurateurBase $base = null,
        private readonly ?JournalAudit $audit = null,
    ) {
    }

    /**
     * @return array{ok:bool, documents:int, fichiers:int, ecarts:list<string>, archive:string, env:string}
     */
    public function restaurerComplete(string $archive, bool $confirme, string $auteur = 'systeme'): array
    {
        if (!is_file($archive)) {
            throw new ErreurSauvegarde('manifeste / archive : fichier introuvable — ' . $archive);
        }
        if (!$confirme) {
            throw new ErreurSauvegarde('restauration complète : la confirmation explicite est requise'
                . ' (aucun écrasement silencieux d’une instance en service)');
        }
        $travail = sys_get_temp_dir() . '/kged-restauration-' . bin2hex(random_bytes(6));
        try {
            if (!@mkdir($travail, 0700)) {
                throw new ErreurSauvegarde('restauration : extraction privée impossible');
            }
            Archive::extraire($archive, $travail);
            $verification = Manifeste::verifier($travail);
            if (!$verification['ok']) {
                throw new ErreurSauvegarde('manifeste de la sauvegarde NON vérifié : '
                    . implode(' ; ', array_slice($verification['ecarts'], 0, 8)));
            }
            $this->exigerInstanceVide();
            $env = $this->restaurerConfiguration($travail . '/configuration/.env');
            $sql = $travail . '/base.sql';
            ($this->base ?? new RestaurateurMariaDb($this->config))->rejouer($sql, $this->config);
            $this->copierContenu($travail . '/documents', $this->config->chemin('STORAGE_ROOT', 'storage/documents'));
            $this->restaurerJournal($travail . '/journal/audit.ndjson');
            $manifeste = $verification['manifeste'];
            $this->journaliser('restauration_complete', $auteur, [
                'archive' => basename($archive),
                'documents' => (int) ($manifeste['documents'] ?? 0),
                'base' => (string) ($manifeste['base'] ?? ''),
                'env' => $env,
            ]);

            return [
                'ok' => true,
                'documents' => (int) ($manifeste['documents'] ?? 0),
                'fichiers' => (int) $verification['fichiers'],
                'ecarts' => [],
                'archive' => basename($archive),
                'env' => $env,
            ];
        } finally {
            $this->supprimer($travail);
        }
    }

    /**
     * @return array{chemin:string, ecrase:bool, archive:string, documents:int}
     */
    public function restaurerDocument(string $archive, string $cheminRelatif, string $auteur = 'systeme'): array
    {
        $chemin = self::cheminSur($cheminRelatif);
        if (!is_file($archive)) {
            throw new ErreurSauvegarde('manifeste / archive : fichier introuvable — ' . $archive);
        }
        $travail = sys_get_temp_dir() . '/kged-restauration-doc-' . bin2hex(random_bytes(6));
        try {
            if (!@mkdir($travail, 0700)) {
                throw new ErreurSauvegarde('restauration : extraction privée impossible');
            }
            Archive::extraire($archive, $travail);
            $verification = Manifeste::verifier($travail);
            if (!$verification['ok']) {
                throw new ErreurSauvegarde('manifeste de la sauvegarde NON vérifié : '
                    . implode(' ; ', array_slice($verification['ecarts'], 0, 8)));
            }
            $source = $travail . '/documents/' . $chemin;
            if (!is_file($source)) {
                throw new ErreurSauvegarde('document absent de la sauvegarde : ' . $chemin);
            }
            $racine = rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
            $ecrase = is_file($racine . '/' . $chemin) || is_dir($racine . '/' . $chemin);
            $préfixe = '';
            if ($ecrase) {
                $préfixe = '.restaurations/' . (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))
                    ->format('Ymd-His') . '-';
                $préfixe .= bin2hex(random_bytes(2)) . '/';
            }
            $cible = $racine . '/' . $préfixe . $chemin;
            $this->assurerDossier(dirname($cible));
            if (!copy($source, $cible)) {
                throw new ErreurSauvegarde('document : copie impossible — ' . $chemin);
            }
            if (is_file($source . '.meta.json')) {
                copy($source . '.meta.json', $cible . '.meta.json');
            }
            $this->restaurerVersions($travail . '/documents/' . self::dossierVersions($chemin), $racine . '/' . $préfixe . self::dossierVersions($chemin));
            $this->journaliser('restauration_document', $auteur, [
                'archive' => basename($archive),
                'chemin' => $chemin,
                'ecrase' => $ecrase,
            ]);

            return [
                'chemin' => $préfixe . $chemin,
                'ecrase' => $ecrase,
                'archive' => basename($archive),
                'documents' => (int) ($verification['manifeste']['documents'] ?? 0),
            ];
        } finally {
            $this->supprimer($travail);
        }
    }

    /** Diagnostic pour l'écran : l'instance est-elle vide et restaurable ? */
    public function instanceVide(): bool
    {
        return $this->documentsBase() === 0 && $this->fichiersFonds(1) === 0;
    }

    /** @throws ErreurSauvegarde si l'instance n'est pas vide */
    private function exigerInstanceVide(): void
    {
        $documents = $this->documentsBase();
        $fichiers = $this->fichiersFonds();
        if ($documents > 0 || $fichiers > 0) {
            throw new ErreurSauvegarde(sprintf(
                'restauration complète refusée : l’instance n’est pas vide (%d document(s) en base, %d fichier(s)'
                . ' dans le fonds). Utilisez une installation neuve ; aucun écrasement silencieux.',
                $documents,
                $fichiers,
            ));
        }
    }

    private function documentsBase(): int
    {
        try {
            $pdo = Base::pdo($this->config);
            $existe = $pdo->query("SHOW TABLES LIKE 'documents'")->fetchColumn();
            if ($existe === false || $existe === null) {
                return 0;
            }

            return (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn();
        } catch (Throwable $e) {
            throw new ErreurSauvegarde('restauration complète refusée : l’état de la base est illisible ('
                . $e->getMessage() . ') — aucune écriture');
        }
    }

    private function fichiersFonds(int $limite = 0): int
    {
        $racine = $this->config->chemin('STORAGE_ROOT', 'storage/documents');
        if (!is_dir($racine)) {
            return 0;
        }
        $nombre = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($racine, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if ($f->isFile()) {
                $nombre++;
                if ($limite > 0 && $nombre >= $limite) {
                    return $nombre;
                }
            }
        }

        return $nombre;
    }

    /** Remet la configuration à l’administrateur sans jamais l’activer. */
    private function restaurerConfiguration(string $source): string
    {
        if (!is_file($source)) {
            return 'aucune';
        }
        $code = realpath($this->config->racine());
        if ($code === false || dirname($code) === $code) {
            throw new ErreurSauvegarde('configuration restaurée : racine du code indéterminée');
        }
        $dossier = dirname($code) . '/.kged-restauration-' . bin2hex(random_bytes(12));
        if (!@mkdir($dossier, 0700)) {
            throw new ErreurSauvegarde('configuration restaurée : dossier privé inaccessible hors du code');
        }
        $cible = $dossier . '/.env.restaure-' . (new DateTimeImmutable('now'))->format('Ymd-His');
        $flux = @fopen($cible, 'xb');
        if ($flux === false) {
            throw new ErreurSauvegarde('configuration restaurée : création impossible — ' . $cible);
        }
        try {
            $contenu = file_get_contents($source);
            if (!chmod($cible, 0600) || $contenu === false || fwrite($flux, $contenu) !== strlen($contenu)
                || !fflush($flux)) {
                throw new ErreurSauvegarde('configuration restaurée : écriture privée impossible — ' . $cible);
            }
        } finally {
            fclose($flux);
        }

        return $cible;
    }

    /** Le journal d'audit de l'archive est déposé à part : le journal vivant n'est jamais réécrit. */
    private function restaurerJournal(string $source): void
    {
        if (!is_file($source)) {
            return;
        }
        $dossier = $this->config->chemin('RESTAURATIONS_ROOT', 'var/restaurations')
            . '/' . (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format('Ymd-His');
        $this->assurerDossier($dossier);
        if (!copy($source, $dossier . '/audit-archive.ndjson')) {
            throw new ErreurSauvegarde('journal d’audit restauré : copie impossible');
        }
    }

    private function restaurerVersions(string $source, string $cible): void
    {
        if (!is_dir($source)) {
            return;
        }
        $this->copyPourCopieDossier($source, $cible);
    }

    private function copyPourCopieDossier(string $source, string $cible): void
    {
        $this->assurerDossier($cible);
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            $relatif = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen(rtrim(str_replace('\\', '/', $source), '/'))), '/');
            $destination = rtrim($cible, '/\\') . '/' . $relatif;
            if ($f->isDir()) {
                $this->assurerDossier($destination);
            } else {
                $this->assurerDossier(dirname($destination));
                copy($f->getPathname(), $destination);
            }
        }
    }

    private function copierContenu(string $source, string $cible): void
    {
        $this->assurerDossier($cible);
        if (!is_dir($source)) {
            return;
        }
        $this->copyPourCopieDossier($source, $cible);
    }

    private static function dossierVersions(string $chemin): string
    {
        $dossier = str_replace('\\', '/', dirname($chemin));
        $base = basename($chemin);

        return ($dossier === '.' ? '' : $dossier . '/') . '.versions/' . $base;
    }

    /** Chemin relatif sûr : refus des chemins absolus, des lecteurs Windows et de toute remontée `..`. */
    public static function cheminSur(string $chemin): string
    {
        $normalise = str_replace('\\', '/', trim($chemin));
        $normalise = ltrim($normalise, '/');
        if ($normalise === '' || str_contains($normalise, "\0")) {
            throw new ErreurSauvegarde('restauration : chemin de document vide ou invalide');
        }
        if (preg_match('#^[A-Za-z]:#', $normalise) === 1) {
            throw new ErreurSauvegarde('restauration : un chemin absolu n’est pas accepté — ' . $chemin);
        }
        foreach (explode('/', $normalise) as $segment) {
            if ($segment === '..') {
                throw new ErreurSauvegarde('restauration : chemin hors de l’archive refusé — ' . $chemin);
            }
        }

        return $normalise;
    }

    private function assurerDossier(string $dossier): void
    {
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new ErreurSauvegarde('dossier impossible à créer : ' . $dossier);
        }
    }

    private function supprimer(string $chemin): void
    {
        if (!is_dir($chemin)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($chemin, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($chemin);
    }

    /** @param array<string, scalar|null> $contexte */
    private function journaliser(string $action, string $auteur, array $contexte): void
    {
        try {
            ($this->audit ?? new JournalAudit($this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
                ->ajouter($action, $auteur, $contexte);
        } catch (Throwable $e) {
            error_log('[GEDv2 sauvegarde] journal de restauration indisponible : ' . $e->getMessage());
        }
    }
}
