<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Ui\Horodatage;
use Ged\Workflows\Ecran as EcranWorkflows;
use Ged\Workflows\Journal;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran WORKFLOWS : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Workflows.js`),
 * calculées depuis `Ged\Workflows` (circuits et règles de `Ecran`, instances de
 * `workflow_instances`, journal en ajout seul).
 *
 * `taches` sont les instances OUVERTES (état non final), `circuits` les
 * définitions réelles avec leur nombre d'instances en cours, `suivi` les états
 * du circuit de la première tâche avec les traces du journal. Aucun compteur,
 * nom ni échéance n'est inventé : une donnée absente vaut « — ».
 */
final class FournisseurWorkflows implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $pdo = Base::pdo($config);
        $donnees = (new EcranWorkflows($config, $pdo))->donnees($requete->getQueryParams());
        $instances = $this->instances($pdo);
        $familles = $this->familles($donnees['circuits'] ?? [], $instances);

        $taches = [];
        $premiere = null;
        foreach ($familles as $famille) {
            foreach ($famille['ouvertes'] as $instance) {
                if ($premiere === null) {
                    $premiere = $instance + ['famille' => $famille];
                }
                $taches[] = [
                    'doc' => (string) ($instance['document_titre'] ?: 'Document #' . (int) $instance['document_id']),
                    'circuit' => (string) $famille['circuit']['nom'],
                    'etape' => $famille['etape'],
                    'par' => (string) ($instance['assigne_a'] ?: '—'),
                    'echeance' => self::date((string) $instance['maj_le']),
                    'coul' => count($taches) === 0 ? '#c4314b' : '#616161',
                    'style' => self::styleTache(count($taches), $instance, $famille['approuver'], $famille['refuser']),
                    'document_id' => (int) $instance['document_id'],
                    'vers' => (string) ($famille['approuver']['vers'] ?? ''),
                    'vers_refus' => (string) ($famille['refuser']['vers'] ?? ''),
                ];
            }
        }

        return [
            'taches' => $taches,
            'circuits' => array_map(static fn (array $famille): array => $famille['ligne'], $familles),
            'suivi' => $premiere === null ? [] : $this->suivi($pdo, $premiere),
            // Administration réelle des workflows dans le cadre unique : création d'un circuit,
            // installation des gabarits, bascule d'une règle. Ce sont les routes existantes.
            '_meta' => [
                'csrf' => \Ged\Ui\Ecrans::jetonCsrf($requete),
                'installe' => (bool) ($donnees['installe'] ?? true),
                'regles' => array_values((array) ($donnees['regles'] ?? [])),
                'gabarits' => array_values((array) ($donnees['gabarits'] ?? [])),
                'circuits' => array_values((array) ($donnees['circuits'] ?? [])),
            ],
        ];
    }

    /**
     * Instances ouvertes ou non, avec le titre réel du document.
     *
     * @return list<array<string, mixed>>
     */
    private function instances(PDO $pdo): array
    {
        try {
            $lignes = $pdo->query(
                'SELECT i.id AS instance_id, i.document_id, i.etat, i.assigne_a, i.maj_le,'
                . ' d.id AS definition_id, d.nom AS circuit_nom, d.corps AS circuit_corps,'
                . ' doc.titre AS document_titre'
                . ' FROM workflow_instances i'
                . " JOIN workflow_definitions d ON d.id = i.definition_id AND d.genre = 'circuit'"
                . ' LEFT JOIN documents doc ON doc.id = i.document_id'
                . ' ORDER BY i.maj_le DESC, i.id DESC LIMIT 100'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Workflows] instances illisibles : ' . $e->getMessage());

            return [];
        }

        return array_map(static function (array $ligne): array {
            $ligne['instance_id'] = (int) $ligne['instance_id'];
            $ligne['definition_id'] = (int) $ligne['definition_id'];
            $ligne['document_id'] = (int) $ligne['document_id'];
            $ligne['assigne_a'] = $ligne['assigne_a'] !== null ? (string) $ligne['assigne_a'] : null;
            $corps = json_decode((string) ($ligne['circuit_corps'] ?? '{}'), true);
            $ligne['corps'] = is_array($corps) ? $corps : [];

            return $ligne;
        }, $lignes);
    }

    /**
     * Regroupe les instances par circuit et calcule les états finaux réels
     * (un état sans transition sortante est final : on ne fige jamais un ordre).
     *
     * @param list<array<string, mixed>> $circuits
     * @param list<array<string, mixed>> $instances
     * @return list<array<string, mixed>>
     */
    private function familles(array $circuits, array $instances): array
    {
        $familles = [];
        foreach ($circuits as $circuit) {
            $definition = (int) $circuit['id'];
            // `Ecran::donnees()` rend déjà `etats` et `transitions` décodés depuis `corps`.
            $etats = array_values((array) ($circuit['etats'] ?? []));
            $transitions = array_values((array) ($circuit['transitions'] ?? []));
            $finaux = self::etatsFinaux($etats, $transitions);
            $ouvertes = array_values(array_filter($instances, static fn (array $i): bool =>
                (int) $i['definition_id'] === $definition && !in_array((string) $i['etat'], $finaux, true)));
            $courant = $ouvertes[0] ?? null;
            $etatCourant = $courant === null ? '' : (string) $courant['etat'];
            $approuver = self::transitionDepuis($transitions, $etatCourant, false);
            $refuser = self::transitionDepuis($transitions, $etatCourant, true);
            $position = self::positionEtat($etats, $etatCourant);
            $total = max(1, count($etats));
            $libelleEtat = self::libelleEtat($etats, $etatCourant);

            $etapes = [];
            foreach ($etats as $index => $etat) {
                $etapes[] = [
                    'n' => self::libelleEtat($etats, (string) ($etat['nom'] ?? '')),
                    'f' => $index < count($etats) - 1 ? '→' : '',
                ];
            }

            $familles[] = [
                'circuit' => $circuit,
                'ouvertes' => $ouvertes,
                'approuver' => $approuver,
                'refuser' => $refuser,
                'etape' => 'Étape ' . ($position + 1) . '/' . $total . ' : ' . $libelleEtat,
                'ligne' => [
                    // Identifiant et TRANSITIONS réelles du circuit : le diagramme montre un lien par
                    // transition écrite dans la définition, jamais un lien inventé.
                    'id' => $definition,
                    'transitions' => array_map(static fn (array $t): array => [
                        'de' => (string) ($t['de'] ?? ''),
                        'vers' => (string) ($t['vers'] ?? ''),
                        // Libellés lisibles pour l'affichage : le code technique reste dans le
                        // data-testid du diagramme, jamais dans le texte montré au lecteur.
                        'de_lisible' => self::libelleEtat($etats, (string) ($t['de'] ?? '')),
                        'vers_lisible' => self::libelleEtat($etats, (string) ($t['vers'] ?? '')),
                    ], $transitions),
                    'nom' => (string) $circuit['nom'],
                    'declencheur' => self::declencheur($circuit),
                    'encours' => (string) count($ouvertes),
                    'etat' => (bool) ($circuit['actif'] ?? false) ? 'Actif' : 'Brouillon',
                    'bg' => (bool) ($circuit['actif'] ?? false) ? '#f1faf1' : '#f5f5f5',
                    'fg' => (bool) ($circuit['actif'] ?? false) ? '#0e700e' : '#616161',
                    'etapes' => $etapes,
                ],
            ];
        }

        return $familles;
    }

    /**
     * @param list<array<string, mixed>> $etats
     * @param list<array<string, mixed>> $transitions
     * @return list<string>
     */
    private static function etatsFinaux(array $etats, array $transitions): array
    {
        $sortants = [];
        foreach ($transitions as $transition) {
            $sortants[(string) ($transition['de'] ?? '')] = true;
        }
        $finaux = [];
        foreach ($etats as $etat) {
            $nom = (string) ($etat['nom'] ?? '');
            if ($nom !== '' && !isset($sortants[$nom])) {
                $finaux[] = $nom;
            }
        }

        return $finaux;
    }

    /**
     * @param list<array<string, mixed>> $transitions
     * @return array{vers:string, libelle:string}|null
     */
    private static function transitionDepuis(array $transitions, string $de, bool $refus): ?array
    {
        foreach ($transitions as $transition) {
            if ((string) ($transition['de'] ?? '') !== $de) {
                continue;
            }
            $libelle = (string) ($transition['libelle'] ?? '');
            $vers = (string) ($transition['vers'] ?? '');
            $estRefus = str_contains(mb_strtolower($libelle . ' ' . $vers), 'refus')
                || str_contains(mb_strtolower($libelle . ' ' . $vers), 'rejet');
            if ($estRefus === $refus) {
                return ['vers' => $vers, 'libelle' => $libelle !== '' ? $libelle : $vers];
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $etats */
    private static function positionEtat(array $etats, string $nom): int
    {
        foreach ($etats as $index => $etat) {
            if ((string) ($etat['nom'] ?? '') === $nom) {
                return $index;
            }
        }

        return 0;
    }

    /** @param list<array<string, mixed>> $etats */
    private static function libelleEtat(array $etats, string $nom): string
    {
        foreach ($etats as $etat) {
            if ((string) ($etat['nom'] ?? '') === $nom) {
                return (string) ($etat['libelle'] ?? $nom);
            }
        }

        return $nom;
    }

    /** @param array<string, mixed> $circuit */
    private static function declencheur(array $circuit): string
    {
        foreach ((array) ($circuit['regles'] ?? []) as $regle) {
            $nom = trim((string) ($regle['nom'] ?? ''));
            if ($nom !== '') {
                return 'règle « ' . $nom . ' »';
            }
        }

        return 'manuel';
    }

    /**
     * Le suivi de la première tâche : un symbole par état du circuit, la trace
     * réelle du journal pour les étapes franchies.
     *
     * @param array<string, mixed> $premiere
     * @return list<array{sym:string, etape:string, detail:string, coul:string}>
     */
    private function suivi(PDO $pdo, array $premiere): array
    {
        $famille = (array) ($premiere['famille'] ?? []);
        $circuit = (array) ($famille['circuit'] ?? []);
        $etats = array_values((array) ($circuit['etats'] ?? []));
        $courant = (string) ($premiere['etat'] ?? '');
        $position = self::positionEtat($etats, $courant);
        $traces = $this->traces($pdo, (int) ($premiere['document_id'] ?? 0), (int) ($premiere['definition_id'] ?? 0));

        $suivi = [];
        foreach ($etats as $index => $etat) {
            $nom = (string) ($etat['nom'] ?? '');
            $libelle = (string) ($etat['libelle'] ?? $nom);
            if ($index < $position) {
                $trace = $traces[$nom] ?? null;
                $suivi[] = [
                    'sym' => '✓', 'etape' => $libelle,
                    'detail' => $trace ?? 'terminé', 'coul' => '#0e700e',
                ];
                continue;
            }
            if ($index === $position) {
                $assigne = (string) ($premiere['assigne_a'] ?? '');
                $suivi[] = [
                    'sym' => (string) ($index + 1), 'etape' => $libelle,
                    'detail' => ($assigne !== '' ? $assigne : 'vous') . ' · à faire', 'coul' => '#0f6cbd',
                ];
                continue;
            }
            $suivi[] = [
                'sym' => (string) ($index + 1), 'etape' => $libelle,
                'detail' => 'en attente', 'coul' => '#bdbdbd',
            ];
        }

        return $suivi;
    }

    /**
     * @return array<string, string>
     */
    private function traces(PDO $pdo, int $documentId, int $definitionId): array
    {
        if ($documentId <= 0 || $definitionId <= 0) {
            return [];
        }
        try {
            $entrees = (new Journal($pdo))->pourDocument($documentId, 50);
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Workflows] journal illisible : ' . $e->getMessage());

            return [];
        }
        $traces = [];
        foreach ($entrees as $entree) {
            if ((int) ($entree['definition_id'] ?? 0) !== $definitionId) {
                continue;
            }
            $vers = (string) ($entree['vers_etat'] ?? '');
            if ($vers === '' || isset($traces[$vers])) {
                continue;
            }
            $details = is_array($entree['details'] ?? null) ? $entree['details'] : [];
            $commentaire = trim((string) ($details['commentaire'] ?? $details['message'] ?? ''));
            $traces[$vers] = (string) ($entree['auteur'] ?? '—') . ' · ' . Horodatage::afficher((string) ($entree['horodatage'] ?? ''))
                . ($commentaire !== '' ? ' · « ' . $commentaire . ' »' : '');
        }

        return $traces;
    }

    /**
     * @param array<string, mixed> $instance
     * @param array{vers:string, libelle:string}|null $approuver
     * @param array{vers:string, libelle:string}|null $refuser
     */
    private static function styleTache(int $index, array $instance, ?array $approuver, ?array $refuser): string
    {
        return $index === 0 ? 'kg-row--sel' : '';
    }

    private static function date(string $valeur): string
    {
        if ($valeur === '') {
            return '—';
        }
        try {
            $date = new \DateTimeImmutable($valeur);
            $fuseau = new \DateTimeZone('Europe/Zurich');
            $local = $date->setTimezone($fuseau);
            $aujourdhui = (new \DateTimeImmutable('now', $fuseau))->format('Y-m-d');
            $demain = (new \DateTimeImmutable('tomorrow', $fuseau))->format('Y-m-d');

            return match ($local->format('Y-m-d')) {
                $aujourdhui => 'aujourd’hui',
                $demain => 'demain',
                default => $local->format('d.m.Y'),
            };
        } catch (Throwable) {
            return $valeur;
        }
    }
}
