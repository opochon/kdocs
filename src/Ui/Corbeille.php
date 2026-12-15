<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Archivage\Garde;
use Ged\Base;
use Ged\Config;
use Ged\Socle\Fichiers;
use PDO;
use Throwable;

/**
 * Écran « Corbeille » (modèle SharePoint / M-Files, lot v5-admin).
 *
 * Un document mis à la corbeille n'est PAS supprimé automatiquement : son fichier, son `.meta.json` et ses
 * versions sont déplacés sous `.corbeille/` (arborescence conservée) et la ligne d'index porte
 * `supprime_le`. Une purge EXPLICITE (administrateur) ne supprime aucune ligne d'index : elle révoque le
 * contenu et date son absence (`absent_depuis`) ; la pièce quitte alors cette liste d'action, jamais
 * l'index ni le journal. Rien n'est effacé tout seul : l'utilisateur RESTAURE ; seul un administrateur peut
 * purger, explicitement. Une pièce sous conservation légale (gel juridique ou scellement actif) ne peut
 * pas être purgée.
 *
 * Lecture seule ici : la restauration et la purge passent par le Socle (`DepotFichiers`), appelées par
 * les routes. Une base muette rend une liste vide NOMMÉE, jamais un 500.
 */
final class Corbeille
{
    private const LIMITE = 200;

    public function __construct(private readonly Config $config, private readonly ?PDO $pdo)
    {
    }

    public static function depuisRacine(?string $racine = null): self
    {
        $config = new Config($racine ?? dirname(__DIR__, 2));
        $pdo = null;
        try {
            $pdo = Base::pdo($config);
        } catch (Throwable) {
            // Base muette : l'écran nomme l'indisponibilité, jamais un 500.
        }

        return new self($config, $pdo);
    }

    /**
     * @return array{
     *   ecran:string,
     *   disponible:bool,
     *   documents:list<array{id:int, titre:string, chemin:string, supprime_le:string, supprime_par:string,
     *                        supprime_le_iso:string, taille:int, taille_lisible:string, etat:string,
     *                        gel_juridique:bool}>,
     *   total_taille:string
     * }
     */
    public function donnees(): array
    {
        $documents = $this->documents();
        $octets = array_sum(array_map(static fn (array $d): int => (int) $d['taille'], $documents));

        return [
            'ecran' => 'corbeille',
            'disponible' => $this->pdo !== null,
            'documents' => $documents,
            'total_taille' => self::tailleLisible($octets),
        ];
    }

    /**
     * @return list<array{id:int, titre:string, chemin:string, supprime_le:string, supprime_par:string,
     *                    supprime_le_iso:string, taille:int, taille_lisible:string, etat:string,
     *                    gel_juridique:bool}>
     */
    private function documents(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        try {
            $lignes = $this->pdo->query('SELECT id, titre, chemin_relatif, supprime_le, supprime_par, taille FROM documents'
                . ' WHERE supprime_le IS NOT NULL AND absent_depuis IS NULL'
                . ' ORDER BY supprime_le DESC, id DESC LIMIT ' . self::LIMITE)->fetchAll();
        } catch (Throwable) {
            return [];
        }

        $documents = [];
        foreach ($lignes as $ligne) {
            $le = (string) ($ligne['supprime_le'] ?? '');
            $taille = (int) ($ligne['taille'] ?? 0);
            $id = (int) ($ligne['id'] ?? 0);
            $chemin = (string) ($ligne['chemin_relatif'] ?? '');
            $gel = $this->gelJuridique($id, $chemin);
            $documents[] = [
                'id' => $id,
                'titre' => (string) ($ligne['titre'] ?? ''),
                'chemin' => $chemin,
                'supprime_le' => $le !== '' ? date('d.m.Y H:i', (int) strtotime($le)) : '',
                'supprime_le_iso' => $le !== '' ? date('Y-m-d H:i:s', (int) strtotime($le)) : '',
                'supprime_par' => (string) ($ligne['supprime_par'] ?? ''),
                'taille' => $taille,
                'taille_lisible' => self::tailleLisible($taille),
                'etat' => $gel ? 'conservation légale' : 'restaurable',
                'gel_juridique' => $gel,
            ];
        }

        return $documents;
    }

    /**
     * Un document est sous conservation légale s'il porte le gel juridique dans son `.meta.json` ou si un
     * scellement actif vit à côté de lui dans la corbeille. Le dossier fait foi : aucun drapeau de base.
     */
    private function gelJuridique(int $idDocument, string $cheminRelatif): bool
    {
        $source = (new \Ged\Sources\Sources($this->config, $this->pdo))->sourceDeDocument($idDocument);
        $racine = $source['racine'] ?? $this->config->chemin('STORAGE_ROOT', 'storage/documents');
        $absolu = rtrim(str_replace('\\', '/', $racine), '/') . '/.corbeille/' . $cheminRelatif;
        try {
            $meta = Fichiers::lireMeta($absolu);
            if (is_array($meta) && (bool) ($meta['gel_juridique'] ?? false)) {
                return true;
            }
            if (class_exists(Garde::class) && Garde::estScelle($absolu, $idDocument) !== null) {
                return true;
            }
        } catch (Throwable) {
            // Fichier illisible : l'état affiché reste « restaurable » ; la purge revérifiera côté service.
        }

        return false;
    }

    /** Taille lisible à l'écran (octets, Ko, Mo, Go) : jamais un nombre brut incompréhensible. */
    private static function tailleLisible(int $octets): string
    {
        if ($octets < 1024) {
            return $octets . ' o';
        }
        if ($octets < 1048576) {
            return round($octets / 1024, 1) . ' Ko';
        }
        if ($octets < 1073741824) {
            return round($octets / 1048576, 1) . ' Mo';
        }

        return round($octets / 1073741824, 1) . ' Go';
    }
}
