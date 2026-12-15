<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\JournalAudit;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use Ged\Socle\MultiFichiers;
use PDO;

/**
 * Gestes d'écriture de la bibliothèque : déplacer, mettre à la corbeille. Aucun n'efface une donnée
 * utilisateur : le fichier, son `.meta.json` et ses versions suivent ensemble ; la suppression est une
 * MISE À LA CORBEILLE (ligne d'index conservée, `supprime_le` renseigné).
 *
 * Les droits sont ceux de la GED, pas ceux du navigateur : la permission HTTP est vérifiée par la garde
 * centrale, puis le service exige le niveau « modifier » sur le dossier source ET cible. Un document
 * scellé refuse la mutation par `Archivage\Garde`.
 */
final class Mutations
{
    private const MAX_IDS = 100;

    private readonly PDO $pdo;
    private readonly \Ged\Sources\Sources $sources;

    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        /** Source ciblée par les gestes de dossier (source par défaut si absente). */
        private readonly int $sourceId = 1,
    ) {
        $this->pdo = \Ged\Base::pdo($config);
        $this->sources = new \Ged\Sources\Sources($config, $this->pdo);
    }

    /**
     * Refuse et journalise si le document appartient à une source non autorisée.
     *
     * @param array<string, mixed> $fiche
     * @return array{id:int, nom:string, chemin:?string, chemin_affiche:string, racine:string,
     *   lecture_seule:bool, groupes:list<string>, est_defaut:bool, ordre:int, disponible:bool, statut:string}
     */
    private function sourceDeFiche(array $fiche, string $etape): array
    {
        $sourceId = (int) ($fiche['source_id'] ?? 1);

        return $this->sources->exigerAcces($sourceId, $this->compte, $this->administrateur, $etape, $this->auteur());
    }

    /** Racine disque d'une source (STORAGE_ROOT pour la source par défaut). */
    private function racineSource(int $sourceId): string
    {
        if ($sourceId <= 1) {
            return rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
        }

        return $this->sources->racine($sourceId);
    }

    private function depotSource(int $sourceId): DepotFichiers
    {
        return new DepotFichiers($this->config, null, $sourceId);
    }

    /** Source d'un document d'index (1 si absent). */
    private function sourceDocument(int $idDocument): int
    {
        $requete = $this->pdo->prepare('SELECT source_id FROM documents WHERE id = ? LIMIT 1');
        $requete->execute([$idDocument]);
        $sourceId = $requete->fetchColumn();

        return $sourceId === false || $sourceId === null ? 1 : max(1, (int) $sourceId);
    }

    /**
     * Déplace des documents vers un dossier existant du fonds.
     *
     * @param list<int> $ids
     * @return int nombre de documents réellement déplacés
     */
    public function deplacer(array $ids, mixed $cible, ?int $sourceCible = null): int
    {
        $ids = $this->identifiants($ids);
        $sourceCible ??= $this->sourceDocument($ids[0]);
        // L'accès et le mode lecture seule de la source de destination sont exigés avant tout octet.
        $this->sources->exigerEcriture($sourceCible, 'déplacement', $this->compte, $this->administrateur, 'déplacement', $this->auteur());
        $depot = $this->depotSource($sourceCible);
        $racine = $this->racineSource($sourceCible);
        if (Fichiers::cheminConfine($racine, (string) $cible) === null) {
            throw new ErreurExplorateur(400, 'déplacement', 'chemin de destination invalide');
        }
        $cible = Chemin::normaliser($cible);
        if (\Ged\DepotFileserver\DossiersReception::depuisConfig($this->config)->estMasque($cible)) {
            throw new ErreurExplorateur(403, 'déplacement', 'un dossier de réception masqué n’est pas une destination');
        }
        if ($cible !== '' && !is_dir($racine . '/' . $cible)) {
            throw new ErreurExplorateur(404, 'déplacement', 'dossier cible introuvable');
        }
        if ($cible !== '' && \Ged\Socle\MultiFichiers::estDossier($racine . '/' . $cible)) {
            throw new ErreurExplorateur(409, 'déplacement', 'un objet multi-fichiers n’est pas un dossier de destination');
        }
        $this->exigerDroit($cible, 'modifier');

        try {
            return $depot->sousVerrouDocuments($ids,
                fn (): int => $this->deplacerSousVerrou($depot, $ids, $racine, $cible, $sourceCible));
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 409) {
                throw new ErreurExplorateur(409, 'déplacement', $e->getMessage());
            }
            throw $e;
        }
    }

    /** @param list<int> $ids */
    private function deplacerSousVerrou(DepotFichiers $depot, array $ids, string $racine, string $cible, int $sourceCible): int
    {
        // L'index et le journal sont validés ensemble, une fois tout le lot déplacé.
        $retours = [];
        $this->pdo->beginTransaction();
        try {
            foreach ($ids as $id) {
                $fiche = $depot->fiche($id);
                if ($fiche === null) {
                    throw new ErreurExplorateur(404, 'déplacement', "document $id introuvable");
                }
                if ($fiche['supprime_le'] !== null) {
                    throw new ErreurExplorateur(409, 'déplacement', "le document $id est à la corbeille");
                }
                $sourceOrigine = $this->sourceDeFiche($fiche, 'déplacement');
                $this->sources->verifierEcriture($sourceOrigine, 'déplacement', 'déplacement');
                $ancien = (string) $fiche['chemin_relatif'];
                if (\Ged\DepotFileserver\DossiersReception::depuisConfig($this->config)->estMasque($ancien)) {
                    throw new ErreurExplorateur(404, 'déplacement', "document $id introuvable");
                }
                $dossierSource = dirname($ancien) === '.' ? '' : dirname($ancien);
                if ($dossierSource === $cible && (int) $sourceOrigine['id'] === $sourceCible) {
                    continue;
                }
                $this->exigerDroit($ancien, 'modifier');

                $absolu = $depot->cheminAbsoluDocument($id, $ancien);
                if (class_exists(\Ged\Archivage\Garde::class)) {
                    \Ged\Archivage\Garde::interdireMutation($absolu, 'déplacement', $id);
                }

                $apres = Fichiers::deplacerAvecAnnexes($absolu, $racine . ($cible === '' ? '' : '/' . $cible) . '/' . basename($absolu));
                $retours[] = [$apres, $absolu];
                $nouveau = substr(str_replace('\\', '/', $apres), strlen($racine) + 1);
                $nom = \Ged\Socle\MultiFichiers::estDossier($apres)
                    ? (\Ged\Socle\MultiFichiers::principal($apres) ?? basename($apres))
                    : basename($apres);

                $etape = 'index';
                try {
                    $maj = $this->pdo->prepare('UPDATE documents SET source_id = ?, chemin_relatif = ?, nom = ? WHERE id = ? AND chemin_relatif = ?');
                    $maj->execute([$sourceCible, $nouveau, $nom, $id, $ancien]);
                    if ($maj->rowCount() !== 1) {
                        throw new \RuntimeException('Document absent ou déjà déplacé');
                    }
                    $etape = 'journal';
                    $this->pdo->prepare('INSERT INTO document_deplacements (document_id, chemin_avant, chemin_apres, cause, auteur)'
                        . ' VALUES (?, ?, ?, ?, ?)')
                        ->execute([$id, $ancien, $nouveau, 'deplacement', $this->auteur()]);
                } catch (\Throwable $erreur) {
                    error_log("déplacement de $ancien : échec ($etape) : " . $erreur->getMessage());
                    throw new \RuntimeException("déplacement de $ancien : échec du traitement ($etape)", 0, $erreur);
                }
                $this->indexerRecherche($nouveau, $sourceCible);
            }
            $this->pdo->commit();
        } catch (\Throwable $erreur) {
            $message = $erreur->getMessage();
            try {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (\Throwable $annulation) {
                $message .= ' ; annulation SQL impossible : ' . $annulation->getMessage();
            }
            foreach (array_reverse($retours) as [$apres, $absolu]) {
                try {
                    $retour = Fichiers::deplacerAvecAnnexes($apres, $absolu);
                    if ($retour !== $absolu) {
                        $message .= " ; emplacement initial occupé, document remis en $retour";
                    }
                } catch (\Throwable $retourErreur) {
                    $message .= " ; retour impossible de $apres vers $absolu : " . $retourErreur->getMessage();
                }
            }
            if ($message !== $erreur->getMessage()) {
                throw new \RuntimeException($message, 0, $erreur);
            }
            throw $erreur;
        }

        return count($retours);
    }

    /**
     * Renomme l'OBJET (titre affiché dans la bibliothèque, écrit dans le `.meta.json` voisin). Le nom
     * technique du fichier reste stable : deux objets peuvent porter le même titre sans se heurter sur
     * le disque, et un titre n'est pas une clé.
     */
    public function renommer(int $id, string $titre, string $auteur): string
    {
        $titre = trim($titre);
        if ($titre === '') {
            throw new ErreurExplorateur(400, 'renommage', 'le nom du document est requis');
        }
        if (mb_strlen($titre) > 512) {
            throw new ErreurExplorateur(400, 'renommage', 'le nom du document est trop long (512 caractères)');
        }
        $depot = new DepotFichiers($this->config);
        $fiche = $depot->fiche($id);
        if ($fiche === null) {
            throw new ErreurExplorateur(404, 'renommage', "document $id introuvable");
        }
        if ($fiche['supprime_le'] !== null) {
            throw new ErreurExplorateur(409, 'renommage', "le document $id est à la corbeille");
        }
        $source = $this->sourceDeFiche($fiche, 'renommage');
        $this->sources->verifierEcriture($source, 'renommage', 'renommage');
        $this->exigerDroit((string) $fiche['chemin_relatif'], 'modifier');
        $this->depotSource((int) $source['id'])->mettreAJour($id, ['titre' => $titre], $auteur, $this->compte, $this->administrateur);

        return $titre;
    }

    /** Met à la corbeille les documents du sous-arbre sans effacer les fichiers hors index. */
    public function supprimerDossier(string $dossier, string $auteur): int
    {
        if ($dossier === '' || Chemin::normaliser($dossier) !== $dossier || preg_match('~(^|/)\.~', $dossier)) {
            throw new ErreurExplorateur(400, 'suppression', 'dossier à supprimer invalide');
        }
        $this->sources->exigerEcriture($this->sourceId, 'suppression', $this->compte, $this->administrateur, 'suppression', $this->auteur());
        $this->exigerDroit($dossier, 'modifier');
        // Comparaison exacte même si la collation de la base ignore la casse et les accents.
        $requete = $this->pdo->prepare('SELECT id, chemin_relatif FROM documents
            WHERE source_id = ? AND supprime_le IS NULL AND absent_depuis IS NULL AND chemin_relatif LIKE BINARY ? ORDER BY id');
        $requete->execute([$this->sourceId, Chemin::motifLike($dossier) . '/%']);
        $ids = [];
        foreach ($requete as $ligne) {
            $this->exigerDroit((string) $ligne['chemin_relatif'], 'modifier');
            $ids[] = (int) $ligne['id'];
        }

        $total = 0;
        foreach (array_chunk($ids, self::MAX_IDS) as $lot) {
            $total += $this->supprimer($lot, $auteur);
        }

        return $total;
    }

    /**
     * Met des documents à la corbeille (jamais une suppression). Le fichier et ses annexes vont sous
     * `.corbeille/` en gardant leur arborescence ; la ligne d'index reste et porte `supprime_le`.
     *
     * @param list<int> $ids
     * @return int nombre de documents mis à la corbeille
     */
    public function supprimer(array $ids, string $auteur): int
    {
        $ids = $this->identifiants($ids);
        $depot = new DepotFichiers($this->config);
        $supprimes = 0;
        foreach ($ids as $id) {
            $fiche = $depot->fiche($id);
            if ($fiche === null) {
                throw new ErreurExplorateur(404, 'suppression', "document $id introuvable");
            }
            if ($fiche['supprime_le'] !== null) {
                continue;   // déjà à la corbeille : geste idempotent
            }
            $source = $this->sourceDeFiche($fiche, 'suppression');
            $this->sources->verifierEcriture($source, 'suppression', 'suppression');
            $this->exigerDroit((string) $fiche['chemin_relatif'], 'modifier');
            $this->depotSource((int) $source['id'])->miseALaCorbeille($id, $auteur !== '' ? $auteur : $this->auteur());
            ++$supprimes;
        }

        return $supprimes;
    }

    /**
     * Copie des documents vers un dossier existant. La source n'est jamais modifiée ni supprimée :
     * un nouveau fichier, son `.meta.json`, ses versions et sa ligne d'index sont créés dans la cible.
     *
     * @param array<mixed> $ids
     * @return list<array{id:int, titre:string, chemin:string, dossier:string}>
     */
    public function copier(array $ids, mixed $cible, string $auteur = '', ?int $sourceCible = null): array
    {
        $ids = $this->identifiants($ids);
        $sourceCible ??= $this->sourceDocument($ids[0]);
        $this->sources->exigerEcriture($sourceCible, 'copie', $this->compte, $this->administrateur, 'copie', $this->auteur());
        $cible = $this->dossierValide($cible, 'copie', true);
        $racine = $this->racineSource($sourceCible);
        $cibleAbs = $racine . ($cible === '' ? '' : '/' . $cible);
        if ($cible !== '' && !is_dir($cibleAbs)) {
            throw new ErreurExplorateur(404, 'copie', 'dossier cible introuvable');
        }
        if ($cible !== '' && MultiFichiers::estDossier($cibleAbs)) {
            throw new ErreurExplorateur(409, 'copie', 'un objet multi-fichiers n’est pas un dossier de destination');
        }
        $this->exigerDroit($cible, 'modifier');

        $depot = $this->depot();
        $auteur = trim($auteur) !== '' ? trim($auteur) : $this->auteur();
        $copies = [];
        foreach ($ids as $id) {
            $fiche = $depot->fiche($id);
            if ($fiche === null) {
                throw new ErreurExplorateur(404, 'copie', "document $id introuvable");
            }
            if ($fiche['supprime_le'] !== null) {
                throw new ErreurExplorateur(409, 'copie', "le document $id est à la corbeille");
            }
            if (($fiche['absent_depuis'] ?? null) !== null) {
                throw new ErreurExplorateur(409, 'copie', "le contenu du document $id est absent");
            }
            $sourceInfo = $this->sourceDeFiche($fiche, 'copie');
            $this->sources->exigerDisponible($sourceInfo, 'copie');
            $source = (string) $fiche['chemin_relatif'];
            $this->exigerDroit($source, 'lire');
            $copies[] = $this->dupliquerDocument($fiche, $cible, null, $auteur, 'document_copie', $sourceCible);
        }
        Arbre::viderCache($this->config);

        return $copies;
    }

    /**
     * Clone des documents dans LEUR dossier : nouvelle copie portant le titre suffixé « (copie) »,
     * même arborescence, historique de versions repris. L'original reste strictement intact.
     *
     * @param array<mixed> $ids
     * @return list<array{id:int, titre:string, chemin:string, dossier:string}>
     */
    public function cloner(array $ids, string $auteur = ''): array
    {
        $ids = $this->identifiants($ids);
        $depot = $this->depot();
        $auteur = trim($auteur) !== '' ? trim($auteur) : $this->auteur();
        $clones = [];
        foreach ($ids as $id) {
            $fiche = $depot->fiche($id);
            if ($fiche === null) {
                throw new ErreurExplorateur(404, 'clonage', "document $id introuvable");
            }
            if ($fiche['supprime_le'] !== null) {
                throw new ErreurExplorateur(409, 'clonage', "le document $id est à la corbeille");
            }
            $sourceInfo = $this->sourceDeFiche($fiche, 'clonage');
            $this->sources->verifierEcriture($sourceInfo, 'clonage', 'clonage');
            $source = (string) $fiche['chemin_relatif'];
            $this->exigerDroit($source, 'modifier');
            $dossier = str_contains($source, '/') ? substr($source, 0, (int) strrpos($source, '/')) : '';
            $titre = $this->titreCloneDisponible((string) ($fiche['titre'] ?? ''), $dossier, (int) $sourceInfo['id']);
            $clones[] = $this->dupliquerDocument($fiche, $dossier, $titre, $auteur, 'document_clone', (int) $sourceInfo['id']);
        }
        Arbre::viderCache($this->config);

        return $clones;
    }

    /**
     * Renomme un DOSSIER réel du fonds (déplacement de l'arborescence, des documents et des droits).
     * Aucun fichier n'est supprimé : le dossier et tout son contenu changent de nom ensemble.
     */
    public function renommerDossier(string $dossier, mixed $nom, string $auteur = ''): string
    {
        $dossier = $this->dossierValide($dossier, 'renommage de dossier', false);
        $propose = trim(str_replace('\\', '/', (string) $nom));
        if ($propose === '' || $propose === '.' || $propose === '..' || str_contains($propose, '/')
            || str_contains($propose, "\0") || str_starts_with($propose, '.')) {
            throw new ErreurExplorateur(400, 'renommage de dossier', 'nom de dossier invalide');
        }
        $segment = Fichiers::assainirSegment($propose);
        if ($segment === '' || str_starts_with(mb_strtolower($segment), MultiFichiers::PREFIXE)) {
            throw new ErreurExplorateur(400, 'renommage de dossier', 'nom de dossier invalide');
        }
        $this->sources->exigerEcriture($this->sourceId, 'renommage de dossier', $this->compte, $this->administrateur, 'renommage de dossier', $this->auteur());
        $this->exigerDroit($dossier, 'modifier');
        $racine = $this->racine();
        if (!is_dir($racine . '/' . $dossier)) {
            throw new ErreurExplorateur(404, 'renommage de dossier', 'dossier introuvable');
        }
        $parent = str_contains($dossier, '/') ? substr($dossier, 0, (int) strrpos($dossier, '/')) : '';
        $nouveau = $parent === '' ? $segment : $parent . '/' . $segment;
        if ($nouveau === $dossier) {
            return $dossier;
        }
        if (file_exists($racine . '/' . $nouveau)) {
            throw new ErreurExplorateur(409, 'renommage de dossier', 'ce dossier existe déjà');
        }
        $auteur = trim($auteur) !== '' ? trim($auteur) : $this->auteur();
        $this->deplacerDossierInterne($dossier, $nouveau, 'renommage', $auteur);

        return $nouveau;
    }

    /**
     * Déplace un DOSSIER (et tout son sous-arbre) sous un autre dossier parent. La cible ne peut pas
     * être le dossier lui-même ni l'un de ses descendants. Rien n'est effacé.
     */
    public function deplacerDossier(string $dossier, mixed $cible, string $auteur = ''): string
    {
        $dossier = $this->dossierValide($dossier, 'déplacement de dossier', false);
        $cible = $this->dossierValide($cible, 'déplacement de dossier', true);
        if ($cible === $dossier || str_starts_with($cible, $dossier . '/')) {
            throw new ErreurExplorateur(400, 'déplacement de dossier',
                'un dossier ne peut pas être déplacé dans lui-même');
        }
        $this->sources->exigerEcriture($this->sourceId, 'déplacement de dossier', $this->compte, $this->administrateur, 'déplacement de dossier', $this->auteur());
        $racine = $this->racine();
        if (!is_dir($racine . '/' . $dossier)) {
            throw new ErreurExplorateur(404, 'déplacement de dossier', 'dossier source introuvable');
        }
        $this->exigerDroit($dossier, 'modifier');
        $cibleAbs = $racine . ($cible === '' ? '' : '/' . $cible);
        if ($cible !== '' && !is_dir($cibleAbs)) {
            throw new ErreurExplorateur(404, 'déplacement de dossier', 'dossier cible introuvable');
        }
        if ($cible !== '' && MultiFichiers::estDossier($cibleAbs)) {
            throw new ErreurExplorateur(409, 'déplacement de dossier', 'un objet multi-fichiers n’est pas un dossier de destination');
        }
        $this->exigerDroit($cible, 'modifier');
        $parentSource = str_contains($dossier, '/') ? substr($dossier, 0, (int) strrpos($dossier, '/')) : '';
        if ($parentSource === $cible) {
            return $dossier;
        }
        $nom = $this->nomDossierDisponible($cible, basename($dossier));
        $nouveau = $cible === '' ? $nom : $cible . '/' . $nom;
        if ($nouveau === $dossier) {
            return $dossier;
        }
        $auteur = trim($auteur) !== '' ? trim($auteur) : $this->auteur();
        $this->deplacerDossierInterne($dossier, $nouveau, 'deplacement', $auteur);

        return $nouveau;
    }

    /**
     * Copie un DOSSIER entier vers un dossier parent. La copie est indexée (chaque document copié
     * reçoit sa ligne, son `_ged_id` et ses versions) ; la source n'est jamais modifiée.
     */
    public function copierDossier(string $dossier, mixed $cible, string $auteur = ''): string
    {
        $dossier = $this->dossierValide($dossier, 'copie de dossier', false);
        $cible = $this->dossierValide($cible, 'copie de dossier', true);
        if ($cible === $dossier || str_starts_with($cible, $dossier . '/')) {
            throw new ErreurExplorateur(400, 'copie de dossier', 'un dossier ne peut pas être copié dans lui-même');
        }
        $this->sources->exigerEcriture($this->sourceId, 'copie de dossier', $this->compte, $this->administrateur, 'copie de dossier', $this->auteur());
        $racine = $this->racine();
        $sourceAbs = $racine . '/' . $dossier;
        if (!is_dir($sourceAbs)) {
            throw new ErreurExplorateur(404, 'copie de dossier', 'dossier source introuvable');
        }
        $this->exigerDroit($dossier, 'lire');
        $cibleAbs = $racine . ($cible === '' ? '' : '/' . $cible);
        if ($cible !== '' && !is_dir($cibleAbs)) {
            throw new ErreurExplorateur(404, 'copie de dossier', 'dossier cible introuvable');
        }
        if ($cible !== '' && MultiFichiers::estDossier($cibleAbs)) {
            throw new ErreurExplorateur(409, 'copie de dossier', 'un objet multi-fichiers n’est pas un dossier de destination');
        }
        $this->exigerDroit($cible, 'modifier');

        $nom = $this->nomDossierDisponible($cible, basename($dossier));
        $destination = $cible === '' ? $nom : $cible . '/' . $nom;
        $destinationAbs = $racine . '/' . $destination;
        if (!@mkdir($destinationAbs, 0775, true) && !is_dir($destinationAbs)) {
            throw new ErreurExplorateur(500, 'copie de dossier', 'le dossier de destination n’a pas pu être créé');
        }
        $this->copierRepertoire($sourceAbs, $destinationAbs);
        $auteur = trim($auteur) !== '' ? trim($auteur) : $this->auteur();
        $copies = 0;
        $this->indexerCopiesDossier($destinationAbs, $destination, $auteur, $copies);
        $this->auditer('dossier_copie', $auteur, [
            'objet' => 'dossier:' . $destination,
            'source' => $dossier,
            'destination' => $destination,
            'documents' => $copies,
        ]);
        Arbre::viderCache($this->config);

        return $destination;
    }

    /**
     * @param array<string, mixed> $fiche
     * @return array{id:int, titre:string, chemin:string, dossier:string}
     */
    private function dupliquerDocument(array $fiche, string $cible, ?string $nouveauTitre, string $auteur, string $action, ?int $sourceCible = null): array
    {
        $sourceCible ??= (int) ($fiche['source_id'] ?? 1);
        $depot = $this->depotSource($sourceCible);
        $sourceId = (int) ($fiche['id'] ?? 0);
        $depotOrigine = $this->depotSource((int) ($fiche['source_id'] ?? 1));
        $sourceAbs = $depotOrigine->cheminAbsoluDocument($sourceId, (string) $fiche['chemin_relatif']);
        if (!is_file($sourceAbs) && !MultiFichiers::estDossier($sourceAbs)) {
            throw new ErreurExplorateur(404, $action === 'document_clone' ? 'clonage' : 'copie',
                'le fichier source est absent du fonds');
        }
        $meta = $this->metaDocument($fiche, $sourceAbs);
        unset($meta['_ged_id'], $meta['id']);
        $meta['dossier'] = $cible;
        if ($nouveauTitre !== null) {
            $meta['titre'] = $nouveauTitre;
        }
        $racine = $this->racineSource($sourceCible);
        $cibleAbs = $racine . ($cible === '' ? '' : '/' . $cible);
        if (!is_dir($cibleAbs) && !@mkdir($cibleAbs, 0775, true) && !is_dir($cibleAbs)) {
            throw new ErreurExplorateur(500, $action === 'document_clone' ? 'clonage' : 'copie',
                'dossier de destination injoignable');
        }

        if (MultiFichiers::estDossier($sourceAbs)) {
            $nom = Fichiers::nomDisponible($cibleAbs, basename($sourceAbs));
            $destinationAbs = $cibleAbs . '/' . $nom;
            if (!@mkdir($destinationAbs, 0775, true) && !is_dir($destinationAbs)) {
                throw new ErreurExplorateur(500, 'copie', 'copie du dossier multi-fichiers impossible');
            }
            $this->copierRepertoire($sourceAbs, $destinationAbs);
            $relatif = substr(str_replace('\\', '/', $destinationAbs), strlen($racine) + 1);
            $id = $depot->enregistrer($relatif, $meta);
            $meta['_ged_id'] = $id;
            MultiFichiers::ecrireMeta($destinationAbs, $meta);
        } else {
            $nom = Fichiers::nomDisponible($cibleAbs, basename($sourceAbs));
            $destinationAbs = Fichiers::copierAvecMeta($sourceAbs, $cibleAbs . '/' . $nom, Fichiers::json($meta, true));
            $relatif = substr(str_replace('\\', '/', $destinationAbs), strlen($racine) + 1);
            $id = $depot->enregistrer($relatif, $meta);
            $meta['_ged_id'] = $id;
            Fichiers::modifierMeta($destinationAbs, static function (array $actuel) use ($id): array {
                $actuel['_ged_id'] = $id;

                return $actuel;
            });
        }

        $nouvelleFiche = $depot->fiche($id);
        $metaIndex = is_array($nouvelleFiche['meta'] ?? null) ? $nouvelleFiche['meta'] : $meta;
        $metaIndex['_ged_id'] = $id;
        $depot->rapporterMeta($relatif, $metaIndex);
        $this->copierVersions($id, $sourceId, $sourceAbs, $destinationAbs, $auteur);
        $this->indexerRecherche($relatif, $sourceCible);
        $this->auditer($action, $auteur, [
            'objet' => 'document:' . $id,
            'document' => $id,
            'source' => $sourceId,
            'chemin' => $relatif,
            'dossier' => $cible,
        ]);

        return ['id' => $id, 'titre' => (string) ($meta['titre'] ?? ''), 'chemin' => $relatif, 'dossier' => $cible];
    }

    private function copierVersions(int $nouveauId, int $sourceId, string $sourceAbs, string $destinationAbs, string $auteur): void
    {
        $sourceDir = Fichiers::dossierVersions($sourceAbs);
        $destinationDir = Fichiers::dossierVersions($destinationAbs);
        $requete = $this->pdo->prepare('SELECT numero, nom_archive, empreinte, taille, cree_le'
            . ' FROM document_versions WHERE document_id = ? ORDER BY numero');
        $requete->execute([$sourceId]);
        $versions = $requete->fetchAll();
        $copiees = 0;
        if ($versions !== [] && is_dir($sourceDir)) {
            if (!is_dir($destinationDir) && !@mkdir($destinationDir, 0775, true) && !is_dir($destinationDir)) {
                throw new ErreurExplorateur(500, 'copie', 'dossier des versions de la copie injoignable');
            }
            $inserer = $this->pdo->prepare('INSERT INTO document_versions (document_id, numero, nom_archive, empreinte, taille, cree_le)'
                . ' VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($versions as $version) {
                $archive = $sourceDir . '/' . basename((string) $version['nom_archive']);
                if (!is_file($archive)) {
                    continue;
                }
                $cibleArchive = $destinationDir . '/' . basename($archive);
                if (!@copy($archive, $cibleArchive)) {
                    throw new ErreurExplorateur(500, 'copie', 'copie d’une version impossible');
                }
                $inserer->execute([
                    $nouveauId, (int) $version['numero'], basename($archive),
                    (string) $version['empreinte'], (int) $version['taille'], (string) $version['cree_le'],
                ]);
                $copiees++;
            }
            Fichiers::cacher(dirname($destinationDir));
        }
        if ($copiees === 0) {
            $principal = MultiFichiers::estDossier($destinationAbs)
                ? (MultiFichiers::cheminPrincipal($destinationAbs) ?? $destinationAbs)
                : $destinationAbs;
            if (is_file($principal)) {
                $this->depot()->archiverVersion($nouveauId, $principal, Fichiers::empreinte($principal),
                    (int) filesize($principal), $auteur);
            }
        }
    }

    /**
     * @param array<string, mixed> $fiche
     * @return array<string, mixed>
     */
    private function metaDocument(array $fiche, string $absolu): array
    {
        $meta = $fiche['meta'] ?? [];
        if (is_string($meta)) {
            $decode = json_decode($meta, true);
            $meta = is_array($decode) ? $decode : [];
        }
        if (!is_array($meta)) {
            $meta = [];
        }
        $disque = MultiFichiers::estDossier($absolu) ? MultiFichiers::lireMeta($absolu) : Fichiers::lireMeta($absolu);
        if (is_array($disque)) {
            $meta = $disque;
        }

        return $meta;
    }

    private function deplacerDossierInterne(string $ancien, string $nouveau, string $cause, string $auteur): void
    {
        $racine = $this->racine();
        $ancienAbs = $racine . '/' . $ancien;
        $nouveauAbs = $racine . '/' . $nouveau;
        if (!is_dir($ancienAbs)) {
            throw new ErreurExplorateur(404, 'déplacement de dossier', 'dossier source introuvable');
        }
        if (file_exists($nouveauAbs)) {
            throw new ErreurExplorateur(409, 'déplacement de dossier', 'cette destination existe déjà');
        }
        $documents = $this->documentsDuSousArbre($ancien);
        foreach ($documents as $document) {
            $chemin = $racine . '/' . (string) $document['chemin_relatif'];
            if (class_exists(\Ged\Archivage\Garde::class)) {
                try {
                    \Ged\Archivage\Garde::interdireMutation($chemin, $cause === 'renommage' ? 'renommage' : 'déplacement',
                        (int) $document['id']);
                } catch (\RuntimeException $e) {
                    throw new ErreurExplorateur(409, 'déplacement de dossier', $e->getMessage());
                }
            }
        }
        $parent = dirname($nouveauAbs);
        if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
            throw new ErreurExplorateur(500, 'déplacement de dossier', 'dossier parent de destination injoignable');
        }
        if (!@rename($ancienAbs, $nouveauAbs)) {
            throw new ErreurExplorateur(500, 'déplacement de dossier', 'le dossier n’a pas pu être déplacé');
        }

        $this->pdo->beginTransaction();
        try {
            $maj = $this->pdo->prepare('UPDATE documents SET chemin_relatif = ? WHERE id = ? AND chemin_relatif = ?');
            $trace = $this->pdo->prepare('INSERT INTO document_deplacements (document_id, chemin_avant, chemin_apres, cause, auteur)'
                . ' VALUES (?, ?, ?, ?, ?)');
            foreach ($documents as $document) {
                $id = (int) $document['id'];
                $avant = (string) $document['chemin_relatif'];
                $apres = $nouveau . substr($avant, strlen($ancien));
                $maj->execute([$apres, $id, $avant]);
                if ($maj->rowCount() !== 1) {
                    throw new \RuntimeException("document $id absent ou déjà déplacé");
                }
                $trace->execute([$id, $avant, $apres, 'deplacement', $auteur]);
            }
            $this->majDroitsDossier($ancien, $nouveau);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            try {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (\Throwable) {
                // Le retour physique ci-dessous reste tenté même si l'annulation SQL échoue.
            }
            @rename($nouveauAbs, $ancienAbs);
            throw new ErreurExplorateur(500, 'déplacement de dossier',
                'déplacement interrompu, dossier remis à sa place : ' . $e->getMessage());
        }

        $this->auditer($cause === 'renommage' ? 'dossier_renomme' : 'dossier_deplace', $auteur, [
            'objet' => 'dossier:' . $nouveau,
            'ancien' => $ancien,
            'nouveau' => $nouveau,
            'documents' => count($documents),
        ]);
        Arbre::viderCache($this->config);
    }

    /** @return list<array{id:int, chemin_relatif:string}> */
    private function documentsDuSousArbre(string $dossier): array
    {
        $requete = $this->pdo->prepare('SELECT id, chemin_relatif FROM documents'
            . ' WHERE source_id = ? AND chemin_relatif LIKE BINARY ? ORDER BY id');
        $requete->execute([$this->sourceId, Chemin::motifLike($dossier) . '/%']);
        $lignes = [];
        foreach ($requete->fetchAll() as $ligne) {
            if (is_array($ligne)) {
                $lignes[] = ['id' => (int) $ligne['id'], 'chemin_relatif' => (string) $ligne['chemin_relatif']];
            }
        }

        return $lignes;
    }

    private function majDroitsDossier(string $ancien, string $nouveau): void
    {
        if (!\Ged\Socle\Schema::tableExiste($this->pdo, 'securite_dossiers')) {
            return;
        }
        $requete = $this->pdo->prepare('SELECT id, chemin_relatif FROM securite_dossiers'
            . ' WHERE chemin_relatif = ? OR chemin_relatif LIKE BINARY ? ORDER BY CHAR_LENGTH(chemin_relatif)');
        $requete->execute([$ancien, Chemin::motifLike($ancien) . '/%']);
        $lignes = $requete->fetchAll();
        if ($lignes === []) {
            return;
        }
        $parentCible = str_contains($nouveau, '/') ? substr($nouveau, 0, (int) strrpos($nouveau, '/')) : '';
        $parentId = null;
        if ($parentCible !== '') {
            $recherche = $this->pdo->prepare('SELECT id FROM securite_dossiers WHERE chemin_relatif = ? LIMIT 1');
            $recherche->execute([$parentCible]);
            $trouve = $recherche->fetchColumn();
            $parentId = $trouve === false ? null : (int) $trouve;
        }
        $majChemin = $this->pdo->prepare('UPDATE securite_dossiers SET chemin_relatif = ? WHERE id = ?');
        $majParent = $this->pdo->prepare('UPDATE securite_dossiers SET chemin_relatif = ?, parent_id = ? WHERE id = ?');
        foreach ($lignes as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            $chemin = (string) $ligne['chemin_relatif'];
            $cible = $chemin === $ancien ? $nouveau : $nouveau . substr($chemin, strlen($ancien));
            if ($chemin === $ancien) {
                $majParent->execute([$cible, $parentId, (int) $ligne['id']]);
            } else {
                $majChemin->execute([$cible, (int) $ligne['id']]);
            }
        }
    }

    private function copierRepertoire(string $source, string $destination): void
    {
        $elements = @scandir($source);
        if ($elements === false) {
            throw new ErreurExplorateur(500, 'copie', 'lecture du dossier source impossible');
        }
        if (!is_dir($destination) && !@mkdir($destination, 0775, true) && !is_dir($destination)) {
            throw new ErreurExplorateur(500, 'copie', 'création du dossier de copie impossible');
        }
        foreach ($elements as $nom) {
            if ($nom === '.' || $nom === '..' || $nom === '.scellement') {
                continue;
            }
            $avant = $source . '/' . $nom;
            $apres = $destination . '/' . $nom;
            if (is_link($avant)) {
                continue;
            }
            if (is_dir($avant)) {
                $this->copierRepertoire($avant, $apres);
                continue;
            }
            if (is_file($avant) && !@copy($avant, $apres)) {
                throw new ErreurExplorateur(500, 'copie', 'copie du fichier « ' . $nom . ' » impossible');
            }
        }
    }

    private function indexerCopiesDossier(string $baseAbs, string $baseRel, string $auteur, int &$copies): void
    {
        $depot = $this->depot();
        /** @var list<array{string, string}> $pile */
        $pile = [[$baseAbs, $baseRel]];
        while ($pile !== []) {
            $element = array_pop($pile);
            [$courantAbs, $courantRel] = $element;
            foreach (@scandir($courantAbs) ?: [] as $nom) {
                if ($nom === '.' || $nom === '..' || str_starts_with($nom, '.') || Fichiers::estInterne($nom)) {
                    continue;
                }
                $absolu = $courantAbs . '/' . $nom;
                $relatif = $courantRel . '/' . $nom;
                if (is_link($absolu)) {
                    continue;
                }
                if (is_dir($absolu)) {
                    if (MultiFichiers::estDossier($absolu)) {
                        $meta = MultiFichiers::lireMeta($absolu) ?? MultiFichiers::metaMinimale($absolu);
                        $this->indexerFichierCopie($absolu, $relatif, $meta, $auteur, $copies);
                        continue;
                    }
                    $pile[] = [$absolu, $relatif];
                    continue;
                }
                if (is_file($absolu) && !str_ends_with($nom, '.meta.json')) {
                    $meta = Fichiers::lireMeta($absolu) ?? Fichiers::metaMinimale($nom);
                    $this->indexerFichierCopie($absolu, $relatif, $meta, $auteur, $copies);
                }
            }
        }
    }

    /** @param array<string, mixed> $meta */
    private function indexerFichierCopie(string $absolu, string $relatif, array $meta, string $auteur, int &$copies): void
    {
        $depot = $this->depot();
        unset($meta['_ged_id'], $meta['id']);
        $dossierRelatif = dirname($relatif) === '.' ? '' : str_replace('\\', '/', dirname($relatif));
        $meta['dossier'] = $dossierRelatif;
        $id = $depot->enregistrer($relatif, $meta);
        $meta['_ged_id'] = $id;
        if (is_dir($absolu)) {
            MultiFichiers::ecrireMeta($absolu, $meta);
        } else {
            Fichiers::modifierMeta($absolu, static function (array $actuel) use ($id): array {
                $actuel['_ged_id'] = $id;

                return $actuel;
            });
        }
        $fiche = $depot->fiche($id);
        $metaIndex = is_array($fiche['meta'] ?? null) ? $fiche['meta'] : $meta;
        $metaIndex['_ged_id'] = $id;
        $depot->rapporterMeta($relatif, $metaIndex);
        $this->insererVersionsDisque($id, $absolu, $auteur);
        $this->indexerRecherche($relatif, $this->sourceId);
        $this->auditer('document_copie', $auteur, [
            'objet' => 'document:' . $id, 'document' => $id, 'chemin' => $relatif, 'dossier' => dirname($relatif),
        ]);
        $copies++;
    }

    private function insererVersionsDisque(int $id, string $absolu, string $auteur): void
    {
        $dossier = Fichiers::dossierVersions($absolu);
        $fichiers = [];
        foreach (@scandir($dossier) ?: [] as $nom) {
            if (preg_match('/^v(\d{3})_/', $nom, $trouve) === 1 && is_file($dossier . '/' . $nom)) {
                $fichiers[(int) $trouve[1]] = $nom;
            }
        }
        if ($fichiers !== []) {
            ksort($fichiers);
            $inserer = $this->pdo->prepare('INSERT IGNORE INTO document_versions'
                . ' (document_id, numero, nom_archive, empreinte, taille, cree_le) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($fichiers as $numero => $nom) {
                $chemin = $dossier . '/' . $nom;
                $inserer->execute([
                    $id, $numero, $nom, Fichiers::empreinte($chemin), (int) filesize($chemin),
                    date('Y-m-d H:i:s', (int) (@filemtime($chemin) ?: time())),
                ]);
            }

            return;
        }
        $principal = MultiFichiers::estDossier($absolu)
            ? (MultiFichiers::cheminPrincipal($absolu) ?? $absolu)
            : $absolu;
        if (is_file($principal)) {
            $this->depot()->archiverVersion($id, $principal, Fichiers::empreinte($principal),
                (int) filesize($principal), $auteur);
        }
    }

    private function indexerRecherche(string $relatif, ?int $sourceId = null): void
    {
        if (!class_exists(\Ged\Recherche\IndexPleinTexte::class)) {
            return;
        }
        try {
            \Ged\Recherche\IndexPleinTexte::depuis($this->config, $this->pdo, $sourceId ?? $this->sourceId)->indexer($relatif);
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] indexation de la copie « ' . $relatif . ' » impossible : ' . $e->getMessage());
        }
    }

    private function titreCloneDisponible(string $titre, string $dossier, int $sourceId = 1): string
    {
        $base = trim($titre) !== '' ? trim($titre) : 'Document';
        $requete = $this->pdo->prepare('SELECT titre, chemin_relatif FROM documents WHERE source_id = ? AND supprime_le IS NULL AND chemin_relatif LIKE BINARY ?');
        $requete->execute([$sourceId, ($dossier === '' ? '' : $dossier . '/') . '%']);
        $connus = [];
        foreach ($requete->fetchAll() as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            $chemin = (string) $ligne['chemin_relatif'];
            $parent = str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '';
            if ($parent === $dossier) {
                $connus[mb_strtolower((string) $ligne['titre'])] = true;
            }
        }
        $candidat = $base . ' (copie)';
        for ($i = 2; isset($connus[mb_strtolower($candidat)]); $i++) {
            $candidat = $base . ' (copie ' . $i . ')';
        }

        return $candidat;
    }

    private function nomDossierDisponible(string $parent, string $nom): string
    {
        $racine = $this->racine();
        $parentAbs = $racine . ($parent === '' ? '' : '/' . $parent);
        if (!file_exists($parentAbs . '/' . $nom) && !is_dir($parentAbs . '/' . $nom)) {
            return $nom;
        }
        for ($i = 2; ; $i++) {
            $essai = $nom . ' (' . $i . ')';
            if (!file_exists($parentAbs . '/' . $essai) && !is_dir($parentAbs . '/' . $essai)) {
                return $essai;
            }
        }
    }

    private function dossierValide(mixed $brut, string $etape, bool $racineAutorisee): string
    {
        $chemin = Chemin::normaliser($brut);
        if (preg_match('~(^|/)\.~', $chemin) === 1) {
            throw new ErreurExplorateur(400, $etape, 'chemin de dossier invalide');
        }
        if ($chemin === '' && !$racineAutorisee) {
            throw new ErreurExplorateur(400, $etape, 'la racine Documents n’est pas un dossier cible');
        }

        return $chemin;
    }

    private function racine(): string
    {
        return $this->racineSource($this->sourceId);
    }

    private function depot(): DepotFichiers
    {
        return $this->depotSource($this->sourceId);
    }

    /** @param array<string, scalar|null> $contexte */
    private function auditer(string $action, string $auteur, array $contexte): void
    {
        try {
            $journal = new JournalAudit($this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
            $journal->ajouter($action, $auteur !== '' ? $auteur : $this->auteur(), $contexte);
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] audit « ' . $action . ' » indisponible : ' . $e->getMessage());
        }
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    private function identifiants(array $ids): array
    {
        $propres = [];
        foreach ($ids as $id) {
            $valeur = (int) $id;
            if ($valeur > 0) {
                $propres[$valeur] = $valeur;
            }
        }
        $propres = array_values($propres);
        if ($propres === []) {
            throw new ErreurExplorateur(400, 'sélection', 'aucun document sélectionné');
        }
        if (count($propres) > self::MAX_IDS) {
            throw new ErreurExplorateur(400, 'sélection', 'trop de documents sélectionnés (100 au plus)');
        }

        return $propres;
    }

    /** Refus nommé si le compte n'a pas le niveau demandé sur le dossier du chemin (administrateur : passe). */
    private function exigerDroit(string $chemin, string $action): void
    {
        if ($this->compte === null || $this->administrateur) {
            return;
        }
        $dossier = str_replace('\\', '/', $chemin);
        try {
            $droits = new DroitsDossiers($this->pdo);
            $id = $droits->dossierPourChemin($dossier);
            if ($id !== null && $droits->autorise((int) $this->compte, $id, $action)) {
                return;
            }
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] droits illisibles sur ' . $dossier . ' : ' . $e->getMessage());
            throw new ErreurExplorateur(503, 'droits', 'droits du dossier illisibles (contrôle indisponible)');
        }

        throw new ErreurExplorateur(403, 'droits',
            sprintf('« %s » exige le niveau « %s »', $dossier === '' ? '/' : $dossier, $action));
    }

    private function auteur(): string
    {
        return $this->compte === null ? 'inconnu' : 'compte#' . $this->compte;
    }
}
