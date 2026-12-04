<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;

/**
 * Données de l'écran « Dépôt fichier » : état de la veille (dernier relevé, durée, fichiers vus,
 * erreurs, prochaine exécution), manifeste d'empreintes, écarts du dernier relevé et garantie du
 * dépôt séparé. Aucune donnée n'est inventée : tout est lu dans le dossier.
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

    public function __construct(private readonly Config $config)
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

        return [
            'ecran' => 'depot-fileserver',
            'racine' => $racine,
            'garantie' => $garantie,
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
            'message' => $this->message($query),
            'erreur' => $erreurInit ?? (isset($query['erreur']) ? (string) $query['erreur'] : null),
        ];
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
            default => null,
        };
    }

    /**
     * Date lisible par le formateur UNIQUE de l'application (Europe/Zurich par défaut) : le stockage
     * de la veille reste en UTC, l'écran affiche l'heure de Genève. C'est le défaut mesuré du lot
     * v3-apercu : « 10:28 » au lieu de « 11:28 ».
     */
    private static function instantLisible(?string $instant): string
    {
        return \Ged\Ui\Horodatage::afficher($instant, 'd/m/Y H:i');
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
