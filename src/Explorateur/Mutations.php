<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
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

    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
    ) {
        $this->pdo = \Ged\Base::pdo($config);
    }

    /**
     * Déplace des documents vers un dossier existant du fonds.
     *
     * @param list<int> $ids
     * @return int nombre de documents réellement déplacés
     */
    public function deplacer(array $ids, mixed $cible): int
    {
        $ids = $this->identifiants($ids);
        $depot = new DepotFichiers($this->config);
        $racine = rtrim(str_replace('\\', '/', $depot->racine()), '/');
        if (Fichiers::cheminConfine($racine, (string) $cible) === null) {
            throw new ErreurExplorateur(400, 'déplacement', 'chemin de destination invalide');
        }
        $cible = Chemin::normaliser($cible);
        if ($cible !== '' && !is_dir($racine . '/' . $cible)) {
            throw new ErreurExplorateur(404, 'déplacement', 'dossier cible introuvable');
        }
        if ($cible !== '' && \Ged\Socle\MultiFichiers::estDossier($racine . '/' . $cible)) {
            throw new ErreurExplorateur(409, 'déplacement', 'un objet multi-fichiers n’est pas un dossier de destination');
        }
        $this->exigerDroit($cible, 'modifier');

        try {
            return $depot->sousVerrouDocuments($ids,
                fn (): int => $this->deplacerSousVerrou($depot, $ids, $racine, $cible));
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 409) {
                throw new ErreurExplorateur(409, 'déplacement', $e->getMessage());
            }
            throw $e;
        }
    }

    /** @param list<int> $ids */
    private function deplacerSousVerrou(DepotFichiers $depot, array $ids, string $racine, string $cible): int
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
                $ancien = (string) $fiche['chemin_relatif'];
                $dossierSource = dirname($ancien) === '.' ? '' : dirname($ancien);
                if ($dossierSource === $cible) {
                    continue;
                }
                $this->exigerDroit($ancien, 'modifier');

                $absolu = $depot->cheminAbsolu($ancien);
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
                    $maj = $this->pdo->prepare('UPDATE documents SET chemin_relatif = ?, nom = ? WHERE id = ? AND chemin_relatif = ?');
                    $maj->execute([$nouveau, $nom, $id, $ancien]);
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
        $this->exigerDroit((string) $fiche['chemin_relatif'], 'modifier');
        $depot->mettreAJour($id, ['titre' => $titre], $auteur, $this->compte, $this->administrateur);

        return $titre;
    }

    /** Met à la corbeille les documents du sous-arbre sans effacer les fichiers hors index. */
    public function supprimerDossier(string $dossier, string $auteur): int
    {
        if ($dossier === '' || Chemin::normaliser($dossier) !== $dossier || preg_match('~(^|/)\.~', $dossier)) {
            throw new ErreurExplorateur(400, 'suppression', 'dossier à supprimer invalide');
        }
        $this->exigerDroit($dossier, 'modifier');
        // Comparaison exacte même si la collation de la base ignore la casse et les accents.
        $requete = $this->pdo->prepare('SELECT id, chemin_relatif FROM documents
            WHERE supprime_le IS NULL AND absent_depuis IS NULL AND chemin_relatif LIKE BINARY ? ORDER BY id');
        $requete->execute([Chemin::motifLike($dossier) . '/%']);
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
            $this->exigerDroit((string) $fiche['chemin_relatif'], 'modifier');
            $depot->miseALaCorbeille($id, $auteur !== '' ? $auteur : $this->auteur());
            ++$supprimes;
        }

        return $supprimes;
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
