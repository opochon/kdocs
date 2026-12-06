<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\EspacePartage\PartageCourriel;
use Ged\EspacePartage\Partages as ServicePartages;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\Collaboration;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran PARTAGES : rend EXACTEMENT la clé `rows` de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Partages.js`),
 * calculée depuis les services réels (`Ged\EspacePartage\Partages`,
 * `Ged\EspacePartage\PartageCourriel`, `Ged\Socle\Collaboration`).
 *
 * L'onglet (`?onglet=avec-moi|par-moi|liens-publics`) décide de la source :
 * partages internes reçus, partages émis (registre de courriel + partages
 * historiques), liens publics actifs. Le sous-titre est le chemin du DOSSIER
 * (jamais le nom du fichier) ; l'expiration proche est calculée, jamais figée.
 */
final class FournisseurPartages implements Fournisseur
{
    private const ICONE_DOSSIER = 'M1.5 4.5h6l1.5 1.5h9.5v10h-17z';
    private const ICONE_DOCUMENT = 'M4 1.5h8l4 4v13H4z';
    private const COULEURS = ['#0f6cbd', '#8764b8', '#038287', '#ca5010', '#498205', '#c4314b'];

    /** @var list<int> Identifiants des documents affichés (marqueurs de compatibilité des parcours). */
    public array $documents = [];

    /** @var array<string, int> Titre affiché → identifiant du document (liens réels des lignes). */
    public array $liens = [];

    /** @var array{avec-moi:int, par-moi:int, liens-publics:int} Compteurs réels des onglets. */
    public array $compteurs = ['avec-moi' => 0, 'par-moi' => 0, 'liens-publics' => 0];

    /** @var list<array<string, mixed>> Métadonnées des lignes visibles (menus d'actions réels). */
    public array $meta = [];

    /** @var list<string> Partageurs de l'onglet courant (filtre réel). */
    public array $partageurs = [];

    public string $onglet = 'avec-moi';

    /** Jeton CSRF des actions de ligne (renvoyer / révoquer / ajouter). */
    public string $csrf = '';

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $utilisateur = (string) ($session['utilisateur'] ?? '');
        $compte = is_int($session['compte'] ?? null) ? (int) $session['compte'] : null;
        $parametres = $requete->getQueryParams();
        $onglet = (string) ($parametres['onglet'] ?? 'avec-moi');
        if (!in_array($onglet, ['avec-moi', 'par-moi', 'liens-publics'], true)) {
            $onglet = 'avec-moi';
        }
        $this->onglet = $onglet;
        $this->csrf = \Ged\Ui\Ecrans::jetonCsrf($requete);
        $this->compteurs = ['avec-moi' => 0, 'par-moi' => 0, 'liens-publics' => 0];
        $this->meta = [];
        $this->partageurs = [];

        $config = new Config($this->racine ?? dirname(__DIR__, 3));
        try {
            $pdo = Base::pdo($config);
            if ($compte === null && $utilisateur !== '') {
                $requeteCompte = $pdo->prepare('SELECT id FROM comptes WHERE identifiant = ?');
                $requeteCompte->execute([$utilisateur]);
                $trouve = (int) ($requeteCompte->fetchColumn() ?: 0);
                $compte = $trouve > 0 ? $trouve : null;
            }
            $lignes = $this->lignes($config, $pdo, $compte, $utilisateur, $onglet);
        } catch (Throwable $e) {
            error_log('[GEDv2 partages maquette] lecture indisponible : ' . $e->getMessage());

            return ['rows' => [], '_meta' => ['compteurs' => $this->compteurs]];
        }

        // Compteurs réels des trois onglets : le gabarit généré porte des nombres figés.
        foreach (array_keys($this->compteurs) as $nomOnglet) {
            if ($nomOnglet === $onglet) {
                $this->compteurs[$nomOnglet] = count($lignes);
                continue;
            }
            try {
                $this->compteurs[$nomOnglet] = count($this->lignes($config, $pdo, $compte, $utilisateur, $nomOnglet));
            } catch (Throwable $e) {
                error_log('[GEDv2 partages maquette] compteur ' . $nomOnglet . ' indisponible : ' . $e->getMessage());
            }
        }

        // Partageurs réellement présents dans l'onglet (menu « Filtrer »).
        $partageurs = [];
        foreach ($lignes as $ligne) {
            $auteur = trim((string) ($ligne['auteur'] ?? ''));
            if ($auteur !== '') {
                $partageurs[$auteur] = $auteur;
            }
        }
        $this->partageurs = array_values($partageurs);

        $filtre = (string) ($parametres['partageur'] ?? '');
        if ($filtre !== '') {
            $lignes = array_values(array_filter(
                $lignes,
                static fn (array $ligne): bool => (string) ($ligne['auteur'] ?? '') === $filtre,
            ));
        }

        $rows = [];
        $this->documents = [];
        $this->liens = [];
        foreach ($lignes as $index => $ligne) {
            $document = (int) ($ligne['document'] ?? 0);
            if ($document > 0) {
                $this->documents[] = $document;
                $this->liens[(string) ($ligne['titre'] ?? '')] = $document;
            }
            $rows[] = $this->rangee($pdo, $ligne, $onglet, $index, $compte);
            $this->meta[] = [
                'id' => (int) ($ligne['id'] ?? 0),
                'document' => $document,
                'titre' => (string) ($ligne['titre'] ?? ''),
                'onglet' => $onglet,
                'auteur' => (string) ($ligne['auteur'] ?? ''),
                'destinataire' => (string) ($ligne['destinataire'] ?? ''),
                'droit' => (string) ($ligne['droit'] ?? ''),
                'courriel' => isset($ligne['courriel_statut']),
                'statut' => (string) ($ligne['courriel_statut'] ?? ''),
            ];
        }
        $this->documents = array_values(array_unique($this->documents));

        return ['rows' => $rows, '_meta' => ['compteurs' => $this->compteurs]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lignes(Config $config, PDO $pdo, ?int $compte, string $utilisateur, string $onglet): array
    {
        if ($onglet === 'par-moi') {
            return $this->partagesParMoi($config, $pdo, $utilisateur);
        }
        if ($onglet === 'liens-publics') {
            return (new ServicePartages($config))->liens($compte);
        }
        if ($compte === null) {
            return [];
        }

        return (new Collaboration($config))->partagesAvecMoi($compte);
    }

    /**
     * Partages émis : registre portable de courriel d'abord, partages internes
     * historiques ensuite (un partage déjà vu par le registre n'est pas doublé).
     *
     * @return list<array<string, mixed>>
     */
    private function partagesParMoi(Config $config, PDO $pdo, string $utilisateur): array
    {
        $lignes = [];
        $dejaVus = [];
        try {
            foreach ((new PartageCourriel($config))->parMoi($utilisateur) as $entree) {
                $dejaVus[(int) ($entree['partage'] ?? 0)] = true;
                $lignes[] = [
                    'id' => (int) ($entree['id'] ?? 0),
                    'partage' => (int) ($entree['partage'] ?? 0),
                    'document' => (int) ($entree['document'] ?? 0),
                    'titre' => (string) ($entree['titre'] ?? ''),
                    'auteur' => (string) ($entree['auteur'] ?? ''),
                    'cree_le' => (string) ($entree['cree_le'] ?? ''),
                    'expire_le' => $entree['expire_le'] ?? null,
                    'destinataire' => (string) ($entree['destinataire'] ?? ''),
                    'droit' => (string) ($entree['droit'] ?? ''),
                    'courriel_statut' => $entree['courriel_statut'] ?? null,
                    'courriel_erreur' => $entree['courriel_erreur'] ?? null,
                ];
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 partages maquette] registre des courriels indisponible : ' . $e->getMessage());
        }

        $requete = $pdo->prepare("SELECT p.id, p.document_id document, d.titre, p.auteur, p.cree_le, p.expire_le, p.cible_type, p.cible_id"
            . " FROM document_collaboration p INNER JOIN documents d ON d.id = p.document_id"
            . " WHERE p.type = 'partage' AND p.type_partage = 'interne' AND p.auteur = ? AND p.revoque_le IS NULL"
            . ' AND d.supprime_le IS NULL AND d.absent_depuis IS NULL ORDER BY p.cree_le DESC, p.id DESC');
        $requete->execute([$utilisateur]);
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $id = (int) ($ligne['id'] ?? 0);
            if ($id < 1 || isset($dejaVus[$id])) {
                continue;
            }
            $cible = (string) ($ligne['cible_type'] ?? 'compte');
            $lignes[] = [
                'id' => $id,
                'partage' => $id,
                'document' => (int) ($ligne['document'] ?? 0),
                'titre' => (string) ($ligne['titre'] ?? ''),
                'auteur' => (string) ($ligne['auteur'] ?? ''),
                'cree_le' => (string) ($ligne['cree_le'] ?? ''),
                'expire_le' => $ligne['expire_le'] ?? null,
                'destinataire' => ($cible === 'groupe' ? 'Groupe #' : 'Compte #') . (int) ($ligne['cible_id'] ?? 0),
                'droit' => '',
            ];
        }

        usort($lignes, static fn (array $a, array $b): int => strcmp((string) $b['cree_le'], (string) $a['cree_le']));

        return $lignes;
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function rangee(PDO $pdo, array $ligne, string $onglet, int $index, ?int $compte): array
    {
        $document = (int) ($ligne['document'] ?? 0);
        $detail = $this->detailDocument($pdo, $document);
        $chemin = str_replace('\\', '/', trim((string) ($detail['chemin_relatif'] ?? ''), '/'));
        $mime = (string) ($detail['mime'] ?? '');
        $dossier = $mime === 'inode/directory' || str_ends_with($chemin, '/');
        $sousTitre = $dossier
            ? 'dossier · ' . $this->compterDocuments($pdo, $chemin) . ' documents'
            : self::dossier($chemin);

        $auteur = (string) ($ligne['auteur'] ?? '');
        $destinataire = (string) ($ligne['destinataire'] ?? '');
        $affiche = $onglet === 'par-moi'
            ? ($destinataire !== '' ? $destinataire : 'Vous')
            : ($auteur !== '' ? $auteur : '—');

        [$expire, $proche] = self::expiration($ligne['expire_le'] ?? null);
        $droit = match ($onglet) {
            'liens-publics' => 'Lien public',
            'par-moi' => self::libelleDroit((string) ($ligne['droit'] ?? '')),
            default => $this->droit($pdo, $compte, (int) ($ligne['document'] ?? 0)),
        };

        return [
            'nom' => (string) ($ligne['titre'] ?? ''),
            'chemin' => $sousTitre,
            'par' => $affiche,
            'ini' => Contexte::initiales($affiche),
            'coul' => self::couleur($affiche, $index),
            'le' => self::date((string) ($ligne['cree_le'] ?? '')),
            'droit' => $droit,
            'expire' => $expire,
            'expCoul' => $proche ? '#bc4b09' : '#424242',
            'ico' => $dossier ? self::ICONE_DOSSIER : self::ICONE_DOCUMENT,
            'fond' => $dossier ? '#ffc83d' : '#fff',
            'trait' => $dossier ? '#e0a800' : '#8a8886',
        ];
    }

    /** @return array<string, mixed> */
    private function detailDocument(PDO $pdo, int $document): array
    {
        if ($document < 1) {
            return [];
        }
        $requete = $pdo->prepare('SELECT chemin_relatif, mime FROM documents WHERE id = ?');
        $requete->execute([$document]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $ligne : [];
    }

    private function compterDocuments(PDO $pdo, string $dossier): int
    {
        if ($dossier === '') {
            return 0;
        }
        $requete = $pdo->prepare('SELECT COUNT(*) FROM documents WHERE supprime_le IS NULL AND (chemin_relatif = ? OR chemin_relatif LIKE ?)');
        $requete->execute([$dossier, $dossier . '/%']);

        return (int) ($requete->fetchColumn() ?: 0);
    }

    /** Chemin de dossier lisible : « 2026/Contrat/x.pdf » → « Documents › 2026 › Contrat ». */
    private static function dossier(string $chemin): string
    {
        $parties = array_values(array_filter(
            explode('/', str_replace('\\', '/', trim($chemin, '/'))),
            static fn (string $partie): bool => $partie !== '',
        ));
        if ($parties === []) {
            return 'Documents';
        }
        if (count($parties) > 1) {
            array_pop($parties);
        }

        return 'Documents › ' . implode(' › ', $parties);
    }

    /** @return array{0:string, 1:bool} */
    private static function expiration(mixed $expire): array
    {
        $expire = is_string($expire) ? trim($expire) : '';
        if ($expire === '') {
            return ['—', false];
        }
        try {
            $date = new \DateTimeImmutable(substr($expire, 0, 10));
        } catch (Throwable) {
            return ['—', false];
        }
        $jours = (int) (new \DateTimeImmutable('today'))->diff($date)->format('%r%a');
        if ($jours < 0) {
            return ['expiré', true];
        }
        if ($jours === 0) {
            return ['aujourd’hui', true];
        }
        if ($jours === 1) {
            return ['demain', true];
        }
        if ($jours <= 7) {
            return ['dans ' . $jours . ' jours', true];
        }

        return [$date->format('d.m.Y'), false];
    }

    private function droit(PDO $pdo, ?int $compte, int $document): string
    {
        if ($document < 1 || $compte === null || !class_exists(DroitsDossiers::class)) {
            return 'Lecture';
        }
        try {
            $droits = new DroitsDossiers($pdo);
            $dossier = $droits->dossierPourDocument($document);
            if ($dossier === null) {
                return 'Lecture';
            }
            foreach (['gerer' => 'Contrôle total', 'modifier' => 'Modification', 'deposer' => 'Dépôt'] as $action => $libelle) {
                if ($droits->autorise((int) $compte, $dossier, $action)) {
                    return $libelle;
                }
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 partages maquette] droit illisible : ' . $e->getMessage());
        }

        return 'Lecture';
    }

    private static function libelleDroit(string $droit): string
    {
        return match ($droit) {
            'lecture' => 'Lecture',
            'commentaire' => 'Commentaire',
            'modification' => 'Modification',
            default => '—',
        };
    }

    private static function couleur(string $nom, int $defaut): string
    {
        if (trim($nom) === '' || $nom === '—') {
            return '#8a8886';
        }

        return self::COULEURS[(crc32(mb_strtolower($nom, 'UTF-8')) + $defaut) % count(self::COULEURS)];
    }

    private static function date(string $date): string
    {
        $date = trim($date);
        if ($date === '') {
            return '—';
        }
        $horodatage = strtotime($date);

        return $horodatage === false ? $date : date('d.m.Y', $horodatage);
    }
}
