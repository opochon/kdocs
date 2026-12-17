<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Config;
use Ged\Securite\JournalAudit;

/**
 * Registre des instantanés et restauration. Tout vit sous `INSTANTANES_ROOT` (hors bibliothèque) :
 * registre JSON, manifestes, blobs adressés par empreinte, sauvegardes de restauration. Aucune
 * suppression d'instantané ni de donnée utilisateur : la rétention marque, elle n'efface pas.
 */
final class DepotInstantanes
{
    private const CONFIG_DEFAUT = ['nombre_max' => 30, 'jours' => 30, 'planification' => 'horaire'];

    private readonly string $racine;
    private readonly string $depot;
    private readonly Executeur $executeur;
    private readonly Horloge $horloge;
    private readonly JournalAudit $audit;
    /** @var (\Closure(string): (int|false))|null */
    private readonly ?\Closure $espaceLibre;

    /**
     * @param (\Closure(string): (int|false))|null $espaceLibre mesure d'espace injectable pour les tests
     */
    public function __construct(
        private readonly Config $config,
        ?Executeur $executeur = null,
        ?Horloge $horloge = null,
        ?JournalAudit $audit = null,
        ?\Closure $espaceLibre = null,
    ) {
        $this->racine = $config->chemin('STORAGE_ROOT', 'storage/documents');
        $this->depot = $config->chemin('INSTANTANES_ROOT', 'var/instantanes');
        $this->executeur = $executeur ?? new ExecuteurSysteme();
        $this->horloge = $horloge ?? new HorlogeSysteme();
        $this->audit = $audit ?? new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
        $this->espaceLibre = $espaceLibre;
    }

    public function racine(): string
    {
        return $this->racine;
    }

    public function dossier(): string
    {
        return $this->depot;
    }

    public function horloge(): Horloge
    {
        return $this->horloge;
    }

    public function assurer(): void
    {
        foreach ([$this->depot, $this->depot . '/blobs', $this->depot . '/restaurations'] as $dossier) {
            if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
                throw new ErreurInstantane('dépôt d’instantanés impossible à créer : ' . $dossier);
            }
        }
    }

    /** @return array{nombre_max:int,jours:int,planification:string} */
    public function config(): array
    {
        $fichier = $this->depot . '/config.json';
        if (!is_file($fichier)) {
            return self::CONFIG_DEFAUT;
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode)) {
            error_log('[GEDv2 instantanes] config.json illisible, valeurs par défaut appliquées');

            return self::CONFIG_DEFAUT;
        }

        return [
            'nombre_max' => self::entier($decode['nombre_max'] ?? null, 1, 1000, self::CONFIG_DEFAUT['nombre_max']),
            'jours' => self::entier($decode['jours'] ?? null, 1, 3650, self::CONFIG_DEFAUT['jours']),
            'planification' => in_array($decode['planification'] ?? null, ['manuelle', 'horaire', 'quotidienne'], true)
                ? (string) $decode['planification'] : self::CONFIG_DEFAUT['planification'],
        ];
    }

    /** @param array<string, mixed> $valeurs */
    public function enregistrerConfig(array $valeurs, string $auteur = 'systeme'): void
    {
        $nombreMax = filter_var($valeurs['nombre_max'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        $jours = filter_var($valeurs['jours'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
        $planification = (string) ($valeurs['planification'] ?? '');
        if ($nombreMax === false || $jours === false || !in_array($planification, ['manuelle', 'horaire', 'quotidienne'], true)) {
            throw new ErreurInstantane('rétention invalide : nombre maximum 1..1000, jours 1..3650, planification manuelle/horaire/quotidienne');
        }
        $this->assurer();
        self::ecrireJson($this->depot . '/config.json', ['nombre_max' => $nombreMax, 'jours' => $jours, 'planification' => $planification]);
        $this->journaliser('retention_instantanes', $auteur, ['nombre_max' => $nombreMax, 'jours' => $jours, 'planification' => $planification]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function registre(): array
    {
        $fichier = $this->depot . '/registre.json';
        if (!is_file($fichier)) {
            return [];
        }
        $decode = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($decode) || !is_array($decode['instantanes'] ?? null)) {
            error_log('[GEDv2 instantanes] registre.json illisible');

            return [];
        }
        // Seuls les instantanés de CE fonds : une entrée d'un autre fonds (autre instance sur le même
        // dépôt) ne doit ni s'afficher, ni servir de point de comparaison, ni être restaurée ici.
        $racine = rtrim($this->racine, '/');
        /** @var list<array<string, mixed>> $entrees */
        $entrees = array_values(array_filter($decode['instantanes'], static fn (mixed $e): bool => is_array($e)
            && (!isset($e['racine']) || rtrim((string) $e['racine'], '/') === $racine)));
        usort($entrees, static fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));
        $config = $this->config();
        $seuil = $this->horloge->maintenant() - $config['jours'] * 86400;
        foreach ($entrees as $rang => &$entree) {
            $date = (int) strtotime((string) ($entree['date'] ?? ''));
            $entree['rang'] = $rang;
            $entree['hors_retention'] = $rang >= $config['nombre_max'] || ($date > 0 && $date < $seuil);
            $entree['date_affichage'] = Dates::afficher((string) ($entree['date'] ?? ''));
            $entree['taille_affichage'] = Dates::taille((int) ($entree['octets'] ?? 0));
        }
        unset($entree);

        return $entrees;
    }

    /**
     * @return array<string, mixed>
     */
    public function creer(string $auteur, ?string $typeForce = null): array
    {
        $this->assurer();
        $maintenant = $this->horloge->maintenant();
        $id = gmdate('Ymd\THis', $maintenant) . '-' . bin2hex(random_bytes(2));
        $detection = (new Plateforme($this->config, $this->executeur))->detecter();
        $type = $typeForce ?? (string) ($detection['instantane']['type'] ?? 'applicatif');
        $repli = null;
        $adaptateur = FabriqueInstantanes::pour($type, $detection, $this->executeur, $this->horloge);
        try {
            $entree = $adaptateur->creer($id, $this->racine, $this->depot);
        } catch (\Throwable $e) {
            if ($type === 'applicatif') {
                throw new ErreurInstantane('instantané applicatif impossible : ' . $e->getMessage(), 0, $e);
            }
            $repli = 'cliché ' . $type . ' indisponible : ' . $e->getMessage();
            error_log('[GEDv2 instantanes] repli applicatif après échec ' . $type . ' : ' . $e->getMessage());
            try {
                $entree = (new InstantaneApplicatif($this->horloge))->creer($id, $this->racine, $this->depot);
            } catch (\Throwable $second) {
                throw new ErreurInstantane('instantané impossible (natif : ' . $e->getMessage() . ' ; applicatif : ' . $second->getMessage() . ')', 0, $second);
            }
        }
        $entree['date'] = Dates::iso($maintenant);
        $entree['auteur'] = $auteur;
        $entree['plateforme'] = (string) ($detection['plateforme'] ?? '');
        $entree['repli'] = $repli;
        $entree['dossier'] = (string) ($entree['dossier'] ?? $id);
        // Le fonds photographié voyage avec l'entrée : deux instances qui partagent un dépôt
        // d'instantanés (même code, `INSTANTANES_ROOT` par défaut) ne mélangent plus leurs registres.
        $entree['racine'] = $this->racine;
        $entree = $this->enregistrerSources($entree, $id);
        $this->enregistrerEntree($entree);
        $this->journaliser('instantane_cree', $auteur, [
            'instantane' => $id,
            'type' => (string) ($entree['type'] ?? ''),
            'fichiers' => (int) ($entree['fichiers'] ?? 0),
            'repli' => $repli ?? '',
        ]);

        return $entree;
    }

    /**
     * @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}>
     */
    public function parcourir(string $id, int $limite = 5000): array
    {
        return $this->parcourirEntree($this->trouver($id), $limite);
    }

    /**
     * Même lecture que `parcourir()`, sans relire le registre : le comparateur de différences
     * parcourt les 184 instantanés d'une seule passe et ne doit pas relire le registre à chaque fois.
     *
     * @param array<string, mixed> $entree
     * @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}>
     */
    public function parcourirEntree(array $entree, int $limite = 5000): array
    {
        $fichiers = (string) ($entree['type'] ?? '') === 'applicatif'
            ? (new InstantaneApplicatif($this->horloge))->parcourir($entree)
            : $this->parcourirNatif($entree);

        return array_slice($fichiers, 0, $limite);
    }

    /**
     * @param array<string, mixed> $entree
     * @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}>
     */
    private function parcourirNatif(array $entree): array
    {
        $point = (string) ($entree['point'] ?? '');
        if ($point === '' || !is_dir($point)) {
            throw new ErreurInstantane('instantané ' . (string) ($entree['type'] ?? '') . ' non lisible : ' . $point);
        }

        return Parcours::fichiers($point, true);
    }

    /** Alias de lecture pour l'aperçu et les copies disponibles. */
    public function contenu(string $id, string $chemin): ?string
    {
        $entree = $this->trouver($id);
        $chemin = Parcours::sur($chemin);
        if ((string) ($entree['type'] ?? '') === 'applicatif') {
            return (new InstantaneApplicatif($this->horloge))->contenu($entree, $chemin);
        }
        $absolu = $this->cheminFichier($id, $chemin);

        return $absolu !== null ? (string) file_get_contents($absolu) : null;
    }

    /** Chemin absolu lisible pour l'aperçu, ou null. */
    public function cheminFichier(string $id, string $chemin): ?string
    {
        $entree = $this->trouver($id);
        $chemin = Parcours::sur($chemin);
        if ((string) ($entree['type'] ?? '') === 'applicatif') {
            return (new InstantaneApplicatif($this->horloge))->chemin($entree, $chemin);
        }
        $absolu = rtrim((string) ($entree['point'] ?? ''), '\\/') . '/' . $chemin;

        return is_file($absolu) ? $absolu : null;
    }

    /**
     * @param list<string> $chemins
     * @return array{restaures:int,erreurs:list<string>,instantane:string,dossier:?string,sauvegardes:list<string>}
     */
    public function restaurer(string $id, array $chemins, string $auteur, ?string $dossier = null): array
    {
        $entree = $this->trouver($id);
        $fichiers = $this->parcourir($id, 50_000);
        $index = [];
        foreach ($fichiers as $fichier) {
            $index[$fichier['chemin']] = $fichier;
        }
        $aRestaurer = [];
        if ($dossier !== null && trim($dossier) !== '') {
            $dossier = rtrim(Parcours::sur($dossier), '/');
            foreach ($fichiers as $fichier) {
                if ($fichier['chemin'] === $dossier || str_starts_with($fichier['chemin'], $dossier . '/')) {
                    $aRestaurer[] = $fichier['chemin'];
                }
            }
        } else {
            foreach ($chemins as $chemin) {
                $aRestaurer[] = Parcours::sur($chemin);
            }
        }
        if ($aRestaurer === []) {
            throw new ErreurInstantane('restauration : aucun fichier choisi');
        }
        $horodatage = gmdate('Ymd\THis', $this->horloge->maintenant());
        $restaures = 0;
        $erreurs = [];
        $sauvegardes = [];
        foreach (array_values(array_unique($aRestaurer)) as $chemin) {
            if (!isset($index[$chemin])) {
                $erreurs[] = $chemin . ' : absent de l’instantané';
                continue;
            }
            $source = $this->cheminFichier($id, $chemin);
            if ($source === null || !is_file($source)) {
                $erreurs[] = $chemin . ' : contenu introuvable dans l’instantané';
                continue;
            }
            $cible = rtrim($this->racine, '/') . '/' . $chemin;
            $dossierCible = dirname($cible);
            if (!is_dir($dossierCible) && !mkdir($dossierCible, 0775, true) && !is_dir($dossierCible)) {
                $erreurs[] = $chemin . ' : dossier de destination impossible à créer';
                continue;
            }
            if (is_file($cible)) {
                $sauvegarde = $this->depot . '/restaurations/' . $horodatage . '/' . $chemin;
                $dossierSauvegarde = dirname($sauvegarde);
                if (!is_dir($dossierSauvegarde) && !mkdir($dossierSauvegarde, 0775, true) && !is_dir($dossierSauvegarde)) {
                    $erreurs[] = $chemin . ' : sauvegarde préalable impossible';
                    continue;
                }
                if (!@copy($cible, $sauvegarde)) {
                    $erreurs[] = $chemin . ' : sauvegarde préalable impossible';
                    continue;
                }
                $sauvegardes[] = $chemin;
            }
            $temporaire = $cible . '.tmp-' . bin2hex(random_bytes(4));
            if (!@copy($source, $temporaire) || !@rename($temporaire, $cible)) {
                @unlink($temporaire);
                $erreurs[] = $chemin . ' : écriture atomique impossible';
                continue;
            }
            @touch($cible, (int) $index[$chemin]['mtime']);
            ++$restaures;
        }
        $this->journaliser('restauration_instantane', $auteur, [
            'instantane' => $id,
            'dossier' => $dossier ?? '',
            'chemins' => implode('|', array_slice($aRestaurer, 0, 20)),
            'restaures' => $restaures,
            'erreurs' => count($erreurs),
        ]);

        return ['restaures' => $restaures, 'erreurs' => $erreurs, 'instantane' => $id,
            'dossier' => $dossier, 'sauvegardes' => $sauvegardes];
    }

    /** @return array<string, mixed> */
    public function trouver(string $id): array
    {
        foreach ($this->registre() as $entree) {
            if ((string) ($entree['id'] ?? '') === $id) {
                return $entree;
            }
        }

        throw new ErreurInstantane('instantané introuvable : ' . $id);
    }

    /**
     * Couvre les SOURCES MONTÉES (id > 1) dans l'instantané : registre complet de chaque fichier
     * (chemin, taille, dates, SHA-256, propriétaire), contenu copié si l'espace destination le
     * permet, sinon registre seul avec la limite inscrite dans l'entrée et l'écran de santé.
     * Aucune écriture dans la source ; la source par défaut (id 1) est déjà le fonds photographié.
     *
     * @param array<string, mixed> $entree
     * @return array<string, mixed>
     */
    private function enregistrerSources(array $entree, string $id): array
    {
        try {
            $sources = (new \Ged\Sources\Sources($this->config))->tous();
        } catch (\Throwable $e) {
            error_log('[GEDv2 instantanes] sources indisponibles pour le registre : ' . $e->getMessage());

            return $entree;
        }
        $montees = array_values(array_filter(
            $sources,
            static fn (array $source): bool => $source['id'] !== 1,
        ));
        if ($montees === []) {
            return $entree;
        }
        $dossier = rtrim($this->depot, '/') . '/' . $id;
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            error_log('[GEDv2 instantanes] dossier de registre source impossible : ' . $dossier);

            return $entree;
        }
        $registre = new RegistreSource($this->espaceLibre);
        $resumes = [];
        foreach ($montees as $source) {
            try {
                $resumes[] = $registre->enregistrer($source, $dossier, $this->depot);
            } catch (\Throwable $e) {
                $sourceId = $source['id'];
                error_log('[GEDv2 instantanes] registre source ' . $sourceId . ' impossible : ' . $e->getMessage());
                $resumes[] = [
                    'source_id' => $sourceId,
                    'nom' => $source['nom'],
                    'racine' => $source['racine'],
                    'fichiers' => 0,
                    'fichiers_avec_empreinte' => 0,
                    'octets' => 0,
                    'espace_requis' => 0,
                    'espace_disponible' => null,
                    'copie_complete' => false,
                    'registre_seul' => true,
                    'blobs_copies' => 0,
                    'limite' => 'registre source impossible : ' . $e->getMessage(),
                    'registre' => 'sources/source-' . $sourceId . '.json',
                ];
            }
        }
        $entree['sources'] = $resumes;

        return $entree;
    }

    /** @param array<string, mixed> $entree */
    private function enregistrerEntree(array $entree): void
    {
        $registre = $this->registreBrut();
        array_unshift($registre, $entree);
        self::ecrireJson($this->depot . '/registre.json', ['instantanes' => $registre]);
    }

    /** @return list<array<string, mixed>> */
    private function registreBrut(): array
    {
        $fichier = $this->depot . '/registre.json';
        if (!is_file($fichier)) {
            return [];
        }
        $decode = json_decode((string) file_get_contents($fichier), true);

        return is_array($decode) && is_array($decode['instantanes'] ?? null)
            ? array_values(array_filter($decode['instantanes'], 'is_array')) : [];
    }

    /** @param array<string, scalar|null> $contexte */
    private function journaliser(string $action, string $auteur, array $contexte): void
    {
        try {
            $this->audit->ajouter($action, $auteur, $contexte, $this->horloge->maintenant());
        } catch (\Throwable $e) {
            // Le journal ne remet jamais en cause l'instantané déjà écrit : la cause part au journal serveur.
            error_log('[GEDv2 instantanes] journal d’audit indisponible : ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $donnees */
    private static function ecrireJson(string $fichier, array $donnees): void
    {
        $json = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new ErreurInstantane('registre d’instantanés non encodable');
        }
        $temporaire = $fichier . '.tmp-' . bin2hex(random_bytes(3));
        if (file_put_contents($temporaire, $json . "\n", LOCK_EX) === false || !@rename($temporaire, $fichier)) {
            @unlink($temporaire);
            throw new ErreurInstantane('écriture impossible : ' . $fichier);
        }
    }

    private static function entier(mixed $valeur, int $min, int $max, int $defaut): int
    {
        $entier = filter_var($valeur, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $entier === false ? $defaut : (int) $entier;
    }
}
