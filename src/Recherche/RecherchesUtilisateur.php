<?php

declare(strict_types=1);

namespace Ged\Recherche;

use PDO;
use RuntimeException;

/**
 * Recherches personnelles d'un utilisateur : les dix dernières requêtes (rejouables) et les
 * recherches enregistrées (nom + requête + filtres). Chaque lecture et chaque écriture est bornée
 * à l'utilisateur propriétaire par une clause SQL paramétrée : un compte ne voit ni n'archive la
 * recherche d'un autre.
 *
 * Aucune ligne n'est jamais supprimée : retirer une recherche enregistrée de la liste la passe au
 * statut `archivee` et mémorise la date et l'auteur de l'archivage.
 */
final class RecherchesUtilisateur
{
    public const RECENTES_MAX = 10;
    public const NOM_MAX = 150;
    public const Q_MAX = 500;

    /** Clés de filtres admises telles quelles dans l'URL de rejeu de /recherche. */
    public const FILTRES_CLES = [
        'type', 'emetteur', 'date_debut', 'date_fin', 'montant_min', 'montant_max',
        'dossier', 'etiquette', 'statut',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Enregistre une requête récente. Le texte vide n'est pas retenu ; deux appels consécutifs
     * identiques (même requête, mêmes filtres) ne créent pas de doublon.
     *
     * @param array<string, mixed> $filtres
     */
    public function enregistrerRecente(string $utilisateur, string $q, array $filtres = []): void
    {
        $utilisateur = self::utilisateur($utilisateur);
        $q = trim($q);
        if ($q === '') {
            return;
        }
        $q = $this->tronquer($q, self::Q_MAX);
        $filtres = self::normaliserFiltres($filtres);
        $json = self::encoderFiltres($filtres);

        $derniere = $this->pdo->prepare(
            'SELECT q, filtres FROM recherches_recentes WHERE utilisateur = :utilisateur ORDER BY id DESC LIMIT 1',
        );
        $derniere->execute([':utilisateur' => $utilisateur]);
        $ligne = $derniere->fetch(PDO::FETCH_ASSOC);
        if (is_array($ligne) && (string) ($ligne['q'] ?? '') === $q
            && self::decoderFiltres($ligne['filtres'] ?? null) === $filtres) {
            return;
        }
        $derniere->closeCursor();

        $insertion = $this->pdo->prepare(
            'INSERT INTO recherches_recentes (utilisateur, q, filtres, cree_le)'
            . ' VALUES (:utilisateur, :q, :filtres, :cree_le)',
        );
        $insertion->execute([
            ':utilisateur' => $utilisateur,
            ':q' => $q,
            ':filtres' => $json,
            ':cree_le' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Les dix dernières requêtes distinctes de l'utilisateur, de la plus récente à la plus ancienne,
     * avec leur URL de rejeu sur /recherche.
     *
     * @return list<array{id:int, q:string, filtres:array<string, string>, url:string}>
     */
    public function recentes(string $utilisateur): array
    {
        $utilisateur = self::utilisateur($utilisateur);
        $requete = $this->pdo->prepare(
            'SELECT id, q, filtres FROM recherches_recentes WHERE utilisateur = :utilisateur ORDER BY id DESC LIMIT 100',
        );
        $requete->execute([':utilisateur' => $utilisateur]);

        $vues = [];
        $resultats = [];
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $q = (string) ($ligne['q'] ?? '');
            if ($q === '' || isset($vues[$q])) {
                continue;
            }
            $vues[$q] = true;
            $filtres = self::decoderFiltres($ligne['filtres'] ?? null);
            $resultats[] = [
                'id' => (int) ($ligne['id'] ?? 0),
                'q' => $q,
                'filtres' => $filtres,
                'url' => self::url($q, $filtres),
            ];
            if (count($resultats) >= self::RECENTES_MAX) {
                break;
            }
        }

        return $resultats;
    }

    /**
     * Enregistre une recherche nommée (nom + requête + filtres). Un nom vide reçoit un libellé
     * lisible construit depuis la requête ; un homonyme actif reçoit un suffixe numéroté, pour que
     * deux enregistrements ne se confondent jamais dans la liste.
     *
     * @param array<string, mixed> $filtres
     */
    public function enregistrer(string $utilisateur, string $nom, string $q, array $filtres = []): int
    {
        $utilisateur = self::utilisateur($utilisateur);
        $q = $this->tronquer(trim($q), self::Q_MAX);
        $filtres = self::normaliserFiltres($filtres);
        $nom = trim($nom);
        if ($nom === '') {
            $nom = $q !== '' ? 'Recherche : ' . $q : 'Recherche du ' . date('d.m.Y H:i');
        }
        $nom = $this->nomUnique($utilisateur, $this->tronquer($nom, self::NOM_MAX));

        $insertion = $this->pdo->prepare(
            'INSERT INTO recherches_enregistrees (utilisateur, nom, q, filtres, statut, cree_le)'
            . ' VALUES (:utilisateur, :nom, :q, :filtres, \'active\', :cree_le)',
        );
        $insertion->execute([
            ':utilisateur' => $utilisateur,
            ':nom' => $nom,
            ':q' => $q,
            ':filtres' => self::encoderFiltres($filtres),
            ':cree_le' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Recherches enregistrées ACTIVES de l'utilisateur (les archivées restent en base, hors liste).
     *
     * @return list<array{id:int, nom:string, q:string, filtres:array<string, string>, url:string}>
     */
    public function enregistrees(string $utilisateur): array
    {
        $utilisateur = self::utilisateur($utilisateur);
        $requete = $this->pdo->prepare(
            'SELECT id, nom, q, filtres FROM recherches_enregistrees'
            . ' WHERE utilisateur = :utilisateur AND statut = \'active\' ORDER BY id DESC',
        );
        $requete->execute([':utilisateur' => $utilisateur]);

        $resultats = [];
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $q = (string) ($ligne['q'] ?? '');
            $filtres = self::decoderFiltres($ligne['filtres'] ?? null);
            $resultats[] = [
                'id' => (int) ($ligne['id'] ?? 0),
                'nom' => (string) ($ligne['nom'] ?? ''),
                'q' => $q,
                'filtres' => $filtres,
                'url' => self::url($q, $filtres),
            ];
        }

        return $resultats;
    }

    /**
     * Retire une recherche de la liste en l'ARCHIVANT : aucune suppression physique. La clause
     * `utilisateur` interdit d'archiver la recherche d'un autre compte. Retourne false si la
     * recherche n'existe pas, appartient à autrui ou est déjà archivée.
     */
    public function archiver(int $id, string $utilisateur): bool
    {
        $utilisateur = self::utilisateur($utilisateur);
        if ($id < 1) {
            return false;
        }
        $mise = $this->pdo->prepare(
            'UPDATE recherches_enregistrees'
            . ' SET statut = \'archivee\', archive_le = :archive_le, archive_par = :archive_par'
            . ' WHERE id = :id AND utilisateur = :utilisateur AND statut = \'active\'',
        );
        $mise->execute([
            ':archive_le' => date('Y-m-d H:i:s'),
            ':archive_par' => $utilisateur,
            ':id' => $id,
            ':utilisateur' => $utilisateur,
        ]);

        return $mise->rowCount() > 0;
    }

    /**
     * URL paramétrée de /recherche rejouant exactement la requête et ses filtres.
     *
     * @param array<string, mixed> $filtres
     */
    public static function url(string $q, array $filtres = []): string
    {
        $parametres = [];
        $q = trim($q);
        if ($q !== '') {
            $parametres['q'] = $q;
        }
        foreach (self::normaliserFiltres($filtres) as $cle => $valeur) {
            $parametres[$cle] = $valeur;
        }

        return '/recherche' . ($parametres === [] ? '' : '?' . http_build_query($parametres));
    }

    /**
     * Ne garde que les filtres connus, non vides, sous forme de chaînes.
     *
     * @param array<string, mixed> $filtres
     * @return array<string, string>
     */
    public static function normaliserFiltres(array $filtres): array
    {
        $propres = [];
        foreach (self::FILTRES_CLES as $cle) {
            $valeur = $filtres[$cle] ?? null;
            if (!is_scalar($valeur)) {
                continue;
            }
            $texte = trim((string) $valeur);
            if ($texte !== '') {
                $propres[$cle] = $texte;
            }
        }

        return $propres;
    }

    private static function utilisateur(string $utilisateur): string
    {
        $utilisateur = trim($utilisateur);
        if ($utilisateur === '') {
            throw new RuntimeException('recherche enregistrée : utilisateur absent');
        }

        return $utilisateur;
    }

    private function tronquer(string $texte, int $maximum): string
    {
        return mb_strlen($texte) <= $maximum ? $texte : mb_substr($texte, 0, $maximum);
    }

    /** @param array<string, string> $filtres */
    private static function encoderFiltres(array $filtres): string
    {
        return (string) json_encode($filtres === [] ? null : $filtres, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, string> */
    private static function decoderFiltres(mixed $brut): array
    {
        if (!is_string($brut) || trim($brut) === '') {
            return [];
        }
        $donnees = json_decode($brut, true);
        if (!is_array($donnees)) {
            return [];
        }

        return self::normaliserFiltres($donnees);
    }

    private function nomUnique(string $utilisateur, string $nom): string
    {
        $exists = $this->pdo->prepare(
            'SELECT nom FROM recherches_enregistrees WHERE utilisateur = :utilisateur AND statut = \'active\'',
        );
        $exists->execute([':utilisateur' => $utilisateur]);
        $noms = array_map(
            static fn (mixed $valeur): string => mb_strtolower((string) $valeur, 'UTF-8'),
            $exists->fetchAll(PDO::FETCH_COLUMN),
        );
        if (!in_array(mb_strtolower($nom, 'UTF-8'), $noms, true)) {
            return $nom;
        }
        for ($indice = 2; $indice < 1000; ++$indice) {
            $suffixe = ' (' . $indice . ')';
            $base = $this->tronquer($nom, max(1, self::NOM_MAX - mb_strlen($suffixe)));
            $candidat = $base . $suffixe;
            if (!in_array(mb_strtolower($candidat, 'UTF-8'), $noms, true)) {
                return $candidat;
            }
        }

        return $nom;
    }
}
