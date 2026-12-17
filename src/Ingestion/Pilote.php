<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Classement\Expertise;
use Ged\Classement\Regles;
use Ged\Config;
use Ged\Contrats\Classeur;
use Ged\Contrats\Depot;
use Ged\Ingestion\Ocr\Chaine;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Emetteurs;
use Ged\Socle\Fichiers;
use Ged\Sources\ErreurSource;
use Ged\Sources\GardeMontage;
use Ged\Sources\Montages;

/**
 * Un « tic » d'ingestion : relever les sources, découper les lots reçus, classer et ranger les pièces prêtes.
 * Budget de temps borné (hébergement mutualisé : jamais un appel PHP long) ; ce qui n'est pas fini l'est au tic
 * suivant. Chaque étape est reprise si une tâche est tuée : les verrous sont courts et expirent.
 */
final class Pilote
{
    /** @param list<Source> $sources ; $depot null = socle absent : les pièces prêtes attendent, rien ne se perd */
    public function __construct(
        private readonly Travaux $travaux,
        private readonly array $sources,
        private readonly Decoupeur $decoupeur,
        private readonly ?Depot $depot,
        private readonly ?Classeur $classeur,
        private readonly string $zoneTravail,
        private readonly ?Config $config = null,
        private readonly ?Chaine $ocr = null,
        private readonly ?Amelioration $amelioration = null,
        private readonly ?Expertise $expertise = null,
        private readonly ?Montages $montages = null,
    ) {
    }

    /** @return array{recus:int, doublons:int, decoupes:int, ranges:int, erreurs:int, alertes:list<string>} */
    public function tic(int $budgetS = 20): array
    {
        // GARDE DE MONTAGE au point d'entrée COMMUN de l'ingestion (classe) : toute source déclarée
        // en lecture seule doit être réellement montée ro, et une table de montages illisible ferme
        // la garde. tache.php, le relais web et les routes passent tous par ici.
        if ($this->config !== null) {
            $refus = (new GardeMontage($this->config, null, $this->montages))->refus();
            if ($refus !== null) {
                throw new ErreurSource(503, 'ingestion', $refus);
            }
        }

        return \Ged\Socle\VerrouTache::executer('ingestion', $this->zoneTravail . '/ingestion.lock',
            fn () => $this->traiter($budgetS), $this->travaux->reprendreReservations(...));
    }

    /** @return array{recus:int, doublons:int, decoupes:int, ranges:int, erreurs:int, alertes:list<string>} */
    private function traiter(int $budgetS): array
    {
        $fin = microtime(true) + $budgetS;
        $compte = ['recus' => 0, 'doublons' => 0, 'decoupes' => 0, 'ranges' => 0, 'erreurs' => 0, 'alertes' => []];

        foreach ($this->sources as $source) {
            try {
                $entrees = $source->relever();
            } catch (\Throwable $e) {
                // Une boîte injoignable n'arrête ni le dossier ni les découpes en cours.
                $compte['alertes'][] = (new \ReflectionClass($source))->getShortName() . ' : ' . $e->getMessage();
                continue;
            }
            try {
            foreach ($entrees as $entree) {
                if ($this->travaux->recevoir($entree) !== null) {
                    $compte['recus']++;
                } elseif (($source instanceof SourceDossier || $source instanceof SourceReception)
                    && $this->travaux->dejaEnregistre($entree)) {
                    // Coupure après l'INSERT : ce chemin appartient déjà à un travail en cours.
                    continue;
                } else {
                    // Déjà reçu : on garde le fichier de côté (jamais supprimé), on ne le traite pas deux fois.
                    if (!$this->mettreDeCote($entree->chemin, 'doublons')) {
                        $message = 'Ingestion : doublon non mis de côté, fichier conservé dans ' . $entree->chemin;
                        error_log($message);
                        $compte['alertes'][] = $message;
                        $compte['erreurs']++;
                    }
                    $compte['doublons']++;
                }
            }
            } catch (\Throwable $e) {
                // Passage interrompu : les pièces rendues mais non reçues seront rendues de nouveau.
                if ($source instanceof SourceDossier || $source instanceof SourceReception) {
                    $source->reprendre();
                }
                throw $e;
            }
            if ($source instanceof SourceDossier || $source instanceof SourceReception) {
                $source->confirmerReleve();
            }
        }

        // Ranger d'abord ce qui est prêt (rapide), puis découper un lot (long).
        while ($this->depot !== null && microtime(true) < $fin && ($t = $this->travaux->reserver('pret')) !== null) {
            try {
                $this->ranger($t);
                $compte['ranges']++;
            } catch (\Throwable $e) {
                $this->travaux->echouer((int) $t['id'], 'rangement : ' . $e->getMessage());
                $compte['erreurs']++;
            }
        }
        if (microtime(true) < $fin && ($t = $this->travaux->reserver('recu', 30)) !== null) {
            try {
                $compte['alertes'] = array_merge($compte['alertes'], $this->decouper($t));
                $compte['decoupes']++;
            } catch (\Throwable $e) {
                $this->travaux->echouer((int) $t['id'], 'découpe : ' . $e->getMessage());
                $compte['erreurs']++;
            }
        }

        return $compte;
    }

    /**
     * @param array<string, mixed> $lot
     * @return list<string> alertes d'invariant réparé
     */
    private function decouper(array $lot): array
    {
        $sortie = $this->zoneTravail . '/pieces/' . $lot['id'];
        $nomOrigine = (string) $lot['nom_origine'];
        // Jamais de moteur PDF sur un fichier bureautique : document unique, ou refus nommé.
        $brutes = $this->estBureautique($nomOrigine)
            ? $this->pieceBureautique((string) $lot['chemin'], $nomOrigine, $sortie)
            : $this->decoupeur->decouper((string) $lot['chemin'], $sortie);
        $normalisee = $this->verifierDecoupe($brutes, (string) $lot['chemin']);
        $pieces = $this->regrouperDocumentsContinus($normalisee['pieces'], (string) $lot['chemin']);
        if ($pieces === []) {
            throw new \RuntimeException('le moteur n’a rendu aucune pièce');
        }
        $base = pathinfo($nomOrigine, PATHINFO_FILENAME);
        $extension = strtolower(pathinfo($nomOrigine, PATHINFO_EXTENSION)) ?: 'pdf';
        // Origine CMM (jonctions) déposée à côté de la copie de travail : elle suit chaque pièce
        // jusqu'au `.meta.json` du document (ajout minimal V2-08b, signalé dans la fiche Ingestion).
        $origine = $this->origineCourriel($lot);
        $auteurDepot = $this->auteurDepot($lot);
        $importDepot = $this->importDepot($lot);
        foreach ($pieces as $p) {
            $nom = $base . (count($pieces) > 1 ? ' (p. ' . Travaux::plages($p['pages']) . ')' : '') . '.' . $extension;
            // Niveau 0 : un PDF image n'a pas de texte natif ; Tesseract (s'il est installé) prend le
            // relais tout de suite, sinon la pièce reste sans texte et part « à contrôler ».
            $p = $this->completerTexteNiveau0($p);
            $analyse = $p['analyse'];
            if ($origine !== null) {
                $analyse['origine_courriel'] = $origine;
            }
            if ($auteurDepot !== null) {
                $analyse['auteur_depot'] = $auteurDepot;
            }
            if ($importDepot !== null) {
                $analyse['import_depot'] = $importDepot;
            }
            $this->travaux->ajouterPiece((int) $lot['id'], $p['fichier'], $nom, (string) $lot['source'], $p['pages'], $p['texte'], $analyse);
        }
        $this->travaux->passer((int) $lot['id'], 'decoupe');

        return $normalisee['alertes'];
    }

    /**
     * Complète le texte d'une pièce : texte natif du PDF (déjà lu par le découpeur) → Tesseract →
     * LightOnOCR-2 si la qualité est insuffisante (cascade F8, `Chaine::lire`). Le résultat est tracé
     * dans l'analyse (`ocr`) pour que le `.meta.json` dise quels moteurs ont lu la pièce, combien de
     * pages sont passées en vision et le temps de chaque étage.
     *
     * @param array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>} $piece
     * @return array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}
     */
    private function completerTexteNiveau0(array $piece): array
    {
        if ($this->ocr === null) {
            return $piece;
        }
        $textePiece = trim((string) $piece['texte']);
        // Un texte natif du découpeur dont la qualité est suffisante n'est jamais relu : la vision
        // ne doit pas remplacer une lecture fiable par un appel modèle (constat RC locale).
        if ($textePiece !== '' && $this->ocr->qualite()->evaluer($textePiece)['suffisante']) {
            return $piece;
        }
        $lecture = $this->ocr->lire((string) $piece['fichier']);
        $texteLu = trim($lecture['texte']);
        if ($texteLu === '' && $textePiece !== '') {
            // Jamais de perte : sans meilleur texte, celui du découpeur reste en place.
            $texteLu = $textePiece;
        }
        $piece['texte'] = $texteLu;
        $piece['analyse']['ocr'] = [
            'moteur' => $lecture['moteur'],
            'pages' => $lecture['pages'],
            'le' => gmdate(DATE_ATOM),
            'pages_vision' => $lecture['pages_vision'],
            'pages_insuffisantes' => $lecture['pages_insuffisantes'],
            'etages' => $lecture['etages'],
            'qualite' => $lecture['qualite'],
        ];
        $modele = $this->ocr->modeleVision();
        if ($modele !== '') {
            $piece['analyse']['ocr']['modele_vision'] = $modele;
        }

        return $piece;
    }

    /**
     * Un scan dont le texte local reste insuffisant part en amélioration différée si un moteur de
     * vision est configuré. Le document est déjà rangé et cherchable : cette file ne retarde jamais
     * le dépôt. Une page que LightOnOCR-2 a déjà relue pendant la cascade n'y retourne pas.
     *
     * @param array<string, mixed> $piece
     * @param array<string, mixed>|null $ocr
     */
    private function mettreEnAmelioration(?int $id, array $piece, ?array $ocr): void
    {
        if ($id === null || $this->amelioration === null || $this->ocr === null || !$this->ocr->visionConfiguree()) {
            return;
        }
        // `$ocr` n'est renseigné que lorsque le découpeur n'a rendu aucun texte exploitable. Un PDF
        // texte ou un document bureautique arrive ici avec `$ocr` à null : sa lecture est déjà fiable,
        // la vision le relirait pour rien (et déclencherait un second appel de classement).
        if ($ocr === null || ($ocr['moteur'] ?? '') === 'texte du PDF') {
            return;
        }
        if (is_array($ocr['pages_insuffisantes'] ?? null) && $ocr['pages_insuffisantes'] === []) {
            return;   // cascade complète : soit Tesseract suffisait, soit LightOnOCR-2 a répondu
        }
        try {
            $fiche = $this->depot?->fiche($id);
            $relatif = is_array($fiche) ? (string) ($fiche['chemin_relatif'] ?? '') : '';
            if ($relatif !== '') {
                // La file différée remplace tout le texte de la pièce : on y met toutes ses pages
                // pour ne jamais assembler un document tronqué.
                $this->amelioration->mettreEnFile($id, $relatif, self::compterPages((string) $piece['pages']));
            }
        } catch (\Throwable $e) {
            error_log('amélioration OCR non mise en file : ' . $e->getMessage());
        }
    }

    /**
     * Un document resté « à contrôler » après les niveaux 0 et 1 part en expertise si le niveau 2 est
     * actif. Confidentiel, dossier exclu ou document déjà classé : jamais envoyé.
     *
     * @param array<string, mixed> $meta
     */
    private function mettreEnExpertise(?int $id, array $meta, bool $valide): void
    {
        if ($id === null || $this->expertise === null || $valide || ($meta['statut'] ?? '') !== 'a_controler') {
            return;
        }
        try {
            $fiche = $this->depot?->fiche($id);
            $relatif = is_array($fiche) ? (string) ($fiche['chemin_relatif'] ?? '') : '';
            if ($relatif !== '') {
                $this->expertise->mettreEnFile($id, $relatif, $meta);
            }
        } catch (\Throwable $e) {
            error_log('expertise en nuage non mise en file : ' . $e->getMessage());
        }
    }

    /**
     * Préchauffe TOUS les artefacts d'aperçu d'une pièce fraîchement déposée, HORS requête : vignette
     * PDF/image, PDF bureautique via LibreOffice, HTML nettoyé d'un message, HTML échappé d'un texte.
     * Le cache est clé par l'empreinte du contenu et idempotent. Une panne d'outil ou une conversion
     * impossible est tracée et n'empêche jamais l'ingestion : la fiche nommera la cause au lieu de
     * casser. Une reprise passagère entre dans la file `FileApercus`.
     */
    private function previsualiser(?int $id): void
    {
        if ($id === null || $this->config === null || $this->depot === null) {
            return;
        }
        \Ged\Apercu\Outils::depuisConfig($this->config);
        \Ged\Apercu\ConvertisseurMsg::depuisConfig($this->config);
        try {
            $fiche = $this->depot->fiche($id);
            $relatif = is_array($fiche) ? (string) ($fiche['chemin_relatif'] ?? '') : '';
            $extension = strtolower(pathinfo($relatif, PATHINFO_EXTENSION));
            $categorie = \Ged\Apercu\Source::categorie($extension);
            if ($relatif === '' || $categorie === 'inconnu') {
                return;
            }
            $cache = \Ged\Apercu\Miniature::dossierDepuisRacine(
                $this->config->chemin('STORAGE_ROOT', 'storage/documents')
            );
            $piece = new \Ged\Apercu\Piece($id, $this->depot->cheminAbsolu($relatif),
                (string) ($fiche['titre'] ?? ''), $categorie, $extension, 1,
                (string) ($fiche['empreinte'] ?? ''));
            $bilan = (new \Ged\Apercu\Miniature())->prechauffer($piece, $cache);
            foreach ($bilan['raisons'] as $raison) {
                error_log(sprintf('[GEDv2 apercu] aperçu non généré pour le document %d : %s', $id, $raison));
                // Une absence d'outil est une cause définitive (la fiche l'affiche) : inutile de faire
                // tourner la file. Un verrou ou un échec passager, lui, est REPRIS au prochain passage.
                if (!in_array($raison, [
                    \Ged\Apercu\Outils::MSG_LIBREOFFICE,
                    \Ged\Apercu\Outils::MSG_RENDU,
                    \Ged\Apercu\Outils::MSG_IMAGEMAGICK,
                    \Ged\Apercu\Outils::MSG_FORMAT,
                    \Ged\Apercu\ConvertisseurMsg::MSG_ABSENT,
                ], true)) {
                    \Ged\Apercu\FileApercus::demander($this->config, $id);
                }
            }
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 apercu] prévisualisation impossible pour le document %d : %s', $id, $e->getMessage()));
        }
    }

    /** « 1-2,4 » → 3 pages. */
    private static function compterPages(string $plages): int
    {
        $total = 0;
        foreach (explode(',', $plages) as $morceau) {
            if (preg_match('/^(\d+)(?:-(\d+))?$/', trim($morceau), $m) === 1) {
                $debut = (int) $m[1];
                $fin = isset($m[2]) ? (int) $m[2] : $debut;
                $total += max(1, $fin - $debut + 1);
            }
        }

        return max(1, $total);
    }

    /** Extensions bureautiques/textuelles : jamais confiées au moteur de découpe PDF (PyMuPDF). */
    private function estBureautique(string $nomFichier): bool
    {
        $extension = strtolower(pathinfo($nomFichier, PATHINFO_EXTENSION));

        return in_array($extension, ['docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'odt', 'ods', 'odp',
            'rtf', 'txt', 'csv', 'eml', 'msg'], true);
    }

    /**
     * Un fichier bureautique est UN document : on copie le fichier tel quel dans la zone de travail,
     * sans appel au moteur PDF, puis on lit son texte avec le lecteur interne (`TexteBureautique`).
     * Aucun outil externe n'est requis : un conteneur illisible rend un document sans texte, jamais
     * une découpe en échec ni un 500. Un échec de copie est nommé.
     *
     * @return list<array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}>
     */
    private function pieceBureautique(string $fichier, string $nomOrigine, string $sortie): array
    {
        if (!is_dir($sortie) && !mkdir($sortie, 0775, true) && !is_dir($sortie)) {
            throw new \RuntimeException('dossier de travail impossible à créer : ' . $sortie);
        }
        $extension = strtolower(pathinfo($nomOrigine, PATHINFO_EXTENSION));
        $cible = $sortie . '/' . pathinfo($nomOrigine, PATHINFO_FILENAME) . '.' . $extension;
        if (!@copy($fichier, $cible)) {
            throw new \RuntimeException('copie du fichier bureautique impossible : ' . $nomOrigine);
        }
        // Le texte alimente le classement, l'index de recherche et le `.meta.json` : même sortie que
        // `pdftotext -layout` pour le reste de la chaîne. `null` = format hors périmètre ou archive
        // illisible, dit dans `texte_lecture` pour que le rattrapage ne le relise pas indéfiniment.
        $texte = (new TexteBureautique())->extraire($cible);
        $lecture = [
            'moteur' => $texte === null ? 'aucun'
                : (in_array($extension, ['odt', 'ods', 'odp'], true) ? 'odf' : 'ooxml'),
            'caracteres' => mb_strlen((string) $texte),
            'le' => gmdate(DATE_ATOM),
            'lecteur' => \Ged\Ingestion\RattrapageTexte::LECTEUR,
        ];
        if ($texte === null) {
            $lecture['raison'] = 'format bureautique non lisible : ' . $extension;
        }
        $analyse = ['bureautique' => $extension, 'consolidation' => 'document unique',
            'texte_lecture' => $lecture];

        return [['fichier' => $cible, 'pages' => [1], 'texte' => (string) $texte, 'analyse' => $analyse]];
    }

    /**
     * Un document juridique ou continu (jugement, décision, contrat, relevé multi-pages) reste UN
     * document. On ne scinde que sur un séparateur explicite ou un changement net d'émetteur/en-tête.
     * Quand toutes les pièces du moteur appartiennent au même document, le PDF source d'origine est
     * conservé tel quel : aucune page n'est perdue.
     *
     * @param list<array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}> $pieces
     * @return list<array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}>
     */
    private function regrouperDocumentsContinus(array $pieces, string $fichierSource): array
    {
        if (count($pieces) < 2) {
            return $pieces;
        }
        $texte = implode("\n", array_map(static fn (array $p): string => (string) $p['texte'], $pieces));
        $normalise = Regles::normaliser($texte);
        if (preg_match('/\b(jugement|decision|contrat|convention|releve|conditions generales|police d assurance|acte|arrete|ordonnance|sentence)\b/', $normalise) !== 1) {
            return $pieces;
        }
        if (preg_match('/(?:^|\n)\s*(?:-{3,}|\*{3,}|nouveau document|page blanche|code[- ]barres?|separateur)\s*(?:\n|$)/ui', $texte) === 1) {
            return $pieces;
        }
        $emetteurs = [];
        foreach ($pieces as $piece) {
            $emetteur = Regles::lireEmetteur((string) $piece['texte']);
            if ($emetteur !== null) {
                $emetteurs[Regles::normaliser($emetteur)] = $emetteur;
            }
        }
        if (count($emetteurs) > 1) {
            return $pieces;   // changement net d'émetteur/en-tête : la découpe reste
        }
        $pages = [];
        foreach ($pieces as $piece) {
            foreach ($piece['pages'] as $page) {
                $pages[] = (int) $page;
            }
        }
        sort($pages);
        $analyse = $pieces[0]['analyse'];
        $analyse['consolidation'] = 'document continu : ' . count($pieces) . ' sorties regroupées';

        return [[
            'fichier' => $fichierSource,
            'pages' => $pages,
            'texte' => $texte,
            'analyse' => $analyse,
        ]];
    }

    /**
     * Origine CMM accompagnant la copie de travail (`<fichier>.depot.json`), ou null.
     *
     * @param array<string, mixed> $lot
     * @return array<string, mixed>|null
     */
    private function origineCourriel(array $lot): ?array
    {
        $fichier = (string) ($lot['chemin'] ?? '') . '.depot.json';
        if (!is_file($fichier)) {
            return null;
        }
        $donnees = json_decode((string) file_get_contents($fichier), true);
        $origine = is_array($donnees) ? ($donnees['metadonnees']['origine'] ?? null) : null;

        return is_array($origine) ? $origine : null;
    }

    /**
     * Auteur du dépôt poussé par l'interface ou l'API (`<fichier>.depot.json`), ou null pour une
     * source automatique. Il suit la pièce jusqu'au `.meta.json` : le journal d'audit peut nommer qui.
     *
     * @param array<string, mixed> $lot
     */
    private function auteurDepot(array $lot): ?string
    {
        $fichier = (string) ($lot['chemin'] ?? '') . '.depot.json';
        if (!is_file($fichier)) {
            return null;
        }
        $donnees = json_decode((string) file_get_contents($fichier), true);
        $auteur = is_array($donnees) ? trim((string) ($donnees['metadonnees']['auteur'] ?? '')) : '';

        return $auteur !== '' && $auteur !== '?' ? $auteur : null;
    }

    /**
     * Identifiant du bilan d'import auquel appartient ce dépôt (`metadonnees.import` du
     * `.depot.json`). Il suit la pièce jusqu'à `origine.import` du `.meta.json` : l'écran « À traiter »
     * peut alors filtrer les pièces d'un même import, et le bilan les retrouve.
     *
     * @param array<string, mixed> $lot
     */
    private function importDepot(array $lot): ?int
    {
        $fichier = (string) ($lot['chemin'] ?? '') . '.depot.json';
        if (!is_file($fichier)) {
            return null;
        }
        $donnees = json_decode((string) file_get_contents($fichier), true);
        $import = is_array($donnees) ? (int) ($donnees['metadonnees']['import'] ?? 0) : 0;

        return $import > 0 ? $import : null;
    }

    /**
     * Le contrat `Classeur` rend un tableau ; on le relit ici en tableau générique pour accepter une
     * clé de justification ajoutée par le secteur Classement sans élargir le contrat partagé.
     *
     * @return array<string, mixed>
     */
    private static function propositionBrute(mixed $proposition): array
    {
        return is_array($proposition) ? $proposition : [];
    }

    /** @param array<string, mixed> $piece */
    private function ranger(array $piece): void
    {
        // Un dépôt direct ne passe pas par ingestion_travaux. Vérifier aussi le fonds
        // avant le rangement, y compris lors d'une reprise après écriture de la fiche.
        if ($this->depot instanceof DepotFichiers) {
            $empreinte = Fichiers::empreinte((string) $piece['chemin']);
            $document = $this->travaux->documentActif($empreinte);
            if ($document !== null) {
                $original = $this->depot->cheminAbsolu($document['chemin_relatif']);
                if (is_file($original) && Fichiers::empreinte($original) === $empreinte) {
                    $this->travaux->passer((int) $piece['id'], 'range', (int) $document['id']);
                    $this->travaux->clore((int) $piece['parent_id']);
                    return;
                }
            }
        }

        $analyse = json_decode((string) $piece['analyse'], true) ?: [];
        $texte = (string) ($analyse['texte'] ?? '');
        unset($analyse['texte']);
        // Origine CMM posée à la découpe : elle repart dans le `.meta.json`, sous `origine.courriel`.
        $origineCourriel = is_array($analyse['origine_courriel'] ?? null) ? $analyse['origine_courriel'] : null;
        unset($analyse['origine_courriel']);
        $auteurDepot = trim((string) ($analyse['auteur_depot'] ?? ''));
        unset($analyse['auteur_depot']);
        $importDepot = (int) ($analyse['import_depot'] ?? 0);
        unset($analyse['import_depot']);

        $proposition = $this->classeur?->proposer($texte, $analyse, (string) $piece['nom_origine']);
        // Justifications du Classeur complétées par la ZONE lue (pdftotext -bbox / OCR TSV) : le
        // volet « Pourquoi ? » peut amener l'aperçu sur le passage, sans changer la proposition.
        $brut = self::propositionBrute($proposition);
        $justifications = is_array($brut['justifications'] ?? null) ? $brut['justifications'] : [];
        if ($justifications !== []) {
            $justifications = Coordonnees::zones((string) ($piece['chemin'] ?? ''), $justifications);
        }
        // Garde du Pilote, indépendante du classeur : JAMAIS un document validé sans émetteur, sans
        // date fiable et sans page. Un classeur défectueux ne peut donc pas abîmer le fonds.
        $valide = (bool) ($proposition['valide'] ?? false);
        $emetteur = trim((string) ($proposition['emetteur'] ?? ''));
        $date = trim((string) ($proposition['date'] ?? ''));
        $pages = trim((string) ($piece['pages'] ?? ''));
        $raison = trim((string) ($proposition['raison'] ?? ''));
        $manques = [];
        if ($emetteur === '') {
            $manques[] = 'émetteur fiable absent';
        }
        if (!Regles::datePlausible($date)) {
            $manques[] = 'date fiable absente ou invalide';
        }
        if ($pages === '' || $pages === '0') {
            $manques[] = 'aucune page dans la pièce';
        }
        if ($valide && $manques !== []) {
            $valide = false;
            $raison = 'à contrôler : ' . implode(' ; ', $manques);
        }
        // Un dossier de réception alimente « À traiter » : la proposition du classeur y arrive
        // toujours en attente de validation humaine, même lorsque le classeur l'aurait validée seul.
        if ($valide && (string) ($piece['source'] ?? '') === 'reception') {
            $valide = false;
            $raison = 'à contrôler : proposition issue d’un dossier de réception (destination À traiter)';
        }
        $ocr = is_array($analyse['ocr'] ?? null) ? $analyse['ocr'] : null;
        // Traçabilité de la lecture bureautique : « ooxml » / « odf » / « aucun », nombre de caractères
        // et date. Elle est écrite DANS le `.meta.json` (le dossier fait foi) et sert aussi au
        // rattrapage pour ne pas relire indéfiniment une pièce réellement vide.
        $texteLecture = is_array($analyse['texte_lecture'] ?? null) ? $analyse['texte_lecture'] : null;
        unset($analyse['texte_lecture']);
        $meta = [
            'titre' => $proposition['titre'] ?? pathinfo((string) $piece['nom_origine'], PATHINFO_FILENAME),
            'source' => $piece['source'],
            'auteur' => $auteurDepot !== '' ? $auteurDepot : 'ingestion',
            'origine' => ['travail' => (int) $piece['id'], 'lot' => (int) $piece['parent_id'], 'pages' => $piece['pages']],
            'pages' => self::compterPages($pages),
            'texte' => $texte,
            'statut' => $valide ? 'valide' : 'a_controler',
        ];
        if ($texteLecture !== null) {
            $meta['texte_lecture'] = $texteLecture;
        }
        if ($ocr !== null) {
            $meta['ocr'] = $ocr;
        }
        if ($origineCourriel !== null) {
            $meta['origine']['courriel'] = $origineCourriel;
        }
        if ($importDepot > 0) {
            $meta['origine']['import'] = $importDepot;
        }
        if ($proposition !== null) {
            foreach (['type', 'emetteur', 'date', 'montant', 'devise', 'etiquettes', 'dossier', 'raison'] as $cle) {
                $meta[$cle] = $proposition[$cle] ?? null;
            }
            $meta['raison'] = $valide ? ($proposition['raison'] ?? null) : $raison;
            // Les suggestions motivées et les identifiants de règles explicites voyagent dans le
            // `.meta.json` : l'écran peut montrer POURQUOI chaque valeur est proposée, et
            // l'administration compte les pièces réellement touchées.
            $suggestions = $proposition['suggestions'];
            $regles = [];
            foreach ($suggestions as $suggestion) {
                foreach (array_merge([(string) ($suggestion['regle_id'] ?? '')],
                    array_map('strval', (array) ($suggestion['regles_ids'] ?? []))) as $regleId) {
                    if ($regleId !== '' && !in_array($regleId, $regles, true)) {
                        $regles[] = $regleId;
                    }
                }
            }
            $meta['classement'] = [
                'source' => $proposition['source'],
                'confiance' => $proposition['confiance'],
                'preuve' => $proposition['preuve'],
                'justifications' => $justifications,
                'suggestions' => $suggestions,
                'regles' => $regles,
                'regle_id' => $regles !== [] ? end($regles) : '',
            ];
        }
        $id = $this->depot?->deposer((string) $piece['chemin'], $meta);
        $this->mettreEnAmelioration($id, $piece, $ocr);
        $this->mettreEnExpertise($id, $meta, $valide);
        $this->travaux->passer((int) $piece['id'], 'range', $id);
        // Un .docx/.xlsx/.pptx/.odt déposé reçoit son PDF d'aperçu TOUT DE SUITE, hors requête, pour
        // que la fiche dise « aperçu PDF généré » dès la première ouverture. Best-effort : l'ingestion
        // n'échoue jamais parce qu'un outil de rendu manque (la fiche nomme alors la cause).
        $this->previsualiser($id);
        // Un tri automatique validé alimente le référentiel des émetteurs, APRÈS le dépôt : aucune
        // écriture de registre n'est faite sous le verrou d'un autre registre.
        if ($this->config !== null && $id !== null && $valide) {
            try {
                (new Emetteurs($this->config))->assurer($emetteur);
            } catch (\Throwable $e) {
                error_log('référentiel émetteurs : inscription non faite — ' . $e->getMessage());
            }
        }
        // Le dépôt a réussi : les workflows réagissent à la fiche canonique sans jamais bloquer l'ingestion.
        if ($this->config !== null && $id !== null && class_exists(\Ged\Workflows\Ecouteur::class)) {
            \Ged\Workflows\Ecouteur::prevenir($this->config, 'document_depose', $id, $meta);
        }
        // Abonnements webhook (parité SharePoint) : mise en FILE seulement, aucun appel réseau dans la
        // requête ; le livreur (CLI/cron) vide la file. Ne lève jamais.
        if ($this->config !== null && $id !== null && class_exists(\Ged\Abonnements\Diffuseur::class)) {
            \Ged\Abonnements\Diffuseur::prevenir($this->config, 'document_depose', $id, $meta);
        }
        // Copie d'archivage PDF/A-2b à côté du document rangé (lot ged-pdfa-1) : un plus pour la
        // consultation longue durée, jamais une condition du dépôt. Appel d'une ligne signalé.
        if ($id !== null) {
            $this->copieArchivage($id);
        }
        if ((int) $piece['parent_id'] > 0) {
            $this->travaux->clore((int) $piece['parent_id']);
        }
    }

    /**
     * Produit la copie d'archivage PDF/A-2b du document qui vient d'être rangé. Un échec est enregistré
     * dans le `.meta.json` (statut « echec » et raison) et tracé, jamais propagé : le document est déjà
     * ingéré et le reste. Sans configuration (oracles), la copie est laissée au rattrapage.
     */
    private function copieArchivage(int $idDocument): void
    {
        if ($this->config === null || $this->depot === null) {
            return;
        }
        // INGESTION_PDFA=0 : pas de copie d'archivage au dépôt (archivage au second plan, décision du 02-12) ;
        // elle reste produite par le rattrapage `tools/tache.php pdfa`, hors du chemin d'ingestion.
        if ($this->config->get('INGESTION_PDFA', '1') === '0') {
            return;
        }
        try {
            $fiche = $this->depot->fiche($idDocument);
            $relatif = is_array($fiche) ? (string) ($fiche['chemin_relatif'] ?? '') : '';
            if ($relatif === '') {
                return;
            }
            CopieArchivage::depuis($this->config)->pour($this->depot->cheminAbsolu($relatif), $relatif, $idDocument);
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 pdfa] document %d : copie non produite — %s', $idDocument, $e->getMessage()));
        }
    }

    private function mettreDeCote(string $chemin, string $sousDossier): bool
    {
        $cible = $this->zoneTravail . '/' . $sousDossier;
        if (!is_dir($cible) && !@mkdir($cible, 0775, true) && !is_dir($cible)) {
            return false;
        }
        $destination = $cible . '/' . basename($chemin);

        return !file_exists($destination) && !is_link($destination) && @rename($chemin, $destination);
    }

    /**
     * Vision peut exceptionnellement rendre une frontière deux fois. Le moteur ClearMyDocs reste la
     * source de découpe, mais la GED garantit son propre invariant : une page d'un lot n'entre qu'une
     * fois dans les métadonnées des pièces. Une pièce entièrement redondante est ignorée ; si elle porte
     * aussi des pages inédites, elles restent dans la chaîne (jamais de page perdue).
     *
     * @param list<array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}> $pieces
     * @return list<array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}>
     */
    private function dedoublonnerPages(array $pieces): array
    {
        // On décide d'abord l'affectation de chaque page. Un parcours « première pièce gagnante »
        // laisse une frontière Vision dans la mauvaise pièce lorsque la seconde est la seule dont le
        // texte porte réellement le marqueur de page.
        $gagnante = [];
        foreach ($pieces as $index => $piece) {
            foreach ($piece['pages'] as $page) {
                $page = (int) $page;
                if ($page <= 0) {
                    continue;
                }
                $score = $this->scoreLecturePage((string) $piece['texte'], $page);
                if (!isset($gagnante[$page]) || $score > $gagnante[$page]['score']) {
                    // À score égal, le premier rendu reste la solution déterministe de repli.
                    $gagnante[$page] = ['index' => $index, 'score' => $score];
                }
            }
        }

        $uniques = [];
        foreach ($pieces as $index => $piece) {
            $pages = [];
            foreach ($piece['pages'] as $page) {
                $page = (int) $page;
                if ($page > 0 && ($gagnante[$page]['index'] ?? null) === $index) {
                    $pages[] = $page;
                }
            }
            if ($pages === []) {
                continue;
            }
            sort($pages);
            $piece['pages'] = $pages;
            $uniques[] = $piece;
        }

        return $uniques;
    }

    /**
     * Porte R2g : après TOUTE sortie du moteur, l'inventaire des pages source est complet et disjoint.
     * La Vision ne décide donc jamais seule qu'une frontière existe : un doublon est attribué de façon
     * déterministe, une lacune est rattachée à la pièce qui prolonge sa séquence, et l'opérateur est averti.
     *
     * @param list<array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}> $pieces
     * @return array{pieces:list<array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}>, alertes:list<string>}
     */
    private function verifierDecoupe(array $pieces, string $fichierSource): array
    {
        $brutes = [];
        foreach ($pieces as $piece) {
            $brutes = array_merge($brutes, array_map('intval', $piece['pages']));
        }
        $brutes = array_values(array_filter($brutes, static fn (int $page): bool => $page > 0));
        $attendues = $this->compterPagesSource($fichierSource);
        if ($brutes === []) {
            throw new \RuntimeException('invariant de découpe : aucune page source vérifiable');
        }

        $uniques = $this->dedoublonnerPages($pieces);
        $vues = [];
        foreach ($uniques as $index => $piece) {
            foreach ($piece['pages'] as $page) {
                $vues[(int) $page] = $index;
            }
        }
        $manquantes = $attendues === null ? [] : array_values(array_diff(range(1, $attendues), array_keys($vues)));
        foreach ($manquantes as $page) {
            $index = $this->pieceQuiProlonge($uniques, $page);
            if ($index === null) {
                throw new \RuntimeException('invariant de découpe : page ' . $page . ' sans pièce à prolonger');
            }
            $uniques[$index]['pages'][] = $page;
            sort($uniques[$index]['pages']);
        }

        // Assertion finale, volontairement redondante : jamais un correctif partiel ne peut passer silencieusement.
        $finales = [];
        foreach ($uniques as $piece) {
            foreach ($piece['pages'] as $page) {
                $finales[] = (int) $page;
            }
        }
        sort($finales);
        $attenduFinal = $attendues === null ? array_values(array_unique($brutes)) : range(1, $attendues);
        sort($attenduFinal);
        if ($finales !== $attenduFinal) {
            throw new \RuntimeException('invariant de découpe violé après correction');
        }

        $doublons = count($brutes) - count(array_unique($brutes));
        $alertes = [];
        if ($doublons > 0 || $manquantes !== []) {
            $alertes[] = 'invariant de découpe réparé : ' . $doublons . ' page(s) double(s), '
                . implode(',', $manquantes ?: []) . ' page(s) rattachée(s) à la séquence adjacente';
        }

        return ['pieces' => $uniques, 'alertes' => $alertes];
    }

    /** Compte natif du PDF ; le repli lit les dictionnaires Page des petits PDF de test. */
    private function compterPagesSource(string $fichier): ?int
    {
        $commande = ['pdfinfo', $fichier];
        $processus = @proc_open($commande, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuyaux);
        if (is_resource($processus)) {
            $sortie = (string) stream_get_contents($tuyaux[1]);
            fclose($tuyaux[1]);
            fclose($tuyaux[2]);
            if (proc_close($processus) === 0 && preg_match('/^Pages:\s*(\d+)\s*$/mi', $sortie, $m) === 1) {
                return max(1, (int) $m[1]);
            }
        }
        $brut = @file_get_contents($fichier);
        if (is_string($brut) && preg_match_all('/\/Type\s*\/Page\b/', $brut, $pages) > 0) {
            return count($pages[0]);
        }

        return null;
    }

    /**
     * La page absente prolonge la séquence gauche ; sans gauche, la droite.
     *
     * @param list<array{fichier:string, pages:list<int>, texte:string, analyse:array<string,mixed>}> $pieces
     */
    private function pieceQuiProlonge(array $pieces, int $page): ?int
    {
        foreach ($pieces as $index => $piece) {
            if (in_array($page - 1, $piece['pages'], true)) {
                return $index;
            }
        }
        foreach ($pieces as $index => $piece) {
            if (in_array($page + 1, $piece['pages'], true)) {
                return $index;
            }
        }

        return null;
    }

    /** Le texte de sortie de CMD4 indique parfois explicitement la page OCR (« Page 86 », « p. 86 »). */
    private function scoreLecturePage(string $texte, int $page): int
    {
        return preg_match('/(?:^|\\R|\\b)(?:page|p\\.)\\s*[:#-]?\\s*' . preg_quote((string) $page, '/') . '\\b/iu', $texte) === 1
            ? 1 : 0;
    }
}
