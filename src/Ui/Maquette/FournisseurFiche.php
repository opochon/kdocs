<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Ui\Document;
use Ged\Ui\Horodatage;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran FICHE : rend EXACTEMENT les clés de `renderVals()` de
 * la maquette (`templates/maquette/donnees/Fiche.js`), calculées depuis le
 * fonds réel (`Ged\Ui\Document`, `Ged\Fiche\Historique`, `Ged\Explorateur\Fiche`).
 *
 * Les textes figés de la maquette deviennent des valeurs : les versions
 * réellement archivées, les accès (partages actifs), l'activité relue de
 * l'historique, et l'onglet courant porté par `?onglet=`. Le verrou et
 * l'extraction (`Ged\Fiche\Verrou`, `Ged\Fiche\Extraction`) nourrissent
 * l'activité (« Extrait par … », « Verrouillé par … ») : aucune ligne inventée.
 *
 * Un identifiant inconnu du fonds ne rend AUCUNE donnée de la maquette (lot
 * v5-zero-factice) : la route répond 404 avant ce rendu, et le fournisseur
 * lui-même rend le contrat avec des listes vides.
 */
final class FournisseurFiche implements Fournisseur
{
    /** @var list<string> Libellés des onglets, dans l'ordre de la maquette. */
    private const ONGLETS = ['Propriétés', 'Versions', 'Accès', 'Activité', 'Liens et notes'];

    private const COULEURS = ['#0f6cbd', '#8764b8', '#038287', '#ca5010', '#498205', '#c4314b'];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /**
     * Métadonnées RÉELLES de l'en-tête et de l'onglet Propriétés (titre, type, date, émetteur,
     * montant, étiquettes, dossier, fichier, archive, pages, statut, extraction, liens, notes).
     *
     * Le gabarit de la maquette porte ces textes figés : ces valeurs sortent donc du contrat `renderVals()`
     * (qui n'a que les clés listées ci-dessus) et sont rendues au script de l'écran, sans jamais
     * retoucher `templates/maquette/pages/Fiche.twig`. Un document inconnu laisse ce tableau vide :
     * le script garde alors les valeurs de la maquette.
     *
     * @var array<string, mixed>
     */
    public array $meta = [];

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $id = self::identifiant($requete);
        $this->meta = [];
        $document = null;
        if ($id > 0) {
            $session = $requete->getAttribute('ged.session');
            $compte = is_array($session) && is_int($session['compte'] ?? null) ? (int) $session['compte'] : null;
            $administrateur = is_array($session) && in_array('*', (array) ($session['permissions'] ?? []), true);
            try {
                $document = Document::depuisRacine($this->racine)->donnees($id, $compte, $administrateur);
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 fiche maquette] document %d illisible : %s', $id, $e->getMessage()));
            }
        }

        if ($document === null) {
            // Aucune valeur de la maquette : le contrat garde ses clés, les listes sont vides.
            return self::valeursVides($requete);
        }

        return $this->valeursReelles($requete, $id, $document);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function valeursReelles(Requete $requete, int $id, array $document): array
    {
        $this->meta = $this->metaReelle($document);
        // Gestes de la fiche : le jeton et l'identifiant réel sont posés hors contrat `_meta`,
        // relus par le gabarit du cadre unique (aucune valeur de maquette).
        $this->meta['id'] = $id;
        $this->meta['csrf'] = \Ged\Ui\Ecrans::jetonCsrf($requete);
        $this->meta['nom_fichier'] = (string) ($document['fichier'] ?? '');
        $this->meta['relation_succes'] = (string) ($requete->getQueryParams()['relation_succes'] ?? '') === '1';
        $this->meta['partages'] = array_values(array_filter((array) ($document['partages'] ?? []), 'is_array'));
        $this->meta['conflits'] = array_values(array_filter((array) ($document['conflits'] ?? []), 'is_array'));
        $this->meta['archivage'] = is_array($document['archivage'] ?? null) ? $document['archivage'] : [];
        $this->meta['fichier_ligne'] = (string) ($document['fichier'] ?? '');
        $this->meta['apercu_pdf'] = (string) ($document['apercu_pdf'] ?? '');
        // Partages : le droit de créer un lien externe suit la session (jamais un bouton mort),
        // et le lien à usage unique revient par un flash de session consommé à ce seul rendu.
        $sessionFiche = $requete->getAttribute('ged.session');
        $permissionsFiche = is_array($sessionFiche) ? (array) ($sessionFiche['permissions'] ?? []) : [];
        $this->meta['peut_partager_externe'] = in_array('*', $permissionsFiche, true)
            || in_array('documents:partager-externe', $permissionsFiche, true);
        // Carte dynamique du document : les propriétés typées de sa classe, avec leurs valeurs.
        // Le script du cadre unique rend le formulaire réel (`POST /documents/champ`).
        $this->meta['champs'] = [];
        $cheminChamps = (string) ($this->meta['chemin'] ?? '');
        if ($cheminChamps !== '') {
            try {
                $carte = (new \Ged\ClassesMetadata\Carte(new Config($this->racine ?? dirname(__DIR__, 3))))
                    ->pourDocument($cheminChamps);
                $this->meta['champs'] = array_values(array_filter($carte['proprietes'], 'is_array'));
            } catch (\Throwable $e) {
                error_log('[GEDv2 maquette Fiche] champs du document ' . $id . ' indisponibles : ' . $e->getMessage());
            }
        }
        $this->meta['partage_succes'] = (string) ($requete->getQueryParams()['partage_succes'] ?? '') === '1';
        $this->meta['partage_externe_succes'] = (string) ($requete->getQueryParams()['partage_externe'] ?? '') === '1';
        $this->meta['relations'] = array_values(array_filter((array) ($document['relations'] ?? []), 'is_array'));
        // Chemin RELATIF réel du document (les relations s'adressent par le dossier) : lu de l'index,
        // car le tableau `Document::donnees` ne porte pas le chemin. Une base muette laisse ''.
        $this->meta['chemin'] = '';
        try {
            $config = new Config($this->racine ?? dirname(__DIR__, 3));
            $fiche = (new \Ged\Socle\DepotFichiers($config))->fiche($id);
            $this->meta['chemin'] = (string) ($fiche['chemin_relatif'] ?? '');
        } catch (\Throwable $e) {
            error_log('[GEDv2 maquette Fiche] chemin du document ' . $id . ' indisponible : ' . $e->getMessage());
        }
        $onglet = (string) ($requete->getQueryParams()['onglet'] ?? self::ONGLETS[0]);
        if (!in_array($onglet, self::ONGLETS, true)) {
            $onglet = self::ONGLETS[0];
        }

        $tabs = [];
        foreach (self::ONGLETS as $libelle) {
            $tabs[] = [
                'label' => $libelle,
                'pick' => null,
                'style' => $libelle === $onglet
                    ? 'color:#242424;font-weight:600;border-bottom-color:#0f6cbd' : '',
            ];
        }

        return [
            'tabs' => $tabs,
            'tProps' => $onglet === 'Propriétés',
            'tVersions' => $onglet === 'Versions',
            'tAcces' => $onglet === 'Accès',
            'tActivite' => $onglet === 'Activité',
            'tLiens' => $onglet === 'Liens et notes',
            'versions' => $this->versions($document),
            'acces' => $this->acces($document),
            'activite' => $this->activite($id, $document),
        ];
    }

    /**
     * Métadonnées réelles de l'en-tête et de l'onglet Propriétés. Chaque valeur absente devient
     * « — » (jamais une valeur de la maquette) ; le script de l'écran les pose sur les éléments
     * visibles du gabarit de la maquette, qui n'est jamais retouché à la main.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function metaReelle(array $document): array
    {
        $suggestions = is_array($document['proposition']['suggestions'] ?? null)
            ? $document['proposition']['suggestions'] : [];
        $champs = [];
        foreach ($suggestions as $suggestion) {
            if (is_array($suggestion) && is_string($suggestion['champ'] ?? null)) {
                $champs[$suggestion['champ']] = $suggestion['valeur'] ?? '';
            }
        }

        $date = (string) ($document['date'] ?? '');
        $montant = $document['montant'] ?? null;
        $dossier = trim((string) ($document['dossier'] ?? ''));
        $fichier = (string) ($document['fichier'] ?? '');
        $taille = (string) ($document['taille_lisible'] ?? '');
        $apercu = (string) ($document['apercu_pdf'] ?? '');
        $fichierLigne = $fichier;
        if ($taille !== '') {
            $fichierLigne .= ' · ' . $taille;
        }
        if ($apercu !== '') {
            $fichierLigne .= ' · ' . $apercu;
        }

        $etiquettes = $champs['etiquettes'] ?? '';        if (is_array($etiquettes)) {
            $etiquettes = implode(', ', array_map('strval', $etiquettes));
        }

        $extraction = is_array($document['extraction'] ?? null) ? $document['extraction'] : [];
        $liens = [];
        foreach ((array) ($document['liens'] ?? []) as $lien) {
            if (!is_array($lien)) {
                continue;
            }
            $cible = (int) ($lien['document'] ?? 0);
            $titre = trim((string) ($lien['titre'] ?? ''));
            $liens[] = [
                'id' => (int) ($lien['id'] ?? 0),
                'cible' => $cible,
                'titre' => $titre !== '' ? $titre : 'Document #' . $cible,
                'url' => $cible > 0 ? '/documents/' . $cible : '',
                'libelle' => (string) ($lien['libelle'] ?? ''),
            ];
        }
        $notes = [];
        foreach ((array) ($document['notes'] ?? []) as $note) {
            if (!is_array($note)) {
                continue;
            }
            $notes[] = [
                'id' => (int) ($note['id'] ?? 0),
                'texte' => (string) ($note['texte'] ?? ''),
                'auteur' => (string) ($note['auteur'] ?? ''),
                'quand' => self::quand((string) ($note['cree_le'] ?? '')),
            ];
        }

        $versionCourante = '';
        foreach ((array) ($document['versions'] ?? []) as $version) {
            if (is_array($version) && (string) ($version['n'] ?? '') !== '' && (string) $version['n'] !== 'copie') {
                $versionCourante = (string) $version['n'];
                break;
            }
        }
        $jusquA = (string) ($extraction['jusqu_a'] ?? '');
        $heureExtraction = '';
        if ($jusquA !== '') {
            $instant = strtotime($jusquA);
            $heureExtraction = $instant !== false ? date('H:i', $instant) : $jusquA;
        }

        return [
            'titre' => (string) ($document['titre'] ?? ''),
            'version_courante' => $versionCourante,
            'type' => (string) ($document['type'] ?? ''),
            'date' => self::dateCourte($date),
            'emetteur' => (string) ($document['emetteur'] ?? ''),
            'montant' => is_numeric($montant)
                ? \Ged\Ui\Format::montant((float) $montant)
                    . (strtoupper(trim((string) ($document['devise'] ?? ''))) !== ''
                        ? ' ' . strtoupper(trim((string) $document['devise'])) : '')
                : '—',
            'echeance' => self::dateCourte((string) ($champs['echeance'] ?? '')),
            'etiquettes' => trim((string) $etiquettes),
            'dossier' => $dossier !== '' ? $dossier : '—',
            'dossier_lisible' => $dossier !== '' ? str_replace('/', ' › ', $dossier) : '—',
            'fichier' => $fichierLigne !== '' ? $fichierLigne : '—',
            'asn' => (string) ($document['asn'] ?? '') !== '' ? (string) $document['asn'] : '—',
            // Empreinte SHA-256 réelle du contenu : la fiche disait « — » alors que la colonne la porte.
            'empreinte' => (string) ($document['empreinte'] ?? '') !== '' ? (string) $document['empreinte'] : '—',
            'pages' => max(0, (int) ($document['pages'] ?? 0)),
            'statut' => (string) ($document['statut'] ?? ''),
            'extraction' => [
                'active' => ($extraction['active'] ?? false) === true,
                'par' => (string) ($extraction['par'] ?? ''),
                'jusqu_a' => (string) ($extraction['jusqu_a'] ?? ''),
                'jusqu_a_heure' => $heureExtraction,
            ],
            'liens' => $liens,
            'notes' => $notes,
            // La miniature est un cache fabriqué hors requête : le script ne la demande que si
            // elle existe réellement (aucune requête 404 en console, aucun cadre cassé).
            'miniature' => $this->miniatureDisponible((int) ($document['id'] ?? 0)),
            // Aperçu RÉEL de la visionneuse : ce que `Ged\Ui\Rendu` a décidé pour ce document
            // (PDF ou image servie par Ged\Apercu, bureau converti hors requête, format inconnu
            // avec url vide). Hors contrat `renderVals()`, comme les autres champs meta.
            'apercu_url' => (string) ($document['rendu']['url'] ?? ''),
            'apercu_categorie' => (string) ($document['rendu']['categorie'] ?? ''),
            'apercu_pages' => max(0, (int) ($document['rendu']['pages'] ?? 0)),
        ];
    }

    /** Vrai quand la vignette de première page existe dans le cache `.apercu/` du fonds. */
    private function miniatureDisponible(int $id): bool
    {
        if ($id < 1) {
            return false;
        }
        try {
            $config = new Config($this->racine ?? dirname(__DIR__, 3));
            $racine = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');

            return is_file($racine . '/.apercu/' . $id . '.vignette.png');
        } catch (Throwable $e) {
            error_log('[GEDv2 fiche maquette] miniature indisponible : ' . $e->getMessage());

            return false;
        }
    }

    /** Date JJ.MM.AAAA d'une valeur ISO ou déjà suisse ; « — » si absente. */
    private static function dateCourte(string $date): string
    {
        $date = trim($date);
        if ($date === '') {
            return '—';
        }
        if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $date) === 1) {
            return $date;
        }
        $lu = strtotime($date);

        return $lu === false ? '—' : date('d.m.Y', $lu);
    }

    /**
     * Versions réellement archivées, de la plus récente à la plus ancienne.
     *
     * @param array<string, mixed> $document
     * @return list<array{n:string, quoi:string, quand:string, qui:string, action:string}>
     */
    private function versions(array $document): array
    {
        $versions = [];
        $courante = '';
        foreach ((array) ($document['versions'] ?? []) as $version) {
            if (!is_array($version)) {
                continue;
            }
            $n = (string) ($version['n'] ?? '');
            if ($courante === '' && $n !== '' && $n !== 'copie') {
                // Les versions arrivent de la plus récente à la plus ancienne : la première
                // numérique est la version courante. On ne propose jamais de la « restaurer ».
                $courante = $n;
            }
            $restaurable = (bool) ($version['restaurable'] ?? false) && $n !== $courante;
            $versions[] = [
                'n' => $n,
                'quoi' => (string) ($version['quoi'] ?? ''),
                'quand' => self::quand((string) ($version['quand'] ?? '')),
                'qui' => (string) ($version['qui'] ?? '—'),
                'action' => $restaurable ? 'Restaurer' : 'Télécharger',
            ];
        }

        return $versions;
    }

    /**
     * Accès actifs : les partages internes et externes du document, jamais révoqués.
     * Le nom de la cible est résolu dans les tables de comptes / groupes ; à défaut,
     * le libellé réel de l'index est conservé (« compte #12 »).
     *
     * @param array<string, mixed> $document
     * @return list<array{nom:string, niveau:string, etat:string, ini:string, coul:string}>
     */
    private function acces(array $document): array
    {
        $acces = [];
        $index = 0;
        foreach ((array) ($document['partages'] ?? []) as $partage) {
            if (!is_array($partage)) {
                continue;
            }
            $cible = (string) ($partage['cible'] ?? '');
            $nom = $this->nomCible($cible);
            $type = (string) ($partage['type'] ?? '');
            // Un partage révoqué ou expiré RESTE listé avec son état daté : il n'est pas actif, mais
            // l'écran ne le cache pas (le journal et la décision restent lisibles).
            $revoque = $partage['revoque_le'] ?? null;
            $expire = $partage['expire_le'] ?? null;
            $etat = '';
            if (is_string($revoque) && $revoque !== '') {
                $etat = 'révoqué le ' . self::quand($revoque);
            } elseif (is_string($expire) && $expire !== '' && strtotime($expire) !== false
                && (int) strtotime($expire) < time()) {
                $etat = 'expiré le ' . self::quand($expire);
            }
            $acces[] = [
                'nom' => $nom,
                'niveau' => match (true) {
                    str_contains($cible, 'lien') => 'Lien externe',
                    $type === 'externe' => 'Lien externe',
                    default => 'Lecture',
                },
                'etat' => $etat,
                'ini' => Contexte::initiales($nom),
                'coul' => self::COULEURS[$index % count(self::COULEURS)],
            ];
            ++$index;
        }

        return $acces;
    }

    /**
     * Activité réelle : historique du Socle (versions archivées, déplacements,
     * événements de collaboration) + état courant du verrou et de l'extraction.
     * Aucune ligne n'est inventée ; une valeur absente n'est pas affichée.
     *
     * @param array<string, mixed> $document
     * @return list<array{quoi:string, quand:string}>
     */
    private function activite(int $id, array $document): array
    {
        $lignes = [];

        $extraction = is_array($document['extraction'] ?? null) ? $document['extraction'] : [];
        if (($extraction['active'] ?? false) === true) {
            $par = (string) ($extraction['par'] ?? '');
            $jusqu = (string) ($extraction['jusqu_a'] ?? '');
            $lignes[] = [
                'quoi' => 'Extrait pour modification' . ($par !== '' ? ' par ' . $par : '')
                    . ($jusqu !== '' ? ' jusqu’à ' . $jusqu : ''),
                'quand' => 'maintenant',
            ];
        }

        $verrou = is_array($document['verrou'] ?? null) ? $document['verrou'] : [];
        if (($verrou['verrouille'] ?? false) === true) {
            $lignes[] = [
                'quoi' => 'Verrouillé (check-out)' . ((string) ($verrou['par'] ?? '') !== '' ? ' par ' . (string) $verrou['par'] : ''),
                'quand' => self::quand((string) ($verrou['depuis'] ?? '')),
            ];
        }

        foreach ((array) ($document['historique'] ?? []) as $evenement) {
            if (!is_array($evenement)) {
                continue;
            }
            $quoi = trim((string) ($evenement['quoi'] ?? ''));
            if ($quoi === '') {
                continue;
            }
            $lignes[] = [
                'quoi' => $quoi,
                'quand' => self::quand((string) ($evenement['quand'] ?? '')),
            ];
        }

        return $lignes;
    }

    /** Nom lisible d'une cible de partage (« compte #12 » → identifiant du compte). */
    private function nomCible(string $cible): string
    {
        if (preg_match('/^(compte|groupe) #([0-9]+)$/', $cible, $trouve) !== 1) {
            return $cible !== '' ? $cible : '—';
        }
        try {
            $pdo = Base::pdo(new Config($this->racine ?? dirname(__DIR__, 3)));
            // Deux requêtes fixes : le nom de table ne s'interpole jamais dans le SQL.
            $requete = $trouve[1] === 'compte'
                ? $pdo->prepare('SELECT identifiant FROM comptes WHERE id = ?')
                : $pdo->prepare('SELECT nom FROM securite_groupes WHERE id = ?');
            $requete->execute([(int) $trouve[2]]);
            $nom = (string) ($requete->fetchColumn() ?: '');
            if ($nom !== '') {
                return $nom;
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 fiche maquette] nom de partage illisible : ' . $e->getMessage());
        }

        return $cible;
    }

    /** Date d'affichage suisse : aujourd'hui / hier / jj.mm.aaaa (heure Europe/Zurich). */
    private static function quand(string $stocke): string
    {
        $stocke = trim($stocke);
        if ($stocke === '') {
            return '—';
        }
        $affiche = Horodatage::afficherCourt($stocke);
        if ($affiche === '—' || $affiche === 'horodatage illisible') {
            return $affiche;
        }
        [$date, $heure] = array_pad(explode(' ', $affiche, 2), 2, '');
        $aujourdhui = (new \DateTimeImmutable('now', new \DateTimeZone(Horodatage::FUSEAU_AFFICHAGE)))->format('d.m.Y');
        $hier = (new \DateTimeImmutable('yesterday', new \DateTimeZone(Horodatage::FUSEAU_AFFICHAGE)))->format('d.m.Y');
        if ($date === $aujourdhui) {
            return 'aujourd’hui' . ($heure !== '' ? ' ' . $heure : '');
        }
        if ($date === $hier) {
            return 'hier' . ($heure !== '' ? ' ' . $heure : '');
        }

        // « Qui a fait quoi et QUAND » : une date seule ne dit pas à quelle heure un dépôt ou un
        // déplacement a eu lieu (constat 5). L'heure reste affichée au-delà d'hier.
        return $affiche;
    }

    /** Identifiant du document depuis le chemin `/documents/{id}` (ou `?id=` en mesure). */
    private static function identifiant(Requete $requete): int
    {
        $parametres = $requete->getQueryParams();
        $id = (int) ($parametres['id'] ?? 0);
        if ($id > 0) {
            return $id;
        }
        $chemin = $requete->getUri()->getPath();
        if (preg_match('#/documents/([0-9]+)#', $chemin, $trouve) === 1) {
            return (int) $trouve[1];
        }

        return 0;
    }

    /**
     * Contrat de la fiche avec des listes VIDES : un document inconnu n'affiche aucune version,
     * aucun accès et aucune activité de la maquette.
     *
     * @return array<string, mixed>
     */
    private static function valeursVides(Requete $requete): array
    {
        $onglet = (string) ($requete->getQueryParams()['onglet'] ?? self::ONGLETS[0]);
        if (!in_array($onglet, self::ONGLETS, true)) {
            $onglet = self::ONGLETS[0];
        }
        $tabs = [];
        foreach (self::ONGLETS as $libelle) {
            $tabs[] = [
                'label' => $libelle,
                'pick' => null,
                'style' => $libelle === $onglet
                    ? 'color:#242424;font-weight:600;border-bottom-color:#0f6cbd' : '',
            ];
        }

        return [
            'tabs' => $tabs,
            'tProps' => $onglet === 'Propriétés',
            'tVersions' => $onglet === 'Versions',
            'tAcces' => $onglet === 'Accès',
            'tActivite' => $onglet === 'Activité',
            'tLiens' => $onglet === 'Liens et notes',
            'versions' => [],
            'acces' => [],
            'activite' => [],
        ];
    }
}
