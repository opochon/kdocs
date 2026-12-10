<?php

declare(strict_types=1);

namespace Ged\Archivage;

use Ged\Base;
use Ged\Config;
use Ged\Securite\JournalAudit;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Destruction contrôlée des documents échus (lot v5-destruction).
 *
 * Trois règles non négociables :
 * 1. AUCUNE destruction automatique : `aDetruire()` n'est qu'une PROPOSITION, elle ne touche à rien ;
 * 2. la destruction est un acte d'ADMINISTRATEUR, avec confirmation explicite et motif obligatoire ;
 * 3. un document sous gel juridique est toujours exclu, même s'il figure dans la sélection.
 *
 * Le fichier quitte le fonds (contenu, métadonnées, versions et scellement), mais la LIGNE D'INDEX
 * reste : `supprime_le` et `absent_depuis` la marquent détruite, et `empreinte` est conservée. Un
 * procès-verbal PDF (liste, empreintes, date, auteur, motif) est écrit dans `.archivage/destructions/`
 * et chaque pièce est journalisée dans le journal d'audit CHAÎNÉ (`JournalAudit`). Aucun `DELETE` SQL.
 */
final class Destruction
{
    private const DOSSIER = '.archivage/destructions';

    private ?PDO $pdo;
    private ?JournalAudit $journal;

    public function __construct(
        private readonly Config $config,
        private readonly Horloge $horloge,
        ?PDO $pdo = null,
        ?JournalAudit $journal = null,
    ) {
        $this->pdo = $pdo;
        $this->journal = $journal;
    }

    public static function depuisConfig(Config $config, ?Horloge $horloge = null, ?JournalAudit $journal = null): self
    {
        return new self($config, $horloge ?? new HorlogeSysteme(), null, $journal);
    }

    public function racine(): string
    {
        return rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
    }

    public function retention(): Retention
    {
        return new Retention($this->racine(), $this->horloge);
    }

    /**
     * La destruction légale est-elle armée ? Réglage `DESTRUCTION_ACTIVE`, DÉSACTIVÉ PAR DÉFAUT :
     * un produit qui arrive chez un client ne doit jamais pouvoir effacer un document faute de choix
     * explicite. Seule la valeur exacte `1` l'active.
     */
    public function active(): bool
    {
        return $this->config->get('DESTRUCTION_ACTIVE', '0') === '1';
    }

    /**
     * Proposition « à détruire » : toutes les pièces vivantes dont la fin de conservation est atteinte.
     * Le gel juridique est signalé (`gel_juridique`, `detruisible = false`), jamais appliqué ici.
     *
     * @return list<array<string, mixed>>
     */
    public function aDetruire(): array
    {
        $aujourdhui = $this->horloge->maintenant()->format('Y-m-d');
        $retention = $this->retention();
        $lignes = $this->pdo()->query(
            "SELECT id, chemin_relatif, nom, titre, type, date_document, empreinte, taille, meta, statut, cree_le"
            . ' FROM documents WHERE supprime_le IS NULL AND absent_depuis IS NULL'
            . ' ORDER BY date_document ASC, id ASC',
        )->fetchAll();

        $propositions = [];
        foreach ($lignes as $ligne) {
            $id = (int) ($ligne['id'] ?? 0);
            $relatif = str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? ''));
            if ($id < 1 || $relatif === '' || str_starts_with($relatif, '/') || str_contains($relatif, '..')) {
                continue;
            }
            $absolu = $this->racine() . '/' . $relatif;
            $meta = $this->meta($absolu, (string) ($ligne['meta'] ?? ''));
            $type = (string) ($meta['type'] ?? $ligne['type'] ?? '');
            $scellement = Scellement::lire($absolu, $id);
            $scelle = Scellement::estActif($scellement);
            $reference = $this->reference($meta, $ligne, $scellement);
            $echeance = $scelle && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($scellement['echeance'] ?? '')) === 1
                ? (string) $scellement['echeance']
                : $retention->echeance($reference, $type);
            if ($echeance > $aujourdhui) {
                continue;
            }
            $annees = $scelle ? (int) ($scellement['retention_annees'] ?? $retention->annees($type)) : $retention->annees($type);
            $gel = (bool) ($meta['gel_juridique'] ?? false);
            $empreinte = (string) ($ligne['empreinte'] ?? '');
            if (!preg_match('/^[0-9a-f]{64}$/', $empreinte) && is_file($absolu)) {
                $empreinte = (string) hash_file('sha256', $absolu);
            }
            $propositions[] = [
                'document_id' => $id,
                'numero_archive' => $this->numeroArchive($meta, $id, (string) ($ligne['cree_le'] ?? '')),
                'titre' => (string) ($meta['titre'] ?? $ligne['titre'] ?? basename($relatif)),
                'type' => $type !== '' ? $type : 'Sans type',
                'chemin_relatif' => $relatif,
                'empreinte' => $empreinte,
                'taille' => (int) ($ligne['taille'] ?? 0),
                'reference' => $reference,
                'echeance' => $echeance,
                'regle' => ($type !== '' ? $type : 'Sans type') . ' · ' . $annees . ' ans',
                'scelle' => $scelle,
                'scelle_le' => $scelle ? (string) ($scellement['scelle_le'] ?? '') : '',
                'gel_juridique' => $gel,
                'detruisible' => !$gel,
            ];
        }
        usort($propositions, static fn (array $a, array $b): int => [$a['echeance'], $a['titre']] <=> [$b['echeance'], $b['titre']]);

        return $propositions;
    }

    /**
     * Destruction en lot, sur confirmation explicite d'un administrateur (la route vérifie le rôle ;
     * le service vérifie en plus la confirmation et le motif, pour qu'aucun appel ne puisse contourner).
     *
     * @param list<int> $ids
     * @return array{pv: array<string, mixed>|null, detruits: list<array<string, mixed>>, exclus: list<array<string, mixed>>}
     */
    public function detruire(array $ids, string $motif, string $auteur, bool $confirmation): array
    {
        if (!$this->active()) {
            // Réglage produit : la destruction légale est DÉSACTIVÉE PAR DÉFAUT (`DESTRUCTION_ACTIVE=0`).
            // Aucun appel, aucune route ne peut contourner ce refus ; la cause est nommée.
            throw new RuntimeException('destruction refusée : destruction légale désactivée par défaut '
                . '(DESTRUCTION_ACTIVE=0) — aucune pièce n’a été détruite. Pour l’activer, posez DESTRUCTION_ACTIVE=1 '
                . 'dans la configuration de l’instance.');
        }
        if (!$confirmation) {
            throw new RuntimeException('destruction refusée : confirmation explicite absente, aucun document détruit');
        }
        $motif = trim($motif);
        if (mb_strlen($motif) < 3) {
            throw new RuntimeException('destruction refusée : motif obligatoire (au moins 3 caractères)');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            throw new RuntimeException('destruction refusée : aucune pièce sélectionnée');
        }

        $propositions = [];
        foreach ($this->aDetruire() as $proposition) {
            $propositions[(int) $proposition['document_id']] = $proposition;
        }

        $instant = $this->horloge->maintenant();
        $idPv = 'PV-' . $instant->format('Ymd-His') . '-' . bin2hex(random_bytes(3));

        // La preuve doit exister AVANT l'effacement : si le dossier des procès-verbaux n'est pas
        // écrivable, rien n'est détruit (sinon des fichiers quitteraient le fonds sans PV).
        $destructionPossible = false;
        foreach ($ids as $id) {
            $proposition = $propositions[$id] ?? null;
            if ($proposition !== null && empty($proposition['gel_juridique'])) {
                $destructionPossible = true;
                break;
            }
        }
        if ($destructionPossible) {
            $this->preparerPv($idPv);
        }

        $detruits = [];
        $exclus = [];
        foreach ($ids as $id) {
            $proposition = $propositions[$id] ?? null;
            if ($proposition === null) {
                $exclus[] = ['document_id' => $id, 'titre' => '', 'raison' => 'pièce inconnue, absente ou non échue'];
                continue;
            }
            if (!empty($proposition['gel_juridique'])) {
                $exclus[] = ['document_id' => $id, 'titre' => (string) $proposition['titre'],
                    'raison' => 'gel juridique : destruction interdite'];
                continue;
            }
            $absolu = $this->racine() . '/' . (string) $proposition['chemin_relatif'];
            // La ligne d'index est lue AVANT le marquage : son `meta` est le repli si le
            // `.meta.json` a déjà disparu du dossier, pour ne jamais écraser les métadonnées.
            $ancien = $this->ligne($id);
            $meta = $this->meta($absolu, (string) ($ancien['meta'] ?? ''));
            $empreinteMeta = '';
            try {
                $empreinteMeta = Empreintes::meta($absolu);
            } catch (Throwable) {
                // Sans `.meta.json` lisible, l'empreinte du fichier et la ligne d'index suffisent.
            }
            $meta['destruction'] = [
                'pv' => $idPv,
                'le' => $instant->format(\DateTimeInterface::ATOM),
                'par' => $auteur,
                'motif' => $motif,
                'empreinte' => (string) $proposition['empreinte'],
            ];
            $this->marquer($id, $meta, $auteur, $instant->format('Y-m-d H:i:s'));
            try {
                $this->effacer($absolu, $id);
            } catch (Throwable $e) {
                if ($ancien !== null) {
                    $this->restaurerLigne($id, $ancien);
                }
                $exclus[] = ['document_id' => $id, 'titre' => (string) $proposition['titre'],
                    'raison' => 'fichier non effacé : ' . $e->getMessage()];
                continue;
            }
            $document = [
                'document_id' => $id,
                'numero_archive' => (string) $proposition['numero_archive'],
                'titre' => (string) $proposition['titre'],
                'type' => (string) $proposition['type'],
                'chemin_relatif' => (string) $proposition['chemin_relatif'],
                'empreinte' => (string) $proposition['empreinte'],
                'empreinte_meta' => $empreinteMeta,
                'echeance' => (string) $proposition['echeance'],
                'scelle_le' => (string) $proposition['scelle_le'],
                'scelle' => (bool) $proposition['scelle'],
                'taille' => (int) $proposition['taille'],
            ];
            $detruits[] = $document;
            $this->auditer('archivage.destruction', $auteur, [
                'objet' => 'document:' . $id,
                'document' => $id,
                'pv' => $idPv,
                'titre' => (string) $proposition['titre'],
                'chemin' => (string) $proposition['chemin_relatif'],
                'type' => (string) $proposition['type'],
                'echeance' => (string) $proposition['echeance'],
                'empreinte' => (string) $proposition['empreinte'],
                'motif' => $motif,
            ]);
        }

        $pv = null;
        if ($detruits !== []) {
            $pv = [
                'version' => 1,
                'id' => $idPv,
                'date' => $instant->format(\DateTimeInterface::ATOM),
                'auteur' => $auteur,
                'motif' => $motif,
                'total' => count($detruits),
                'documents' => $detruits,
            ];
            $pv['empreinte_pv'] = hash('sha256', $this->canonique($pv));
            $this->ecrirePv($pv);
            $this->journaliserSecteur([
                'action' => 'archivage.destruction',
                'pv' => $idPv,
                'auteur' => $auteur,
                'motif' => $motif,
                'documents' => count($detruits),
                'horodatage' => $instant->format(\DateTimeInterface::ATOM),
            ]);
        }

        return ['pv' => $pv, 'detruits' => $detruits, 'exclus' => $exclus];
    }

    /**
     * Durées de conservation par type de document : la nomenclature (Métadonnées) fournit les types,
     * la table du fonds fournit les années. Aucun type n'est inventé.
     *
     * @return list<array{type:string, annees:int}>
     */
    public function dureesParType(): array
    {
        $types = [];
        try {
            $types = (new \Ged\Socle\Nomenclature($this->config))->types();
        } catch (Throwable) {
            $types = [];
        }
        if ($types === []) {
            $types = \Ged\Socle\Nomenclature::TYPES_DEFAUT;
        }
        try {
            foreach ($this->pdo()->query("SELECT DISTINCT type FROM documents WHERE type IS NOT NULL AND type <> '' ORDER BY type")->fetchAll(PDO::FETCH_COLUMN) as $type) {
                $types[] = (string) $type;
            }
        } catch (Throwable) {
            // Base muette : la nomenclature livrée reste la liste affichable.
        }

        $vus = [];
        $lignes = [];
        $retention = $this->retention();
        foreach ($types as $type) {
            $nom = trim((string) $type);
            if ($nom === '') {
                continue;
            }
            $cle = mb_strtolower($nom);
            if (isset($vus[$cle])) {
                continue;
            }
            $vus[$cle] = true;
            $lignes[] = ['type' => $nom, 'annees' => $retention->annees($nom)];
        }
        usort($lignes, static fn (array $a, array $b): int => strnatcasecmp($a['type'], $b['type']));

        return $lignes;
    }

    /**
     * Modifie les durées par type (acte d'administration tracé dans le journal chaîné).
     *
     * @param array<string, int|string> $durees
     * @return array<string, int>
     */
    public function enregistrerDurees(array $durees, string $auteur): array
    {
        $table = $this->retention()->enregistrerDurees(array_map('intval', $durees));
        $this->auditer('archivage.durees_conservation', $auteur, [
            'objet' => 'archivage:durees',
            'nombre' => count($durees),
        ]);
        $this->journaliserSecteur([
            'action' => 'archivage.durees_conservation',
            'auteur' => $auteur,
            'types' => count($durees),
            'horodatage' => $this->horloge->maintenant()->format(\DateTimeInterface::ATOM),
        ]);

        return $table;
    }

    /** @return list<array<string, mixed>> procès-verbaux, du plus récent au plus ancien */
    public function pvs(): array
    {
        $fichiers = glob($this->racine() . '/' . self::DOSSIER . '/*/pv.json') ?: [];
        $pvs = [];
        foreach ($fichiers as $fichier) {
            $pv = json_decode((string) file_get_contents($fichier), true);
            if (is_array($pv) && isset($pv['id'])) {
                $pvs[] = $pv;
            }
        }
        usort($pvs, static fn (array $a, array $b): int => (string) ($b['date'] ?? '') <=> (string) ($a['date'] ?? ''));

        return $pvs;
    }

    public function cheminJsonPv(string $id): string
    {
        return $this->dossierPv($id) . '/pv.json';
    }

    public function cheminPdf(string $id): string
    {
        return $this->dossierPv($id) . '/pv.pdf';
    }

    /** @return array<string, mixed>|null */
    public function pv(string $id): ?array
    {
        $fichier = $this->cheminJsonPv($id);
        if (!is_file($fichier)) {
            return null;
        }
        $pv = json_decode((string) file_get_contents($fichier), true);

        return is_array($pv) ? $pv : null;
    }

    // ------------------------------------------------------------------ interne

    private function pdo(): PDO
    {
        return $this->pdo ??= Base::pdo($this->config);
    }

    private function journal(): JournalAudit
    {
        return $this->journal ??= new JournalAudit(
            $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson',
        );
    }

    /** @param array<string, scalar|null> $contexte */
    private function auditer(string $action, string $auteur, array $contexte): void
    {
        try {
            $this->journal()->ajouter($action, $auteur, $contexte);
        } catch (Throwable $e) {
            // Une destruction ne doit pas être silencieuse : le PV et le journal du secteur gardent
            // la trace. L'échec du journal chaîné est remonté au journal PHP, jamais avalé.
            error_log('[GEDv2 audit] ' . $action . ' non journalisé : ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $entree */
    private function journaliserSecteur(array $entree): void
    {
        $dossier = $this->racine() . '/.archivage';
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new RuntimeException("destruction : impossible de créer $dossier");
        }
        file_put_contents($dossier . '/journal.ndjson',
            json_encode($entree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $ligne
     * @param array<string, mixed>|null $scellement
     */
    private function reference(array $meta, array $ligne, ?array $scellement): string
    {
        foreach ([$scellement['reference'] ?? null, $meta['date'] ?? null, $ligne['date_document'] ?? null] as $date) {
            if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($date, 0, 10)) === 1) {
                return substr($date, 0, 10);
            }
        }
        $creation = (string) ($ligne['cree_le'] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $creation) === 1 ? substr($creation, 0, 10) : $this->horloge->maintenant()->format('Y-m-d');
    }

    /** @param array<string, mixed> $meta */
    private function numeroArchive(array $meta, int $id, string $creation): string
    {
        $numero = trim((string) ($meta['asn'] ?? ''));
        if ($numero !== '') {
            return $numero;
        }
        $annee = preg_match('/^\d{4}/', $creation) === 1 ? substr($creation, 0, 4) : $this->horloge->maintenant()->format('Y');

        return 'ARC-' . $annee . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed> */
    private function meta(string $absolu, string $metaBase): array
    {
        $fichier = $absolu . '.meta.json';
        $contenu = is_file($fichier) ? file_get_contents($fichier) : $metaBase;
        $meta = is_string($contenu) ? json_decode($contenu, true) : null;

        return is_array($meta) ? $meta : [];
    }

    /** @return array<string, mixed>|null */
    private function ligne(int $id): ?array
    {
        $requete = $this->pdo()->prepare('SELECT supprime_le, supprime_par, absent_depuis, meta FROM documents WHERE id = ?');
        $requete->execute([$id]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $ligne : null;
    }

    /** @param array<string, mixed> $meta */
    private function marquer(int $id, array $meta, string $auteur, string $maintenant): void
    {
        $this->pdo()->prepare('UPDATE documents SET supprime_le = ?, supprime_par = ?, absent_depuis = ?, meta = ? WHERE id = ?')
            ->execute([$maintenant, $auteur, $maintenant,
                json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
    }

    /** @param array<string, mixed> $ancien */
    private function restaurerLigne(int $id, array $ancien): void
    {
        $this->pdo()->prepare('UPDATE documents SET supprime_le = ?, supprime_par = ?, absent_depuis = ?, meta = ? WHERE id = ?')
            ->execute([$ancien['supprime_le'] ?? null, $ancien['supprime_par'] ?? null,
                $ancien['absent_depuis'] ?? null, (string) ($ancien['meta'] ?? '{}'), $id]);
    }

    private function effacer(string $absolu, int $id): void
    {
        $dossierDocument = dirname($absolu);
        $nom = basename($absolu);
        $versions = $dossierDocument . '/.versions/' . $nom;
        if (is_dir($versions)) {
            $this->supprimerDossier($versions);
        } elseif (is_link($versions) || file_exists($versions)) {
            // Une annexe présente sous une forme inattendue ne doit pas être ignorée : sinon le
            // fichier principal disparaît alors qu'une copie reste dans le fonds.
            throw new RuntimeException('annexe non effacée : ' . $versions);
        }
        // Le dossier `.scellement/` est partagé par les pièces du même dossier : on n'efface que les
        // justificatifs, jetons et copies d'historique de CETTE pièce.
        $scellement = $dossierDocument . '/.scellement';
        foreach ([$scellement . '/' . $nom . '.*', $scellement . '/historique/' . $nom . '.*'] as $motif) {
            foreach (glob($motif) ?: [] as $fichier) {
                if (!is_file($fichier) || !@unlink($fichier)) {
                    throw new RuntimeException('annexe non effacée : ' . $fichier);
                }
            }
        }
        // Les aperçus sont des copies dérivées : leur disparition est aussi vérifiée.
        foreach (glob($this->racine() . '/.apercu/' . $id . '.*') ?: [] as $derive) {
            if (!is_file($derive) || !@unlink($derive)) {
                throw new RuntimeException('annexe non effacée : ' . $derive);
            }
        }
        // Le fichier principal part en DERNIER : un échec sur les métadonnées ou une annexe laisse
        // le contenu en place, et la ligne restaurée reste cohérente avec le fonds.
        foreach ([$absolu . '.meta.json', $absolu] as $fichier) {
            if ((is_link($fichier) || file_exists($fichier)) && (!is_file($fichier) || !@unlink($fichier))) {
                throw new RuntimeException('fichier non effacé : ' . $fichier);
            }
        }
    }

    private function supprimerDossier(string $dossier): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        $echecs = [];
        foreach ($it as $fichier) {
            /** @var \SplFileInfo $fichier */
            $ok = $fichier->isDir() ? @rmdir($fichier->getPathname()) : @unlink($fichier->getPathname());
            if (!$ok) {
                $echecs[] = $fichier->getPathname();
            }
        }
        if (!@rmdir($dossier) && is_dir($dossier)) {
            $echecs[] = $dossier;
        }
        if ($echecs !== []) {
            throw new RuntimeException('annexe non effacée : ' . implode(', ', $echecs));
        }
    }

    /** @param array<string, mixed> $pv */
    private function ecrirePv(array $pv): void
    {
        $this->preparerPv((string) $pv['id']);
        $dossier = $this->dossierPv((string) $pv['id']);
        $json = json_encode($pv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false || file_put_contents($dossier . '/pv.json', $json . "\n", LOCK_EX) === false) {
            throw new RuntimeException('destruction : procès-verbal JSON non écrit');
        }
        if (file_put_contents($dossier . '/pv.pdf', PvDestruction::rendre($pv), LOCK_EX) === false) {
            throw new RuntimeException('destruction : procès-verbal PDF non écrit');
        }
    }

    /**
     * Crée (ou vérifie) le dossier du procès-verbal avant tout effacement. Cette vérification est
     * faite en tête de `detruire()` : une preuve impossible à écrire doit refuser l'acte, pas le
     * constater après coup.
     */
    private function preparerPv(string $idPv): void
    {
        $dossier = $this->dossierPv($idPv);
        $parent = dirname($dossier);
        if (is_file($this->racine() . '/.archivage') || is_file($parent)) {
            throw new RuntimeException("destruction refusée : procès-verbal non écrivable ($dossier), aucun document détruit");
        }
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new RuntimeException("destruction refusée : procès-verbal non écrivable ($dossier), aucun document détruit");
        }
        if (!is_writable($dossier)) {
            throw new RuntimeException("destruction refusée : procès-verbal non écrivable ($dossier), aucun document détruit");
        }
    }

    private function dossierPv(string $id): string
    {
        if (preg_match('/^PV-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $id) !== 1) {
            throw new RuntimeException("procès-verbal : identifiant invalide ($id)");
        }

        return $this->racine() . '/' . self::DOSSIER . '/' . $id;
    }

    /** @param array<string, mixed> $pv */
    private function canonique(array $pv): string
    {
        return json_encode($pv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }
}
