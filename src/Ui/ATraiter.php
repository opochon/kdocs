<?php

declare(strict_types=1);

namespace Ged\Ui;

use Ged\Base;
use Ged\Classement\Correspondances;
use Ged\Classement\Correspondance;
use Ged\Classement\Habitudes;
use Ged\Classement\PropositionDocument;
use Ged\Classement\Regles;
use Ged\Classement\Seuil;
use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\JournalAudit;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Nomenclature;
use PDO;
use Throwable;

/**
 * Adaptateur de l'écran /a-traiter : il lit le FONDS réel (dossier + index reconstructible) et les tables
 * d'ingestion, sans changer le gabarit (mêmes classes, mêmes data-testid). Il ne classe pas seul :
 *
 * - « Classés automatiquement / À contrôler » viennent des documents vivants du fonds (leur `statut`) ;
 *   « En cours de lecture » vient des travaux d'ingestion encore ouverts ;
 * - la file est celle des documents au statut `a_controler`, du plus ancien au plus récent ;
 * - « Classement proposé » affiche ce que le Classeur a écrit à l'ingestion (source IA/habitude/règle,
 *   raison, preuve) ;
 * - `valider()` est le SEUL geste qui écrit : la mise à jour du fonds passe par `Ged\Contrats\Depot`, et
 *   le choix humain enseigne l'habitude (`Ged\Classement\Habitudes`) — jamais un tri automatique.
 *
 * L'aperçu réel se construit depuis le chemin indexé (O(1) par pièce) : pas de parcours du fonds entier à
 * chaque rendu, le dossier « fait foi » étant déjà vérifié par la présence du fichier.
 */
final class ATraiter
{
    /** Libellés et classes CSS des sources de proposition (voir `public/assets/css/ged.css`). */
    private const SOURCES = ['ia' => 'IA', 'habitude' => 'Habitude', 'regle' => 'Règle', 'correspondance' => 'Règle',
        'apprentissage' => 'Apprentissage', 'regle+apprentissage' => 'Contenu + apprentissage', 'humain' => 'Humain'];

    /** Borne de la file affichée : la requête est paginée (LIMIT) et ne lit jamais plus que la file. */
    private const FILE_MAX = 1000;

    /**
     * Pastilles de filtre de l'écran, dans leur ordre d'affichage (source unique du serveur).
     * « Autres » ferme la liste des catégories de TYPE : factures + relevés + courriers + autres
     * couvrent toute la file (un document sans type connu n'est plus hors de tout filtre).
     */
    public const FILTRES = ['Tous', 'Factures', 'Relevés', 'Courriers', 'Confiance faible', 'Erreurs de lecture', 'Autres'];

    /**
     * Boutons de tri de la file (?tri=…) : clé d'URL => libellé. `anciens` est l'ordre historique de la
     * file (les plus anciennes d'abord, donc rien ne dort) ; il reste le défaut.
     */
    public const TRIS = [
        'anciens' => 'Plus anciennes',
        'recents' => 'Plus récentes',
        'confiance' => 'Moins sûres d’abord',
        'emetteur' => 'Émetteur A–Z',
    ];

    private readonly ?Depot $depot;
    private readonly ?Habitudes $habitudes;
    private readonly JournalAudit $audit;
    private readonly ?Correspondances $correspondances;

    /** Bilan d'import filtré (?import=N), posé par `donnees()` avant toute lecture de file. */
    private int $filtreImport = 0;

    /**
     * Filtre de pastille courant (?filtre=…), normalisé dans `donnees()`. Il ne s'applique qu'à
     * l'écran : le badge du rail et les compteurs de fond restent sur la file entière.
     */
    private string $filtre = 'Tous';

    /** Tri courant (?tri=…), normalisé dans `donnees()` : une clé inconnue retombe sur `anciens`. */
    private string $tri = 'anciens';

    /**
     * Liste des répertoires déjà lus pour la preuve de présence, le temps d'un rendu : une lecture
     * par dossier (appel système réel), jamais une réponse de stat/realpath mémorisée.
     * `null` = dossier illisible (on tranche alors par une ouverture réelle).
     *
     * @var array<string, array<string, true>|null>
     */
    private array $presenceDossiers = [];

    /**
     * Disponibilité des sources déclarées pour le rendu courant (id => bool), lue une fois.
     * Une source externe hors ligne ne doit jamais faire dater `absent_depuis` ses documents :
     * le montage perdu n'est pas une preuve de disparition.
     *
     * @var array<int, bool>|null
     */
    private ?array $disponibilitesSources = null;

    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo,
        ?Depot $depot = null,
        ?Habitudes $habitudes = null,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        ?JournalAudit $audit = null,
        ?Correspondances $correspondances = null,
    ) {
        $this->depot = $depot ?? ($pdo !== null ? new DepotFichiers($config) : null);
        $this->habitudes = $habitudes ?? ($pdo !== null ? new Habitudes($pdo) : null);
        $this->audit = $audit ?? new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
        $this->correspondances = $correspondances ?? ($pdo !== null ? new Correspondances($config) : null);
    }

    /** Construit l'écran depuis la racine du projet (la config vient de l'environnement). */
    public static function depuisRacine(?string $racine = null, ?int $compte = null, bool $administrateur = false): self
    {
        $config = new Config($racine ?? dirname(__DIR__, 2));

        return new self($config, Base::pdo($config), null, null, $compte, $administrateur);
    }

    /**
     * Données du gabarit `ecrans/a-traiter.twig` pour la query string de l'écran.
     *
     * @param array<string, mixed> $parametres
     *
     * @return array<string, mixed>
     */
    public function donnees(array $parametres, string $csrf): array
    {
        // « Vérifier les N » du bilan d'import ouvre la file FILTRÉE sur ce même import.
        $this->filtreImport = max(0, (int) ($parametres['import'] ?? 0));
        $this->filtre = self::normaliserFiltre($parametres['filtre'] ?? null);
        $tri = $parametres['tri'] ?? null;
        $this->tri = is_string($tri) && isset(self::TRIS[$tri]) ? $tri : 'anciens';
        // Le bilan se compte dans l'index (COUNT borné par statut), jamais en reparcourant le fonds.
        $auto = $this->compterValides();
        $base = $this->file();
        // Les comptes et le filtre partent de la MÊME file de base (ACL, import, présence déjà
        // appliqués) : une pastille annonce exactement le nombre de pièces que son clic affiche.
        $seuil = Seuil::depuis($this->config);
        $comptes = $this->compterFiltres($base, $seuil);
        $file = self::trier($this->appliquerFiltre($base, $seuil), $this->tri);

        $choisi = (int) ($parametres['doc'] ?? 0);
        $courant = null;
        foreach ($file as $ligne) {
            if ($ligne['id'] === $choisi) {
                $courant = $ligne;
                break;
            }
        }
        // Un lien /a-traiter?doc=… reste une adresse de pièce, pas seulement une position dans la
        // première tranche de la file. C'est important si l'index contient encore des entrées dont
        // le fichier a disparu : elles ne doivent ni masquer le document demandé ni envoyer une
        // retouche vers une autre pièce. Avec un filtre de pastille actif, l'aperçu suit en revanche
        // la liste filtrée (premier élément), jamais une pièce hors filtre.
        if ($this->filtre === 'Tous') {
            $courant ??= $choisi > 0 ? $this->ligneDuDocumentAControler($choisi) : null;
        }
        $courant ??= $file[0] ?? $this->courantVide();
        $enCours = $this->enCours();
        $fusion = [];
        $lotCourant = (int) ($courant['lot'] ?? 0);
        if ($courant['id'] > 0 && $lotCourant > 0) {
            foreach ($this->piecesDuLot($lotCourant, $file) as $candidate) {
                if ($candidate['id'] !== $courant['id'] && (int) ($candidate['lot'] ?? 0) === $lotCourant) {
                    $fusion[] = ['id' => $candidate['id'], 'titre' => $candidate['titre']];
                }
            }
        }
        $refusLot = json_decode((string) ($parametres['lot_refus'] ?? '{}'), true);

        return [
            'bilan' => [
                'auto' => $auto,
                'a_controler' => count($file),
                'en_cours' => $enCours['en_cours'],
                'seuil' => $this->seuilPourcent(),
                'lots' => $enCours['lots'],
            ],
            'file' => $file,
            'courant' => $courant,
            'types' => $this->types($courant['type']),
            'csrf' => $csrf,
            'fusion' => $fusion,
            'etiquettes_connues' => $this->etiquettesConnues(),
            'motif_suggere' => \Ged\Classement\ReglesCorrection::motifSuggere(
                implode("\n", (array) ($courant['texte'] ?? [])),
                (string) ($courant['emetteur'] ?? ''),
                (string) (($courant['suggestions_par_champ']['type']['valeur'] ?? '') ?: ($courant['type'] ?? '')),
                $this->types((string) ($courant['type'] ?? '')),
            ),
            'lotValide' => max(0, (int) ($parametres['lot_valide'] ?? 0)),
            'lotRefus' => is_array($refusLot) ? $refusLot : [],
            'filtre_import' => $this->filtreImport,
            'filtre' => $this->filtre,
            'tri' => $this->tri,
            'comptes_filtres' => $comptes,
        ];
    }

    /**
     * Le geste HUMAIN de validation : met à jour le document via le dépôt (statut `valide`, rangement
     * recalculé, trace), puis enseigne le choix à l'habitude de l'émetteur. Seul ce chemin enseigne.
     *
     * @param array<string, mixed> $champs
     */
    public function valider(int $id, array $champs, string $auteur): void
    {
        if ($this->depot === null) {
            throw new \RuntimeException('validation impossible : le dépôt du fonds est indisponible');
        }
        $fiche = $this->depot->fiche($id);
        if ($fiche === null) {
            throw new \RuntimeException("document $id introuvable dans l'index");
        }
        // La suggestion AVANT correction : c'est elle qui permet de ne créer une règle que si
        // l'utilisateur a réellement changé une valeur.
        $avantCorrection = PropositionDocument::depuisLigne($fiche);
        $metaAvant = is_array($fiche['meta'] ?? null) ? $fiche['meta']
            : (is_string($fiche['meta'] ?? null) ? (json_decode((string) $fiche['meta'], true) ?: []) : []);

        // Sans proposition, le type part vide : la validation au clavier ne doit JAMAIS ranger un faux type.
        $type = $this->champ($champs['type'] ?? null);
        if ($type === null) {
            throw new \RuntimeException('type requis : choisissez un type avant de valider');
        }
        // Seuil d'Olivier : une pièce sans émetteur ou sans date n'est jamais validable, même si le
        // Classeur a proposé un type. Le refus est nommé, côté service comme côté écran.
        // Garde-fou (lot v4-coherence) : une pièce sans date ni émetteur ne se valide pas par accident.
        // L'humain peut l'assumer EXPLICITEMENT ; le choix est inscrit au dossier et tracé au journal.
        $date = $this->dateIso($champs['date'] ?? null);
        $emetteur = $this->champ($champs['emetteur'] ?? null);
        $emetteurSaisi = $emetteur ?? '';
        $emetteurAvant = trim((string) $avantCorrection['emetteur']);
        $emetteurCorrige = $emetteur !== null && $emetteur !== $emetteurAvant;
        // Sans correction humaine, l'émetteur proposé passe par le canon du registre puis par la
        // forme d'affichage stable (casse lisible, forme sociale conservée, ponctuation normalisée).
        // Une correction humaine, elle, est respectée telle quelle puis inscrite comme canon.
        $emetteurCanonise = false;
        if ($emetteur !== null && !$emetteurCorrige) {
            try {
                $emetteur = (new \Ged\Socle\Emetteurs($this->config))->resoudre($emetteur);
            } catch (Throwable) {
                // Registre illisible : la canonisation d'affichage reste appliquée ci-dessous.
            }
            $canonique = Regles::nomEmetteurCanonique($emetteur);
            if ($canonique !== '' && $canonique !== $emetteur) {
                $emetteur = $canonique;
                $emetteurCanonise = true;
            }
        }
        $sansDate = $this->drapeau($champs['sans_date'] ?? null);
        $emetteurInconnu = $this->drapeau($champs['emetteur_inconnu'] ?? null);
        $dossier = $this->champ($champs['dossier'] ?? null);
        $refus = [];
        if ($date === null && !$sansDate) {
            $refus[] = 'date requise : saisissez la date du document ou cochez « sans date »';
        }
        if ($emetteur === null && !$emetteurInconnu) {
            $refus[] = 'émetteur requis : saisissez l’émetteur ou cochez « émetteur inconnu »';
        }
        if ($refus !== []) {
            throw new \RuntimeException('validation refusée — ' . implode(' ; ', $refus));
        }
        // Dossier de rangement : seule une correction SAISIE l'emporte ; sinon le dépôt recalcule le
        // rangement (année/type/émetteur corrigés), jamais figé sur l'emplacement d'arrivée.
        $dossierSaisi = $this->champ($champs['dossier'] ?? null);
        $dossierSuitCanon = false;
        // Un dossier qui n'était que le dossier DÉRIVÉ de l'ancienne lecture (même casse/ponctuation)
        // suit le canon de l'émetteur : la pièce est rangée sous le nom stable, sans être une
        // correction humaine du dossier.
        if ($dossierSaisi !== null && $emetteur !== null && $emetteurCanonise) {
            $dossierAvant = $this->dossierAvant($fiche);
            $saisiPropre = trim(str_replace('\\', '/', $dossierSaisi), '/');
            $proposePropre = trim((string) $avantCorrection['dossier'], '/');
            $estDerive = $saisiPropre !== '' && ($saisiPropre === $dossierAvant
                || (trim((string) ($metaAvant['dossier'] ?? '')) === '' && $saisiPropre === $proposePropre));
            if ($estDerive) {
                $dossierSaisi = $this->dossierDerive([
                    'type' => $type, 'emetteur' => $emetteur, 'date' => $date,
                ], (string) ($fiche['chemin_relatif'] ?? 'document.pdf'));
                $dossier = $dossierSaisi;
                $dossierSuitCanon = true;
            }
        }
        $dossierLisible = $dossierSaisi ?? dirname((string) ($fiche['chemin_relatif'] ?? ''));

        // Une validation qui ne fournit pas d'étiquettes ne les EFFACE pas : l'écran de validation
        // ne gère pas les étiquettes. Sans cette règle, chaque validation produisait des règles
        // « retirer » pour des étiquettes que personne n'avait retirées.
        $etiquettes = array_key_exists('etiquettes', $champs)
            ? $this->etiquettes($champs['etiquettes'])
            : $this->etiquettes($metaAvant['etiquettes'] ?? null);

        $meta = [
            'titre' => $this->champ($champs['titre'] ?? null) ?? (string) ($fiche['titre'] ?? $fiche['nom'] ?? ''),
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $date,
            'montant' => is_numeric($champs['montant'] ?? null) ? (float) $champs['montant'] : null,
            'etiquettes' => $etiquettes,
            'statut' => 'valide',
            'classement' => [
                'source' => 'humain', 'confiance' => 1.0, 'preuve' => 'validation humaine',
                'auteur' => $auteur, 'le' => date('c'),
                // La justification de la proposition reste attachée à la pièce : on ne réécrit pas
                // l'histoire du classement en validant.
                'justifications' => is_array($fiche['meta']['classement']['justifications'] ?? null)
                    ? $fiche['meta']['classement']['justifications'] : [],
            ],
        ];
        // Le dossier n'est imposé QUE si l'utilisateur l'a réellement changé. Sinon le dépôt le
        // recalcule depuis le type, l'émetteur et la date : changer le type ne range jamais la pièce
        // dans l'ancien dossier.
        $dossierNormalise = $dossier !== null ? trim(str_replace('\\', '/', $dossier), '/') : '';
        $dossierSuggere = trim((string) $avantCorrection['dossier'], '/');
        $dossierCorrige = !$dossierSuitCanon && $dossierNormalise !== '' && $dossierNormalise !== $dossierSuggere;
        if ($dossierCorrige) {
            $meta['dossier'] = $dossierNormalise;
        }

        // Exceptions EXPLICITES : « sans date » / « émetteur inconnu ». Elles vivent dans le
        // `.meta.json` (le dossier fait foi) pour que les seuils de production puissent les exclure
        // d'une mesure, sans jamais confondre un oubli avec un choix assumé.
        $exceptions = [];
        if ($date === null && $sansDate) {
            $exceptions[] = ['champ' => 'date', 'motif' => 'sans_date', 'auteur' => $auteur, 'le' => gmdate(DATE_ATOM)];
        }
        if ($emetteur === null && $emetteurInconnu) {
            $exceptions[] = ['champ' => 'emetteur', 'motif' => 'emetteur_inconnu', 'auteur' => $auteur, 'le' => gmdate(DATE_ATOM)];
        }
        if ($exceptions !== []) {
            $existantes = is_array($fiche['meta']['exceptions_validation'] ?? null) ? $fiche['meta']['exceptions_validation'] : [];
            $meta['exceptions_validation'] = array_values(array_merge($existantes, $exceptions));
        }

        // Dossier corrigé par l'humain : inscrit au dossier, le rangement le suit (même source unique).
        // Sans saisie, aucune clé `dossier` n'est posée : le dépôt range selon le type/émetteur corrigés.
        if ($dossierSaisi !== null) {
            $meta['dossier'] = $dossierSaisi;
            // Une validation dans À traiter peut viser un dossier corrigé ou ré-proposé après une
            // règle : la pièce suit ce dossier dès la validation, même en mode « sur place » —
            // sinon la correction resterait sans effet sur la pièce elle-même.
            $dossierVise = trim(str_replace('\\', '/', $dossierSaisi), '/');
            if ($dossierVise !== '' && $dossierVise !== $this->dossierAvant($fiche)) {
                $meta['suivre_rangement'] = true;
            }
        }

        $this->depot->mettreAJour($id, $meta, $auteur, $this->compte, $this->administrateur);

        // RÈGLE MOTEUR (18.12.2026) : le déclencheur de workflow n'est évalué qu'une fois le classement
        // VALIDÉ. Une pièce encore `a_controler` ne démarre rien ; ici elle devient `valide`, le moteur
        // reçoit l'évènement de dépôt et démarre les circuits dont le type correspond (ou reprend une
        // instance historique laissée en `attente_classement`). Ne lève jamais : la validation est acquise.
        if ($this->pdo !== null) {
            try {
                \Ged\Workflows\Ecouteur::prevenir(
                    $this->config,
                    'document_depose',
                    $id,
                    $meta + ['id' => $id],
                    $auteur,
                    $this->compte,
                    $this->administrateur,
                );
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 validation] déclencheur de workflow non évalué pour %d : %s', $id, $e->getMessage()));
            }
        }

        // Correction => règle explicite (lot v5-suggestion-regles). La règle n'est créée QUE si
        // l'utilisateur a coché « Retenir comme règle » ET qu'une valeur de la suggestion a changé.
        // Les habitudes et l'apprentissage continuent d'être alimentés plus bas, comme avant.
        $correctionRetenue = $this->drapeau($champs['retenir_regle'] ?? null)
            || (string) ($champs['portee'] ?? 'document') === 'emetteur';
        if ($this->drapeau($champs['retenir_regle'] ?? null)) {
            try {
                $avant = [
                    'type' => (string) $avantCorrection['type'],
                    'dossier' => (string) $avantCorrection['dossier'],
                    'etiquettes' => $this->etiquettes($metaAvant['etiquettes'] ?? null),
                ];
                $apres = [
                    'type' => (string) $meta['type'],
                    'dossier' => $dossierCorrige ? $dossierNormalise : (string) $avantCorrection['dossier'],
                    'etiquettes' => $this->etiquettes($meta['etiquettes']),
                ];
                $texte = is_array($metaAvant['texte'] ?? null)
                    ? implode("\n", array_map('strval', (array) $metaAvant['texte']))
                    : (string) ($metaAvant['texte'] ?? '');
                $regles = (new \Ged\Classement\Corrections($this->config))->retenir(
                    $texte,
                    (string) ($meta['emetteur'] ?? ''),
                    $avant,
                    $apres,
                    isset($champs['regle_motif']) ? (string) $champs['regle_motif'] : null,
                    $auteur,
                    (string) ($metaAvant['emetteur'] ?? ''),
                );
            } catch (Throwable $e) {
                // La validation reste acquise ; la cause de la règle non créée est nommée.
                error_log(sprintf('[GEDv2 règles] correction du document %d non transformée en règle : %s',
                    $id, $e->getMessage()));
            }
        }

        // La trace est écrite APRÈS l'écriture réussie : une exception refusée par le dépôt n'est pas
        // journalisée comme un choix accepté. Une panne du journal ne défait pas la validation ; elle
        // est nommée dans le journal d'erreurs PHP, jamais avalée.
        foreach ($exceptions as $exception) {
            try {
                $this->audit->ajouter('validation_exception', $auteur, [
                    'objet' => 'document:' . $id, 'document' => $id,
                    'champ' => $exception['champ'], 'motif' => $exception['motif'],
                ]);
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 validation] exception « %s » du document %d non journalisée : %s',
                    (string) $exception['champ'], $id, $e->getMessage()));
            }
        }

        $emetteur = (string) ($meta['emetteur'] ?? '');
        $type = (string) $meta['type'];   // posé juste au-dessus (type requis vérifié) : toujours présent
        // Portée explicite : « ce document et les prochains de <émetteur> » écrit une règle dans les
        // métadonnées. Un choix « ce document seulement » n'écrit aucune règle.
        if (($champs['portee'] ?? 'document') === 'emetteur') {
            $this->enregistrerPortee($fiche, $meta, $emetteur, $auteur);
        }
        // Les pièces encore dans « À traiter » sont ré-proposées sans être rangées ni déplacées.
        // Ce passage vient APRÈS l'enregistrement de la portée : sinon la règle générale
        // « prochains documents de l'émetteur » n'existe pas encore et les autres pièces ne
        // reçoivent que la règle propre au numéro corrigé.
        if ($correctionRetenue && $this->pdo !== null) {
            (new \Ged\Classement\Reproposition($this->config, $this->pdo))
                ->appliquerAuxAControler($auteur, $id);
        }
        if ($this->habitudes !== null && $emetteur !== '' && $type !== '') {
            $this->habitudes->retenirChoix($emetteur, Habitudes::CHAMP_TYPE, $type, (string) $id);
            // Le dossier choisi par l'humain est aussi une habitude : il ne sert pas à valider seul,
            // mais il explique et guide les propositions suivantes du même émetteur.
            if ($dossierLisible !== '' && $dossierLisible !== '.' && $dossierLisible !== $this->dossierAvant($fiche)) {
                $this->habitudes->retenirChoix($emetteur, Habitudes::CHAMP_DOSSIER, $dossierLisible, (string) $id);
            }
        }
        // L'émetteur VALIDÉ devient un correspondant appris, même sans type : c'est la mémoire qui
        // reconnaît la société dans les pièces suivantes (même mécanisme que Paperless). Quand
        // l'humain a CORRIGÉ le nom, la clé apprise est l'ANCIENNE lecture et la valeur le nom
        // corrigé : c'est ce couple qui permet de retrouver « ASSURANCES DU RIVAGE FICTIF SA » dans
        // la pièce suivante et de la classer sous « Rivage Assurances SA » (constat 6). Apprendre
        // seulement le nom corrigé ne pouvait jamais reconnaître l'ancienne lecture.
        if ($this->habitudes !== null && $emetteur !== '') {
            $emetteurLu = trim($avantCorrection['emetteur']);
            $cle = $emetteurLu !== '' && Regles::normaliser($emetteurLu) !== Regles::normaliser($emetteur)
                ? $emetteurLu : $emetteur;
            $this->habitudes->retenirChoix($cle, Habitudes::CHAMP_EMETTEUR, $emetteur, (string) $id);
        }
        // Validation humaine : le référentiel d'émetteurs apprend le nom retenu et sa variante. Une
        // correction ou une canonisation d'affichage fait foi sur le libellé ; une validation sans
        // changement ne réécrit pas un canon déjà établi par une règle apprise.
        if ($emetteur !== '') {
            try {
                $priorite = ($emetteurCorrige || $emetteurCanonise) ? 'humain' : 'lecture';
                $variante = $emetteurSaisi !== '' ? $emetteurSaisi : $emetteur;
                (new \Ged\Socle\Emetteurs($this->config))->assurer($emetteur, $variante, $priorite);
            } catch (Throwable $e) {
                error_log('référentiel émetteurs : inscription non faite — ' . $e->getMessage());
            }
        }
    }

    /** @param array<string, mixed> $meta */
    private function dossierDerive(array $meta, string $cheminActuel): string
    {
        $prevu = \Ged\Classement\Reclassement::cheminPrevu($meta, $cheminActuel);
        $dossier = dirname($prevu);

        return $dossier === '.' ? '' : $dossier;
    }

    /**
     * Portée « ce document et les prochains de <émetteur> » : les champs RÉELLEMENT corrigés
     * deviennent des correspondances explicites, visibles et modifiables dans Métadonnées. Aucune
     * règle n'est créée pour une valeur inchangée ; une règle existante est remplacée, pas dupliquée.
     *
     * @param array<string, mixed> $fiche
     * @param array<string, mixed> $meta
     */
    private function enregistrerPortee(array $fiche, array $meta, string $emetteur, string $auteur): void
    {
        if ($this->correspondances === null || $emetteur === '') {
            return;
        }
        $avant = is_array($fiche['meta'] ?? null) ? $fiche['meta'] : [];
        foreach (['type', 'dossier'] as $champ) {
            $ancienne = trim((string) ($avant[$champ] ?? ''));
            $nouvelle = trim((string) ($meta[$champ] ?? ''));
            if ($champ === 'dossier' && $ancienne === '') {
                $ancienne = $this->dossierAvant($fiche);
            }
            if ($nouvelle === '' || $nouvelle === $ancienne) {
                continue;
            }
            // Même règle que la correction : une seule règle par émetteur et par champ, fusionnée
            // avec la règle existante (apprise ou déjà corrigée), pas un doublon. Une règle créée
            // par la seule portée garde le libellé de l'émetteur dans `motif` (contrat historique
            // de l'écran) ; quand une règle existe déjà pour cet émetteur, son motif est conservé
            // vide pour ne pas coller la règle à un texte de pièce.
            $motif = $this->regleExistePourEmetteur($champ, $emetteur) ? '' : $emetteur;
            $this->correspondances->fusionner([
                'champ' => $champ,
                'algorithme' => Correspondance::LITTERAL,
                'motif' => $motif,
                'valeur' => $nouvelle,
                'insensible' => true,
                'emetteur' => $emetteur,
                'action' => Correspondances::AJOUTER,
                'auteur' => $auteur,
                'cree_le' => gmdate(DATE_ATOM),
            ], $auteur);
        }
    }

    private function regleExistePourEmetteur(string $champ, string $emetteur): bool
    {
        if ($this->correspondances === null) {
            return false;
        }
        foreach ($this->correspondances->regles() as $regle) {
            if ((string) $regle['champ'] !== $champ) {
                continue;
            }
            $condition = trim((string) $regle['emetteur']);
            if ($condition === '') {
                continue;
            }
            if (\Ged\Classement\Regles::normaliser($condition) === \Ged\Classement\Regles::normaliser($emetteur)
                || \Ged\Classement\Regles::emetteursCorrespondent($condition, $emetteur)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $fiche */
    private function dossierAvant(array $fiche): string
    {
        $dossier = dirname((string) ($fiche['chemin_relatif'] ?? ''));

        return $dossier === '.' ? '' : $dossier;
    }

    /**
     * Validation de lot : les pièces complètes empruntent le même chemin que la validation unitaire.
     * Un refus (proposition incomplète, droits de dépôt manquants sur l'arrivée) est COMPTÉ dans les
     * refus avec sa raison, jamais un abandon muet du lot.
     *
     * @param array<mixed> $ids identifiants demandés (coercés en int)
     * @return array{valides: list<int>, refuses: array<int, string>}
     */
    public function validerPropositions(array $ids, string $auteur): array
    {
        $parId = [];
        foreach ($this->file() as $piece) {
            $parId[(int) $piece['id']] = $piece;
        }
        $valides = [];
        $refuses = [];
        foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
            $piece = $parId[$id] ?? null;
            if ($piece === null) { $refuses[$id] = 'pièce absente de la file'; continue; }
            $manques = [];
            if (trim((string) $piece['type']) === '') $manques[] = 'type';
            if (trim((string) $piece['emetteur']) === '') $manques[] = 'émetteur';
            if ($this->dateIso($piece['date']) === null) $manques[] = 'date';
            if ($manques !== []) { $refuses[$id] = 'proposition incomplète : ' . implode(', ', $manques); continue; }
            try {
                $this->valider($id, ['type' => $piece['type'], 'emetteur' => $piece['emetteur'], 'titre' => $piece['titre'],
                    'date' => $piece['date'], 'montant' => $piece['montant'], 'etiquettes' => $piece['etiquettes']], $auteur);
            } catch (\RuntimeException $e) {
                // Refus métier (proposition invalide, droits de dépôt manquants sur l'arrivée) : le document
                // est compté avec sa raison, le lot continue. Une erreur de programmation, elle, remonte.
                $refuses[$id] = mb_substr($e->getMessage(), 0, 512);
                continue;
            }
            $valides[] = $id;
        }

        return ['valides' => $valides, 'refuses' => $refuses];
    }

    /** Identifiant du document qui suit celui-ci dans la file (recalculée après validation), ou null. */
    public function suivant(int $id, string $tri = 'anciens'): ?int
    {
        $ids = [];
        foreach (self::trier($this->file(), isset(self::TRIS[$tri]) ? $tri : 'anciens') as $ligne) {
            $ids[] = $ligne['id'];
        }
        $rang = array_search($id, $ids, true);
        if ($rang === false) {
            return $ids[0] ?? null;
        }

        return $ids[$rang + 1] ?? null;
    }

    /** Compteur de la file réelle de CE fonds : la source unique du badge « À traiter » du rail. */
    public function compterAControler(): int
    {
        return count($this->docsAControler());
    }

    /**
     * Identifiants de la file réelle (pièces `a_controler` vivantes, ACL du compte appliquée) :
     * le badge « À traiter » en a besoin pour compter UNE fois une pièce qui attend aussi une étape
     * de workflow.
     *
     * @return list<int>
     */
    public function idsAControler(): array
    {
        return array_map(static fn (array $doc): int => (int) $doc['id'], $this->docsAControler());
    }

    /** @return list<array<string, mixed>> */
    private function file(): array
    {
        return array_map(fn (array $doc): array => $this->ligne($doc), $this->docsAControler());
    }

    /**
     * La file telle que l'écran « À traiter » la compte (mêmes pièces vivantes, même ACL, même ordre
     * « plus anciennes d'abord ») pour le bloc compact de l'accueil : le nombre annoncé est celui de
     * la file entière, les lignes en sont les premières. Une seule lecture, un seul compte.
     *
     * @return array{total:int, ids:list<int>, lignes:list<array<string, mixed>>}
     */
    public function resumeFile(): array
    {
        $file = $this->file();

        return [
            'total' => count($file),
            'ids' => array_map(static fn (array $piece): int => (int) $piece['id'], $file),
            'lignes' => $file,
        ];
    }

    /**
     * État LÉGER de la file, pour le sondage de l'écran : des compteurs et les identifiants présents,
     * jamais le HTML ni le contenu des pièces. Le rendu coûte le même travail borné que la file.
     *
     * @return array{a_controler:int, auto:int, en_cours:int, lots:int, fichiers:list<int>}
     */
    public function etat(): array
    {
        $file = $this->file();
        $enCours = $this->enCours();

        return [
            'a_controler' => count($file),
            'auto' => $this->compterValides(),
            'en_cours' => $enCours['en_cours'],
            'lots' => $enCours['lots'],
            'fichiers' => array_map(static fn (array $piece): int => (int) $piece['id'], $file),
        ];
    }

    /**
     * La file des documents `a_controler`, lue par une requête indexée et bornée : le travail est
     * proportionnel à la FILE, jamais à la taille du fonds. Une ligne dont le fichier a disparu est
     * ignorée (le dossier fait foi) ; l'ordre reste celui de l'écran (plus ancien d'abord).
     *
     * @return list<array{id:int, absolu:string, ligne:array<string, mixed>, meta:array<string, mixed>}>
     */
    private function docsAControler(): array
    {
        // La preuve de présence est refaite à CHAQUE rendu : une liste de dossier lue pour le rendu
        // précédent ne peut pas faire entrer un fichier supprimé entre-temps.
        $this->presenceDossiers = [];
        $this->disponibilitesSources = null;
        if ($this->depot === null) {
            return [];
        }
        try {
            if ($this->depot instanceof DepotFichiers) {
                return $this->documentsAControlerVivants();
            }
            $lignes = array_values(array_filter($this->depot->lister(), static fn (array $ligne): bool =>
                    ($ligne['statut'] ?? 'a_controler') === 'a_controler'
                    && ($ligne['supprime_le'] ?? null) === null && ($ligne['absent_depuis'] ?? null) === null));
        } catch (Throwable) {
            // Base muette (table absente, liaison perdue) : l'écran reste lisible, jamais un 500 muet.
            return [];
        }

        $docs = [];
        foreach ($lignes as $ligne) {
            $document = $this->documentDepuisLigne($ligne);
            if ($document !== null) {
                $docs[] = $document;
            }
        }
        usort($docs, static function (array $a, array $b): int {
            return [self::cleDate($a), $a['id']] <=> [self::cleDate($b), $b['id']];
        });

        return $docs;
    }

    /**
     * Lit la file par tranches indexées. `absent_depuis` écarte les absents connus AVANT la limite ;
     * une ligne devenue orpheline entre l'indexation et ce rendu est encore refusée par la preuve disque
     * puis remplacée par la tranche suivante. Une file vivante ne peut donc pas être masquée.
     *
     * @return list<array{id:int, absolu:string, ligne:array<string, mixed>, meta:array<string, mixed>}>
     */
    private function documentsAControlerVivants(): array
    {
        $documents = [];
        $apresId = 0;
        do {
            $tranche = $this->trancheAControler($apresId);
            foreach ($tranche as $ligne) {
                $document = $this->documentDepuisLigne($ligne);
                if ($document !== null) {
                    $documents[] = $document;
                    if (count($documents) === self::FILE_MAX) {
                        break 2;
                    }
                }
            }
            if ($tranche !== []) {
                // Curseur par identifiant : les orphelins rencontrés viennent de recevoir
                // `absent_depuis`, donc un OFFSET serait décalé par les lignes qui sortent de la
                // requête. Le curseur ne dépend pas de ce que l'on vient de dater.
                $apresId = (int) $tranche[count($tranche) - 1]['id'];
            }
        } while (count($tranche) === self::FILE_MAX);

        usort($documents, static function (array $a, array $b): int {
            return [self::cleDate($a), $a['id']] <=> [self::cleDate($b), $b['id']];
        });

        return $documents;
    }

    /**
     * Une tranche de la file « à contrôler », lue DANS la requête par statut ET par le périmètre ACL du
     * compte (V2-13, point B3) : jamais une ligne hors droits, jamais un filtrage après coup. Le compte
     * synthétique des oracles (id nul) garde la lecture historique par statut.
     *
     * @return list<array<string, mixed>>
     */
    private function trancheAControler(int $apresId): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $where = "d.statut = 'a_controler' AND d.supprime_le IS NULL AND d.absent_depuis IS NULL AND d.id > ?";
        $params = [$apresId];
        if ($this->filtreImport > 0) {
            $where .= " AND JSON_UNQUOTE(JSON_EXTRACT(d.meta, '$.origine.import')) = ?";
            $params[] = (string) $this->filtreImport;
        }
        [$acl, $aclParams] = $this->clauseAcl();
        if ($acl !== null) {
            $where .= ' AND ' . $acl;
            $params = [...$params, ...$aclParams];
        }
        $sql = 'SELECT * FROM documents d WHERE ' . $where;
        $sql .= ' ORDER BY d.id ASC LIMIT ?';
        $params[] = self::FILE_MAX;
        $requete = $this->pdo->prepare($sql);
        // LIMIT lié en entier : les préparés émulés citeraient un entier passé par execute() comme une
        // chaîne (« LIMIT '50' »), refusé par MariaDB.
        foreach ($params as $rang => $valeur) {
            $requete->bindValue($rang + 1, $valeur, is_int($valeur) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $requete->execute();

        return $requete->fetchAll();
    }

    /**
     * Le périmètre ACL du lecteur, posé DANS chaque requête de liste, ET l'exclusion des dossiers de
     * réception (masqués pour tous, administrateur compris). Compte synthétique (id nul) et
     * administrateur gardent leur comportement ACL ; tout autre compte ne lit que ses dossiers.
     *
     * @return array{0:?string, 1:list<mixed>}
     */
    private function clauseAcl(): array
    {
        $clauses = [];
        $params = [];
        if (!$this->administrateur && $this->compte !== null && $this->compte > 0) {
            [$acl, $aclParams] = DroitsDossiers::predicatLecture('d', $this->compte);
            $clauses[] = $acl;
            $params = [...$params, ...$aclParams];
        }
        [$reception, $receptionParams] = (new \Ged\DepotFileserver\DossiersReception($this->config))
            ->clauseSqlPositionnelle('d');
        if ($reception !== null) {
            $clauses[] = $reception;
            $params = [...$params, ...$receptionParams];
        }

        return [$clauses === [] ? null : implode(' AND ', $clauses), $params];
    }

    /**
     * Résout une pièce explicitement demandée, avec la même preuve disque que la file. La limite de
     * la liste ne peut donc jamais changer la cible d'un geste d'édition.
     *
     * @return array<string, mixed>|null
     */
    private function ligneDuDocumentAControler(int $id): ?array
    {
        if ($this->depot === null || $id < 1) {
            return null;
        }
        try {
            $ligne = $this->depot->fiche($id);
        } catch (Throwable) {
            return null;
        }
        if ($ligne === null || ($ligne['statut'] ?? '') !== 'a_controler' || ($ligne['supprime_le'] ?? null) !== null) {
            return null;
        }
        if ((new \Ged\DepotFileserver\DossiersReception($this->config))->estMasque((string) ($ligne['chemin_relatif'] ?? ''))) {
            return null;
        }
        $document = $this->documentDepuisLigne($ligne);

        return $document === null ? null : $this->ligne($document);
    }

    /**
     * Les pièces sœurs sont cherchées par leur lot afin que fusionner reste disponible après une
     * scission, même lorsqu'une tranche de file est précédée par des index sans fichier.
     *
     * @param list<array<string, mixed>> $file
     * @return list<array<string, mixed>>
     */
    private function piecesDuLot(int $lot, array $file): array
    {
        /** @var array<int, array<string, mixed>> $pieces clés = identifiants de documents, pas une liste */
        $pieces = $file;
        if ($this->pdo === null || $lot < 1) {
            return $pieces;
        }
        try {
            $where = "d.supprime_le IS NULL AND d.statut = 'a_controler'"
                . " AND JSON_UNQUOTE(JSON_EXTRACT(d.meta, '$.origine.lot')) = ?";
            $params = [(string) $lot];
            [$acl, $aclParams] = $this->clauseAcl();
            if ($acl !== null) {
                $where .= ' AND ' . $acl;
                $params = [...$params, ...$aclParams];
            }
            $requete = $this->pdo->prepare('SELECT * FROM documents d WHERE ' . $where . ' ORDER BY d.id ASC');
            $requete->execute($params);
            foreach ($requete->fetchAll() as $ligne) {
                $document = $this->documentDepuisLigne($ligne);
                if ($document === null) {
                    continue;
                }
                $piece = $this->ligne($document);
                $pieces[(int) $piece['id']] = $piece;
            }
        } catch (Throwable) {
            // La file déjà résolue reste utilisable si une base ancienne ne sait pas lire le JSON.
        }

        return array_values($pieces);
    }

    /**
     * @param array<string, mixed> $ligne
     * @return array{id:int, absolu:string, ligne:array<string, mixed>, meta:array<string, mixed>}|null
     */
    private function documentDepuisLigne(array $ligne): ?array
    {
        if ($this->depot === null) {
            return null;
        }
        $relatif = str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? ''));
        if ($relatif === '' || str_contains($relatif, '..')) {
            return null;
        }
        if (!$this->sourceDisponible($ligne)) {
            // Source externe hors ligne : le montage perdu n'est pas une preuve que le fichier a
            // disparu. On ne l'affiche pas et on ne pose JAMAIS absent_depuis.
            return null;
        }
        if ((new \Ged\DepotFileserver\DossiersReception($this->config))->estMasque($relatif)) {
            return null;
        }
        try {
            // Le chemin relatif d'un document se résout dans la racine de SA source, pas dans le
            // fonds par défaut : ouvrir /a-traiter sur une source externe (source_id > 1) marquait
            // sinon toutes ses pièces absentes faute de les trouver sous STORAGE_ROOT.
            $absolu = $this->depot instanceof DepotFichiers
                ? $this->depot->cheminAbsoluDeLigne($ligne, $relatif)
                : $this->depot->cheminAbsolu($relatif);
        } catch (Throwable) {
            return null;
        }
        if (!$this->fichierVivant($absolu)) {
            // Le dossier fait foi : la ligne d'index n'est ni supprimée ni comptée, elle est DATÉE
            // absente. Le drapeau est posé une seule fois et journalisé (UPDATE, zéro suppression).
            $this->marquerAbsent($ligne, $absolu);

            return null;
        }
        $meta = is_string($ligne['meta'] ?? null) ? (json_decode((string) $ligne['meta'], true) ?: []) : (array) ($ligne['meta'] ?? []);

        return ['id' => (int) $ligne['id'], 'absolu' => $absolu, 'ligne' => $ligne, 'meta' => $meta];
    }

    /**
     * Pose `absent_depuis` sur une ligne d'index dont le fichier n'est plus là : un UPDATE, JAMAIS une
     * suppression. Le drapeau n'est posé que si l'absence est certaine (le dossier a pu être listé,
     * ou il n'existe plus) : un dossier illisible n'est pas une preuve de disparition. Le chemin est
     * vérifié en même temps que l'identifiant pour ne jamais dater la ligne d'une autre pièce.
     *
     * @param array<string, mixed> $ligne
     */
    private function marquerAbsent(array $ligne, string $absolu): void
    {
        $id = (int) ($ligne['id'] ?? 0);
        $relatif = str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? ''));
        if ($id < 1 || $relatif === '' || $this->pdo === null) {
            return;
        }
        $dossier = str_replace('\\', '/', dirname($absolu));
        if (!array_key_exists($dossier, $this->presenceDossiers)) {
            $this->presenceDossiers[$dossier] = $this->lireDossier($dossier);
        }
        $liste = $this->presenceDossiers[$dossier];
        if ($liste === null && is_dir($dossier)) {
            return;   // lecture du dossier impossible : absence non prouvée, aucune écriture
        }

        try {
            $requete = $this->pdo->prepare('UPDATE documents SET absent_depuis = NOW()'
                . ' WHERE id = ? AND chemin_relatif = ? AND absent_depuis IS NULL AND supprime_le IS NULL');
            $requete->execute([$id, $relatif]);
            if ($requete->rowCount() < 1) {
                return;   // déjà datée, ou ligne d'un autre chemin : rien à journaliser
            }
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 à traiter] drapeau absent non posé sur %d : %s', $id, $e->getMessage()));

            return;
        }

        // Journal d'audit en ajout seul : l'absence constatée est traçable, la donnée reste en place.
        try {
            $journal = $this->config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
            (new JournalAudit($journal))->ajouter('document_absent', 'systeme', [
                'objet' => 'document:' . $id,
                'chemin' => $relatif,
                'cause' => 'fichier absent du fonds, constaté à la lecture de la file',
            ]);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 audit] absence de %d non journalisée : %s', $id, $e->getMessage()));
        }
    }

    /**
     * Une ligne de la source par défaut (id 1) est toujours contrôlée. Pour une source externe,
     * seule une source déclarée et dont le montage est présent autorise la preuve de présence ;
     * montage perdu = on n'affiche pas et on ne date jamais absent.
     *
     * @param array<string, mixed> $ligne
     */
    private function sourceDisponible(array $ligne): bool
    {
        $sourceId = isset($ligne['source_id']) && is_numeric($ligne['source_id']) ? (int) $ligne['source_id'] : 1;
        if ($sourceId <= 1) {
            return true;
        }
        if ($this->disponibilitesSources === null) {
            $disponibilites = [];
            try {
                foreach ((new \Ged\Sources\Sources($this->config, $this->pdo))->tous() as $source) {
                    $disponibilites[(int) $source['id']] = (bool) $source['disponible'];
                }
            } catch (Throwable) {
                $disponibilites = [];
            }
            $this->disponibilitesSources = $disponibilites;
        }

        return $this->disponibilitesSources[$sourceId] ?? false;
    }

    /**
     * Preuve de présence disque d'une pièce, indépendante de tout cache de métadonnées du processus.
     * La LISTE DU DOSSIER (une lecture réelle par dossier et par rendu) dit si le nom est là ; un nom
     * absent est encore vérifié par une OUVERTURE réelle. Un fichier supprimé ne peut donc pas passer
     * pour vivant à cause d'une réponse de stat/realpath mémorisée.
     */
    private function fichierVivant(string $absolu): bool
    {
        $dossier = str_replace('\\', '/', dirname($absolu));
        if (!array_key_exists($dossier, $this->presenceDossiers)) {
            $this->presenceDossiers[$dossier] = $this->lireDossier($dossier);
        }
        $liste = $this->presenceDossiers[$dossier];
        if (is_array($liste) && isset($liste[basename($absolu)])) {
            return true;
        }
        clearstatcache(true, $absolu);
        $flux = @fopen($absolu, 'rb');
        if ($flux === false) {
            return false;
        }
        fclose($flux);

        return true;
    }

    /** @return array<string, true>|null null = dossier illisible (l'ouverture réelle tranche) */
    private function lireDossier(string $dossier): ?array
    {
        $entrees = @scandir($dossier);

        return is_array($entrees) ? array_fill_keys($entrees, true) : null;
    }

    /** Nombre de documents vivants déjà classés (`valide`) lisibles par ce compte : un COUNT indexé. */
    private function compterValides(): int
    {
        if ($this->depot instanceof DepotFichiers && $this->pdo !== null) {
            try {
                $where = "d.statut = 'valide' AND d.supprime_le IS NULL AND d.absent_depuis IS NULL";
                $params = [];
                [$acl, $aclParams] = $this->clauseAcl();
                if ($acl !== null) {
                    $where .= ' AND ' . $acl;
                    $params = $aclParams;
                }
                $requete = $this->pdo->prepare('SELECT COUNT(*) FROM documents d WHERE ' . $where);
                $requete->execute($params);

                return (int) $requete->fetchColumn();
            } catch (Throwable) {
                return 0;
            }
        }
        try {
            $auto = 0;
            foreach ($this->depot?->lister() ?? [] as $ligne) {
                if (($ligne['statut'] ?? '') === 'valide') {
                    $auto++;
                }
            }

            return $auto;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @param array{id:int, absolu:string, ligne:array<string, mixed>, meta:array<string, mixed>} $doc
     *
     * @return array<string, mixed>
     */
    private function ligne(array $doc): array
    {
        $meta = $doc['meta'];
        // UNE SEULE proposition : celle que rend `PropositionDocument` pour tous les écrans. La ligne
        // d'index brute sert de repli si le `.meta.json` ne porte pas encore un champ (index antérieur).
        $ligne = $doc['ligne'];
        $ligne['meta'] = $meta;
        $proposition = PropositionDocument::depuisLigne($ligne);
        $sourceCle = $proposition['source'];
        $source = $sourceCle !== '' ? (self::SOURCES[$sourceCle] ?? ucfirst($sourceCle)) : '';
        $rendu = Rendu::pour($doc['id'], $doc['absolu'], $meta);
        $pages = Rendu::compterPages($meta);
        // Justifications brutes du Classeur (volet « Pourquoi ? ») : lues telles quelles, jamais devinées.
        $classement = is_array($meta['classement'] ?? null) ? $meta['classement'] : [];
        $justifications = is_array($classement['justifications'] ?? null) ? $classement['justifications'] : [];

        $nomFichier = (string) ($ligne['nom'] ?? '') !== '' ? (string) $ligne['nom'] : basename((string) ($ligne['chemin_relatif'] ?? ''));

        return [
            'id' => $doc['id'],
            'titre' => $proposition['titre'],
            'nom' => $nomFichier,
            'icone' => IconeType::depuisNom($nomFichier),
            'emetteur' => $proposition['emetteur'],
            'type' => $proposition['type'],
            'source' => $source,
            'source_cle' => $sourceCle,
            'confiance' => $proposition['confiance'],
            // Score brut (0..1) pour comparer au seuil sans arrondi ; `confiance` reste le pourcentage affiché.
            'score' => $proposition['score'],
            'lecture_erreur' => $this->lectureEnEchec($meta),
            'raison' => $proposition['raison'],
            'preuve' => $proposition['preuve'],
            'date' => $proposition['date'],
            // Source UNIQUE : le dossier de rangement vient de `PropositionDocument` (jamais recomposé ici).
            'dossier' => $proposition['dossier'],
            'proposition' => $proposition,
            'suggestions' => $proposition['suggestions'],
            'suggestions_par_champ' => array_column($proposition['suggestions'], null, 'champ'),
            'regle_raison' => (string) ($meta['classement']['preuve'] ?? ''),
            'regles_proposition' => $proposition['regles_appliquees'],
            'regle_resume' => implode(' ; ', array_values(array_unique(array_filter(array_map(
                static fn (array $regle): string => trim((string) ($regle['raison'] ?? '')),
                $proposition['regles_appliquees'],
            ))))),
            'manques' => $proposition['manques'],
            'montant' => isset($meta['montant']) && is_numeric($meta['montant']) ? (float) $meta['montant'] : null,
            'etiquettes' => $this->etiquettes($meta['etiquettes'] ?? null),
            'pages' => $pages,
            'texte' => $this->lignesTexte($meta['texte'] ?? null),
            'rendu' => $rendu,
            'lot' => (int) ($meta['origine']['lot'] ?? 0),
            'import' => (int) ($meta['origine']['import'] ?? 0),
            'justifications' => $justifications,
            'justifications_lignes' => $this->justificationsLisibles($justifications, $meta),
        ];
    }

    /**
     * Traduit les justifications brutes du Classeur pour le volet « Pourquoi ? » : un libellé de
     * champ, sa valeur proposée, le passage réel, la page et la zone (quand elle a été lue).
     *
     * @param array<string, mixed> $justifications
     * @param array<string, mixed> $meta
     * @return list<array<string, mixed>>
     */
    private function justificationsLisibles(array $justifications, array $meta): array
    {
        $libelles = ['type' => 'Type', 'emetteur' => 'Émetteur', 'date' => 'Date', 'titre' => 'Titre', 'montant' => 'Montant'];
        $sources = self::SOURCES + ['identifiant' => 'Identifiant', 'apprentissage' => 'Apprentissage', 'correspondance' => 'Règle'];
        $lignes = [];
        foreach ($libelles as $champ => $libelle) {
            $justification = $justifications[$champ] ?? null;
            if (!is_array($justification)) {
                continue;
            }
            $passage = trim((string) ($justification['passage'] ?? ''));
            if ($passage === '') {
                continue;
            }
            $zone = is_array($justification['zone'] ?? null) ? $justification['zone'] : null;
            $sourceCle = (string) ($justification['source'] ?? '');
            $lignes[] = [
                'champ' => $champ,
                'libelle' => $libelle,
                'valeur' => $this->valeurLue($champ, $meta),
                'source' => $sources[$sourceCle] ?? ucfirst($sourceCle),
                'passage' => $passage,
                'page' => $zone === null ? 0 : max(0, (int) ($zone['page'] ?? 0)),
                'zone' => $zone,
            ];
        }

        return $lignes;
    }

    /** @param array<string, mixed> $meta */
    private function valeurLue(string $champ, array $meta): string
    {
        return match ($champ) {
            'date' => $this->dateIso($meta['date'] ?? null) === null ? '' : (new \DateTimeImmutable((string) $meta['date']))->format('d.m.Y'),
            'montant' => isset($meta['montant']) && is_numeric($meta['montant'])
                ? \Ged\Ui\Format::montant((float) $meta['montant']) . ' CHF' : '',
            default => isset($meta[$champ]) && is_scalar($meta[$champ]) ? trim((string) $meta[$champ]) : '',
        };
    }

    /** @param array{meta:array<string, mixed>, ligne:array<string, mixed>} $doc */
    private static function cleDate(array $doc): string
    {
        $date = $doc['meta']['date'] ?? null;
        if (is_string($date) && preg_match('#^\d{4}-\d{2}-\d{2}$#', $date) === 1) {
            return $date;
        }
        $cree = (string) ($doc['ligne']['cree_le'] ?? '');

        return strlen($cree) >= 10 ? substr($cree, 0, 10) : '9999-12-31';
    }

    /** @return array{en_cours:int, lots:int} */
    private function enCours(): array
    {
        if ($this->pdo === null) {
            return ['en_cours' => 0, 'lots' => 0];
        }
        try {
            $enCours = (int) $this->pdo->query("SELECT COUNT(*) FROM ingestion_travaux WHERE etat IN ('recu','decoupe','pret')")->fetchColumn();
            $lots = (int) $this->pdo->query("SELECT COUNT(DISTINCT CASE WHEN parent_id = 0 THEN id ELSE parent_id END) FROM ingestion_travaux WHERE etat IN ('recu','decoupe','pret')")->fetchColumn();
        } catch (Throwable) {
            return ['en_cours' => 0, 'lots' => 0];
        }

        return ['en_cours' => $enCours, 'lots' => $lots > 0 ? $lots : $enCours];
    }

    /** @return array<string, mixed> */
    private function courantVide(): array
    {
        return [
            'id' => 0, 'titre' => '', 'emetteur' => '', 'type' => '', 'source' => '', 'source_cle' => '',
            'confiance' => null, 'raison' => 'aucun document à contrôler', 'preuve' => '', 'date' => '',
            'dossier' => '', 'proposition' => null, 'manques' => ['date', 'emetteur'],
            'suggestions' => [], 'suggestions_par_champ' => [], 'regle_raison' => '',
            'regles_proposition' => [], 'regle_resume' => '',
            'montant' => null, 'etiquettes' => [], 'pages' => 0, 'texte' => [], 'rendu' => null, 'lot' => 0,
            'import' => 0, 'justifications' => [], 'justifications_lignes' => [],
        ];
    }

    /** @return list<string> */
    private function types(string $courant): array
    {
        try {
            $types = (new Nomenclature($this->config))->types();
        } catch (Throwable $e) {
            // Registre illisible : on garde LA source unique (Nomenclature) pour ne pas retomber sur
            // une liste recopiée dans l'écran. La cause technique est tracée, jamais avalée.
            error_log('À traiter : nomenclature illisible — ' . $e->getMessage());
            $types = Nomenclature::TYPES_DEFAUT;
        }
        if ($courant !== '' && !in_array($courant, $types, true)) {
            array_unshift($types, $courant);
        }

        return array_values(array_unique($types));
    }

    private function seuilPourcent(): int
    {
        return Seuil::pourcent($this->config);
    }

    /**
     * Ordonne la file affichée. Le tri est STABLE : à clé égale, l'ordre de base (plus anciennes d'abord)
     * décide, donc deux affichages successifs montrent la même suite.
     *
     * @param list<array<string, mixed>> $file
     * @return list<array<string, mixed>>
     */
    private static function trier(array $file, string $tri): array
    {
        if ($tri === 'anciens') {
            return $file;
        }
        $rang = array_flip(array_map(static fn (array $ligne): int => (int) $ligne['id'], $file));
        $minuscule = static fn (mixed $v): string => mb_strtolower(trim((string) $v), 'UTF-8');
        usort($file, static function (array $a, array $b) use ($tri, $rang, $minuscule): int {
            $ordre = match ($tri) {
                'recents' => $rang[(int) $b['id']] <=> $rang[(int) $a['id']],
                'confiance' => (float) ($a['score'] ?? 0) <=> (float) ($b['score'] ?? 0),
                // Les pièces sans émetteur passent en dernier : ce sont celles qu'il reste à identifier.
                'emetteur' => [$minuscule($a['emetteur']) === '' ? 1 : 0, $minuscule($a['emetteur'])]
                    <=> [$minuscule($b['emetteur']) === '' ? 1 : 0, $minuscule($b['emetteur'])],
                default => 0,
            };

            return $ordre !== 0 ? $ordre : $rang[(int) $a['id']] <=> $rang[(int) $b['id']];
        });

        return $file;
    }

    /** Normalise le paramètre d'URL : une pastille inconnue retombe sur « Tous », jamais une erreur. */
    private static function normaliserFiltre(mixed $valeur): string
    {
        $label = is_string($valeur) ? trim($valeur) : '';
        if ($label !== '') {
            foreach (self::FILTRES as $connu) {
                if (mb_strtolower($label, 'UTF-8') === mb_strtolower($connu, 'UTF-8')) {
                    return $connu;
                }
            }
        }

        return 'Tous';
    }

    /**
     * Comptes des pastilles calculés sur la MÊME file que la liste (ACL, import et présence déjà
     * appliqués), AVANT le filtre de pastille. Un clic affiche donc exactement le compte annoncé.
     *
     * @param list<array<string, mixed>> $file
     * @param float $seuil seuil d'auto-classement (0..1)
     * @return array<string, int>
     */
    private function compterFiltres(array $file, float $seuil): array
    {
        $comptes = array_fill_keys(self::FILTRES, 0);
        foreach ($file as $ligne) {
            foreach (self::FILTRES as $label) {
                if ($this->correspondAuFiltre($ligne, $label, $seuil)) {
                    $comptes[$label]++;
                }
            }
        }

        return $comptes;
    }

    /**
     * Applique le filtre courant AVANT toute tranche d'affichage : la pagination éventuelle ne voit
     * que des pièces qui correspondent déjà.
     *
     * @param list<array<string, mixed>> $file
     * @return list<array<string, mixed>>
     */
    private function appliquerFiltre(array $file, float $seuil): array
    {
        if ($this->filtre === 'Tous') {
            return $file;
        }
        $filtre = $this->filtre;

        return array_values(array_filter(
            $file,
            fn (array $ligne): bool => $this->correspondAuFiltre($ligne, $filtre, $seuil),
        ));
    }

    /** @param array<string, mixed> $ligne */
    private function correspondAuFiltre(array $ligne, string $filtre, float $seuil): bool
    {
        if ($filtre === 'Tous') {
            return true;
        }
        if ($filtre === 'Confiance faible') {
            return $this->confianceFaible($ligne, $seuil);
        }
        if ($filtre === 'Erreurs de lecture') {
            return (bool) ($ligne['lecture_erreur'] ?? false);
        }
        // Le type classé vient de la proposition (`.meta.json` fait foi), jamais du texte ni du nom.
        $type = self::normaliserComparaison((string) ($ligne['type'] ?? ''));
        $facture = str_contains($type, 'factur');
        $releve = str_contains($type, 'relev');
        $courrier = str_contains($type, 'courrier');

        return match ($filtre) {
            'Factures' => $facture,
            'Relevés' => $releve,
            'Courriers' => $courrier,
            // Catégorie explicite des pièces qui ne sont ni facture, ni relevé, ni courrier : les
            // filtres de type couvrent ainsi TOUTE la file, au lieu de laisser 44 pièces sans porte.
            'Autres' => !$facture && !$releve && !$courrier,
            default => false,
        };
    }

    /** @param array<string, mixed> $ligne */
    private function confianceFaible(array $ligne, float $seuil): bool
    {
        $score = $ligne['score'] ?? null;
        if (is_numeric($score)) {
            return (float) $score < $seuil;
        }
        $confiance = $ligne['confiance'] ?? null;

        return is_numeric($confiance) && ((float) $confiance / 100.0) < $seuil;
    }

    /**
     * Lecture en échec : l'OCR ou le lecteur bureautique a rendu « aucun » moteur, une erreur
     * explicite est inscrite au dossier, le texte lu est vide alors qu'il a été enregistré, ou la
     * pièce n'a ni texte ni émetteur/date lisibles (scan jamais lu).
     *
     * @param array<string, mixed> $meta
     */
    private function lectureEnEchec(array $meta): bool
    {
        foreach (['ocr', 'texte_lecture'] as $cle) {
            $lecture = $meta[$cle] ?? null;
            if (!is_array($lecture)) {
                continue;
            }
            $moteur = self::normaliserComparaison((string) ($lecture['moteur'] ?? ''));
            if (in_array($moteur, ['aucun', 'erreur', 'echec', 'indisponible'], true)) {
                return true;
            }
            foreach (['erreur', 'raison_erreur'] as $champ) {
                $valeur = $lecture[$champ] ?? null;
                if (is_string($valeur) && trim($valeur) !== '') {
                    return true;
                }
            }
        }
        foreach (['erreur_lecture', 'lecture_erreur'] as $cle) {
            $valeur = $meta[$cle] ?? null;
            if ($valeur === true
                || (is_string($valeur) && trim($valeur) !== '')
                || (is_array($valeur) && $valeur !== [])) {
                return true;
            }
        }
        $texte = $meta['texte'] ?? null;
        $texte = is_array($texte) ? implode('', array_map('strval', $texte)) : (string) $texte;
        if (trim($texte) !== '') {
            return false;
        }
        if (array_key_exists('texte', $meta) && $meta['texte'] !== null) {
            return true;   // un texte explicitement enregistré vide : la lecture n'a rien rendu
        }

        return trim((string) ($meta['emetteur'] ?? '')) === ''
            && trim((string) ($meta['date'] ?? '')) === '';
    }

    private static function normaliserComparaison(string $valeur): string
    {
        $valeur = mb_strtolower(trim($valeur), 'UTF-8');
        $valeur = strtr($valeur, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e',
            'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u',
            'ü' => 'u', 'œ' => 'oe', '’' => "'",
        ]);

        return trim((string) preg_replace('/\s+/u', ' ', $valeur));
    }

    private function champ(mixed $valeur): ?string
    {
        if (!is_string($valeur)) {
            return null;
        }
        $valeur = trim($valeur);

        return $valeur !== '' ? $valeur : null;
    }

    /** Case cochée : un drapeau explicite de formulaire vaut « oui », tout le reste vaut « non ». */
    private function drapeau(mixed $valeur): bool
    {
        return is_scalar($valeur)
            && in_array(mb_strtolower(trim((string) $valeur)), ['1', 'on', 'true', 'oui', 'yes'], true);
    }

    private function dateIso(mixed $valeur): ?string
    {
        return is_string($valeur) && preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $valeur, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $valeur : null;
    }

    /** @return list<string> */
    private function etiquettes(mixed $valeur): array
    {
        $liste = is_array($valeur) ? $valeur : (is_string($valeur) ? explode(',', $valeur) : []);

        return array_values(array_filter(array_map(static fn ($e): string => trim((string) $e), $liste), static fn (string $e): bool => $e !== ''));
    }

    /**
     * Étiquettes existantes du fonds, proposées en autocomplétion (lecture seule, jamais bloquante).
     *
     * @return list<string>
     */
    private function etiquettesConnues(): array
    {
        try {
            return array_map(
                static fn (array $e): string => (string) $e['nom'],
                (new \Ged\Socle\Etiquettes($this->config))->lister(false),
            );
        } catch (Throwable $e) {
            error_log('À traiter : étiquettes du fonds illisibles — ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<string> */
    private function lignesTexte(mixed $texte): array
    {
        if (is_array($texte)) {
            $lignes = array_map('strval', $texte);
        } elseif (is_string($texte) && trim($texte) !== '') {
            $lignes = preg_split('/\R/u', $texte) ?: [];
        } else {
            return [];
        }

        return array_values(array_filter(array_map('trim', $lignes), static fn (string $l): bool => $l !== ''));
    }
}
