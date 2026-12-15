<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\AccesFichiers;
use Ged\Socle\Fichiers;
use Ged\Socle\Registre;
use PDO;

/**
 * Dossiers de la bibliothèque : création et liste plate des chemins existants.
 *
 * LE DOSSIER FAIT FOI : un dossier est un répertoire réel sous `STORAGE_ROOT`, pas une ligne d'index.
 * Un dossier vide existe donc dès sa création et reste visible dans l'arbre. Les droits de dossier
 * (ACL) décident de sa visibilité : un compte non administrateur ne voit un dossier que s'il peut le
 * lire ; l'administrateur (ou un oracle sans compte) voit tout.
 */
final class Dossiers
{
    private const MAX_DOSSIERS = 5_000;
    /** Registre du fonds qui distingue un dossier créé par un humain d'un répertoire vide résiduel. */
    private const REGISTRE_CREES = 'dossiers-crees';

    private readonly PDO $pdo;

    /**
     * Présence du schéma ACL, vérifiée avant la pose du dossier de droits. Vrai est mémorisé, faux
     * est revérifié à la création suivante (une installation peut survenir). Sans cette garde, une
     * base neuve émettait « Trying to access array offset on int » en formatant l'INSERT en échec.
     */
    private ?bool $accesDisponibles = null;

    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        /** Source ciblée, ou null = source par défaut pour les gestes, toutes accessibles pour la liste. */
        private readonly ?int $sourceId = null,
    ) {
        $this->pdo = \Ged\Base::pdo($config);
    }

    /**
     * Crée un dossier sous un parent (racine si vide). Le nom est assaini comme un segment de chemin
     * de la GED ; un doublon est refusé, jamais écrasé.
     *
     * @return array{chemin:string, libelle:string}
     */
    public function creer(mixed $parent, mixed $nom): array
    {
        $parent = Chemin::normaliser($parent);
        $propose = trim(str_replace('\\', '/', (string) $nom));
        if ($propose === '' || $propose === '.' || $propose === '..' || str_contains($propose, '/')
            || str_contains($propose, "\0") || str_starts_with($propose, '.')) {
            throw new ErreurExplorateur(400, 'création de dossier', 'nom de dossier invalide');
        }
        $segment = Fichiers::assainirSegment($propose);
        if ($segment === '') {
            throw new ErreurExplorateur(400, 'création de dossier', 'nom de dossier invalide');
        }
        // `multi.` est RÉSERVÉ aux objets multi-fichiers : un dossier créé ici deviendrait un document
        // dès qu'une pièce y serait déposée, et son ACL primerait la vraie arborescence.
        if (str_starts_with(mb_strtolower($segment), \Ged\Socle\MultiFichiers::PREFIXE)) {
            throw new ErreurExplorateur(400, 'création de dossier', 'le préfixe « multi. » est réservé aux objets multi-fichiers');
        }
        $chemin = $parent === '' ? $segment : $parent . '/' . $segment;
        if (mb_strlen($chemin) > 255) {
            throw new ErreurExplorateur(400, 'création de dossier', 'nom de dossier trop long');
        }

        // Une source en lecture seule ou hors ligne n'accepte aucun nouveau dossier ; une source
        // non autorisée est refusée et journalisée par la porte unique `Sources`.
        (new \Ged\Sources\Sources($this->config, $this->pdo))->exigerEcriture(
            $this->sourceId ?? 1, 'création de dossier', $this->compte, $this->administrateur, 'création de dossier',
        );
        $racine = $this->racine();
        if (\Ged\DepotFileserver\DossiersReception::depuisConfig($this->config)->estMasque($parent)) {
            throw new ErreurExplorateur(403, 'création de dossier', 'ce dossier est un dossier de réception masqué');
        }
        $parentAbsolu = $racine . ($parent === '' ? '' : '/' . $parent);
        if (!is_dir($parentAbsolu)) {
            throw new ErreurExplorateur(404, 'création de dossier', 'dossier parent introuvable');
        }
        $this->exigerDroit($parent, 'modifier');

        $absolu = $parentAbsolu . '/' . $segment;
        if (is_dir($absolu)) {
            throw new ErreurExplorateur(409, 'création de dossier', 'ce dossier existe déjà');
        }
        if (!@mkdir($absolu, 0775) && !is_dir($absolu)) {
            throw new ErreurExplorateur(500, 'création de dossier', 'le dossier n’a pas pu être créé');
        }
        // Un dossier créé par un humain reste visible même vide ; le registre du fonds en garde la
        // trace (jamais de suppression : un dossier existant peut être réutilisé après un dépôt).
        try {
            (new Registre($this->config))->modifier(self::REGISTRE_CREES, static function (array $etat) use ($chemin): array {
                $chemins = [];
                foreach ((array) ($etat['chemins'] ?? []) as $connu) {
                    if (is_string($connu) && $connu !== '' && !in_array($connu, $chemins, true)) {
                        $chemins[] = $connu;
                    }
                }
                if (!in_array($chemin, $chemins, true)) {
                    $chemins[] = $chemin;
                }

                return ['chemins' => $chemins];
            }, ['chemins' => []]);
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] dossier créé non inscrit au registre : ' . $chemin . ' — ' . $e->getMessage());
        }
        // Un dossier VIDE n'écrit aucune ligne d'index : la signature du cache d'arbre ne changerait
        // pas pour un sous-dossier. On vide donc explicitement le cache après la création.
        Arbre::viderCache($this->config);

        // Le dossier ACL suit immédiatement le répertoire : l'héritage du parent s'applique, et un
        // administrateur peut poser ses règles sur ce chemin sans attendre le premier document.
        // La présence du schéma est vérifiée AVANT la requête (voir la propriété) : sans elle, on ne
        // « rattrape pas proprement », on émet un avertissement PHP dans le formatage yiisoft.
        if ($this->accesDisponibles !== true) {
            $this->accesDisponibles = \Ged\Socle\Schema::tableExiste($this->pdo, 'securite_dossiers');
        }
        if ($this->accesDisponibles === true) {
            try {
                (new DroitsDossiers($this->pdo))->assurerDossierPourChemin($chemin . '/.dossier');
            } catch (\Throwable $e) {
                error_log('[GEDv2 explorateur] dossier ACL non posé pour ' . $chemin . ' : ' . $e->getMessage());
            }
        }

        return ['chemin' => $chemin, 'libelle' => self::libelle($segment)];
    }

    /**
     * Tous les chemins de dossier du périmètre : ceux de l'index (ancêtres compris) et ceux qui
     * existent sur le disque, y compris vides. Sert au sélecteur de destination du déplacement.
     *
     * @return list<array{chemin:string, libelle:string, profondeur:int}>
     */
    public function tous(): array
    {
        $chemins = [];
        $sources = new \Ged\Sources\Sources($this->config, $this->pdo);
        $listeSources = $this->sourceId !== null
            ? [$sources->exigerAcces($this->sourceId, $this->compte, $this->administrateur, 'dossiers',
                $this->compte !== null ? 'compte:' . $this->compte : '')]
            : $sources->accessibles($this->compte, $this->administrateur);

        $portee = new Portee($this->pdo, $this->compte, $this->administrateur, $this->config, $this->sourceId);
        [$clauses, $params] = $portee->clauses('d');
        $sql = 'SELECT DISTINCT d.chemin_relatif, d.source_id FROM documents d WHERE ' . implode(' AND ', $clauses)
            . ' ORDER BY d.chemin_relatif LIMIT ' . self::MAX_DOSSIERS;
        Portee::verifier($sql);
        $requete = $this->pdo->prepare($sql);
        $requete->execute($params);
        $nomsSources = [];
        foreach ($listeSources as $source) {
            $nomsSources[$source['id']] = $source;
        }
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $relatif = (string) $ligne['chemin_relatif'];
            $sourceId = (int) ($ligne['source_id'] ?? 1);
            $repertoire = dirname(str_replace('\\', '/', $relatif));
            if ($repertoire === '.') {
                continue;
            }
            $prefixe = '';
            foreach (explode('/', $repertoire) as $segment) {
                if ($segment === '') {
                    continue;
                }
                $prefixe = $prefixe === '' ? $segment : $prefixe . '/' . $segment;
                $chemins[$sourceId . '|' . $prefixe] = ['chemin' => $prefixe, 'source_id' => $sourceId];
                if (count($chemins) >= self::MAX_DOSSIERS) {
                    break 2;
                }
            }
        }

        // Les répertoires vides résiduels (ex. une année 2016 avec 0 pièce) ne sont pas proposés :
        // seuls ceux créés par un humain ou contenant réellement quelque chose restent visibles.
        $crees = $this->cheminsCrees();
        foreach ($listeSources as $source) {
            if (!$source['disponible']) {
                continue;
            }
            $dossiersSource = new self($this->config, $this->compte, $this->administrateur, $source['id']);
            foreach ($dossiersSource->dossiersDisque('') as $disque) {
                $cle = $source['id'] . '|' . $disque;
                if (count($chemins) < self::MAX_DOSSIERS && !isset($chemins[$cle])
                    && !$dossiersSource->estAnneeResiduelle($disque, $crees)) {
                    $chemins[$cle] = ['chemin' => $disque, 'source_id' => $source['id']];
                }
            }
        }

        $liste = [];
        foreach ($chemins as $entree) {
            $chemin = (string) $entree['chemin'];
            $sourceId = (int) $entree['source_id'];
            $segments = explode('/', $chemin);
            $source = $nomsSources[$sourceId] ?? null;
            $liste[] = [
                'chemin' => $chemin,
                'libelle' => self::libelle((string) end($segments)),
                'profondeur' => count($segments),
                'source_id' => $sourceId,
                'source_nom' => $source['nom'] ?? 'Documents',
                'lecture_seule' => $source['lecture_seule'] ?? false,
                'source_indisponible' => $source !== null && !$source['disponible'],
            ];
        }
        usort($liste, static fn (array $a, array $b): int => [$a['source_id'], strtolower($a['chemin'])]
            <=> [$b['source_id'], strtolower($b['chemin'])]);

        return $liste;
    }

    /**
     * Chemins créés par un humain depuis la bibliothèque, ancêtres compris. Un descendant créé
     * (`2024/Janvier`) rend aussi son parent (`2024`) visible.
     *
     * @return array<string, true>
     */
    public function cheminsCrees(): array
    {
        try {
            $etat = (new Registre($this->config))->lire(self::REGISTRE_CREES, ['chemins' => []]);
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] registre des dossiers créés illisible : ' . $e->getMessage());

            return [];
        }
        $crees = [];
        foreach ((array) ($etat['chemins'] ?? []) as $chemin) {
            if (!is_string($chemin)) {
                continue;
            }
            $prefixe = '';
            foreach (explode('/', trim(str_replace('\\', '/', $chemin), '/')) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
                    continue;
                }
                $prefixe = $prefixe === '' ? $segment : $prefixe . '/' . $segment;
                $crees[$prefixe] = true;
            }
        }

        return $crees;
    }

    /**
     * Seul un dossier d'ANNÉE (« 2016 ») vide, que la GED a laissé derrière un rangement, est masqué.
     * Tout autre répertoire réel reste visible même vide (le dossier fait foi, comme dans l'Explorateur
     * Windows), et un dossier illisible reste visible et verrouillé (règle R7) : on ne sait pas ce
     * qu'il contient.
     *
     * @param array<string, true> $crees
     */
    public function estAnneeResiduelle(string $chemin, array $crees): bool
    {
        $chemin = Chemin::normaliser($chemin);
        if (preg_match('/^(19|20)\d{2}$/', basename($chemin)) !== 1 || isset($crees[$chemin])) {
            return false;
        }
        $absolu = $this->racine() . '/' . $chemin;
        if (!AccesFichiers::lisible($absolu)) {
            return false;
        }

        return !$this->aDuContenu($chemin);
    }

    /**
     * Le dossier contient-il quelque chose de visible (fichier non caché, même non indexé) dans son
     * sous-arbre ? Sert à distinguer une année résiduelle vide d'un dossier réellement peuplé.
     */
    public function aDuContenu(string $chemin): bool
    {
        $chemin = Chemin::normaliser($chemin);
        $base = $this->racine() . ($chemin === '' ? '' : '/' . $chemin);
        if (!is_dir($base)) {
            return false;
        }
        $pile = [$base];
        $vus = 0;
        while ($pile !== []) {
            $courant = array_pop($pile);
            foreach (@scandir($courant) ?: [] as $nom) {
                if ($nom === '.' || $nom === '..' || str_starts_with($nom, '.')) {
                    continue;
                }
                $enfant = $courant . '/' . $nom;
                if (is_file($enfant)) {
                    return true;
                }
                if (is_dir($enfant)) {
                    $pile[] = $enfant;
                    if (++$vus >= self::MAX_DOSSIERS * 5) {
                        return false;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Répertoires RÉELS sous un chemin, récursivement, hors répertoires internes (`.versions`,
     * `.corbeille`, caches). Les droits de lecture filtrent ce qu'un compte non administrateur voit.
     *
     * @return list<string>
     */
    public function dossiersDisque(string $depuis): array
    {
        $depuis = Chemin::normaliser($depuis);
        $racine = $this->racine();
        $base = $racine . ($depuis === '' ? '' : '/' . $depuis);
        if (!is_dir($base)) {
            return [];
        }
        $trouves = [];
        $aVoir = [$depuis];
        $prochain = 0;   // file d'attente INDEXÉE : `array_shift` recopiait le tableau à chaque dossier (O(n²))
        $lisibles = [];
        $filtrer = $this->compte !== null && !$this->administrateur;
        if ($filtrer) {
            // UNE requête pour tous les dossiers ACL, puis décision en mémoire : auparavant deux
            // requêtes (ou plus, avec l'héritage) PAR DOSSIER parcouru. Une carte VIDE n'est pas
            // « pas de filtre » : un compte sans aucune règle ne voit aucun dossier.
            $lisibles = (new DroitsDossiers($this->pdo))->lisibles((int) $this->compte);
        }
        while ($prochain < count($aVoir) && count($trouves) < self::MAX_DOSSIERS) {
            $courant = $aVoir[$prochain++];
            $absolu = $racine . ($courant === '' ? '' : '/' . $courant);
            foreach (self::sousDossiers($absolu) as $nom) {
                $chemin = $courant === '' ? $nom : $courant . '/' . $nom;
                if (\Ged\DepotFileserver\DossiersReception::depuisConfig($this->config)->estMasque($chemin)) {
                    continue;
                }
                if ($filtrer && !self::cheminLisible($chemin, $lisibles)) {
                    continue;
                }
                $trouves[] = $chemin;
                // Un dossier inaccessible au compte du service est AFFICHÉ (verrouillé) mais jamais
                // parcouru : son contenu ne doit ni fuiter ni faire tourner l'indexation dans le vide.
                if (!\Ged\Socle\AccesFichiers::lisible($racine . '/' . $chemin)) {
                    continue;
                }
                $aVoir[] = $chemin;
                if (count($trouves) >= self::MAX_DOSSIERS) {
                    break;
                }
            }
        }
        sort($trouves, SORT_NATURAL | SORT_FLAG_CASE);

        return $trouves;
    }

    /**
     * Décision de lecture d'un chemin de dossier à partir de la carte ACL, sans requête.
     *
     * Le dossier ACL le plus proche décide : on remonte le chemin segment par segment. Aucun dossier
     * ACL couvrant le chemin = refus (comme `DroitsDossiers::autorise`).
     *
     * @param array<string, bool> $lisibles
     */
    private static function cheminLisible(string $chemin, array $lisibles): bool
    {
        $courant = trim(str_replace('\\', '/', $chemin), '/');
        while ($courant !== '') {
            if (array_key_exists($courant, $lisibles)) {
                return $lisibles[$courant];
            }
            $position = strrpos($courant, '/');
            if ($position === false) {
                return false;
            }
            $courant = substr($courant, 0, $position);
        }

        return false;
    }

    /**
     * Sous-dossiers VISIBLES d'un répertoire : une énumération, puis un `stat` par entrée.
     *
     * `glob(..., GLOB_ONLYDIR)` avait été préféré ici pour éviter le `stat` par entrée : MESURÉ,
     * c'est l'inverse sur ce poste (Windows, antivirus temps réel) — 40 à 64 ms pour 1 000
     * sous-dossiers, contre 20 à 21 ms pour `scandir` + `is_dir`, et un nom qui contient un
     * métacaractère de glob (`Dossier [1]`) serait filtré. La construction froide de l'arbre
     * repasse donc sous son budget ; le motif ne décide jamais de ce que voit l'écran.
     *
     * @return list<string>
     */
    private static function sousDossiers(string $absolu): array
    {
        $noms = [];
        foreach (@scandir($absolu) ?: [] as $nom) {
            if ($nom === '.' || $nom === '..' || str_starts_with($nom, '.')) {
                continue;
            }
            if (is_dir($absolu . '/' . $nom)) {
                // Un objet multi-fichiers N'EST PAS un dossier de navigation : il apparaît une seule
                // fois comme document dans la liste de son parent.
                if (!\Ged\Socle\MultiFichiers::estDossier($absolu . '/' . $nom)) {
                    $noms[] = $nom;
                }
            }
        }

        return $noms;
    }

    private function racine(): string
    {
        if ($this->sourceId === null || $this->sourceId === 1) {
            return rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
        }

        return (new \Ged\Sources\Sources($this->config, $this->pdo))->racine($this->sourceId);
    }

    /** Refus nommé si le compte n'a pas le niveau demandé sur le dossier (administrateur : passe). */
    private function exigerDroit(string $dossier, string $action): void
    {
        if ($this->compte === null || $this->administrateur) {
            return;
        }
        try {
            $droits = new DroitsDossiers($this->pdo);
            $id = $droits->dossierPourChemin($dossier);
            if ($id !== null && $droits->autorise((int) $this->compte, $id, $action)) {
                return;
            }
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] droits illisibles sur ' . $dossier . ' : ' . $e->getMessage());
            throw new ErreurExplorateur(503, 'création de dossier',
                'droits du dossier illisibles (contrôle indisponible)');
        }

        throw new ErreurExplorateur(403, 'création de dossier',
            sprintf('le dossier « %s » exige le niveau « %s »', $dossier === '' ? '/' : $dossier, $action));
    }

    private static function libelle(string $segment): string
    {
        return ucfirst(str_replace('_', ' ', $segment));
    }
}
