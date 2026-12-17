<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Recherche\Extraits;
use Ged\Recherche\RecherchesUtilisateur;
use Ged\Recherche\Termes;
use Ged\Recherche\Ecran as EcranRecherche;
use Ged\Ui\Ecrans;
use Ged\Ui\ExtraitsLisibles;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran RECHERCHE : rend EXACTEMENT les clés de `renderVals()`
 * de la maquette (`templates/maquette/donnees/Recherche.js`), calculées depuis
 * le moteur réel (`Ged\Recherche\Ecran`, `Service`, `Pertinence`).
 *
 * Chaque résultat porte son titre, son type, son émetteur, sa date suisse, le
 * chemin de son DOSSIER (jamais le nom du fichier) et l'extrait réellement
 * surligné : `avant` / `terme` / `apres` viennent des segments du moteur, pas
 * d'un texte figé. Une panne de base est NOMMÉE à l'écran (référence traçable)
 * et ne rend aucun résultat : jamais un fonds inventé. Une recherche sans
 * résultat rend une liste vide, et une source de « semblables » inconnue le dit.
 */
final class FournisseurRecherche implements Fournisseur
{
    private const COULEURS = ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010', '#498205'];

    /** @var array<string, int> Titre affiché → identifiant du document (liens réels des résultats). */
    public array $liens = [];

    /** @var array{id:int, titre:string}|null Document source d'une liste « Documents semblables ». */
    public ?array $semblable = null;

    /** Total et durée réels de la recherche (pour le compteur de l'écran, hors contrat `res`). */
    public int $total = 0;

    public string $duree = '0,00';

    /** Terme réellement recherché (le gabarit porte un texte figé). */
    public string $q = '';

    /** Jeton CSRF du formulaire « Enregistrer la recherche ». */
    public string $csrf = '';

    /** @var array<string, string> Filtres actifs (`type`, `emetteur`, …) → valeurs. */
    public array $filtres = [];

    /** @var list<string> Types RÉELLEMENT présents dans le corpus filtré (options du filtre). */
    public array $types = [];

    /** @var array<int, bool> Identifiant de résultat → vignette réellement présente dans `.apercu/`. */
    public array $miniatures = [];

    /** @var array<int, string> Identifiant de résultat → extension réelle du fichier (icône de repli). */
    public array $extensions = [];

    /** @var array<int, bool> Identifiant de résultat → aperçu RÉELLEMENT servable (pièce résoluble). */
    public array $apercus = [];

    /** @var array<int, string> Identifiant de résultat → dossier réel relatif (affichage dans le dossier). */
    public array $dossiers = [];

    /** @var array<int, string> Identifiant de résultat → URL réelle de l'explorateur sur ce dossier. */
    public array $dossiersUrl = [];

    /**
     * Identifiant de résultat → preuve lisible de la correspondance (champs qui portent le terme et
     * segments surlignables des champs concernés). Hors contrat `res`, rendu par le gabarit.
     *
     * @var array<int, array{champs:list<string>, libelle:string, emetteur_segments:list<array{t:string, hit:bool}>, type_segments:list<array{t:string, hit:bool}>}>
     */
    public array $raisons = [];

    /** @var list<array{id:int, q:string, filtres:array<string, string>, url:string}> */
    public array $recentes = [];

    /** @var list<array{id:int, nom:string, q:string, filtres:array<string, string>, url:string}> */
    public array $enregistrees = [];

    /** URL locale de retour sur l'écran Recherche, conservée par les formulaires de recherche. */
    public string $retour = '/recherche';

    /** Message de confirmation d'un geste personnel (enregistrement, retrait), vide sinon. */
    public string $message = '';

    /**
     * Panne du moteur, NOMMÉE (`etape`, `cause`, `reference`) : une panne n'est pas une absence.
     * L'écran la dit et ne montre AUCUN résultat ; il ne retombe jamais sur les données de la
     * maquette (le lot v5-zero-factice interdit d'inventer un fonds).
     *
     * @var array{etape:string, cause:string, reference:string}|null
     */
    public ?array $erreur = null;

    /** `semblable=<id>` demandé mais source introuvable : l'écran le dit, sans panne de base. */
    public bool $semblableIntrouvable = false;

    /** « Vouliez-vous dire … ? » (recherche sans résultat), ou null. */
    public ?string $suggestion = null;

    /** Saisie corrigée à proposer dans le lien de suggestion. */
    public string $suggestionQ = '';

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $compte = is_array($session) && is_int($session['compte'] ?? null) ? (int) $session['compte'] : null;
        $administrateur = is_array($session) && in_array('*', (array) ($session['permissions'] ?? []), true);
        $utilisateur = is_array($session) ? trim((string) ($session['utilisateur'] ?? '')) : '';
        $parametres = $requete->getQueryParams();
        $this->liens = [];
        $this->semblable = null;
        $this->total = 0;
        $this->duree = '0,00';
        $this->q = (string) ($parametres['q'] ?? '');
        $this->csrf = Ecrans::jetonCsrf($requete);
        $this->filtres = [];
        $this->types = [];
        $this->miniatures = [];
        $this->extensions = [];
        $this->apercus = [];
        $this->dossiers = [];
        $this->dossiersUrl = [];
        $this->raisons = [];
        $this->recentes = [];
        $this->enregistrees = [];
        $this->message = (int) ($parametres['recherche_enregistree'] ?? 0) > 0
            ? 'Recherche enregistrée.'
            : ((string) ($parametres['recherche_archivee'] ?? '') === '1'
                ? 'Recherche retirée de la liste (archivée).'
                : '');
        $paramsRetour = $parametres;
        unset($paramsRetour['semblable'], $paramsRetour['recherche_enregistree'], $paramsRetour['recherche_archivee']);
        $this->retour = '/recherche' . ($paramsRetour === [] ? '' : '?' . http_build_query($paramsRetour));
        $this->erreur = null;
        $this->semblableIntrouvable = false;
        $this->suggestion = null;
        $this->suggestionQ = '';
        $semblableDemande = trim((string) ($parametres['semblable'] ?? '')) !== '';

        try {
            $donnees = EcranRecherche::depuisRacine($this->racine, $compte, $administrateur)
                ->donnees($parametres, Ecrans::jetonCsrf($requete));
        } catch (Throwable $e) {
            error_log('[GEDv2 recherche maquette] moteur indisponible : ' . $e->getMessage());
            // Une panne se NOMME (référence traçable) et ne rend aucun résultat : l'ancien repli
            // affichait les documents figés de la maquette, donc un fonds inventé.
            $this->erreur = self::erreurNommee('recherche plein texte', $e);
            $this->chargerRecherches($utilisateur, false);

            return ['res' => [], '_meta' => $this->meta()];
        }

        $erreur = is_array($donnees['erreur'] ?? null) ? $donnees['erreur'] : null;
        $this->erreur = $erreur === null ? null : [
            'etape' => (string) ($erreur['etape'] ?? 'recherche plein texte'),
            'cause' => (string) ($erreur['cause'] ?? 'la recherche est indisponible'),
            'reference' => (string) ($erreur['reference'] ?? ''),
        ];
        if ($this->erreur !== null) {
            // Une erreur n'est jamais une absence : pas de liste, pas de repli.
            $this->chargerRecherches($utilisateur, false);

            return ['res' => [], '_meta' => $this->meta()];
        }

        $resultats = is_array($donnees['resultats'] ?? null) ? $donnees['resultats'] : [];
        $chemins = $this->chemins($resultats);
        $terme = (string) ($donnees['q'] ?? ($parametres['q'] ?? ''));
        $this->q = $terme;
        $this->total = (int) ($donnees['total'] ?? count($resultats));
        $this->duree = (string) ($donnees['duree'] ?? '0,00');
        $this->suggestion = is_string($donnees['suggestion'] ?? null) ? (string) $donnees['suggestion'] : null;
        $this->suggestionQ = is_string($donnees['suggestion_q'] ?? null) ? (string) $donnees['suggestion_q'] : '';
        $this->types = array_values(array_map('strval', (array) ($donnees['types_filtre'] ?? [])));
        $this->semblable = is_array($donnees['semblable'] ?? null) ? $donnees['semblable'] : null;
        $this->semblableIntrouvable = $semblableDemande && $this->semblable === null;
        foreach ((array) ($donnees['filtres'] ?? []) as $nom => $valeur) {
            if (is_string($valeur) && $valeur !== '') {
                $this->filtres[(string) $nom] = $valeur;
            }
        }

        $res = [];
        $termesTitre = Termes::depuis($terme)->positifs();
        foreach ($resultats as $index => $resultat) {
            if (!is_array($resultat)) {
                continue;
            }
            $id = (int) ($resultat['id'] ?? 0);
            $chemin = $chemins[$id] ?? (string) ($resultat['chemin'] ?? '');
            $sourceDocument = null;
            if ($id > 0) {
                // LE FICHIER FAIT FOI : une ligne d'index dont le fichier n'est plus sur le disque n'est
                // pas un résultat (sinon miniature et aperçu répondraient 404, défaut du 09.12). En
                // revanche, un fichier PRÉSENT reste affiché même si l'aperçu n'est pas encore résoluble
                // (index/méta en cours) : c'est le cas d'une pièce tout juste indexée. Une source hors
                // ligne garde ses lignes d'index : l'absence du montage n'efface aucun résultat.
                try {
                    $config = new Config($this->racine ?? dirname(__DIR__, 3));
                    $sourceDocument = (new \Ged\Sources\Sources($config))->sourceDeDocument($id);
                    $disponible = $sourceDocument === null || $sourceDocument['disponible'];
                    $cheminRelatif = ltrim(str_replace('\\', '/', $chemin), '/');
                    $absolu = $cheminRelatif !== ''
                        ? (new \Ged\Socle\DepotFichiers($config))->cheminAbsoluDocument($id, $cheminRelatif)
                        : null;
                    if ($cheminRelatif === '' || ($disponible && ($absolu === null || !is_file($absolu)))) {
                        continue;
                    }
                } catch (Throwable $e) {
                    error_log('[GEDv2 recherche maquette] chemin du fonds indisponible : ' . $e->getMessage());
                }
            }
            if ($id > 0) {
                $this->liens[(string) ($resultat['titre'] ?? '')] = $id;
                // L'aperçu n'est monté par le script que si la pièce se résout comme la route la résout :
                // un fichier présent mais un index/méta en cours reste CLIQUABLE, sans 404 de visionneuse.
                $this->apercus[$id] = $this->pieceResoluble($id);
                // La miniature n'est proposée que si le FICHIER est là : une ligne d'index orpheline
                // (fichier supprimé hors GED) provoquait un 404 en console sur `/recherche`.
                $this->miniatures[$id] = $this->miniatureDisponible($id, $chemin);
                // Dossier réel du document : le menu « Afficher dans le dossier » ouvre l'explorateur
                // sur ce dossier, jamais sur une racine inventée.
                $dossier = self::dossierBrut($chemin);
                $this->dossiers[$id] = $dossier;
                $sourceId = $sourceDocument !== null ? $sourceDocument['id'] : 1;
                $this->dossiersUrl[$id] = '/documents?' . ($sourceId > 1 ? 'source=' . $sourceId . '&' : '')
                    . 'dossier=' . rawurlencode($dossier);
            }
            if ($id > 0) {
                // Lot v5-chirurgie-1 : le type de fichier accompagne la miniature réelle dans le
                // marqueur de compatibilité (`_meta.extensions`), hors du contrat de clés `res`.
                $this->extensions[$id] = strtolower((string) pathinfo($chemin, PATHINFO_EXTENSION));
            }
            [$avant, $cible, $apres] = $this->extrait($resultat, $terme, $chemin, $termesTitre);
            $titre = (string) ($resultat['titre'] ?? '');
            $typeAffiche = (string) ($resultat['type'] ?? '—') !== '' ? (string) $resultat['type'] : '—';
            $emetteurAffiche = (string) ($resultat['emetteur'] ?? '') !== '' ? (string) $resultat['emetteur'] : '—';
            if ($id > 0) {
                $this->raisons[$id] = $this->raison($resultat, $termesTitre, $titre, $typeAffiche, $emetteurAffiche, $cible);
            }
            $res[] = [
                'titre' => $titre,
                // Le terme est surligné LÀ OÙ IL A ÉTÉ TROUVÉ : dans le titre quand c'est lui qui
                // correspond. Cela n'invente aucun extrait (la ligne d'extrait reste soumise au texte).
                'titre_segments' => self::titreSegments($titre, $termesTitre),
                'type' => $typeAffiche,
                'emetteur' => $emetteurAffiche,
                'date' => self::date((string) ($resultat['date'] ?? '')),
                'chemin' => self::dossier($chemin),
                'avant' => $avant,
                'terme' => $cible,
                'apres' => $apres,
                'coul' => self::COULEURS[$index % count(self::COULEURS)],
                // La surbrillance appartient à la SEULE ligne sélectionnée (aria-selected dans le
                // gabarit, déplacé par le script) : aucune classe d'état figée sur la première ligne.
                'style' => 'kg-d-flex kg-gap-14px kg-items-flex-start kg-p-14px-20px kg-border-b-1px-solid-var-kg-surface-4',
            ];
        }

        $this->chargerRecherches(
            $utilisateur,
            !$semblableDemande && trim($this->q) !== '',
        );

        return ['res' => $res, '_meta' => $this->meta()];
    }

    /**
     * Charge les recherches personnelles du compte (récentes et enregistrées) depuis la base. Une
     * panne de ces tables ne casse jamais l'écran de recherche : les listes restent vides et la
     * cause est tracée.
     */
    private function chargerRecherches(string $utilisateur, bool $enregistrerRecente): void
    {
        $this->recentes = [];
        $this->enregistrees = [];
        if ($utilisateur === '') {
            return;
        }
        try {
            $service = new RecherchesUtilisateur(
                Base::pdo(new Config($this->racine ?? dirname(__DIR__, 3))),
            );
            if ($enregistrerRecente) {
                $service->enregistrerRecente($utilisateur, $this->q, $this->filtres);
            }
            $this->recentes = $service->recentes($utilisateur);
            $this->enregistrees = $service->enregistrees($utilisateur);
        } catch (Throwable $e) {
            error_log('[GEDv2 recherche maquette] recherches utilisateur indisponibles : ' . $e->getMessage());
        }
    }

    /**
     * Vrai quand la pièce se résout comme la route `/documents/{id}/apercu/fichier` la résoudra
     * (index + méta lisibles). Un fichier présent mais non résoluble reste un RÉSULTAT cliquable ;
     * seul son aperçu n'est pas monté — jamais un 404 en console.
     */
    private function pieceResoluble(int $id): bool
    {
        if ($id < 1) {
            return false;
        }
        try {
            $source = \Ged\Apercu\Source::depuis(new Config($this->racine ?? dirname(__DIR__, 3)));
            $piece = $source->parId($id);

            return $piece !== null && $piece->existe();
        } catch (Throwable $e) {
            error_log('[GEDv2 recherche maquette] pièce non résoluble : ' . $e->getMessage());

            return false;
        }
    }


    /**
     * Valeurs techniques de l'écran, hors contrat `res` : le terme, les filtres ACTIFS, les types réels
     * du corpus et le jeton CSRF. Le formulaire de filtre les relit sans second calcul serveur.
     *
     * @return array<string, mixed>
     */
    private function meta(): array
    {
        return [
            'q' => $this->q,
            'filtres' => $this->filtres,
            'types' => $this->types,
            'csrf' => $this->csrf,
            'total' => $this->total,
            'duree' => $this->duree,
            'suggestion' => $this->suggestion,
            'suggestion_q' => $this->suggestionQ,
            // Lien réel de chaque résultat, pour le rendu Twig direct (aucune réécriture HTML).
            'liens' => $this->liens,
            // Vignettes réellement présentes dans le cache : le volet d'aperçu ne
            // demande jamais une image qui rendrait un 404.
            'apercus' => $this->apercus,
            'miniatures' => $this->miniatures,
            // Dossier réel et URL d'explorateur de chaque résultat (menu « Afficher dans le dossier »).
            'dossiers' => $this->dossiers,
            'dossiers_url' => $this->dossiersUrl,
            // Preuve de correspondance de chaque résultat : champ(s) qui portent le terme + segments
            // surlignables du type et de l'émetteur quand c'est eux qui ont matché.
            'raisons' => $this->raisons,
            // Recherches personnelles du compte, déjà bornées à son propriétaire par le service.
            'recentes' => $this->recentes,
            'enregistrees' => $this->enregistrees,
            'retour' => $this->retour,
            'message' => $this->message,
        ];
    }

    /**
     * Vrai quand la vignette de première page existe dans le cache `.apercu/` du fonds **et** que la
     * pièce est réellement sur le disque. Une ligne d'index orpheline ne doit jamais faire promettre
     * une miniature : la route répondrait 404 (défaut constaté sur `/recherche` le 09.12).
     */
    private function miniatureDisponible(int $id, string $chemin = ''): bool
    {
        if ($id < 1) {
            return false;
        }
        try {
            $config = new Config($this->racine ?? dirname(__DIR__, 3));
            $source = (new \Ged\Sources\Sources($config))->sourceDeDocument($id);
            $racine = $source !== null && $source['id'] > 1
                ? (string) $source['racine']
                : (string) $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents');
            $racine = rtrim(str_replace('\\', '/', $racine), '/');
            // Sans chemin connu (ligne d'index orpheline), on ne peut RIEN prouver : pas de miniature.
            if ($chemin === '') {
                return false;
            }
            $absolu = (new \Ged\Socle\DepotFichiers($config))->cheminAbsoluDocument(
                $id, ltrim(str_replace('\\', '/', $chemin), '/'));
            if (!is_file($absolu)) {
                return false;
            }

            return is_file($racine . '/.apercu/' . $id . '.vignette.png');
        } catch (Throwable $e) {
            error_log('[GEDv2 recherche maquette] miniature indisponible : ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Chemin de l'index par document, borné aux identifiants affichés. Une base
     * muette rend un tableau vide et TRACE la panne (le chemin affiché reste vide).
     *
     * @param list<array<string, mixed>> $resultats
     * @return array<int, string>
     */
    private function chemins(array $resultats): array
    {
        $ids = [];
        foreach ($resultats as $resultat) {
            $id = (int) ($resultat['id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        try {
            $pdo = Base::pdo(new Config($this->racine ?? dirname(__DIR__, 3)));
            $requete = $pdo->prepare('SELECT id, chemin_relatif FROM documents WHERE id = ?');
            $chemins = [];
            foreach ($ids as $id) {
                $requete->execute([$id]);
                $ligne = $requete->fetch(PDO::FETCH_ASSOC);
                if (is_array($ligne)) {
                    $chemins[(int) $ligne['id']] = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
                }
                $requete->closeCursor();
            }

            return $chemins;
        } catch (Throwable $e) {
            error_log('[GEDv2 recherche maquette] chemins indisponibles : ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Pourquoi ce résultat sort : liste des champs réellement porteurs du terme et segments
     * surlignables pour le type et l'émetteur. Le titre est déjà surligné par `titre_segments`,
     * le corps par l'extrait. Aucun champ n'est inventé si le moteur ne prouve rien.
     *
     * @param array<string, mixed> $resultat
     * @param list<string> $termes
     * @return array{champs:list<string>, libelle:string, emetteur_segments:list<array{t:string, hit:bool}>, type_segments:list<array{t:string, hit:bool}>}
     */
    private function raison(array $resultat, array $termes, string $titre, string $type, string $emetteur, string $cibleExtrait): array
    {
        $champs = is_array($resultat['champs'] ?? null) ? array_values(array_map('strval', $resultat['champs'])) : [];
        if ($champs === [] && $termes !== []) {
            // Repli quand l'adaptateur ne fournit pas encore les champs : on prouve au moins le titre,
            // le type, l'émetteur et le corps par la présence réelle du terme.
            foreach (['titre' => $titre, 'type' => $type, 'emetteur' => $emetteur] as $nom => $valeur) {
                if (self::contientTermes($valeur, $termes)) {
                    $champs[] = $nom;
                }
            }
            if ($cibleExtrait !== '') {
                $champs[] = 'contenu';
            }
        }
        $libelles = ['titre' => 'Titre', 'type' => 'Type', 'emetteur' => 'Émetteur', 'contenu' => 'Texte du document'];
        $champs = array_values(array_filter(array_unique($champs), static fn (string $c): bool => isset($libelles[$c])));
        $noms = array_map(static fn (string $c): string => $libelles[$c], $champs);
        $segmentsEmetteur = in_array('emetteur', $champs, true) && $emetteur !== '—'
            ? self::titreSegments($emetteur, $termes)
            : [];
        $segmentsType = in_array('type', $champs, true) && $type !== '—'
            ? self::titreSegments($type, $termes)
            : [];

        return [
            'champs' => $champs,
            'libelle' => implode(', ', $noms),
            'emetteur_segments' => $segmentsEmetteur,
            'type_segments' => $segmentsType,
        ];
    }

    /** @param list<string> $termes */
    private static function contientTermes(string $valeur, array $termes): bool
    {
        $plie = mb_strtolower($valeur, 'UTF-8');
        foreach ($termes as $terme) {
            $t = mb_strtolower(trim($terme), 'UTF-8');
            if ($t !== '' && str_contains($plie, $t)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extrait lisible autour du premier terme trouvé. Le terme surligné vient
     * des segments du moteur ; à défaut, le titre porte la recherche.
     *
     * @param array<string, mixed> $resultat
     * @param list<string> $termes termes positifs de la demande (repli sur le texte brut)
     * @return array{0:string, 1:string, 2:string}
     */
    private function extrait(array $resultat, string $terme, string $chemin = '', array $termes = []): array
    {
        $extrait = $this->extraitMoteur($resultat, $terme, $chemin);
        if ($extrait !== ['', '', ''] || $chemin === '' || $termes === []) {
            return $extrait;
        }
        // Le mot est bien dans le TEXTE du document (relevé tabulaire, bruit de colonnes) et la règle de
        // lisibilité a tout écarté : « Texte du document » sans extrait ne prouve rien. On montre la
        // fenêtre brute autour du mot, espaces normalisés, mot surligné.
        return self::fenetreBrute($this->texteDocument($chemin), $termes) ?? $extrait;
    }

    /**
     * @param array<string, mixed> $resultat
     * @return array{0:string, 1:string, 2:string}
     */
    private function extraitMoteur(array $resultat, string $terme, string $chemin): array
    {
        $bruts = is_array($resultat['extraits'] ?? null) ? $resultat['extraits'] : [];
        // Le dossier fait foi : si l'index n'a gardé aucune fenêtre autour du terme
        // (ligne rejouée par un autre fonds), on relit le texte du `.meta.json` voisin.
        if ($bruts === [] && $terme !== '' && $chemin !== '') {
            $texte = $this->texteDocument($chemin);
            if ($texte !== '') {
                $bruts = Extraits::extraire($texte, [$terme]);
            }
        }
        // Le tri se fait à la FIN, sur le texte composé (`extraitLisible`) : `retenir()` refusait en
        // bloc une fenêtre qui MÊLE bruit et adresse, alors que la règle est de la ROGNER au passage
        // propre (parcours mobile 2ter : l'adresse doit rester visible, le tampon non).
        $extraits = array_values(array_filter($bruts, static fn (mixed $e): bool => is_array($e)));

        $premier = null;
        $repli = '';
        foreach ($extraits as $segments) {
            $construit = self::segments($segments);
            if ($construit !== null) {
                $premier ??= $construit;
                continue;
            }
            // Fenêtre propre mais terme rogné hors du mark : on garde le texte lisible
            // (sans surlignage) plutôt que de retomber sur le titre du document.
            if ($repli === '') {
                $repli = trim((string) preg_replace('/\s+/u', ' ', implode('', array_map(
                    static fn (array $segment): string => $segment['t'],
                    $segments,
                ))));
            }
        }

        // Le nettoyage OCR peut rogner le terme cherché lui-même (un jeton sans voyelle
        // comme « 7f3c9d » devient « 7 »). Le terme est une intention de l'utilisateur :
        // si une fenêtre brute du moteur le porte en entier, elle prime sur le texte rogné.
        $complet = $premier;
        foreach ($bruts as $segments) {
            if (!is_array($segments)) {
                continue;
            }
            $construit = self::segments($segments);
            if ($construit === null) {
                continue;
            }
            if ($complet !== null
                && $complet[1] !== ''
                && mb_stripos($construit[1], $complet[1]) === false) {
                continue;
            }
            if ($complet === null || mb_strlen($construit[1]) > mb_strlen($complet[1])) {
                $complet = $construit;
            }
        }
        if ($complet !== null) {
            return self::extraitLisible($complet);
        }
        if ($repli !== '') {
            return self::extraitLisible(['', '', $repli]);
        }

        // Aucun extrait fabriqué à partir du TITRE : répéter le titre sous lui-même n'apprend rien et
        // faisait croire à un extrait sur une pièce dont le texte OCR a été écarté (défaut du 09.12).
        // Un résultat dont le terme n'est que dans le titre n'a donc PAS de ligne d'extrait.
        //
        return ['', '', ''];
    }

    /**
     * Fenêtre d'environ 60 caractères de part et d'autre de la première occurrence d'un terme en DÉBUT
     * de mot (jamais « pelle » dans « appelle »). Le mot trouvé est rendu tel qu'écrit dans le texte.
     *
     * @param list<string> $termes
     * @return array{0:string, 1:string, 2:string}|null
     */
    private static function fenetreBrute(string $texte, array $termes): ?array
    {
        $texte = trim((string) preg_replace('/\s+/u', ' ', $texte));
        if ($texte === '') {
            return null;
        }
        $meilleur = null;
        foreach ($termes as $terme) {
            $terme = trim($terme);
            if ($terme === '') {
                continue;
            }
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($terme, '/') . '/iu', $texte, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $octets = (int) $m[0][1];
            if ($meilleur === null || $octets < $meilleur[0]) {
                $meilleur = [$octets, $m[0][0]];
            }
        }
        if ($meilleur === null) {
            return null;
        }
        // Règle « OCR bruité » (V2-10d) respectée : le repli ne s'applique qu'à un VRAI mot, entouré de
        // texte lisible (au moins deux mots ordinaires dans les trois mots voisins). Un jeton hexadécimal
        // ou un mot noyé dans des fragments (« Ps TC iar ee ») ne produit toujours aucun extrait.
        if (preg_match('/^\p{L}{3,}$/u', $meilleur[1]) !== 1) {
            return null;
        }
        $voisins = array_merge(
            array_slice(preg_split('/\s+/u', trim(substr($texte, 0, $meilleur[0]))) ?: [], -3),
            array_slice(preg_split('/\s+/u', trim(substr($texte, $meilleur[0] + strlen($meilleur[1])))) ?: [], 0, 3),
        );
        $ordinaires = 0;
        foreach ($voisins as $mot) {
            if (preg_match('/^(?:\p{Ll}{2,}|\p{Lu}\p{Ll}{2,})$/u', $mot) === 1 && preg_match('/[aeiouyàâéèêëîïôöùûü]/iu', $mot) === 1) {
                ++$ordinaires;
            }
        }
        if ($ordinaires < 2) {
            return null;
        }
        $debut = mb_strlen(substr($texte, 0, $meilleur[0]));
        $longueur = mb_strlen($meilleur[1]);
        $avant = mb_substr($texte, max(0, $debut - 60), min(60, $debut));
        $apres = mb_substr($texte, $debut + $longueur, 60);
        if ($debut > 60) {
            $avant = '… ' . ltrim((string) preg_replace('/^\S*\s/u', '', $avant));
        }
        if ($debut + $longueur + 60 < mb_strlen($texte)) {
            $apres = rtrim((string) preg_replace('/\s\S*$/u', '', $apres)) . ' …';
        }

        return [$avant, $meilleur[1], $apres];
    }

    /**
     * GARDE DE RENDU : un extrait composé ici peut venir d'une autre source que `Extraits::extraire`
     * (segments de l'index, repli de texte). On applique la règle de lisibilité au TEXTE FINAL, et on
     * GARDE la fenêtre propre qu'elle désigne : bruit seul → rien ; bruit + adresse → l'adresse seule.
     * Le terme reste surligné quand il tombe dans la fenêtre.
     *
     * @param array{0:string, 1:string, 2:string} $extrait
     * @return array{0:string, 1:string, 2:string}
     */
    private static function extraitLisible(array $extrait): array
    {
        $texte = trim(implode(' ', array_filter($extrait, static fn (string $p): bool => trim($p) !== '')));
        if ($texte === '') {
            return ['', '', ''];
        }
        $terme = $extrait[1];
        // Le TERME (tel que composé : plusieurs mots trouvés y sont joints) est une intention de
        // l'utilisateur : quand la fenêtre propre commence au DÉBUT du texte, on garde le candidat tel
        // quel — le surlignage reste entier, même pour un jeton sans voyelle. Un texte MIXTE (bruit en
        // tête puis adresse) a une fenêtre propre qui commence plus loin : il est rogné ci-dessous.
        $propre = ExtraitsLisibles::extraitPropre($texte, self::positionTerme($texte, $terme));
        if ($propre === null) {
            return ['', '', ''];
        }
        if ($terme !== '' && $propre['debut'] === 0) {
            return $extrait;
        }
        if ($terme !== '' && mb_strpos($propre['texte'], $terme) !== false) {
            $position = mb_strpos($propre['texte'], $terme);

            return [
                mb_substr($propre['texte'], 0, $position),
                $terme,
                mb_substr($propre['texte'], $position + mb_strlen($terme)),
            ];
        }
        $fenetre = $propre['texte'];
        $terme = $extrait[1];
        if ($terme !== '') {
            $position = mb_strpos($fenetre, $terme);
            if ($position !== false) {
                return [
                    mb_substr($fenetre, 0, $position),
                    $terme,
                    mb_substr($fenetre, $position + mb_strlen($terme)),
                ];
            }
        }

        return ['', '', $fenetre];
    }

    /**
     * Segments du TITRE pour le surlignage : les termes réellement cherchés sont marqués, le reste
     * rendu tel quel (échappé par le gabarit). Aucun texte ajouté.
     *
     * @param list<string> $termes
     * @return list<array{t:string, hit:bool}>
     */
    private static function titreSegments(string $titre, array $termes): array
    {
        $termes = array_values(array_filter($termes, static fn (string $t): bool => trim($t) !== ''));
        if ($titre === '' || $termes === []) {
            return [['t' => $titre, 'hit' => false]];
        }
        // Les termes les plus longs d'abord : « contrat maintenance » ne doit pas être coupé par
        // « contrat » seul.
        usort($termes, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $motif = '/(' . implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), $termes)) . ')/iu';
        $parts = preg_split($motif, $titre, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$titre];

        $segments = [];
        foreach ($parts as $partie) {
            $estTerme = false;
            foreach ($termes as $terme) {
                if (mb_strtolower($partie) === mb_strtolower($terme)) {
                    $estTerme = true;
                    break;
                }
            }
            $segments[] = ['t' => $partie, 'hit' => $estTerme];
        }

        return $segments;
    }

    /** Position (en caractères) du terme dans le texte, ou null s'il n'y est pas. */
    private static function positionTerme(string $texte, string $terme): ?int
    {
        if ($terme === '') {
            return null;
        }
        $position = mb_strpos($texte, $terme);

        return $position === false ? null : $position;
    }

    /** Texte du document lu dans son `.meta.json` (le dossier fait foi). */
    private function texteDocument(string $chemin): string
    {
        if ($this->racine === null) {
            return '';
        }
        try {
            $config = new Config($this->racine);
            $base = rtrim($config->chemin('STORAGE_ROOT', 'var/oracles/apercu/documents'), '/');
            $fichier = $base . '/' . ltrim($chemin, '/') . '.meta.json';
            if (!is_file($fichier)) {
                return '';
            }
            $meta = json_decode((string) file_get_contents($fichier), true);

            return is_array($meta) && is_string($meta['texte'] ?? null) ? $meta['texte'] : '';
        } catch (Throwable $e) {
            error_log('[GEDv2 recherche maquette] texte du document illisible : ' . $e->getMessage());

            return '';
        }
    }

    /**
     * @param list<mixed> $segments
     * @return array{0:string, 1:string, 2:string}|null
     */
    private static function segments(array $segments): ?array
    {
        $avant = '';
        $terme = '';
        $apres = '';
        $dansTerme = false;
        $fini = false;
        $liste = array_values(array_filter($segments, static fn (mixed $segment): bool => is_array($segment)));
        foreach ($liste as $index => $segment) {
            $texte = (string) ($segment['t'] ?? '');
            $trouve = ($segment['hit'] ?? false) === true;
            if ($fini) {
                // Après la première expression trouvée, le reste est du texte : les occurrences
                // suivantes ne se recollent pas au terme (sinon « contratmaintenancemaintenance »).
                $apres .= $texte;
                continue;
            }
            if ($trouve) {
                $terme .= $texte;
                $dansTerme = true;
                continue;
            }
            if (!$dansTerme) {
                $avant .= $texte;
                continue;
            }
            // Le lien court entre deux mots trouvés (« de », espaces, ponctuation) reste dans le
            // terme ; un texte long après une expression trouvée ouvre l'après.
            $prochainTrouve = false;
            for ($suivant = $index + 1; $suivant < count($liste); ++$suivant) {
                if (trim((string) ($liste[$suivant]['t'] ?? '')) === '') {
                    continue;
                }
                $prochainTrouve = ($liste[$suivant]['hit'] ?? false) === true;
                break;
            }
            if ($prochainTrouve && mb_strlen(trim($texte)) <= 12) {
                $terme .= $texte;
                continue;
            }
            $apres .= $texte;
            $fini = true;
        }
        if ($terme === '') {
            return null;
        }

        return [
            self::rognerFin(trim($avant), 90),
            trim(preg_replace('/\s+/u', ' ', $terme) ?? $terme),
            self::rognerDebut(trim($apres), 120),
        ];
    }

    private static function rognerFin(string $texte, int $maximum): string
    {
        if (mb_strlen($texte) <= $maximum) {
            return $texte;
        }

        return '… ' . ltrim(mb_substr($texte, -$maximum));
    }

    private static function rognerDebut(string $texte, int $maximum): string
    {
        if (mb_strlen($texte) <= $maximum) {
            return $texte;
        }

        return rtrim(mb_substr($texte, 0, $maximum)) . ' …';
    }

    /** Dossier réel du fichier, relatif au fonds (« 2026/Contrat »), sans le nom du fichier. */
    private static function dossierBrut(string $chemin): string
    {
        $chemin = trim(str_replace('\\', '/', $chemin), '/');
        if ($chemin === '') {
            return '';
        }
        $position = strrpos($chemin, '/');
        if ($position === false) {
            return '';
        }

        return substr($chemin, 0, $position);
    }

    /** Chemin de dossier lisible : « 2026/Contrat/x.pdf » → « Documents › 2026 › Contrat ». */
    private static function dossier(string $chemin): string
    {
        $parties = array_values(array_filter(
            explode('/', str_replace('\\', '/', trim($chemin, '/'))),
            static fn (string $partie): bool => $partie !== '',
        ));
        if ($parties === []) {
            return 'Documents';
        }
        if (count($parties) > 1) {
            array_pop($parties);
        }

        return 'Documents › ' . implode(' › ', $parties);
    }

    private static function date(string $date): string
    {
        $date = trim($date);
        if ($date === '') {
            return '—';
        }
        $horodatage = strtotime($date);

        return $horodatage === false ? $date : date('d.m.Y', $horodatage);
    }

    /**
     * Panne nommée, traçable, sans exposer le message brut du pilote (il peut contenir un chemin) :
     * une référence courte permet de retrouver l'entrée du journal.
     *
     * @return array{etape:string, cause:string, reference:string}
     */
    private static function erreurNommee(string $etape, Throwable $e): array
    {
        $cause = $e instanceof \PDOException
            ? 'la base de recherche est indisponible'
            : 'le moteur de recherche est momentanément indisponible';

        return [
            'etape' => $etape,
            'cause' => $cause,
            'reference' => substr(hash('sha256', $etape . $e->getMessage() . microtime()), 0, 10),
        ];
    }
}
