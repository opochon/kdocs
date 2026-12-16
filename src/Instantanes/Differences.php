<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Throwable;

/**
 * Différences entre les manifestes d'instantanés successifs : la seule trace exploitable quand
 * l'application n'a pas de journal d'audit (ou quand les changements viennent du disque).
 *
 * Chaque couple (instantané précédent, instantané suivant) donne les ajouts, modifications,
 * renommages/déplacements (même empreinte, chemin différent) et suppressions observés entre les
 * deux dates. Aucun contenu n'est inventé : un fichier inchangé ne produit rien, et un instantané
 * illisible est ignoré avec sa cause au journal serveur.
 */
final class Differences
{
    /** Formule exigée quand l'audit système n'a pu nommer l'auteur d'un changement. */
    public const AUTEUR_INCONNU = 'inconnu (audit non actif)';

    public function __construct(
        private readonly DepotInstantanes $depot,
        private readonly ?AuditQui $audit = null,
        private readonly int $limiteFichiers = 50_000,
    ) {
    }

    /**
     * @return list<array<string,mixed>>
     */
    /**
     * Changements vus entre instantan??s successifs, du plus r??cent au plus ancien.
     *
     * Born?? : seuls les intervalles qui touchent la p??riode [$debut, $fin] (jours AAAA-MM-JJ) sont
     * compar??s, en partant du plus r??cent, et le calcul s'arr??te ?? $limite ??v??nements. Sans borne,
     * 240 instantan??s d'un fonds qui bouge produisaient 140 000 ??v??nements et ??puisaient la m??moire
     * de l'??cran Instantan??s (500 muet). Les chemins internes de la GED (segments pr??fix??s d'un point :
     * `.versions/`, `.ged/`???) ne sont pas des changements de l'utilisateur et sont ignor??s.
     *
     * @return list<array<string,mixed>>
     */
    public function evenements(?string $debut = null, ?string $fin = null, int $limite = 0): array
    {
        // `registre()` rend du plus r??cent au plus ancien ; on remet dans l'ordre chronologique.
        // ?? date ??gale (deux instantan??s pris dans la m??me seconde), l'ordre d'insertion est
        // conserv?? : l'instantan?? pris en premier reste le pr??c??dent.
        $entrees = array_reverse($this->depot->registre());
        $entrees = array_values(array_filter($entrees, static fn (array $e): bool => (string) ($e['id'] ?? '') !== ''));
        usort($entrees, static fn (array $a, array $b): int => strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? '')));
        $jour = static fn (array $e): string => substr((string) ($e['date'] ?? ''), 0, 10);
        if ($fin !== null && $fin !== '') {
            $entrees = array_values(array_filter($entrees, static fn (array $e): bool => $jour($e) <= $fin));
        }
        if ($debut !== null && $debut !== '') {
            $premier = count($entrees);
            foreach ($entrees as $i => $e) {
                if ($jour($e) >= $debut) {
                    $premier = $i;
                    break;
                }
            }
            // L'instantan?? qui pr??c??de la p??riode sert de point de comparaison au premier intervalle.
            $entrees = array_slice($entrees, max(0, $premier - 1));
        }
        if (count($entrees) < 2) {
            return [];
        }

        $auditParChemin = [];
        $auditActif = false;
        $auditCharge = false;
        $depuisAudit = (int) strtotime((string) ($entrees[0]['date'] ?? '')) ?: (time() - 30 * 86400);
        $evenements = [];
        $courantEntree = null;
        $courant = null;

        for ($i = count($entrees) - 1; $i >= 0; $i--) {
            $entree = $entrees[$i];
            $manifeste = $this->manifeste($entree);
            if ($manifeste === null) {
                continue;
            }
            if ($courant !== null && $courantEntree !== null) {
                if (!$auditCharge) {
                    [$auditActif, $auditParChemin] = $this->chargerAudit($depuisAudit);
                    $auditCharge = true;
                }
                foreach ($this->comparer($manifeste, $courant, $courantEntree, (string) ($entree['date'] ?? ''), $auditParChemin, $auditActif) as $evenement) {
                    $evenements[] = $evenement;
                }
                if ($limite > 0 && count($evenements) >= $limite) {
                    break;
                }
            }
            $courant = $manifeste;
            $courantEntree = $entree;
        }
        usort($evenements, static fn (array $a, array $b): int => strcmp((string) ($b['quand_iso'] ?? ''), (string) ($a['quand_iso'] ?? '')));

        return $limite > 0 ? array_slice($evenements, 0, $limite) : $evenements;
    }

    /**
     * Fichiers d'un instantan?? (chemin => taille, empreinte), sans les chemins internes de la GED.
     *
     * @param array<string,mixed> $entree
     * @return array<string,array{taille:int,empreinte:string}>|null
     */
    private function manifeste(array $entree): ?array
    {
        try {
            $fichiers = $this->depot->parcourirEntree($entree, $this->limiteFichiers);
        } catch (Throwable $e) {
            error_log('[GEDv2 instantanes] diff??rence impossible pour l???instantan?? ' . (string) ($entree['id'] ?? '') . ' : ' . $e->getMessage());

            return null;
        }
        $courant = [];
        foreach ($fichiers as $fichier) {
            $chemin = $fichier['chemin'];
            if ($chemin === '' || preg_match('#(^|/)\.#', $chemin) === 1) {
                continue;
            }
            $courant[$chemin] = [
                'taille' => $fichier['taille'],
                'empreinte' => $fichier['empreinte'],
            ];
        }

        return $courant;
    }

    /**
     * @return array{0:bool, 1:array<string,list<array{horodatage:string,auteur:string,qui_complet:string,action:string}>>}
     */
    private function chargerAudit(int $depuis): array
    {
        if ($this->audit === null) {
            return [false, []];
        }
        try {
            $etat = $this->audit->etat();
            $actif = $etat['actif'];
            if (!$actif) {
                return [false, []];
            }
            $parChemin = [];
            foreach ($this->audit->evenements(max(0, $depuis - 300)) as $evenement) {
                $chemin = $evenement['chemin'];
                if ($chemin === '') {
                    continue;
                }
                $parChemin[$chemin][] = [
                    'horodatage' => $evenement['horodatage'],
                    'auteur' => $evenement['auteur'],
                    'qui_complet' => $evenement['qui_complet'],
                    'action' => $evenement['action'],
                ];
            }

            return [true, $parChemin];
        } catch (Throwable $e) {
            error_log('[GEDv2 instantanes] audit indisponible pour les différences : ' . $e->getMessage());

            return [false, []];
        }
    }

    /**
     * @param array<string,array{taille:int,empreinte:string}> $avant
     * @param array<string,array{taille:int,empreinte:string}> $courant
     * @param array<string,mixed> $entree
     * @param array<string,list<array{horodatage:string,auteur:string,qui_complet:string,action:string}>> $auditParChemin
     * @return list<array<string,mixed>>
     */
    private function comparer(array $avant, array $courant, array $entree, string $datePrecedente, array $auditParChemin, bool $auditActif): array
    {
        $ajoutes = [];
        $modifies = [];
        foreach ($courant as $chemin => $meta) {
            if (!isset($avant[$chemin])) {
                $ajoutes[$chemin] = $meta;
                continue;
            }
            if ($avant[$chemin]['empreinte'] !== $meta['empreinte']) {
                $modifies[$chemin] = $meta;
            }
        }
        $supprimes = [];
        foreach ($avant as $chemin => $meta) {
            if (!isset($courant[$chemin])) {
                $supprimes[$chemin] = $meta;
            }
        }

        // Renommage / déplacement : même empreinte qui disparaît d'un chemin et réapparaît ailleurs.
        $ajoutsParEmpreinte = [];
        foreach ($ajoutes as $chemin => $meta) {
            if ($meta['empreinte'] !== '') {
                $ajoutsParEmpreinte[$meta['empreinte']][] = $chemin;
            }
        }
        foreach ($ajoutsParEmpreinte as &$chemins) {
            sort($chemins);
        }
        unset($chemins);

        $evenements = [];
        foreach ($supprimes as $ancien => $meta) {
            $empreinte = $meta['empreinte'];
            if ($empreinte === '' || !isset($ajoutsParEmpreinte[$empreinte]) || $ajoutsParEmpreinte[$empreinte] === []) {
                continue;
            }
            $nouveau = (string) array_shift($ajoutsParEmpreinte[$empreinte]);
            if (!isset($ajoutes[$nouveau])) {
                continue;
            }
            $action = dirname($ancien) === dirname($nouveau) ? 'Renommé' : 'Déplacé';
            $evenements[] = $this->evenement($nouveau, $action, $entree, $datePrecedente, $auditParChemin, $auditActif,
                $courant[$nouveau]['taille'], $ancien);
            unset($ajoutes[$nouveau], $supprimes[$ancien]);
        }
        foreach ($modifies as $chemin => $meta) {
            $evenements[] = $this->evenement($chemin, 'Modifié', $entree, $datePrecedente, $auditParChemin, $auditActif, $meta['taille']);
        }
        foreach ($ajoutes as $chemin => $meta) {
            $evenements[] = $this->evenement($chemin, 'Ajouté', $entree, $datePrecedente, $auditParChemin, $auditActif, $meta['taille']);
        }
        foreach ($supprimes as $chemin => $meta) {
            $evenements[] = $this->evenement($chemin, 'Supprimé', $entree, $datePrecedente, $auditParChemin, $auditActif, $meta['taille']);
        }
        usort($evenements, static fn (array $a, array $b): int => strcmp((string) ($b['quand_iso'] ?? ''), (string) ($a['quand_iso'] ?? '')));

        return $evenements;
    }

    /**
     * @param array<string,mixed> $entree
     * @param array<string,list<array{horodatage:string,auteur:string,qui_complet:string,action:string}>> $auditParChemin
     * @return array<string,mixed>
     */
    private function evenement(string $chemin, string $action, array $entree, string $datePrecedente, array $auditParChemin, bool $auditActif, int $taille, ?string $ancien = null): array
    {
        $iso = (string) ($entree['date'] ?? '');
        if ($iso === '' || strtotime($iso) === false) {
            $iso = Dates::iso(time());
        }
        $id = substr(hash('sha256', 'instantane|' . (string) ($entree['id'] ?? '') . '|' . $chemin . '|' . $action . '|' . ($ancien ?? '')), 0, 24);
        $auteur = $this->auteurPour($chemin, $ancien, $action, $datePrecedente, $iso, $auditParChemin, $auditActif);
        $dossier = dirname($chemin) === '.' ? '' : dirname($chemin);
        $par = 'disque';

        return [
            'id' => $id,
            'quand' => Dates::afficher($iso),
            'quand_court' => Dates::afficherCourt($iso),
            'quand_iso' => $iso,
            'chemin' => $chemin,
            'dossier' => $dossier,
            'action' => $action,
            'ancien' => $ancien,
            'taille' => $taille,
            'taille_affichage' => Dates::taille($taille),
            'qui' => $auteur['auteur'],
            'qui_complet' => $auteur['qui_complet'],
            'phrase' => $this->phrase($auteur['auteur'], $action, $chemin, $iso),
            'par' => $par,
            'par_complet' => $par,
            'source' => 'disque',
            'action_source' => 'instantane',
            'instantane' => (string) ($entree['id'] ?? ''),
            'debut_intervalle' => $datePrecedente,
            'fin_intervalle' => $iso,
        ];
    }

    /**
     * @param array<string,list<array{horodatage:string,auteur:string,qui_complet:string,action:string}>> $auditParChemin
     * @return array{auteur:string,qui_complet:string}
     */
    private function auteurPour(string $chemin, ?string $ancien, string $action, string $debutIso, string $finIso, array $auditParChemin, bool $auditActif): array
    {
        $debut = (int) strtotime($debutIso) ?: 0;
        $fin = (int) strtotime($finIso) ?: 0;
        $candidats = $this->auditParChemin($auditParChemin, $chemin, $ancien);
        foreach ($candidats as $candidat) {
            if ($candidat['auteur'] === '' || $candidat['auteur'] === 'compte inconnu') {
                continue;
            }
            $ts = (int) strtotime($candidat['horodatage']) ?: 0;
            if ($debut > 0 && $ts > 0 && $ts < $debut - 300) {
                continue;
            }
            if ($fin > 0 && $ts > $fin + 300) {
                continue;
            }
            if ($candidat['action'] === $action) {
                return ['auteur' => $candidat['auteur'], 'qui_complet' => $candidat['qui_complet']];
            }
        }
        foreach ($candidats as $candidat) {
            if ($candidat['auteur'] === '' || $candidat['auteur'] === 'compte inconnu') {
                continue;
            }
            $ts = (int) strtotime($candidat['horodatage']) ?: 0;
            if (($debut <= 0 || $ts <= 0 || $ts >= $debut - 300) && ($fin <= 0 || $ts <= $fin + 300)) {
                return ['auteur' => $candidat['auteur'], 'qui_complet' => $candidat['qui_complet']];
            }
        }
        $inconnu = $auditActif ? 'compte inconnu' : self::AUTEUR_INCONNU;

        return ['auteur' => $inconnu, 'qui_complet' => $inconnu];
    }

    /**
     * @param array<string,list<array{horodatage:string,auteur:string,qui_complet:string,action:string}>> $auditParChemin
     * @return list<array{horodatage:string,auteur:string,qui_complet:string,action:string}>
     */
    private function auditParChemin(array $auditParChemin, string $chemin, ?string $ancien): array
    {
        $trouves = $auditParChemin[$chemin] ?? [];
        if ($ancien !== null && $ancien !== '' && $ancien !== $chemin) {
            foreach ($auditParChemin[$ancien] ?? [] as $candidat) {
                $trouves[] = $candidat;
            }
        }

        return $trouves;
    }

    private function phrase(string $auteur, string $action, string $chemin, string $iso): string
    {
        $verbe = match ($action) {
            'Supprimé' => 'a supprimé',
            'Modifié' => 'a modifié',
            'Ajouté' => 'a ajouté',
            'Renommé' => 'a renommé',
            'Déplacé' => 'a déplacé',
            default => 'a modifié',
        };
        $fichier = basename($chemin);
        $heure = '';
        try {
            $heure = (new \DateTimeImmutable($iso))->setTimezone(Dates::fuseau())->format('H:i');
        } catch (Throwable) {
            $heure = '';
        }
        if ($auteur === self::AUTEUR_INCONNU) {
            $nomAction = match ($action) {
                'Supprimé' => 'suppression',
                'Ajouté' => 'ajout',
                'Renommé' => 'renommage',
                'Déplacé' => 'déplacement',
                default => 'modification',
            };

            return self::AUTEUR_INCONNU . ' : ' . $nomAction . ' de ' . $fichier . ($heure !== '' ? ' à ' . $heure : '');
        }

        return $auteur . ' ' . $verbe . ' ' . $fichier . ($heure !== '' ? ' à ' . $heure : '');
    }
}
