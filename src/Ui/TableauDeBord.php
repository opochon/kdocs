<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Taches;
use Ged\Socle\Vues;
use PDO;
use Throwable;

/**
 * Écran « Tableau de bord » (modèle Paperless `DashboardComponent`, lot ged-parite-ecrans-1).
 *
 * Paperless compose son tableau de bord de widgets (vues enregistrées, statistiques, dépôt) ;
 * GEDv2 montre ce que l'utilisateur doit TRAITER, dans l'ordre du quotidien :
 *   - les documents à classer (statut `a_controler` du fonds, le dossier fait foi) ;
 *   - les traitements en échec non acquittés ;
 *   - les courriers récents relevés par l'ingestion ;
 *   - les vues enregistrées épinglées au tableau de bord.
 *
 * Tout est en LECTURE : l'ouverture de l'écran n'écrit jamais, ni dans le fonds ni dans l'index.
 * Une panne (base muette, registre illisible) rend la section vide et NOMMÉE, jamais un 500.
 */
final class TableauDeBord
{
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
            // Base muette : l'écran nomme « 0 » et « aucune », jamais un 500.
        }

        return new self($config, $pdo);
    }

    /**
     * Données du gabarit `ecrans/tableau-de-bord.twig`.
     *
     * La page est une GRILLE DE WIDGETS (lot v3-accueil) : `widgets` porte la disposition de
     * l'utilisateur (ou le défaut de son rôle) et `catalogue` le choix proposé par « Modifier la page ».
     * Les clés historiques (`a_classer`, `taches`, `courriers`, `vues`) restent pour le repli <noscript>
     * et les lectures existantes : elles ne changent pas de forme.
     *
     * Aucune écriture : la disposition est lue, jamais posée ici.
     *
     * @return array<string, mixed>
     */
    public function donnees(?string $utilisateur = null, ?int $compte = null, bool $administrateur = false, string $csrf = ''): array
    {
        $widgets = Widgets::depuisRacine($this->config->racine(), $utilisateur, $compte, $administrateur);
        // Contenus initiaux portés par la page (lot v3-perf) : plus une requête HTTP par widget, donc
        // plus de file d'attente de huit requêtes sur un serveur mono-processus. JSON encodé avec les
        // drapeaux HEX : aucune valeur du fonds ne peut fermer le `<script>`.
        $contenus = $widgets->contenus('tableau-de-bord');
        $initiaux = json_encode(
            $contenus,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE,
        );

        return [
            'ecran' => 'tableau-de-bord',
            'prenom' => mb_convert_case(explode('.', explode('@', (string) $utilisateur)[0])[0], MB_CASE_TITLE, 'UTF-8'),
            'jour' => self::jour(),
            'indicateurs' => $widgets->indicateurs(),
            'contenus' => $contenus,
            'a_classer' => $this->aClasser(),
            'taches' => $this->tachesEnEchec(),
            'courriers' => $this->courriersRecents(),
            'vues' => $this->vuesEpinglees(),
            'widgets' => $widgets->disposition('tableau-de-bord'),
            'widgets_initial_json' => is_string($initiaux) ? $initiaux : 'null',
            'catalogue' => $widgets->catalogue('tableau-de-bord'),
            'csrf' => $csrf,
        ];
    }

    private static function jour(): string
    {
        $date = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Zurich'));
        $jours = ['Dimanche', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi'];
        $mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        return $jours[(int) $date->format('w')] . ' ' . $date->format('j') . ' ' . $mois[(int) $date->format('n') - 1];
    }

    /** @return array{total:int, apercu:list<array{id:int, titre:string, chemin:string}>} */
    private function aClasser(): array
    {
        if ($this->pdo === null) {
            return ['total' => 0, 'apercu' => []];
        }
        try {
            $depot = new DepotFichiers($this->config);
            // Le tableau de bord montre les pièces ARRIVÉES RÉCEMMENT (l'ordre de la file d'À traiter
            // reste, lui, du plus ancien au plus récent) : on borne la lecture puis on prend la queue.
            $lignes = $depot->listerParStatut('a_controler', 200);
            $apercu = [];
            foreach (array_slice($lignes, -5) as $ligne) {
                $apercu[] = [
                    'id' => (int) ($ligne['id'] ?? 0),
                    'titre' => self::titreLisible((string) ($ligne['titre'] ?? ''), (string) ($ligne['nom'] ?? '')),
                    'chemin' => (string) ($ligne['chemin_relatif'] ?? ''),
                ];
            }

            return ['total' => $depot->compterParStatut('a_controler'), 'apercu' => $apercu];
        } catch (Throwable) {
            return ['total' => 0, 'apercu' => []];
        }
    }

    /** @return array{total:int, apercu:list<array{id:int, fichier:string, resultat:string}>} */
    private function tachesEnEchec(): array
    {
        try {
            $echecs = [];
            foreach ((new Taches($this->config))->lister(100) as $tache) {
                if (($tache['status'] ?? '') === Taches::FAILURE && ($tache['acknowledged'] ?? false) !== true) {
                    $echecs[] = [
                        'id' => (int) ($tache['id'] ?? 0),
                        'fichier' => (string) ($tache['task_file_name'] ?? ''),
                        'resultat' => (string) ($tache['result'] ?? ''),
                    ];
                }
            }

            return ['total' => count($echecs), 'apercu' => array_slice($echecs, 0, 5)];
        } catch (Throwable) {
            return ['total' => 0, 'apercu' => []];
        }
    }

    /** @return list<array{sujet:string, statut:string, dossier:string, date:string}> */
    private function courriersRecents(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        try {
            // `pieces` et `message_id` permettent de nommer un message même sans objet relevé
            // (ingestion d'adresse) : la section n'est jamais vide alors que des courriers sont passés.
            $lignes = $this->pdo->query('SELECT sujet, statut, dossier, pieces, message_id, traite_le, recu_le'
                . ' FROM ingestion_messages ORDER BY COALESCE(traite_le, recu_le) DESC, id DESC LIMIT 5')->fetchAll();
        } catch (Throwable $e) {
            // Table absente (première installation) : aucune invention, mais la panne est TRACÉE.
            error_log(sprintf('[GEDv2 tableau de bord] courriers illisibles : %s', $e->getMessage()));

            return [];
        }

        $courriers = [];
        foreach ($lignes as $ligne) {
            $date = (string) ($ligne['traite_le'] ?? $ligne['recu_le'] ?? '');
            $sujet = trim((string) ($ligne['sujet'] ?? ''));
            if ($sujet === '') {
                $pieces = (int) ($ligne['pieces'] ?? 0);
                $sujet = 'Courrier sans objet' . ($pieces > 0 ? ' · ' . $pieces . ' pièce' . ($pieces > 1 ? 's' : '') : '');
            }
            $courriers[] = [
                'sujet' => $sujet,
                'statut' => self::statutLisible((string) ($ligne['statut'] ?? '')),
                'dossier' => (string) ($ligne['dossier'] ?? ''),
                'date' => $date !== '' ? date('d.m.Y H:i', (int) strtotime($date)) : '',
            ];
        }

        return $courriers;
    }

    /** Un titre réduit à un numéro (« 007 ») n'aide personne : nom d'origine, sinon « Sans titre ». */
    private static function titreLisible(string $titre, string $nom): string
    {
        $titre = trim($titre);
        if ($titre !== '' && preg_match('/^[\d\s._-]+$/u', $titre) !== 1) {
            return $titre;
        }
        $nom = trim($nom);

        return $nom !== '' ? $nom : 'Sans titre';
    }

    /** Statut technique du journal courrier → mot français lisible par un utilisateur. */
    private static function statutLisible(string $statut): string
    {
        return match (strtoupper(trim($statut))) {
            '' => 'reçu',
            'SUCCESS' => 'traité',
            'PROCESSED_WO_CONSUMPTION' => 'traité sans pièce',
            'FAILED' => 'en échec',
            'PURGE' => 'purgé',
            default => $statut,
        };
    }

    /** @return list<array{id:int, nom:string}> */
    private function vuesEpinglees(): array
    {
        try {
            $vues = [];
            foreach ((new Vues($this->config))->tableauDeBord() as $vue) {
                $vues[] = ['id' => (int) $vue['id'], 'nom' => (string) $vue['nom']];
            }

            return $vues;
        } catch (Throwable) {
            return [];
        }
    }
}
