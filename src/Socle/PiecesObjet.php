<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Config;

/**
 * PIÈCES D'UN OBJET MULTI-FICHIERS (slices 2 et 3 de `docs/MULTI-FICHIERS.md`) : ajouter une annexe,
 * en retirer une, décrire l'objet pour la fiche.
 *
 * Règles tenues ici, jamais ailleurs :
 * - une annexe est un FICHIER ordinaire déposé DANS le dossier `multi.<nom>/` ; elle n'obtient jamais
 *   sa propre ligne d'index et ne quitte jamais sa place sans une copie ;
 * - un nom déjà pris n'est jamais écrasé (`nom-2`, `nom-3`…) ; la copie se fait sous un `.tmp` du
 *   même dossier puis par `rename`, et l'empreinte du fichier final est vérifiée ;
 * - chaque pièce est versionnée PAR PIÈCE dans `.versions/<pièce>/` (`Fichiers::archiver`) dès son
 *   arrivée : aucune version n'est inventée, aucun service n'est requis ;
 * - retirer une annexe la DÉPLACE vers `.corbeille/` de l'objet (avec ses versions) : le produit
 *   n'efface jamais une donnée utilisateur. La pièce principale ne se retire pas.
 */
final class PiecesObjet
{
    private readonly DepotFichiers $depot;
    private readonly string $racine;

    public function __construct(Config $config)
    {
        $this->depot = new DepotFichiers($config);
        $this->racine = $this->depot->racine();
    }

    /**
     * Description de l'objet pour la fiche : chemin du dossier, pièce principale, pièces (principale
     * en tête) telles qu'elles sont SUR LE DISQUE. Null si l'identifiant ne désigne pas un objet
     * multi-fichiers vivant (un document simple n'a pas de liste de pièces).
     *
     * @return array{chemin:string, principal:?string, pieces:list<array{nom:string, principal:bool,
     *               chemin:string, taille:int, mime:string, versions:int}>}|null
     */
    public function decrire(int $idDocument): ?array
    {
        $ligne = $this->objet($idDocument, false);

        return $ligne === null ? null : [
            'chemin' => $ligne['relatif'],
            'principal' => MultiFichiers::principal($ligne['absolu']),
            'pieces' => MultiFichiers::pieces($ligne['absolu']),
        ];
    }

    /** Chemin absolu d'une pièce NOMMÉE de l'objet, ou null (nom inconnu, hors dossier, interne). */
    public function cheminPiece(int $idDocument, string $nom): ?string
    {
        $ligne = $this->objet($idDocument, false);
        if ($ligne === null || !$this->nomValide($nom)) {
            return null;
        }

        return in_array($nom, MultiFichiers::fichiers($ligne['absolu']), true)
            ? Fichiers::cheminConfine($this->racine, $ligne['relatif'] . '/' . $nom)
            : null;
    }

    /**
     * Ajoute une annexe à l'objet depuis un fichier reçu (téléversement). Rend le nom RÉELLEMENT posé
     * (`nom-2.ext` en cas de collision) : jamais un écrasement silencieux.
     *
     * @return array{nom:string, chemin:string}
     */
    public function ajouter(int $idDocument, string $source, string $nomVoulu, string $auteur): array
    {
        $ligne = $this->objet($idDocument, true);
        if (!is_file($source)) {
            throw new \RuntimeException('pièce : fichier reçu introuvable');
        }
        $nom = Fichiers::assainirSegment(trim($nomVoulu) !== '' ? $nomVoulu : basename($source));
        if (!$this->nomValide($nom)) {
            throw new \RuntimeException("pièce : « $nom » n’est pas un nom de pièce acceptable");
        }
        $nom = Fichiers::nomDisponible($ligne['absolu'], $nom);
        $cible = $ligne['absolu'] . '/' . $nom;

        // Copie sous un temporaire du même dossier, empreinte vérifiée, puis publication par rename :
        // une coupure ne laisse jamais une annexe à moitié écrite sous son nom définitif.
        $temporaire = $ligne['absolu'] . '/.' . $nom . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!copy($source, $temporaire)) {
            throw new \RuntimeException("pièce : copie impossible de $source vers le dossier de l’objet");
        }
        if (Fichiers::empreinte($temporaire) !== Fichiers::empreinte($source)) {
            @unlink($temporaire);
            throw new \RuntimeException('pièce : la copie ne correspond pas au fichier reçu');
        }
        if (!@rename($temporaire, $cible)) {
            @unlink($temporaire);
            throw new \RuntimeException("pièce : publication impossible de $nom dans l’objet");
        }

        // Version 1 (puis suivante) de la pièce, par le mécanisme fichier existant.
        MultiFichiers::archiverPiece($cible);
        $this->renseignerIndex($ligne, $idDocument);

        return ['nom' => $nom, 'chemin' => $cible];
    }

    /**
     * Retire une ANNEXE de l'objet : elle part avec ses versions dans `multi.<nom>/.corbeille/`.
     * La pièce principale est refusée (retirer le contenu d'un document n'est pas « retirer une
     * annexe ») ; rien n'est jamais effacé.
     */
    public function retirer(int $idDocument, string $nom, string $auteur): void
    {
        $ligne = $this->objet($idDocument, true);
        if (!$this->nomValide($nom) || !in_array($nom, MultiFichiers::fichiers($ligne['absolu']), true)) {
            throw new \RuntimeException("pièce : « $nom » n’est pas une pièce de cet objet");
        }
        if ($nom === MultiFichiers::principal($ligne['absolu'])) {
            throw new \RuntimeException('pièce : la pièce principale ne se retire pas (elle est le contenu du document)');
        }
        $corbeille = $ligne['absolu'] . '/.corbeille';
        if (!is_dir($corbeille) && !mkdir($corbeille, 0775, true) && !is_dir($corbeille)) {
            throw new \RuntimeException('pièce : impossible de créer la corbeille de l’objet');
        }
        Fichiers::cacher($corbeille);
        // Deux retraits du même nom ne s'écrasent jamais : la corbeille de l'objet garde TOUT.
        $nomCorbeille = Fichiers::nomDisponible($corbeille, $nom);
        if (!@rename($ligne['absolu'] . '/' . $nom, $corbeille . '/' . $nomCorbeille)) {
            throw new \RuntimeException("pièce : déplacement de $nom vers la corbeille impossible");
        }
        $versions = Fichiers::dossierVersions($ligne['absolu'] . '/' . $nom);
        if (is_dir($versions)) {
            $cible = $corbeille . '/.versions/' . $nomCorbeille;
            if (!is_dir(dirname($cible)) && !mkdir(dirname($cible), 0775, true) && !is_dir(dirname($cible))) {
                throw new \RuntimeException('pièce : impossible de créer la corbeille des versions');
            }
            @rename($versions, $cible);
        }
        $this->renseignerIndex($ligne, $idDocument);
    }

    /**
     * L'objet visé par un identifiant : chemin relatif, absolu, contrôle de vivacité et de type.
     * `$strict` lève une erreur nommée ; sans lui, un document qui n'est pas un objet rend null.
     *
     * @return array{relatif:string, absolu:string}|null
     */
    private function objet(int $idDocument, bool $strict): ?array
    {
        $ligne = $this->depot->fiche($idDocument);
        if ($ligne === null) {
            if ($strict) {
                throw new \RuntimeException("pièce : document $idDocument inconnu");
            }

            return null;
        }
        if ($ligne['supprime_le'] !== null) {
            if ($strict) {
                throw new \RuntimeException("pièce : le document $idDocument est à la corbeille, le restaurer d’abord");
            }

            return null;
        }
        $relatif = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
        try {
            $absolu = $this->depot->cheminAbsolu($relatif);
        } catch (\InvalidArgumentException $e) {
            if ($strict) {
                throw new \RuntimeException('pièce : chemin hors du fonds', 0, $e);
            }

            return null;
        }
        if (!MultiFichiers::estDossier($absolu)) {
            if ($strict) {
                throw new \RuntimeException("pièce : le document $idDocument n’est pas un objet multi-fichiers");
            }

            return null;
        }

        return ['relatif' => $relatif, 'absolu' => $absolu];
    }

    /** Un nom de pièce ne sort jamais du dossier de l'objet et n'est jamais un fichier interne. */
    private function nomValide(string $nom): bool
    {
        return $nom !== '' && !str_contains($nom, '/') && !str_contains($nom, '\\')
            && !str_contains($nom, '..') && !Fichiers::estInterne($nom) && !str_ends_with($nom, '.meta.json');
    }

    /**
     * Recopie dans l'index ce que le dossier montre maintenant (liste des pièces, signature). La fiche
     * lit de toute façon le dossier ; cette écriture garde l'index cohérent sans attendre un passage.
     *
     * @param array{relatif:string, absolu:string} $ligne
     */
    private function renseignerIndex(array $ligne, int $idDocument): void
    {
        // Base : le .meta.json du dossier (le dossier fait foi), sinon la copie de l'index (aucune clé
        // posée hors application n'est perdue), sinon les métadonnées minimales (titre = principale).
        $meta = MultiFichiers::lireMeta($ligne['absolu']);
        if ($meta === null) {
            $fiche = $this->depot->fiche($idDocument);
            $meta = is_array($fiche['meta'] ?? null) && $fiche['meta'] !== []
                ? $fiche['meta']
                : MultiFichiers::metaMinimale($ligne['absolu']);
        }
        $this->depot->rapporterMeta($ligne['relatif'], MultiFichiers::metaIndex($meta, $ligne['absolu']));
    }
}
