<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use Ged\Socle\MultiFichiers;
use PDO;

/**
 * Propriétés affichées par le menu contextuel : un document (taille, type, dates, version,
 * empreinte, chemin) ou un dossier (taille totale, nombre de fichiers et de sous-dossiers).
 *
 * Le disque fait foi : les compteurs d'un dossier sont lus sur le disque, jamais déduits d'une
 * table d'index qui peut être en retard. Le périmètre de lecture est celui de la GED : un compte
 * réel ne lit les propriétés d'un document ou d'un dossier que s'il y est autorisé. Aucun chemin
 * fourni par le navigateur n'ouvre un dossier hors du fonds (`Chemin::normaliser` + confinement).
 */
final class Proprietes
{
    /** Borne de parcours : un dossier de GED ordinaire reste très loin de cette limite. */
    private const MAX_ENTREES = 50_000;

    private readonly PDO $pdo;
    private readonly DepotFichiers $depot;

    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        private readonly int $sourceId = 1,
    ) {
        $this->pdo = \Ged\Base::pdo($config);
        $this->depot = new DepotFichiers($config, null, $sourceId);
    }

    /**
     * Propriétés d'un document. En contexte corbeille, le document est accepté même s'il porte
     * `supprime_le` : l'appelant (route) a déjà exigé le droit d'administration de la corbeille.
     *
     * @return array<string, mixed>
     */
    public function document(int $id, bool $corbeille = false): array
    {
        if ($id < 1) {
            throw new ErreurExplorateur(400, 'propriétés', 'document non désigné');
        }
        if ($corbeille) {
            $requete = $this->pdo->prepare('SELECT d.id, d.source_id, d.titre, d.nom, d.chemin_relatif, d.type, d.statut,'
                . ' d.mime, d.taille, d.empreinte, d.date_document, d.cree_le, d.maj_le, d.meta,'
                . ' d.supprime_le, d.supprime_par'
                . ' FROM documents d WHERE d.id = :id_document AND d.supprime_le IS NOT NULL');
            $requete->execute(['id_document' => $id]);
            $document = $requete->fetch();
        } else {
            $portee = new Portee($this->pdo, $this->compte, $this->administrateur, $this->config);
            [$clauses, $params] = $portee->clauses('d');
            $params['id_document'] = $id;
            $sql = 'SELECT d.id, d.source_id, d.titre, d.nom, d.chemin_relatif, d.type, d.statut,'
                . ' d.mime, d.taille, d.empreinte, d.date_document, d.cree_le, d.maj_le, d.meta,'
                . ' d.supprime_le, d.supprime_par'
                . ' FROM documents d WHERE d.id = :id_document AND ' . implode(' AND ', $clauses);
            Portee::verifier($sql);
            $requete = $this->pdo->prepare($sql);
            $requete->execute($params);
            $document = $requete->fetch();
        }
        if (!is_array($document)) {
            throw new ErreurExplorateur(404, 'propriétés', 'document introuvable');
        }

        $meta = json_decode((string) ($document['meta'] ?? '{}'), true);
        $meta = is_array($meta) ? $meta : [];
        $chemin = trim(str_replace('\\', '/', (string) ($document['chemin_relatif'] ?? '')), '/');
        $version = $this->versionDocument($id);
        $taille = (int) ($document['taille'] ?? 0);
        $typeDocument = trim((string) ($document['type'] ?? ''));
        if ($typeDocument === '' && isset($meta['type']) && is_scalar($meta['type'])) {
            $typeDocument = trim((string) $meta['type']);
        }
        $typeFichier = trim((string) ($document['mime'] ?? ''));
        $dates = self::dates(
            (string) ($document['cree_le'] ?? ''),
            (string) ($document['maj_le'] ?? ''),
            (string) ($document['date_document'] ?? ''),
        );

        $lignes = [
            self::ligne('taille', 'Taille', self::tailleLisible($taille) . ' (' . $taille . ' octets)'),
            self::ligne('type', 'Type', trim($typeDocument . ($typeFichier !== '' ? ($typeDocument !== '' ? ' · ' : '') . $typeFichier : '')) ?: '—'),
            self::ligne('dates', 'Dates', $dates),
            self::ligne('version', 'Version', 'v' . $version),
            self::ligne('empreinte', 'Empreinte SHA-256', (string) ($document['empreinte'] ?? '')),
            self::ligne('chemin', 'Chemin', $chemin !== '' ? $chemin : '—', true),
        ];
        if ($corbeille) {
            $lignes[] = self::ligne('corbeille', 'Mis à la corbeille le', (string) ($document['supprime_le'] ?? '—'));
            $lignes[] = self::ligne('corbeille_par', 'Mis à la corbeille par', (string) ($document['supprime_par'] ?? '—'));
        }

        return [
            'type' => 'document',
            'id' => $id,
            'source_id' => (int) ($document['source_id'] ?? 1),
            'titre' => (string) ($document['titre'] ?? ''),
            'chemin' => $chemin,
            'dossier' => str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '',
            'taille' => $taille,
            'taille_lisible' => self::tailleLisible($taille),
            'type_fichier' => $typeFichier,
            'type_document' => $typeDocument,
            'dates' => $dates,
            'cree_le' => (string) ($document['cree_le'] ?? ''),
            'modifie_le' => (string) ($document['maj_le'] ?? ''),
            'date_document' => (string) ($document['date_document'] ?? ''),
            'version' => $version,
            'empreinte' => (string) ($document['empreinte'] ?? ''),
            'statut' => (string) ($document['statut'] ?? ''),
            'corbeille' => $corbeille,
            'lignes' => $lignes,
        ];
    }

    /**
     * Propriétés d'un dossier : taille totale, nombre de fichiers et de sous-dossiers de son
     * sous-arbre. Les fichiers internes (`.meta.json`, `.versions`, caches) ne sont jamais comptés ;
     * un objet multi-fichiers compte pour UN fichier, jamais pour un sous-dossier.
     *
     * @return array<string, mixed>
     */
    public function dossier(mixed $dossier): array
    {
        $chemin = Chemin::normaliser($dossier);
        if ($chemin !== '' && preg_match('~(^|/)\.~', $chemin) === 1) {
            throw new ErreurExplorateur(400, 'propriétés', 'chemin de dossier invalide');
        }
        $this->exigerLectureDossier($chemin);
        $racine = $this->depot->racine();
        $base = $racine . ($chemin === '' ? '' : '/' . $chemin);
        if (!is_dir($base)) {
            throw new ErreurExplorateur(404, 'propriétés', 'dossier introuvable');
        }

        $compteurs = $this->compterDossier($base);
        $libelle = $chemin === '' ? 'Documents' : self::libelle((string) basename($chemin));
        $modifie = $compteurs['modifie'] > 0 ? date('d.m.Y H:i', $compteurs['modifie']) : '—';
        $parent = $chemin === '' ? '' : (str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '');

        $lignes = [
            self::ligne('taille', 'Taille totale', self::tailleLisible($compteurs['taille']) . ' (' . $compteurs['taille'] . ' octets)'),
            self::ligne('fichiers', 'Fichiers', (string) $compteurs['fichiers']),
            self::ligne('sous_dossiers', 'Sous-dossiers', (string) $compteurs['sous_dossiers']),
            self::ligne('dates', 'Dernière modification', $modifie),
            self::ligne('chemin', 'Chemin', $chemin !== '' ? $chemin : 'Documents (racine)', true),
        ];

        return [
            'type' => 'dossier',
            'chemin' => $chemin,
            'source_id' => $this->sourceId,
            'libelle' => $libelle,
            'parent' => $parent,
            'taille' => $compteurs['taille'],
            'taille_lisible' => self::tailleLisible($compteurs['taille']),
            'fichiers' => $compteurs['fichiers'],
            'sous_dossiers' => $compteurs['sous_dossiers'],
            'modifie_le' => $modifie,
            'lignes' => $lignes,
        ];
    }

    /**
     * @return array{taille:int, fichiers:int, sous_dossiers:int, modifie:int}
     */
    private function compterDossier(string $base): array
    {
        $taille = 0;
        $fichiers = 0;
        $sousDossiers = 0;
        $modifie = 0;
        $vus = 0;
        $pile = [$base];

        while ($pile !== []) {
            $courant = array_pop($pile);
            $elements = @scandir($courant);
            if ($elements === false) {
                continue;
            }
            foreach ($elements as $nom) {
                if ($nom === '.' || $nom === '..' || str_starts_with($nom, '.')) {
                    continue;
                }
                if (++$vus > self::MAX_ENTREES) {
                    break 2;
                }
                $absolu = $courant . '/' . $nom;
                if (is_link($absolu)) {
                    continue;
                }
                if (is_dir($absolu)) {
                    if (MultiFichiers::estDossier($absolu)) {
                        // L'objet multi-fichiers EST un document : une seule pièce de GED.
                        $fichiers++;
                        $mesure = $this->mesurerMulti($absolu);
                        $taille += $mesure['taille'];
                        $modifie = max($modifie, $mesure['modifie']);
                        continue;
                    }
                    $sousDossiers++;
                    $mtime = @filemtime($absolu);
                    if (is_int($mtime)) {
                        $modifie = max($modifie, $mtime);
                    }
                    $pile[] = $absolu;
                    continue;
                }
                if (is_file($absolu) && !str_ends_with($nom, '.meta.json') && !Fichiers::estInterne($nom)) {
                    $fichiers++;
                    $taille += (int) (@filesize($absolu) ?: 0);
                    $mtime = @filemtime($absolu);
                    if (is_int($mtime)) {
                        $modifie = max($modifie, $mtime);
                    }
                }
            }
        }

        return ['taille' => $taille, 'fichiers' => $fichiers, 'sous_dossiers' => $sousDossiers, 'modifie' => $modifie];
    }

    /** @return array{taille:int, modifie:int} */
    private function mesurerMulti(string $dossier): array
    {
        $taille = 0;
        $modifie = 0;
        $pile = [$dossier];
        while ($pile !== []) {
            $courant = array_pop($pile);
            foreach (@scandir($courant) ?: [] as $nom) {
                if ($nom === '.' || $nom === '..' || str_starts_with($nom, '.')) {
                    continue;
                }
                $absolu = $courant . '/' . $nom;
                if (is_link($absolu)) {
                    continue;
                }
                if (is_dir($absolu)) {
                    $pile[] = $absolu;
                    continue;
                }
                if (is_file($absolu) && !str_ends_with($nom, '.meta.json')) {
                    $taille += (int) (@filesize($absolu) ?: 0);
                    $mtime = @filemtime($absolu);
                    if (is_int($mtime)) {
                        $modifie = max($modifie, $mtime);
                    }
                }
            }
        }

        return ['taille' => $taille, 'modifie' => $modifie];
    }

    private function exigerLectureDossier(string $chemin): void
    {
        if ($this->compte === null || $this->administrateur || $chemin === '') {
            return;
        }
        try {
            $droits = new DroitsDossiers($this->pdo);
            $id = $droits->dossierPourChemin($chemin);
            if ($id !== null && $droits->autorise($this->compte, $id, 'lire')) {
                return;
            }
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] droits illisibles pour les propriétés de ' . $chemin . ' : ' . $e->getMessage());
            throw new ErreurExplorateur(503, 'propriétés', 'droits du dossier illisibles (contrôle indisponible)');
        }

        throw new ErreurExplorateur(403, 'propriétés',
            sprintf('la lecture du dossier « %s » est refusée à ce compte', $chemin));
    }

    private function versionDocument(int $id): int
    {
        $requete = $this->pdo->prepare('SELECT COALESCE(MAX(numero), 0) FROM document_versions WHERE document_id = ?');
        $requete->execute([$id]);
        $numero = (int) $requete->fetchColumn();

        return max(1, $numero);
    }

    /**
     * @return array{cle:string, libelle:string, valeur:string, mono:bool}
     */
    private static function ligne(string $cle, string $libelle, string $valeur, bool $mono = false): array
    {
        return ['cle' => $cle, 'libelle' => $libelle, 'valeur' => $valeur, 'mono' => $mono];
    }

    private static function dates(string $cree, string $modifie, string $document): string
    {
        $parties = [];
        if ($cree !== '') {
            $parties[] = 'Créé le ' . self::dateLisible($cree);
        }
        if ($modifie !== '') {
            $parties[] = 'Modifié le ' . self::dateLisible($modifie);
        }
        if ($document !== '') {
            $parties[] = 'Document daté du ' . self::dateLisible($document);
        }

        return $parties === [] ? '—' : implode(' · ', $parties);
    }

    private static function dateLisible(string $valeur): string
    {
        $temps = strtotime($valeur);
        if ($temps === false) {
            return $valeur;
        }

        return str_contains($valeur, ':') ? date('d.m.Y H:i', $temps) : date('d.m.Y', $temps);
    }

    private static function tailleLisible(int $octets): string
    {
        if ($octets < 1024) {
            return $octets . ' o';
        }
        if ($octets < 1024 * 1024) {
            return number_format($octets / 1024, 1, '.', "'") . ' Ko';
        }
        if ($octets < 1024 * 1024 * 1024) {
            return number_format($octets / (1024 * 1024), 1, '.', "'") . ' Mo';
        }

        return number_format($octets / (1024 * 1024 * 1024), 1, '.', "'") . ' Go';
    }

    private static function libelle(string $segment): string
    {
        return ucfirst(str_replace('_', ' ', $segment));
    }
}
