<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;
use PDO;

/**
 * Données de l'écran « Dépôt surveillé » : sources déclarées, derniers fichiers reçus (heure locale),
 * indicateurs (reçus, garantis, en attente, erreurs), volet de réglage, adresse e-mail de dépôt.
 * Aucune donnée n'est inventée : sources et e-mail viennent du fonds et de la configuration, les
 * fichiers du manifeste ; un dépôt sans source déclarée porte la source réelle « Dépôt du fonds ».
 */
final class EcranDepot
{
    private const LIBELLES = [
        'nouveau' => 'Nouveau fichier',
        'modifie' => 'Modifié hors application',
        'deplace' => 'Déplacé hors application',
        'supprime' => 'Disparu du serveur de fichiers',
        'restaure' => 'Réapparu',
    ];

    public function __construct(private readonly Config $config, private readonly ?PDO $pdo = null)
    {
    }

    /**
     * @param array<string, mixed> $query paramètres d'URL (message d'action, erreur nommée)
     * @return array<string, mixed>
     */
    public function donnees(array $query): array
    {
        $racine = $this->config->chemin('STORAGE_ROOT', 'storage/documents');
        $garantie = $this->config->chemin('DEPOT_SEPARE', 'var/depot-separe');
        $veille = Veille::depuisConfig($this->config);

        // Recette rc2 : un fonds déjà peuplé sans manifeste n'affiche plus « 0 fichier suivi ».
        // Le premier passage l'initialise (un scan), puis l'écran lit ce manifeste.
        $erreurInit = null;
        try {
            $veille->assurerManifeste();
        } catch (\Throwable $e) {
            $erreurInit = 'Initialisation du manifeste impossible : ' . $e->getMessage();
            error_log('[GEDv2 dépôt fichier] ' . $erreurInit);
        }

        $etat = (new EtatVeille($veille, Planification::depuisConfig($this->config)))->resume();
        $instantDernier = $etat['dernier_releve']['instant'];

        // Les écarts affichés sont ceux DU DERNIER RELEVÉ (donc ceux survenus depuis le précédent).
        $journal = [];
        foreach ($veille->journal(200) as $evenement) {
            $instant = (string) ($evenement['instant'] ?? '');
            if ($instantDernier !== '' && $instant !== $instantDernier) {
                continue;
            }
            $type = (string) ($evenement['type'] ?? '');
            $journal[] = [
                'type' => $type,
                'libelle' => self::LIBELLES[$type] ?? $type,
                'chemin' => (string) ($evenement['chemin'] ?? ''),
                'ancien_chemin' => (string) ($evenement['ancien_chemin'] ?? ''),
                'instant' => $instant,
                'empreinte' => substr((string) ($evenement['empreinte'] ?? ''), 0, 8),
            ];
        }

        $planification = $etat['planification'];

        // Sources déclarées (fonds) + source réelle du dépôt si aucune n'est encore déclarée.
        $serviceSources = new Sources($this->config);
        $sources = $serviceSources->lister();
        if ($sources === []) {
            $sources = [[
                'id' => 'depot-du-fonds', 'nom' => 'Dépôt du fonds', 'chemin' => $racine,
                'regle' => 'dépôt direct · vers À traiter', 'destination' => 'a_traiter',
                'fichiers' => 'PDF, JPG, PNG, TIFF, DOCX, XLSX', 'doublons' => 'signaler',
                'ocr' => true, 'separer' => false, 'reception' => false, 'actif' => true,
            ]];
        }

        $manifeste = (new Manifeste($racine))->lire()['fichiers'];
        $derniers = [];
        $absents = [];
        foreach ($manifeste as $chemin => $entree) {
            $relatif = str_replace('\\', '/', (string) $chemin);
            // Un fichier reçu est une PIÈCE. La fiche `.meta.json` qui l'accompagne et le journal
            // interne `.ged/` sont la mémoire du fonds : les lister dupliquait chaque dépôt (même
            // heure, deux lignes) et gonflait « Reçus aujourd'hui ». La maquette montre une ligne
            // par fichier déposé.
            if (str_ends_with($relatif, '.meta.json') || self::cheminInterne($relatif)) {
                continue;
            }
            $vu = (string) ($entree['vu_le'] ?? '');
            if ($vu === '' && isset($entree['mtime'])) {
                $vu = gmdate(DATE_ATOM, (int) $entree['mtime']);
            }
            $absent = ($entree['etat'] ?? 'present') === 'absent';
            $absents[$relatif] = $absent;
            $derniers[] = [
                'chemin' => $relatif,
                'nom' => basename($relatif),
                'vu_le' => $vu,
                'heure' => self::heureLocale($vu),
                'source' => $sources[0]['nom'],
                'resultat' => '',
                'etat' => '',
            ];
        }
        usort($derniers, static fn (array $a, array $b): int => strcmp($b['vu_le'], $a['vu_le']));
        $derniers = array_slice($derniers, 0, 30);

        // « Résultat » nomme ce qui est arrivé au fichier. Il se lit dans l'index ouverte (type, émetteur,
        // date, statut) pour les seuls fichiers affichés — jamais une valeur inventée, jamais un parcours
        // du fonds entier. Sans index lisible, le fichier est « en attente de classement », pas « classé ».
        $index = $this->indexerChemins(array_map(static fn (array $f): string => $f['chemin'], $derniers));
        foreach ($derniers as $rang => $fichier) {
            if ($absents[$fichier['chemin']] ?? false) {
                $derniers[$rang]['resultat'] = 'disparu du serveur de fichiers';
                $derniers[$rang]['etat'] = 'Erreur';
                continue;
            }
            $document = $index[$fichier['chemin']] ?? null;
            if ($document === null) {
                $derniers[$rang]['resultat'] = 'en attente de classement';
                $derniers[$rang]['etat'] = 'À traiter';
                continue;
            }
            $derniers[$rang]['resultat'] = self::resultatLisible($document);
            $derniers[$rang]['etat'] = ($document['statut'] ?? '') === 'valide' ? 'Classé' : 'À traiter';
        }

        $dernierFichier = $derniers[0] ?? null;
        $sources = array_map(static function (array $source) use ($dernierFichier): array {
            $source['dernier'] = $dernierFichier === null ? '—' : 'il y a ' . self::ilYa($dernierFichier['vu_le']);
            $source['point'] = ($source['actif'] ?? true) ? 'ok' : 'neutre';

            return $source;
        }, $sources);
        $selectionSource = null;
        $demande = (string) ($query['source'] ?? '');
        foreach ($sources as $source) {
            if ($demande !== '' && $source['id'] === $demande) {
                $selectionSource = $source;
            }
        }
        $selectionSource ??= $sources[0];

        $recusAujourdhui = 0;
        $aujourdhui = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Zurich')))->format('Y-m-d');
        foreach ($derniers as $fichier) {
            if ($fichier['vu_le'] !== '' && self::jourLocal($fichier['vu_le']) === $aujourdhui) {
                ++$recusAujourdhui;
            }
        }
        $enAttente = 0;
        if ($this->pdo !== null) {
            try {
                $enAttente = (int) $this->pdo->query("SELECT COUNT(*) FROM documents WHERE statut = 'a_controler'"
                    . ' AND supprime_le IS NULL AND absent_depuis IS NULL')->fetchColumn();
            } catch (\PDOException $e) {
                // Index absent : l'écran le dit par zéro, jamais par une valeur inventée.
                error_log('Dépôt surveillé : pièces en attente illisibles — ' . $e->getMessage());
            }
        }

        return [
            'ecran' => 'depot-fileserver',
            'racine' => $racine,
            'garantie' => $garantie,
            'sources' => $sources,
            'selection_source' => $selectionSource,
            'derniers' => $derniers,
            'adresse_depot' => $serviceSources->adresseDepot(),
            'veille_active' => $serviceSources->active(),
            'indicateurs' => [
                'recus' => $recusAujourdhui,
                'garantis' => $etat['garantis'],
                'attente' => $enAttente,
                'erreurs' => count($etat['erreurs']) + count(array_filter($manifeste, static fn (array $e): bool => ($e['etat'] ?? 'present') === 'absent')),
            ],
            'resume' => [
                'fichiers' => $etat['fichiers'],
                'presents' => $etat['presents'],
                'absents' => $etat['absents'],
                'versions_garanties' => $etat['garantis'],
                'garantis' => $etat['garantis'],
                'verifies' => $etat['verifies'],
                'manquants' => count($etat['manquants']),
                'instance' => $instantDernier,
                'derniere_execution' => self::instantLisible($instantDernier),
                'duree' => self::dureeLisible($etat['dernier_releve']['duree_ms']),
                'dernier_fichiers' => $etat['dernier_releve']['fichiers'],
                'dernier_evenements' => $etat['dernier_releve']['evenements'],
                'erreurs' => $etat['erreurs'],
                'planification' => $planification,
                'prochaine' => $planification['prochaine'],
                'prochaine_lisible' => self::instantLisible($planification['prochaine']),
            ],
            'journal' => $journal,
            'disparus' => $this->disparus(),
            'message' => $this->message($query),
            'erreur' => $erreurInit ?? (isset($query['erreur']) ? (string) $query['erreur'] : null),
        ];
    }

    /**
     * Pièces dont le fichier a disparu du serveur (supprimé ou déplacé hors de la GED) : la liste reste
     * affichée tant que la pièce n'est pas revenue, au lieu de s'effacer au relevé suivant. Chaque ligne
     * mène à la page de la pièce, qui garde ses versions.
     *
     * @return list<array{id:int, nom:string, chemin:string, depuis:string}>
     */
    private function disparus(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $requete = $this->pdo->prepare('SELECT id, nom, chemin_relatif, absent_depuis FROM documents'
            . ' WHERE absent_depuis IS NOT NULL AND supprime_le IS NULL ORDER BY absent_depuis DESC, id DESC LIMIT 200');
        $requete->execute();
        $liste = [];
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $liste[] = [
                'id' => (int) $ligne['id'],
                'nom' => (string) $ligne['nom'],
                'chemin' => (string) $ligne['chemin_relatif'],
                'depuis' => self::instantLisible(str_replace(' ', 'T', (string) $ligne['absent_depuis']) . '+00:00', true),
            ];
        }

        return $liste;
    }

    /** @param array<string, mixed> $query */
    private function message(array $query): ?string
    {
        $fait = isset($query['fait']) ? (string) $query['fait'] : '';
        $entier = static fn (string $cle): int => isset($query[$cle]) && is_numeric($query[$cle]) ? (int) $query[$cle] : 0;

        return match ($fait) {
            'scan' => sprintf(
                'Scan terminé : %d fichier(s), %d nouveau(x), %d modifié(s) hors application, %d déplacé(s), %d supprimé(s).',
                $entier('fichiers'), $entier('nouveaux'), $entier('modifies'), $entier('deplaces'), $entier('supprimes'),
            ),
            'verification' => $entier('manquants') === 0
                ? sprintf('Garantie vérifiée : %d contenu(s), aucun manquant.', $entier('verifies'))
                : sprintf('Garantie incomplète : %d contenu(s) manquant(s) sur %d.', $entier('manquants'), $entier('verifies')),
            'export' => sprintf('Arborescence classique exportée : %d fichier(s).', $entier('exportes')),
            'deposer' => $entier('refuses') === 0
                ? sprintf('%d fichier(s) déposé(s) dans le dépôt surveillé. Lancez un relevé pour les indexer.', $entier('recus'))
                : sprintf('%d fichier(s) déposé(s), %d refusé(s). Lancez un relevé pour indexer les fichiers reçus.', $entier('recus'), $entier('refuses')),
            'source' => 'Source enregistrée : la veille suivante appliquera son réglage.',
            'veille-suspendue' => 'Veille suspendue : aucun nouveau fichier n’est relevé jusqu’à la reprise.',
            'veille-reprise' => 'Veille reprise : le prochain passage relève les fichiers reçus.',
            default => null,
        };
    }

    /**
     * Indexe les pièces AFFICHÉES seulement : une requête préparée sur leurs chemins relatifs, bornée à
     * la page. Index absent ou illisible : la carte est vide et l'erreur est tracée, l'écran nomme
     * « en attente de classement » au lieu d'inventer un classement.
     *
     * @param list<string> $chemins
     * @return array<string, array<string, mixed>>
     */
    private function indexerChemins(array $chemins): array
    {
        if ($this->pdo === null || $chemins === []) {
            return [];
        }
        try {
            $requete = $this->pdo->prepare(
                'SELECT chemin_relatif, type, emetteur, date_document, statut FROM documents'
                . ' WHERE chemin_relatif IN (' . implode(',', array_fill(0, count($chemins), '?')) . ')'
                . ' AND supprime_le IS NULL AND absent_depuis IS NULL',
            );
            $requete->execute($chemins);
        } catch (\PDOException $e) {
            error_log('Dépôt surveillé : index des derniers fichiers illisible — ' . $e->getMessage());

            return [];
        }
        $index = [];
        foreach ($requete->fetchAll(\PDO::FETCH_ASSOC) as $ligne) {
            $chemin = str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? ''));
            if ($chemin !== '') {
                $index[$chemin] = $ligne;
            }
        }

        return $index;
    }

    /**
     * « Résultat » d'un fichier indexé : `Type · Émetteur · JJ.MM.AAAA`, les seules parties réellement
     * connues. Sans aucun champ lu, la pièce reste « en attente de classement ».
     *
     * @param array<string, mixed> $document
     */
    private static function resultatLisible(array $document): string
    {
        $parties = [];
        foreach (['type', 'emetteur'] as $champ) {
            $valeur = trim((string) ($document[$champ] ?? ''));
            if ($valeur !== '') {
                $parties[] = $valeur;
            }
        }
        $date = trim((string) ($document['date_document'] ?? ''));
        if ($date !== '') {
            try {
                $parties[] = (new \DateTimeImmutable($date))->format('d.m.Y');
            } catch (\Exception) {
                $parties[] = $date;
            }
        }

        return $parties === [] ? 'en attente de classement' : implode(' · ', $parties);
    }

    /**
     * Le fichier appartient-il à la mémoire interne du fonds (`.ged/`, `.corbeille/`, `.ged/…`) ?
     * Un chemin interne n'est jamais un fichier déposé par un utilisateur.
     */
    private static function cheminInterne(string $relatif): bool
    {
        foreach (explode('/', $relatif) as $segment) {
            if ($segment !== '' && $segment[0] === '.') {
                return true;
            }
        }

        return false;
    }

    /** Heure locale Europe/Zurich (HH:MM) d'un instant de manifeste, ou `—`. */
    private static function heureLocale(string $instant): string
    {
        if ($instant === '') {
            return '—';
        }
        try {
            return (new \DateTimeImmutable($instant))
                ->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('H:i');
        } catch (\Exception) {
            return '—';
        }
    }

    /** Jour local Europe/Zurich (AAAA-MM-JJ) d'un instant de manifeste. */
    private static function jourLocal(string $instant): string
    {
        try {
            return (new \DateTimeImmutable($instant))
                ->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('Y-m-d');
        } catch (\Exception) {
            return '';
        }
    }

    /** « 40 s », « 3 min », « hier 18:02 » : l'âge d'un relevé, en heure locale. */
    private static function ilYa(string $instant): string
    {
        try {
            $quand = new \DateTimeImmutable($instant);
            $secondes = max(0, time() - $quand->getTimestamp());
            if ($secondes < 60) {
                return $secondes . ' s';
            }
            if ($secondes < 3600) {
                return intdiv($secondes, 60) . ' min';
            }
            if ($secondes < 86400) {
                return intdiv($secondes, 3600) . ' h';
            }

            return $quand->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('d.m.Y H:i');
        } catch (\Exception) {
            return '—';
        }
    }

    /** Date lisible en heure locale, ou `—`. */
    private static function instantLisible(?string $instant, bool $heureLocale = false): string
    {
        if ($instant === null || $instant === '') {
            return '—';
        }
        try {
            $date = new \DateTimeImmutable($instant);

            return ($heureLocale ? $date->setTimezone(new \DateTimeZone('Europe/Zurich')) : $date)->format('d/m/Y H:i');
        } catch (\Exception) {
            return $instant;
        }
    }

    /** Durée lisible : millisecondes sous la seconde, sinon secondes à une décimale. */
    private static function dureeLisible(?int $millisecondes): string
    {
        if ($millisecondes === null) {
            return '—';
        }
        if ($millisecondes < 1000) {
            return $millisecondes . ' ms';
        }

        return number_format($millisecondes / 1000, 1, ',', ' ') . ' s';
    }
}
