<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Config;

/**
 * Surveillance continue par relevés courts (aucun démon obligatoire) : l'arbre courant est comparé au
 * dernier état, les changements sont classés (ajout, modification, renommage/déplacement, suppression),
 * puis l'auteur est cherché dans l'audit système. Un second relevé sans changement n'invente rien.
 */
final class Surveillance
{
    private readonly string $racine;
    private readonly string $depot;
    private readonly AuditQui $audit;

    public function __construct(
        private readonly Config $config,
        private readonly Executeur $executeur,
        private readonly Horloge $horloge,
        ?AuditQui $audit = null,
    ) {
        $this->audit = $audit ?? new AuditQui($config, $executeur);
        $this->racine = $config->chemin('STORAGE_ROOT', 'storage/documents');
        $this->depot = $config->chemin('INSTANTANES_ROOT', 'var/instantanes');
    }

    /**
     * @return array{initialise:bool,evenements:list<array<string,mixed>>,date:string,nombre:int}
     */
    public function relever(int $limite = 5000): array
    {
        $courant = [];
        foreach (Parcours::fichiers($this->racine, true, $limite) as $fichier) {
            $courant[$fichier['chemin']] = ['taille' => $fichier['taille'], 'mtime' => $fichier['mtime'], 'empreinte' => $fichier['empreinte']];
        }
        $precedent = $this->etat();
        $iso = Dates::iso($this->horloge->maintenant());
        if ($precedent === null) {
            $this->ecrireEtat($iso, $courant);

            return ['initialise' => true, 'evenements' => [], 'date' => $iso, 'nombre' => count($courant)];
        }
        $avant = $precedent['fichiers'];
        $evenements = $this->comparer($avant, $courant);
        $evenements = $this->nommerAuteurs($evenements);
        $this->ajouterEvenements($evenements);
        $this->ecrireEtat($iso, $courant);

        return ['initialise' => false, 'evenements' => $evenements, 'date' => $iso, 'nombre' => count($courant)];
    }

    /** @return array{date:string,fichiers:array<string,mixed>,nombre:int}|null */
    public function etat(): ?array
    {
        $fichier = $this->depot . '/etat-courant.json';
        if (!is_file($fichier)) {
            return null;
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode) || !is_array($decode['fichiers'] ?? null)) {
            error_log('[GEDv2 instantanes] état de surveillance illisible');

            return null;
        }

        return ['date' => (string) ($decode['date'] ?? ''), 'fichiers' => $decode['fichiers'], 'nombre' => count($decode['fichiers'])];
    }

    /** @return list<array<string,mixed>> */
    public function evenements(int $limite = 5000): array
    {
        $fichier = $this->depot . '/evenements.ndjson';
        if (!is_file($fichier)) {
            return [];
        }
        $lignes = file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $evenements = [];
        foreach (array_slice($lignes, -$limite) as $ligne) {
            $decode = json_decode($ligne, true);
            if (is_array($decode)) {
                $evenements[] = $decode;
            }
        }
        usort($evenements, static fn (array $a, array $b): int => strcmp((string) ($b['quand_iso'] ?? ''), (string) ($a['quand_iso'] ?? '')));

        return $evenements;
    }

    /**
     * @param array<string,mixed> $avant
     * @param array<string,mixed> $courant
     * @return list<array<string,mixed>>
     */
    private function comparer(array $avant, array $courant): array
    {
        $maintenant = $this->horloge->maintenant();
        $modifies = [];
        $ajoutes = [];
        foreach ($courant as $chemin => $meta) {
            if (!is_array($meta)) {
                continue;
            }
            if (!isset($avant[$chemin]) || !is_array($avant[$chemin])) {
                $ajoutes[$chemin] = $meta;
                continue;
            }
            if ((string) ($avant[$chemin]['empreinte'] ?? '') !== (string) ($meta['empreinte'] ?? '')) {
                $modifies[$chemin] = $meta;
            }
        }
        $supprimes = [];
        foreach ($avant as $chemin => $meta) {
            if (!isset($courant[$chemin])) {
                $supprimes[$chemin] = is_array($meta) ? $meta : [];
            }
        }

        // Renommage/déplacement : même empreinte qui disparaît d'un chemin et apparaît à un autre.
        $ajoutsParEmpreinte = [];
        foreach ($ajoutes as $chemin => $meta) {
            $hash = (string) ($meta['empreinte'] ?? '');
            if ($hash !== '') {
                $ajoutsParEmpreinte[$hash][] = $chemin;
            }
        }
        $evenements = [];
        foreach ($supprimes as $avantChemin => $meta) {
            $hash = (string) ($meta['empreinte'] ?? '');
            $nouveaux = $hash !== '' ? ($ajoutsParEmpreinte[$hash] ?? []) : [];
            if ($nouveaux !== []) {
                $nouveau = (string) array_shift($ajoutsParEmpreinte[$hash]);
                unset($ajoutes[$nouveau]);
                $action = dirname($avantChemin) === dirname($nouveau) ? 'Renommé' : 'Déplacé';
                $evenements[] = $this->evenement($nouveau, $action, $this->mtime($courant, $nouveau, $maintenant), $avantChemin, $maintenant, (int) ($courant[$nouveau]['taille'] ?? 0));
                unset($supprimes[$avantChemin]);
            }
        }
        foreach ($modifies as $chemin => $meta) {
            $evenements[] = $this->evenement((string) $chemin, 'Modifié', $this->mtime($courant, (string) $chemin, $maintenant), null, $maintenant, (int) ($meta['taille'] ?? 0));
        }
        foreach ($ajoutes as $chemin => $meta) {
            $evenements[] = $this->evenement((string) $chemin, 'Ajouté', $this->mtime($courant, (string) $chemin, $maintenant), null, $maintenant, (int) ($meta['taille'] ?? 0));
        }
        foreach ($supprimes as $chemin => $meta) {
            $evenements[] = $this->evenement((string) $chemin, 'Supprimé', $maintenant, null, $maintenant, (int) ($meta['taille'] ?? 0));
        }
        usort($evenements, static fn (array $a, array $b): int => strcmp((string) ($b['quand_iso'] ?? ''), (string) ($a['quand_iso'] ?? '')));

        return $evenements;
    }

    /** @param array<string,mixed> $courant */
    private function mtime(array $courant, string $chemin, int $defaut): int
    {
        $mtime = (int) ($courant[$chemin]['mtime'] ?? 0);

        return $mtime > 0 ? $mtime : $defaut;
    }

    /** @return array<string,mixed> */
    private function evenement(string $chemin, string $action, int $horodatage, ?string $ancien, int $detection, int $taille = 0): array
    {
        $quand = $horodatage > 0 ? $horodatage : $detection;
        $iso = Dates::iso($quand);
        $hoteComplet = gethostname();
        $hoteComplet = $hoteComplet !== false && $hoteComplet !== '' ? $hoteComplet : 'poste';
        $hoteCourt = strtok($hoteComplet, '.') ?: $hoteComplet;
        $par = 'disque · ' . $hoteCourt;
        $id = substr(hash('sha256', $iso . $chemin . $action . ($ancien ?? '')), 0, 24);

        return [
            'id' => $id,
            'quand' => Dates::afficher($iso),
            'quand_court' => Dates::afficherCourt($iso),
            'quand_iso' => $iso,
            'chemin' => $chemin,
            'dossier' => dirname($chemin) === '.' ? '' : dirname($chemin),
            'action' => $action,
            'ancien' => $ancien,
            'taille' => $taille,
            'taille_affichage' => Dates::taille($taille),
            'qui' => 'compte inconnu',
            'qui_complet' => 'compte inconnu',
            'phrase' => '',
            'par' => $par,
            'par_complet' => 'disque · ' . $hoteComplet,
            'source' => 'disque',
        ];
    }

    /**
     * @param list<array<string,mixed>> $evenements
     * @return list<array<string,mixed>>
     */
    private function nommerAuteurs(array $evenements): array
    {
        // L'état de l'audit est demandé UNE fois : s'il n'est pas armé, l'écran dit pourquoi au lieu
        // de laisser croire à un compte introuvable. « compte inconnu » ne reste que pour un audit
        // actif qui n'a réellement produit aucun événement correspondant.
        $etat = $this->audit->etat();
        $auditActif = (bool) $etat['actif'];
        $audit = $this->audit->evenements($this->horloge->maintenant() - 3600);
        $parChemin = [];
        foreach ($audit as $e) {
            $parChemin[$e['chemin']] = $e;
        }
        foreach ($evenements as &$evenement) {
            $trouve = false;
            $candidats = array_filter([(string) ($evenement['chemin'] ?? ''), (string) ($evenement['ancien'] ?? '')]);
            foreach ($candidats as $chemin) {
                if (isset($parChemin[$chemin])) {
                    $auteur = $parChemin[$chemin]['auteur'];
                    $complet = $parChemin[$chemin]['qui_complet'];
                    if ($auteur !== '' && $auteur !== 'compte inconnu') {
                        $evenement['qui'] = $auteur;
                        $evenement['qui_complet'] = $complet;
                        $trouve = true;
                    }
                    break;
                }
            }
            if (!$trouve && !$auditActif) {
                $evenement['qui'] = AuditQui::AUDIT_INACTIF;
                $evenement['qui_complet'] = AuditQui::AUDIT_INACTIF;
            }
            $evenement['phrase'] = $this->phrase($evenement);
        }
        unset($evenement);

        return $evenements;
    }

    /**
     * Phrase lisible de l'écran : « ged-essai a supprimé essai.txt à 21:25 ».
     *
     * @param array<string,mixed> $evenement
     */
    private function phrase(array $evenement): string
    {
        $verbe = match ((string) ($evenement['action'] ?? '')) {
            'Supprimé' => 'a supprimé',
            'Modifié' => 'a modifié',
            'Ajouté' => 'a ajouté',
            'Renommé' => 'a renommé',
            'Déplacé' => 'a déplacé',
            default => 'a modifié',
        };
        $fichier = basename((string) ($evenement['chemin'] ?? ''));
        $quand = (string) ($evenement['quand_iso'] ?? '');
        $heure = '';
        if ($quand !== '') {
            try {
                $heure = (new \DateTimeImmutable($quand))->setTimezone(Dates::fuseau())->format('H:i');
            } catch (\Throwable) {
                $heure = '';
            }
        }
        $qui = (string) ($evenement['qui'] ?? 'compte inconnu');
        if ($qui === AuditQui::AUDIT_INACTIF) {
            $action = match ((string) ($evenement['action'] ?? '')) {
                'Supprimé' => 'suppression',
                'Ajouté' => 'ajout',
                'Renommé' => 'renommage',
                'Déplacé' => 'déplacement',
                default => 'modification',
            };

            return AuditQui::AUDIT_INACTIF . ' : ' . $action . ' de ' . $fichier
                . ($heure !== '' ? ' à ' . $heure : '');
        }

        return $qui . ' ' . $verbe . ' ' . $fichier . ($heure !== '' ? ' à ' . $heure : '');
    }

    /** @param list<array<string,mixed>> $evenements */
    private function ajouterEvenements(array $evenements): void
    {
        if ($evenements === []) {
            return;
        }
        if (!is_dir($this->depot) && !mkdir($this->depot, 0775, true) && !is_dir($this->depot)) {
            throw new ErreurInstantane('journal des changements impossible à créer');
        }
        $fichier = $this->depot . '/evenements.ndjson';
        $connus = [];
        if (is_file($fichier)) {
            foreach (file($fichier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ligne) {
                $decode = json_decode($ligne, true);
                if (is_array($decode) && isset($decode['id'])) {
                    $connus[(string) $decode['id']] = true;
                }
            }
        }
        $ajout = '';
        foreach ($evenements as $evenement) {
            if (isset($connus[(string) $evenement['id']])) {
                continue;
            }
            $json = json_encode($evenement, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($json)) {
                $ajout .= $json . "\n";
            }
        }
        if ($ajout !== '' && file_put_contents($fichier, $ajout, FILE_APPEND | LOCK_EX) === false) {
            throw new ErreurInstantane('écriture du journal des changements impossible');
        }
    }

    /** @param array<string,mixed> $fichiers */
    private function ecrireEtat(string $iso, array $fichiers): void
    {
        if (!is_dir($this->depot) && !mkdir($this->depot, 0775, true) && !is_dir($this->depot)) {
            throw new ErreurInstantane('état de surveillance impossible à créer');
        }
        $json = json_encode(['date' => $iso, 'fichiers' => $fichiers], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new ErreurInstantane('état de surveillance non encodable');
        }
        $fichier = $this->depot . '/etat-courant.json';
        $temporaire = $fichier . '.tmp-' . bin2hex(random_bytes(3));
        if (file_put_contents($temporaire, $json . "\n", LOCK_EX) === false || !@rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new ErreurInstantane('état de surveillance impossible à écrire');
        }
    }
}
