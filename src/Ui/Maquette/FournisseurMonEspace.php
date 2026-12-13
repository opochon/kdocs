<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Base;
use Ged\Config;
use Ged\EspacePartage\EspacePerso;
use Ged\Recherche\Requete as RequeteRecherche;
use Ged\Recherche\Service as RechercheService;
use Ged\Socle\Vues;
use Ged\Ui\Widgets;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;
use Throwable;

/**
 * Fournisseur de l'écran Mon espace (gabarit de la maquette).
 *
 * Le contrat `renderVals()` (favoris, vues, recents) garde ses clés et ses formes. Les valeurs réelles
 * que la maquette ne savait pas porter — identifiant du document, dossier réel, destination d'une vue,
 * compteur d'une vue, présence des widgets — sortent dans `meta`, et les gestes dans `gestes` selon la
 * convention du socle de bascule.
 *
 * Les favoris et les récents viennent d'`EspacePerso` (filtrés par le compte) ; les vues de `Vues` ;
 * leur compteur du MÊME moteur de recherche que l'écran Recherche (périmètre ACL compris). Aucun
 * littéral de la maquette (ni nom, ni date, ni compteur) ne subsiste à l'écran.
 */
final class FournisseurMonEspace implements Fournisseur
{
    /** Carte de la maquette (titre de section) → identifiant du widget correspondant. */
    private const CARTES = [
        'Favoris' => 'favoris',
        'Mes vues enregistrées' => 'vues-enregistrees',
        'Mes documents récents' => 'recents',
    ];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $utilisateur = trim((string) ($session['utilisateur'] ?? ''));
        if ($utilisateur === '') {
            throw new RuntimeException('Mon espace : session utilisateur absente');
        }
        $compte = is_int($session['compte'] ?? null) ? $session['compte'] : null;
        $administrateur = in_array('*', (array) ($session['permissions'] ?? []), true);
        $config = new Config($this->racine ?? dirname(__DIR__, 3));
        $espace = new EspacePerso($config);
        $registre = new Vues($config);
        $pdo = self::pdo($config);
        $favoris = $espace->favoris($utilisateur, $compte);
        $recents = $espace->recents($utilisateur, $compte);
        $vues = $registre->lister();
        $fichiers = self::fichiers($pdo, array_map(static fn (array $f): int => (int) $f['document'], [...$favoris, ...$recents]));
        $vignettes = self::vignettes($config, array_map(static fn (array $r): int => (int) $r['document'], $recents));
        $compteur = $pdo === null ? null : new RechercheService($pdo, $compte, $administrateur, $config);
        $widgets = Widgets::depuisRacine($this->racine, $utilisateur, $compte, $administrateur);

        return [
            'favoris' => array_map(static fn (array $f): array => [
                'nom' => (string) $f['titre'],
                'lieu' => $fichiers[(int) $f['document']]['lieu'] ?? 'Document',
                'quand' => self::quand((string) $f['ajoute_le']),
                'ico' => 'M4 1.5h8l4 4v13H4z', 'fond' => '#fff', 'trait' => '#8a8886',
            ], $favoris),
            'vues' => array_map(fn (array $v): array => [
                'nom' => (string) $v['nom'],
                'regle' => self::regle((array) $v['filtres'], $registre->criteresRecherche($v)),
                'n' => self::compterVue($v, $registre, $compteur),
            ], $vues),
            'recents' => array_map(static fn (array $r): array => [
                'nom' => (string) $r['titre'], 'quand' => self::quand((string) $r['quand']), 'coul' => '#0f6cbd',
            ], $recents),
            // Hors contrat : gestes du gabarit de la maquette (repli maquette si absents).
            'gestes' => [
                'monespace.modifier-la-page' => ['testid' => 'bouton-modifier-page'],
                // Le testid définitif est posé PAR LIGNE par le script (`favori-retirer-<id>`) : la
                // maquette n'a qu'un seul bouton étoile pour toutes les lignes.
                'monespace.retirer-des-favoris' => ['testid' => 'favori-retirer'],
                'monespace.nouvelle-vue' => ['testid' => 'monespace-nouvelle-vue'],
            ],
            // Hors contrat : valeurs réelles posées par `public/assets/js/ui/monespace-maquette.js`.
            'meta' => [
                'utilisateur' => $utilisateur,
                'favoris' => array_map(static fn (array $f): array => [
                    'id' => (int) $f['document'],
                    'titre' => (string) $f['titre'],
                    'href' => '/documents/' . (int) $f['document'],
                    'retirer' => '/favoris/' . (int) $f['document'] . '/retirer',
                ], $favoris),
                'vues' => array_map(fn (array $v): array => [
                    'id' => (int) $v['id'],
                    'nom' => (string) $v['nom'],
                    'href' => '/documents?vue=' . (int) $v['id'],
                ], $vues),
                'recents' => array_map(static fn (array $r): array => [
                    'id' => (int) $r['document'],
                    'href' => '/documents/' . (int) $r['document'],
                    'titre' => (string) $r['titre'],
                    'extension' => $fichiers[(int) $r['document']]['extension'] ?? '',
                    // Vignette seulement si la route peut la servir : jamais une URL morte.
                    'miniature' => isset($vignettes[(int) $r['document']]) ? '/documents/' . (int) $r['document'] . '/miniature' : '',
                ], $recents),
                'nouvelle_vue' => '/vues',
                // Entrées de la barre de commandes de l'ancien écran (aucune fonction perdue) : la
                // bibliothèque et l'écran des liens de partage, qui garde les formulaires de révocation.
                'bibliotheque' => '/bibliotheque',
                'liens_partages' => '/liens-partages',
                'cartes' => self::CARTES,
                'widgets' => array_map(static fn (array $w): array => [
                    'id' => (string) $w['id'], 'titre' => (string) $w['titre'], 'taille' => (string) $w['taille'],
                ], $widgets->disposition('favoris')),
                'catalogue' => array_map(static fn (array $c): array => [
                    'id' => (string) $c['id'], 'titre' => (string) $c['titre'], 'description' => (string) $c['description'],
                    'tailles' => array_map('strval', (array) $c['tailles']),
                ], $widgets->catalogue('favoris')),
                'disposition_url' => '/favoris/disposition',
                'favori_succes' => (string) ($requete->getQueryParams()['favori_succes'] ?? '') === '1',
            ],
        ];
    }

    /** @param array<string, mixed> $vue */
    private static function compterVue(array $vue, Vues $registre, ?RechercheService $compteur): string
    {
        $filtres = (array) ($vue['filtres'] ?? []);
        // Une vue portée par une étiquette ou un champ personnalisé n'est pas exprimable par le moteur
        // de recherche : mieux vaut PAS de chiffre qu'un chiffre faux.
        if ($compteur === null || (array) ($filtres['etiquettes'] ?? []) !== [] || is_array($filtres['champ'] ?? null)) {
            return '—';
        }
        try {
            $resultat = $compteur->rechercher(RequeteRecherche::depuisParametres($registre->criteresRecherche($vue)));
        } catch (Throwable) {
            return '—';
        }

        return $resultat->erreur === null ? (string) $resultat->total : '—';
    }

    /**
     * Extension des récents et dossier réel de chaque favori (« Documents › 2026 › Contrat »), lu dans l'index pour les documents
     * déjà filtrés par le compte. Une pièce sans index garde « Document ».
     *
     * Une requête paramétrée par identifiant (jamais de liste `IN (…)` construite dans la chaîne SQL :
     * le lot « un seul accès à la base » interdit toute valeur concaténée dans du SQL, et la liste des
     * favoris d'un lecteur est courte). Même forme que `FournisseurRecherche::chemins`.
     *
     * @param list<int> $ids
     * @return array<int, array{lieu: string, extension: string}>
     */
    private static function fichiers(?PDO $pdo, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($pdo === null || $ids === []) {
            return [];
        }
        try {
            $requete = $pdo->prepare('SELECT id, chemin_relatif FROM documents WHERE id = ?');
            $fichiers = [];
            foreach ($ids as $id) {
                $requete->execute([$id]);
                $ligne = $requete->fetch(PDO::FETCH_ASSOC);
                $requete->closeCursor();
                if (!is_array($ligne)) {
                    continue;
                }
                $dossier = trim(str_replace('\\', '/', (string) dirname((string) $ligne['chemin_relatif'])), '/');
                $lieu = $dossier === '' || $dossier === '.'
                    ? 'Documents'
                    : 'Documents › ' . str_replace('/', ' › ', $dossier);
                $fichiers[$id] = [
                    'lieu' => $lieu,
                    'extension' => strtoupper(pathinfo((string) $ligne['chemin_relatif'], PATHINFO_EXTENSION)),
                ];
            }

            return $fichiers;
        } catch (Throwable $erreur) {
            // L'écran reste lisible sans le chemin (« Document ») : la panne est TRACÉE, jamais silencieuse.
            error_log('[GEDv2 mon espace maquette] chemins des documents indisponibles : ' . $erreur->getMessage());

            return [];
        }
    }

    /**
     * Vignettes RÉELLEMENT servables (le fichier de cache existe), pour ne pas demander une image qui
     * répondrait 404 — la console doit rester sans erreur.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    private static function vignettes(Config $config, array $ids): array
    {
        try {
            $fonds = rtrim(str_replace('\\', '/', (string) $config->chemin('STORAGE_ROOT', 'storage/documents')), '/');
        } catch (Throwable) {
            return [];
        }
        $trouvees = [];
        foreach (array_unique($ids) as $id) {
            if ($id > 0 && is_file($fonds . '/.apercu/' . $id . '.vignette.png')) {
                $trouvees[$id] = true;
            }
        }

        return $trouvees;
    }

    private static function pdo(Config $config): ?PDO
    {
        try {
            return Base::pdo($config);
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $filtres
     *  @param array<string, mixed> $recherche
     */
    private static function regle(array $filtres, array $recherche): string
    {
        $parties = [];
        foreach (['type' => 'Type', 'emetteur' => 'Émetteur', 'de' => 'Depuis', 'a' => 'Jusqu’au'] as $cle => $libelle) {
            if (is_string($filtres[$cle] ?? null) && $filtres[$cle] !== '') {
                $parties[] = $libelle . ' = ' . (in_array($cle, ['de', 'a'], true) ? self::date($filtres[$cle]) : $filtres[$cle]);
            }
        }
        foreach ((array) ($filtres['etiquettes'] ?? []) as $etiquette) {
            $parties[] = 'Étiquette = ' . (string) $etiquette;
        }
        if (is_array($filtres['champ'] ?? null)) {
            $champ = $filtres['champ'];
            $parties[] = (string) $champ['cle'] . ' ' . (string) $champ['op'] . ' ' . (string) $champ['valeur'];
        }
        foreach (['q' => 'Recherche', 'montant_min' => 'Montant minimum', 'montant_max' => 'Montant maximum'] as $cle => $libelle) {
            if (is_scalar($recherche[$cle] ?? null) && (string) $recherche[$cle] !== '') {
                $parties[] = $libelle . ' = ' . (string) $recherche[$cle];
            }
        }
        return $parties === [] ? 'Tous les documents' : implode(' · ', $parties);
    }

    /**
     * Date lisible d'un lien personnel : « il y a 12 min », « il y a 1 h », « hier », « mardi », puis
     * JJ.MM.AAAA au-delà d'une semaine. Une date absente reste « — » (jamais une date de la maquette).
     */
    public static function quand(string $horodatage, ?DateTimeImmutable $maintenant = null): string
    {
        if (trim($horodatage) === '') {
            return '—';
        }
        try {
            $quand = (new DateTimeImmutable($horodatage, new DateTimeZone('Europe/Zurich')))->setTimezone(new DateTimeZone('Europe/Zurich'));
        } catch (Throwable) {
            return '—';
        }
        $maintenant = ($maintenant ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))
            ->setTimezone(new DateTimeZone('Europe/Zurich'));
        $secondes = $maintenant->getTimestamp() - $quand->getTimestamp();
        if ($secondes < 0) {
            return self::date($quand->format('Y-m-d'));
        }
        if ($secondes < 60) {
            return 'à l’instant';
        }
        if ($secondes < 3600) {
            return 'il y a ' . (int) floor($secondes / 60) . ' min';
        }
        if ($secondes < 86400 && $quand->format('Y-m-d') === $maintenant->format('Y-m-d')) {
            return 'il y a ' . (int) floor($secondes / 3600) . ' h';
        }
        $hier = $maintenant->modify('-1 day')->format('Y-m-d');
        if ($quand->format('Y-m-d') === $hier) {
            return 'hier';
        }
        if ($secondes < 7 * 86400) {
            $jours = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];

            return $jours[(int) $quand->format('N')];
        }

        return self::date($quand->format('Y-m-d'));
    }

    private static function date(string $date): string
    {
        return $date === '' ? '—' : (new DateTimeImmutable($date, new DateTimeZone('Europe/Zurich')))
            ->setTimezone(new DateTimeZone('Europe/Zurich'))->format(strlen($date) <= 10 ? 'd.m.Y' : 'd.m.Y H:i');
    }
}
