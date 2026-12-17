<?php

declare(strict_types=1);

namespace Ged\Sources;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\DossiersReception;
use Ged\DepotFileserver\Planification as PlanificationVeille;
use Ged\Instantanes\DepotInstantanes;
use Ged\Sauvegarde\Planification as PlanificationSauvegarde;
use Ged\Sauvegarde\RegistreSauvegardes;
use Ged\Sauvegarde\Reglages;
use PDO;
use Throwable;

/**
 * SANTÉ PAR SOURCE : un seul écran, une ligne par dossier source.
 *
 * Pour chaque source, la santé répond avec des faits relus, jamais inventés :
 * - indexée (documents et texte indexés, progression de l'indexation sur place, erreur nommée) ;
 * - dernier instantané (registre des instantanés de l'instance) ;
 * - dernière sauvegarde vérifiée et sa destination ;
 * - prochaines exécutions (veille/indexation, instantané, sauvegarde) ;
 * - mode de montage réel lu dans `/proc/mounts` (`ro`/`rw`), écart nommé si une source déclarée en
 *   lecture seule est montée en écriture, et cause nommée si la table des montages est illisible ;
 * - alerte nommée dès qu'un élément manque ou échoue.
 *
 * Le service n'écrit rien et ne lance aucun traitement : l'écran lit, l'installateur et les tâches
 * courtes agissent.
 */
final class Sante
{
    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
        private readonly ?Montages $montages = null,
    ) {
    }

    public static function depuisConfig(Config $config, ?PDO $pdo = null, ?Montages $montages = null): self
    {
        return new self($config, $pdo, $montages);
    }

    /**
     * @return array{sources:list<array<string, mixed>>, receptions:list<array<string, mixed>>,
     *   instantane:?array<string, mixed>, sauvegarde:array<string, mixed>,
     *   planification:array<string, mixed>, alertes:list<string>, le:string}
     */
    public function donnees(?DateTimeImmutable $maintenant = null): array
    {
        $maintenant ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich'));
        $pdo = $this->pdo ?? $this->pdoSur();
        $montages = $this->montages ?? Montages::systeme();
        $causeTable = $montages->causeIllisible();
        $gestion = new Sources($this->config, $pdo, $montages);
        $indexation = new Indexation($this->config, $pdo, $montages);

        $instantane = $this->dernierInstantane();
        $sourcesInstantane = [];
        if (is_array($instantane) && is_array($instantane['sources'] ?? null)) {
            foreach ($instantane['sources'] as $resume) {
                if (is_array($resume) && (int) ($resume['source_id'] ?? 0) > 0) {
                    $sourcesInstantane[(int) $resume['source_id']] = $resume;
                }
            }
        }
        $sauvegarde = $this->etatSauvegarde();
        $planification = $this->planificationVeille($maintenant);

        $prochaines = [
            'veille' => $planification['prochaine'],
            'instantane' => $planification['instantane']['prochaine'],
            'sauvegarde' => (string) $sauvegarde['prochaine'],
        ];
        $prochaine = null;
        foreach ($prochaines as $candidat) {
            if (is_string($candidat) && $candidat !== '' && ($prochaine === null || strcmp($candidat, $prochaine) < 0)) {
                $prochaine = $candidat;
            }
        }

        $lignes = [];
        $alertesGlobales = [];
        if ($causeTable !== null) {
            $alertesGlobales[] = 'garde de montage : ' . $causeTable
                . ' — impossible de vérifier les modes de montage, les tâches sont refusées';
        }
        foreach ($gestion->tous() as $source) {
            $id = (int) $source['id'];
            $etatIndex = $indexation->etat($id);
            if ($etatIndex['etat'] === 'jamais' && $pdo !== null) {
                // Une source déjà peuplée avant l'écran de santé : au moins les compteurs de l'index.
                try {
                    $requete = $pdo->prepare('SELECT COUNT(*) FROM documents WHERE source_id = ? AND supprime_le IS NULL AND absent_depuis IS NULL');
                    $requete->execute([$id]);
                    $documents = (int) $requete->fetchColumn();
                    if ($documents > 0) {
                        $etatIndex['documents'] = $documents;
                        $etatIndex['avec_empreinte'] = $documents;
                    }
                } catch (Throwable) {
                    // Base muette : les compteurs restent nuls.
                }
            }
            $montage = $source['disponible'] && $causeTable === null ? $montages->pour($source['racine']) : null;
            $modeMontage = $montage === null ? null : ($montage['lecture_seule'] ? 'ro' : 'rw');
            $ecartMontage = $source['lecture_seule'] && $source['chemin'] !== null
                && $source['disponible'] && $modeMontage === 'rw';
            $montageInconnu = $source['lecture_seule'] && $source['chemin'] !== null
                && $source['disponible'] && $causeTable === null && $montage === null;
            $alertes = [];
            if ($causeTable !== null) {
                $alertes[] = 'table des montages illisible : mode de montage indéterminé (' . $causeTable . ')';
            }
            if ($montageInconnu) {
                $alertes[] = 'montage introuvable dans la table des montages : impossible de vérifier la lecture seule, les tâches refusent de tourner';
            }
            if ($ecartMontage) {
                $alertes[] = 'montage en écriture (rw) alors que la source est déclarée en lecture seule : les tâches refusent de tourner';
            }
            if (!$source['disponible']) {
                $alertes[] = 'source indisponible : le montage est absent';
            }
            if ($etatIndex['erreur'] !== null) {
                $alertes[] = 'indexation en erreur : ' . $etatIndex['erreur'];
            } elseif ($etatIndex['etat'] === 'jamais') {
                $alertes[] = 'indexation jamais lancée';
            } elseif (!$etatIndex['complet']) {
                $alertes[] = sprintf('indexation en cours (%d %%)', $etatIndex['pourcentage']);
            }
            $couvert = false;
            $copieComplete = false;
            $fichiersInstantane = 0;
            $limiteInstantane = '';
            $couvertureAffichage = '—';
            if ($instantane === null) {
                $alertes[] = 'aucun instantané pris';
            } elseif ($id === 1) {
                // La source par défaut EST le fonds photographié par l'instantané principal.
                $couvert = true;
                $copieComplete = true;
                $fichiersInstantane = (int) ($instantane['fichiers'] ?? 0);
                $couvertureAffichage = $fichiersInstantane > 0
                    ? sprintf('%d fichiers · copie complète', $fichiersInstantane)
                    : 'fonds inclus dans l’instantané';
            } elseif (!isset($sourcesInstantane[$id])) {
                $alertes[] = 'instantané : source non couverte';
                $couvertureAffichage = 'non couverte';
            } else {
                $resume = $sourcesInstantane[$id];
                $fichiersInstantane = (int) ($resume['fichiers'] ?? 0);
                $copieComplete = (bool) ($resume['copie_complete'] ?? false);
                $limiteInstantane = trim((string) ($resume['limite'] ?? ''));
                $attendus = max((int) $etatIndex['fichiers'], (int) $etatIndex['documents']);
                $couvert = $attendus <= 0 || $fichiersInstantane >= $attendus;
                $couvertureAffichage = sprintf(
                    '%d/%d fichiers · %s',
                    $fichiersInstantane,
                    $attendus,
                    $copieComplete ? 'copie complète' : 'registre seul',
                );
                if (!$couvert) {
                    $alertes[] = sprintf('instantané incomplet : %d/%d fichiers de la source',
                        $fichiersInstantane, $attendus);
                }
                if (!$copieComplete) {
                    $alertes[] = 'instantané en registre seul : '
                        . ($limiteInstantane !== '' ? $limiteInstantane : 'copie complète non réalisée');
                }
            }
            if ($sauvegarde['derniere'] === null) {
                $alertes[] = 'aucune sauvegarde vérifiée';
            } elseif (is_array($sauvegarde['dernier_echec'])
                && strcmp((string) ($sauvegarde['dernier_echec']['date'] ?? ''), (string) ($sauvegarde['derniere']['date'] ?? '')) > 0) {
                $alertes[] = 'dernière sauvegarde en échec : ' . (string) ($sauvegarde['dernier_echec']['message'] ?? '');
            }
            if (empty($planification['posee'])) {
                $alertes[] = 'veille des modifications non planifiée';
            }
            if (empty($sauvegarde['planification']['posee'])) {
                $alertes[] = 'sauvegarde nocturne non planifiée';
            }
            if (!$source['disponible'] || $etatIndex['erreur'] !== null || $ecartMontage || $montageInconnu) {
                $alertesGlobales[] = $source['nom'] . ' : ' . $alertes[0];
            }

            $lignes[] = [
                'id' => $id,
                'nom' => (string) $source['nom'],
                'chemin' => (string) $source['chemin_affiche'],
                'disponible' => (bool) $source['disponible'],
                'lecture_seule' => (bool) $source['lecture_seule'],
                'montage' => $modeMontage,
                'montage_point' => $montage['point'] ?? null,
                'montage_type' => $montage['type'] ?? null,
                'montage_affichage' => $modeMontage === null
                    ? '—'
                    : $modeMontage . ($source['chemin'] === null ? ' (local)' : ' (' . $montage['type'] . ')'),
                'montage_en_ecart' => $ecartMontage,
                'groupes' => $source['groupes'],
                'etat_indexation' => $etatIndex['etat'],
                'indexee' => $etatIndex['complet'],
                'indexee_affichage' => $etatIndex['complet']
                    ? sprintf('oui (%d/%d)', $etatIndex['documents'], max($etatIndex['fichiers'], $etatIndex['documents']))
                    : ($etatIndex['etat'] === 'jamais' ? 'non' : sprintf('en cours (%d %%)', $etatIndex['pourcentage'])),
                'fichiers' => $etatIndex['fichiers'],
                'documents' => $etatIndex['documents'],
                'avec_empreinte' => $etatIndex['avec_empreinte'],
                'avec_texte' => $etatIndex['avec_texte'],
                'pourcentage' => $etatIndex['pourcentage'],
                'dernier_passage_indexation' => $etatIndex['dernier_passage'],
                'dernier_instantane' => is_array($instantane) ? (string) ($instantane['date'] ?? '') : null,
                'dernier_instantane_affichage' => is_array($instantane) ? (string) ($instantane['date_affichage'] ?? '—') : '—',
                'instantane_couvert' => $couvert,
                'instantane_fichiers' => $fichiersInstantane,
                'instantane_copie_complete' => $copieComplete,
                'instantane_limite' => $limiteInstantane,
                'instantane_couverture_affichage' => $couvertureAffichage,
                'derniere_sauvegarde' => is_array($sauvegarde['derniere']) ? (string) ($sauvegarde['derniere']['date'] ?? '') : null,
                'derniere_sauvegarde_affichage' => is_array($sauvegarde['derniere']) ? (string) ($sauvegarde['derniere']['date_affichage'] ?? '—') : '—',
                'destination' => (string) $sauvegarde['destination_affichee'],
                'prochaine_execution' => $prochaine,
                'prochaine_execution_affichage' => $prochaine === null ? '—' : self::afficher($prochaine),
                'prochaine_veille' => $prochaines['veille'],
                'prochain_instantane' => $prochaines['instantane'],
                'prochaine_sauvegarde' => $prochaines['sauvegarde'],
                'alerte' => $alertes[0] ?? null,
                'alertes' => $alertes,
                'ton' => ($ecartMontage || $montageInconnu || $causeTable !== null || !$source['disponible'] || $etatIndex['erreur'] !== null)
                    ? 'danger'
                    : ($alertes === [] ? 'ok' : 'attention'),
            ];
        }

        $receptions = [];
        foreach ((new DossiersReception($this->config))->sourcesAbsolues() as $reception) {
            $disponible = is_dir($reception['chemin']);
            $montage = $disponible && $causeTable === null ? $montages->pour($reception['chemin']) : null;
            $modeMontage = $montage === null ? null : ($montage['lecture_seule'] ? 'ro' : 'rw');
            $ecart = $reception['lecture_seule'] && $disponible && $modeMontage === 'rw';
            $inconnu = $reception['lecture_seule'] && $disponible && $causeTable === null && $montage === null;
            $alerte = null;
            if (!$disponible) {
                $alerte = 'dossier de réception indisponible : le montage est absent';
            } elseif ($causeTable !== null) {
                $alerte = 'table des montages illisible : mode de montage indéterminé (' . $causeTable . ')';
            } elseif ($ecart) {
                $alerte = 'montage en écriture (rw) alors que le dossier est déclaré en lecture seule : les tâches refusent de tourner';
            } elseif ($inconnu) {
                $alerte = 'montage introuvable dans la table des montages : impossible de vérifier la lecture seule, les tâches refusent de tourner';
            }
            if ($alerte !== null) {
                $alertesGlobales[] = ($reception['nom'] !== '' ? $reception['nom'] : 'Dossier de réception') . ' : ' . $alerte;
            }
            $receptions[] = [
                'id' => $reception['id'],
                'nom' => $reception['nom'],
                'chemin' => $reception['chemin'],
                'disponible' => $disponible,
                'lecture_seule' => $reception['lecture_seule'],
                'montage' => $modeMontage,
                'montage_point' => $montage['point'] ?? null,
                'montage_type' => $montage['type'] ?? null,
                'montage_affichage' => $modeMontage === null
                    ? '—'
                    : $modeMontage . ' (' . $montage['type'] . ')',
                'montage_en_ecart' => $ecart,
                'alerte' => $alerte,
                'ton' => $alerte === null ? 'ok' : ($disponible && $causeTable === null ? 'attention' : 'danger'),
            ];
        }

        return [
            'sources' => $lignes,
            'receptions' => $receptions,
            'instantane' => $instantane,
            'sauvegarde' => $sauvegarde,
            'planification' => $planification,
            'alertes' => $alertesGlobales,
            'le' => $maintenant->format('c'),
        ];
    }

    private function pdoSur(): ?PDO
    {
        try {
            return Base::pdo($this->config);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function dernierInstantane(): ?array
    {
        try {
            $entrees = (new DepotInstantanes($this->config))->registre();

            return $entrees[0] ?? null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function etatSauvegarde(): array
    {
        $reglages = new Reglages($this->config);
        $lire = $reglages->lire();
        $destination = $reglages->destination();
        $etat = (new RegistreSauvegardes($destination))->lire();
        $derniere = null;
        foreach ($etat['archives'] as $archive) {
            if (($archive['etat'] ?? '') === 'reussie') {
                $archive['date_affichage'] = self::afficher((string) ($archive['date'] ?? ''));
                $derniere = $archive;
                break;
            }
        }
        $echec = null;
        if (is_array($etat['dernier_echec'])) {
            $echec = [
                'date' => (string) ($etat['dernier_echec']['date'] ?? ''),
                'date_affichage' => self::afficher((string) ($etat['dernier_echec']['date'] ?? '')),
                'message' => (string) ($etat['dernier_echec']['message'] ?? ''),
            ];
        }
        $planification = PlanificationSauvegarde::pour($this->config, null, (int) $lire['heure'])->etat();

        return [
            'derniere' => $derniere,
            'dernier_echec' => $echec,
            'destination' => $destination,
            'destination_affichee' => $reglages->destinationAffichee($lire),
            'destination_reglee' => (string) $lire['destination'],
            'type' => (string) $lire['type'],
            'prochaine' => (string) $planification['prochaine'],
            'prochaine_affichage' => self::afficher((string) $planification['prochaine']),
            'planification' => $planification,
        ];
    }

    /** @return array<string, mixed> */
    private function planificationVeille(DateTimeImmutable $maintenant): array
    {
        try {
            $plan = PlanificationVeille::depuisConfig($this->config);
            $etat = $plan->etat($maintenant);
            $etat['prochaine_affichage'] = is_string($etat['prochaine'])
                ? self::afficher($etat['prochaine']) : '—';
            $instantane = $etat['instantane'];
            $instantane['prochaine_affichage'] = is_string($instantane['prochaine'])
                ? self::afficher($instantane['prochaine']) : '—';
            $etat['instantane'] = $instantane;

            return $etat;
        } catch (Throwable) {
            return ['posee' => false, 'prochaine' => null, 'instantane' => ['posee' => false, 'prochaine' => null]];
        }
    }

    private static function afficher(string $date): string
    {
        $temps = strtotime($date);
        if ($temps === false) {
            return $date !== '' ? $date : '—';
        }

        return (new DateTimeImmutable('@' . $temps))
            ->setTimezone(new DateTimeZone('Europe/Zurich'))
            ->format('d/m/Y H:i');
    }
}
