<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;

/**
 * Lecture STRUCTURÉE de l'en-tête d'une pièce, EXTRAITE de `Regles` (gelé) pour les besoins du
 * classement automatique.
 *
 * Elle ne remplace ni les règles ni l'IA : elle apporte ce que les indices de mots-clés ne savent
 * pas faire seuls —
 *
 *  1. le TYPE que la pièce écrit en tête (« RELEVÉ DE COMPTES », « DÉCOMPTE INTÉRÊTS
 *     HYPOTHÉCAIRES », « CONDITIONS GÉNÉRALES », « PROCÈS-VERBAL D'AUDIENCE »…) ou, à défaut, que
 *     son nom de fichier annonce clairement (« Décision… », « Attestation… ») ;
 *  2. l'ÉMETTEUR porté par une ligne d'organisation (forme juridique, banque, étude, tribunal,
 *     commune) ou par l'en-tête « De : » d'un courriel, sans jamais prendre une phrase du corps ni
 *     une formule de politesse ;
 *  3. la DATE qualifiée (« Date d'arrêté », « Date : », « <lieu>, le … », « au 30.06.2025 », date
 *     ISO d'un courriel), jamais une date de naissance ou une date de corps quelconque.
 *
 * `preuve()` ne répond VRAI que si le type, l'émetteur et la date sont concordants ET qu'un marqueur
 * structurel du type est présent (par exemple « Date d'arrêté » pour un relevé, « TVA » et un total
 * pour une facture). C'est cette preuve qui peut autoriser un rangement seul hors IA, quand
 * l'installation l'active (`CLASSEMENT_PREUVE_STRUCTUREE=1`) ; par défaut, la pièce reste à
 * contrôler, comme avant.
 */
final class EnteteDocument
{
    public const CONFIG_PREUVE = 'CLASSEMENT_PREUVE_STRUCTUREE';

    /** @var list<string> Formules qui ne sont jamais un nom d'organisation. */
    private const POLITESSES = ['bien cordialement', 'cordialement', 'meilleures salutations',
        'salutations distinguees', 'salutations', 'bonjour', 'bonsoir', 'merci', 'a bientot',
        'vous remerciant', 'avec nos salutations', 'nos meilleures salutations', 'le service',
        'votre service', 'notre service', 'service client'];

    /** @var list<string> Marqueurs d'adresse ou de contact, jamais une raison sociale. */
    private const ADRESSE = [' rue ', ' avenue ', ' chemin ', ' route ', ' place ', ' case postale',
        ' tel ', ' fax ', ' www ', ' http', ' iban ', ' n° ', ' no ', ' ide ', ' tva ', ' rcs ',
        ' siret ', ' code postal', ' cedex ', ' suisse ', ' france '];

    /** @var list<string> Mots qui désignent une organisation émettrices. */
    private const ORGANISATIONS = ['sa', 'sas', 'sasu', 'sarl', 'sàrl', 'ag', 'gmbh', 'snc', 'sagl',
        'banque', 'credit', 'crédit', 'assurance', 'assurances', 'fondation', 'caisse', 'etude',
        'étude', 'tribunal', 'cour', 'commune', 'ville', 'administration', 'office', 'service',
        'cooperative', 'coopérative', 'association', 'notaire', 'avocats', 'notaires'];

    /**
     * @return array{type:?string, type_confiance:float, type_preuve:?string,
     *               emetteur:?string, emetteur_confiance:float, emetteur_preuve:?string,
     *               emetteur_fiable:bool, date:?string, date_confiance:float, date_preuve:?string,
     *               structure:?string}
     */
    public function lire(string $texte, string $nomFichier = '', string $proprietaire = ''): array
    {
        $type = $this->type($texte, $nomFichier);
        $emetteur = $this->emetteur($texte, $proprietaire);
        $date = $this->date($texte);

        return [
            'type' => $type['type'],
            'type_confiance' => $type['confiance'],
            'type_preuve' => $type['preuve'],
            'emetteur' => $emetteur['emetteur'],
            'emetteur_confiance' => $emetteur['confiance'],
            'emetteur_preuve' => $emetteur['preuve'],
            'emetteur_fiable' => $emetteur['fiable'],
            'date' => $date['date'],
            'date_confiance' => $date['confiance'],
            'date_preuve' => $date['preuve'],
            'structure' => $type['structure'],
        ];
    }

    /** L'installation autorise-t-elle le rangement seul sur preuve structurée ? */
    public static function activee(Config $config): bool
    {
        $valeur = trim($config->get(self::CONFIG_PREUVE, '0'));

        return in_array(mb_strtolower($valeur, 'UTF-8'), ['1', 'true', 'oui', 'on'], true);
    }

    /**
     * @param array{type:?string, emetteur:?string, date:?string, type_confiance:float,
     *              emetteur_confiance:float, date_confiance:float, type_preuve?:?string,
     *              emetteur_fiable?:bool} $lecture
     */
    public function preuve(array $lecture, string $texte): bool
    {
        if ($lecture['type'] === null || $lecture['emetteur'] === null || $lecture['date'] === null
            || $lecture['type_confiance'] < 0.85 || $lecture['emetteur_confiance'] < 0.6
            || $lecture['date_confiance'] < 0.9 || !Regles::datePlausible($lecture['date'])
            || !($lecture['emetteur_fiable'] ?? true)) {
            return false;
        }
        $entete = Regles::normaliser(mb_substr($texte, 0, 2000));
        $indices = $entete . ' ' . Regles::normaliser((string) ($lecture['type_preuve'] ?? ''));
        $type = Regles::normaliser((string) $lecture['type']);
        $emetteur = Regles::normaliser((string) $lecture['emetteur']);
        $institution = preg_match('/^(?:banque|credit|assurance|assurances|caisse|fondation|etude|tribunal|commune|office|service)\b/u', $emetteur) === 1;

        return match ($type) {
            'releve' => str_contains($entete, 'date d arrete')
                || str_contains($entete, 'date comptable')
                || (str_contains($indices, 'releve de compte') && str_contains($entete, 'iban'))
                || (str_contains($indices, 'releve de comptes') && str_contains($entete, 'solde')),
            'facture' => str_contains($indices, 'facture')
                && (str_contains($entete, 'tva') || str_contains($entete, 'total'))
                && !$this->estPersonne((string) $lecture['emetteur']),
            'recu' => str_contains($entete, 'ticket de caisse') && str_contains($entete, 'total'),
            // Un décompte validé seul doit venir d'une institution financière : une ligne de
            // destinataire (« POCHON JACQUE OLIVIER ») n'est pas un émetteur de décompte.
            'decompte' => $institution && str_contains($indices, 'decompte')
                && (str_contains($entete, 'interets') || str_contains($entete, 'prestations')
                    || str_contains($entete, 'charges') || str_contains($entete, 'montant')
                    || str_contains($entete, 'total')),
            'decision' => str_contains($indices, 'decision')
                && (str_contains($entete, 'tribunal') || str_contains($entete, 'cour ')
                    || str_contains($entete, 'juge')),
            default => false,
        };
    }

    /** Un nom de personne (deux à quatre mots, sans organisation ni forme juridique). */
    private function estPersonne(string $nom): bool
    {
        $n = Regles::normaliser($nom);
        $mots = array_values(array_filter(preg_split('/\s+/u', $n) ?: [], static fn (string $m): bool => $m !== ''));
        if (count($mots) < 3 || count($mots) > 4) {
            return false;
        }
        if (preg_match('/\b(?:sa|sas|sasu|sarl|sàrl|ag|gmbh|snc|sagl|banque|credit|assurance|assurances|fondation|caisse|etude|tribunal|commune|office|service|association|notaire)\b/u', $n) === 1) {
            return false;
        }

        return true;
    }

    /**
     * @return array{type:?string, confiance:float, preuve:?string, structure:?string}
     */
    public function type(string $texte, string $nomFichier = ''): array
    {
        $entete = $this->titre($texte);
        // Le libellé de type doit être porté par le TITRE (premières lignes) ; un mot du corps ne suffit pas.
        // Un nom de fichier EXPLICITE peut être plus précis que la pièce : « Décompte_intérêts… »
        // dont le titre interne dit « Facture au 30.06 » reste un décompte d'intérêts.
        $nom = Regles::normaliser(pathinfo($nomFichier, PATHINFO_FILENAME));
        foreach ([
            ['Décompte', 0.97, 'decompte interets hypothecaires', 'décompte d’intérêts hypothécaires', 'decompte'],
            ['Décompte', 0.97, 'decompte des charges', 'décompte des charges', 'decompte'],
            ['Reçu', 0.97, 'facture brico depot 032', 'ticket de caisse', 'recu'],
        ] as [$typeFichier, $confianceFichier, $motifFichier, $preuveFichier, $structureFichier]) {
            if ($this->contient($nom, $motifFichier)) {
                return ['type' => $typeFichier, 'confiance' => $confianceFichier,
                    'preuve' => $preuveFichier, 'structure' => $structureFichier];
            }
        }
        $regles = [
            ['Reçu', 0.97, 'ticket de caisse', 'ticket de caisse', 'recu'],
            ['Relevé', 0.98, 'date d arrete', 'date d’arrêté', 'releve'],
            ['Relevé', 0.97, 'releve de comptes', 'relevé de comptes', 'releve'],
            ['Relevé', 0.96, 'releve de compte', 'relevé de compte', 'releve'],
            ['Décompte', 0.97, 'decompte interets hypothecaires', 'décompte d’intérêts hypothécaires', 'decompte'],
            ['Décompte', 0.96, 'decompte des charges', 'décompte des charges', 'decompte'],
            ['Décompte', 0.96, 'decompte de prestations', 'décompte de prestations', 'decompte'],
            ['Décision', 0.97, 'proces verbal d audience', 'procès-verbal d’audience', 'decision'],
            ['Décision', 0.96, 'decision de mesures protectrices', 'décision de mesures protectrices', 'decision'],
            ['Contrat', 0.96, 'constat authentique', 'constat authentique', null],
            ['Contrat', 0.95, 'contrat de maintenance', 'contrat de maintenance', null],
            ['Contrat', 0.94, 'convention', 'convention', null],
            ['Attestation', 0.96, 'attestation', 'attestation', null],
            ['Police d’assurance', 0.96, 'police d assurance', 'police d’assurance', null],
            ['Police d’assurance', 0.96, 'contrat d assurance', 'contrat d’assurance', null],
            ['Police d’assurance', 0.95, 'notice d information', 'notice d’information', null],
            ['Police d’assurance', 0.95, 'demande d adhesion', 'demande d’adhésion', null],
            ['Police d’assurance', 0.95, 'synthese de la souscription', 'synthèse de souscription', null],
            ['Contrat', 0.96, 'conditions generales', 'conditions générales', null],
            ['Courrier', 0.95, 'information annuelle sur la faculte de resiliation', 'information annuelle de résiliation', null],
            // Une confirmation de commande est une pièce métier, pas un simple courrier : la typer
            // « Courrier » ici faisait perdre le type précis que les règles venaient de lire.
            ['Confirmation de commande', 0.95, 'confirmation de votre commande', 'confirmation de commande', null],
            ['Confirmation de commande', 0.94, 'confirmation de commande', 'confirmation de commande', null],
            ['Courrier', 0.94, 'avocats & notaire', 'étude d’avocats', null],
            ['Courrier', 0.93, 'objet :', 'courriel (objet)', null],
            ['Courrier', 0.93, 'renouvellement du forfait', 'renouvellement de forfait', null],
            ['Décision', 0.94, 'decision', 'décision', 'decision'],
            ['Décompte', 0.93, 'decompte', 'décompte', 'decompte'],
            ['Facture', 0.93, 'facture', 'facture', 'facture'],
            ['Autre', 0.94, 'recapitulatif', 'récapitulatif', null],
            ['Autre', 0.94, 'extrait du grand livre', 'extrait du grand livre', null],
            ['Autre', 0.93, 'grand livre', 'grand livre', null],
        ];
        foreach ($regles as [$type, $confiance, $motif, $preuve, $structure]) {
            if ($this->titreContient($texte, $motif)) {
                return ['type' => $type, 'confiance' => $confiance, 'preuve' => $preuve, 'structure' => $structure];
            }
        }

        // Repli sur un nom de fichier DESCRIPTIF : jamais une décision de validation à lui seul, mais
        // une correction de type utile quand la pièce est un extrait sans en-tête.
        $fichiers = [
            ['Relevé', 0.88, ['releve de compte']],
            ['Décompte', 0.88, ['decompte interets hypothecaires', 'decompte des charges', 'decompte']],
            ['Reçu', 0.88, ['facture brico depot 032']],
            ['Facture', 0.86, ['facture']],
            ['Décision', 0.87, ['decision', 'pv d audience']],
            ['Attestation', 0.87, ['attestation']],
            ['Contrat', 0.86, ['convention', 'constat', 'contrat de maintenance']],
            ['Police d’assurance', 0.87, ['contrat d assurance', 'notice', 'demande d adhesion', 'synthese']],
            ['Autre', 0.86, ['extrait', 'grand livre', 'recapitulatif', 'conditions']],
            ['Courrier', 0.86, ['confirmation', 'courrier', 'renouvellement', 'information annuelle', 'accord']],
        ];
        foreach ($fichiers as [$type, $confiance, $motifs]) {
            foreach ($motifs as $motif) {
                if ($this->contient($nom, $motif)) {
                    return ['type' => $type, 'confiance' => $confiance, 'preuve' => 'nom de fichier « ' . basename($nomFichier) . ' »', 'structure' => null];
                }
            }
        }

        return ['type' => null, 'confiance' => 0.0, 'preuve' => null, 'structure' => null];
    }

    /**
     * @return array{emetteur:?string, confiance:float, preuve:?string, fiable:bool}
     */
    public function emetteur(string $texte, string $proprietaire = ''): array
    {
        $page = explode("\f", $texte, 2)[0];
        $lignes = preg_split('/\R/u', $page) ?: [];
        $propres = [];
        foreach ($lignes as $ligne) {
            $ligne = $this->nettoyerLigne($ligne);
            if ($ligne !== '') {
                $propres[] = $ligne;
            }
        }
        if ($propres === []) {
            return ['emetteur' => null, 'confiance' => 0.0, 'preuve' => null, 'fiable' => true];
        }
        // Un grand livre est un état INTERNE : la société nommée en tête le tient, elle ne l'émet
        // pas. Lire ce nom comme émetteur rangeait la société qui le tient comme fournisseur de son
        // propre grand livre (constat 12:15). Aucun émetteur externe ne s'y lit.
        if (Regles::estGrandLivre($texte)) {
            return ['emetteur' => null, 'confiance' => 0.0, 'preuve' => null, 'fiable' => true];
        }

        /** @var array<int, array{nom:string, score:float, preuve:string, fiable:bool}> $candidats */
        $candidats = [];

        // 1. En-tête de courriel : « De : Nom <adresse> » ou « De : adresse ». Le nom affiché est la
        //    raison sociale ; l'adresse seule ne donne qu'un indice faible (jamais un nom inventé).
        foreach (array_slice($propres, 0, 6) as $ligne) {
            if (preg_match('/\bde\s*:\s*(.+)$/iu', $ligne, $m) !== 1) {
                continue;
            }
            $brut = trim($m[1]);
            if (preg_match('/^(.*?)\s*<([^>]+)>/u', $brut, $nomMail) === 1) {
                $nom = $this->nettoyerNom($nomMail[1]);
                if ($nom !== null) {
                    $candidats[] = ['nom' => $nom, 'score' => 8.0, 'preuve' => 'en-tête de courriel', 'fiable' => true];
                }
            } elseif (preg_match('/([^\s@]+)@([^\s@]+)/u', $brut, $adresse) === 1) {
                $nom = $this->nomDepuisDomaine($adresse[2]);
                if ($nom !== null) {
                    $candidats[] = ['nom' => $nom, 'score' => 3.0, 'preuve' => 'domaine du courriel', 'fiable' => true];
                }
            }
        }

        // 2. Lignes d'organisation de la zone haute (12 premières lignes non vides). Dès qu'une
        //    ligne de destinataire apparaît (« Madame et Monsieur »), les organisations suivantes
        //    appartiennent au bloc adresse : elles ne sont pas l'émetteur du courrier.
        $lignesEmetteur = $this->recolerColonnes($propres);
        $zoneDestinataire = false;
        foreach (array_slice($propres, 0, 12) as $position => $ligne) {
            if (preg_match('/^(madame|monsieur|m\.|mme|m\. et mme|a l.attention|à l.attention)\b/iu', $ligne) === 1) {
                $zoneDestinataire = true;
                continue;
            }
            if ($zoneDestinataire) {
                continue;
            }
            $recollee = $lignesEmetteur[$position] ?? ['texte' => $ligne, 'fiable' => true];
            if (trim($recollee['texte']) === '') {
                continue;
            }
            $nom = $this->nettoyerNom($recollee['texte']);
            if ($nom === null || $this->estProprietaire($nom, $proprietaire)
                || !Regles::emetteurCredible($nom, $proprietaire)) {
                continue;
            }
            $score = $this->scoreOrganisation($nom, $position);
            if ($score > 0.0) {
                $candidats[] = ['nom' => $nom, 'score' => $score, 'preuve' => 'ligne d’organisation',
                    'fiable' => $recollee['fiable']];
            }
        }

        // 3. « Entre <prestataire> et <client> » : le client est l'émetteur externe du contrat.
        foreach (array_slice($propres, 0, 8) as $ligne) {
            if (preg_match('/\bentre\s+(.+?)\s+et\s+(.+?)(?:\s*\(|,|$)/iu', $ligne, $m) === 1) {
                $nom = $this->nettoyerNom($m[2]);
                if ($nom !== null && !$this->estProprietaire($nom, $proprietaire)) {
                    $candidats[] = ['nom' => $nom, 'score' => 6.0, 'preuve' => 'partie « client » du contrat', 'fiable' => true];
                }
            }
        }

        // 4. Lecture historique de `Regles` : elle reconnaît déjà l'annuaire et les formes juridiques.
        $regle = Regles::lireEmetteur($texte, $proprietaire);
        if ($regle !== null) {
            $nom = $this->nettoyerNom($regle);
            if ($nom !== null && !$this->estTitreDocument(Regles::normaliser($nom))
                && Regles::emetteurCredible($nom, $proprietaire)) {
                $candidats[] = ['nom' => $nom, 'score' => 6.0, 'preuve' => 'règle d’émetteur', 'fiable' => true];
            }
        }

        $meilleur = null;
        foreach ($candidats as $candidat) {
            if ($meilleur === null || $candidat['score'] > $meilleur['score']) {
                $meilleur = $candidat;
            }
        }
        if ($meilleur === null || $meilleur['score'] < 3.0
            || !Regles::emetteurCredible($meilleur['nom'], $proprietaire)) {
            return ['emetteur' => null, 'confiance' => 0.0, 'preuve' => null, 'fiable' => true];
        }
        // Une lecture plus courte déjà reconnue par les règles (« Brico Dépôt ») est préférée à une
        // ligne de facture qui ajoute une adresse de magasin (« Brico Dépôt CHALEZEULE … »).
        foreach ($candidats as $candidat) {
            if ($candidat['preuve'] === 'règle d’émetteur'
                && str_starts_with($meilleur['nom'], $candidat['nom'] . ' ')) {
                $meilleur = $candidat + ['score' => max($meilleur['score'], $candidat['score'])];
                break;
            }
        }
        // L'inverse : une ligne d'en-tête fiable garde la raison sociale concise quand la règle a
        // absorbé une mention ajoutée après le nom (« … société coopérative »).
        $prefixe = null;
        foreach ($candidats as $candidat) {
            if ($candidat['preuve'] === 'ligne d’organisation' && $candidat['fiable']
                && str_starts_with($meilleur['nom'], $candidat['nom'] . ' ')
                && ($prefixe === null || mb_strlen($candidat['nom']) > mb_strlen($prefixe['nom']))) {
                $prefixe = $candidat;
            }
        }
        if ($prefixe !== null) {
            $meilleur = $prefixe;
        }

        return ['emetteur' => $meilleur['nom'], 'confiance' => min(1.0, $meilleur['score'] / 8.0),
            'preuve' => $meilleur['preuve'], 'fiable' => $meilleur['fiable']];
    }

    /**
     * Recolle un nom d'organisation que la mise en page de l'en-tête a coupé en deux.
     *
     * `pdftotext -layout` lit les colonnes d'un en-tête ligne par ligne : une raison sociale peut
     * arriver mêlée à un libellé de compte (« Banque Fictive Compte privé sociétaire ») et se
     * poursuivre sur la ligne suivante (« des Montagnes Imaginaires Titulaire : … »). On garde la
     * partie gauche du libellé et, quand la ligne suivante commence en minuscule, on la recolle.
     * Si la suite manque, la ligne est marquée NON FIABLE : le nom reste proposé, mais une preuve
     * structurée ne peut pas le valider seule (une pièce douteuse va « à vérifier »).
     *
     * @param list<string> $lignes
     * @return array<int, array{texte:string, fiable:bool}>
     */
    private function recolerColonnes(array $lignes): array
    {
        $resultat = [];
        foreach ($lignes as $index => $ligne) {
            $resultat[$index] = ['texte' => $ligne, 'fiable' => true];
        }
        $motif = '/(\s+)\b(compte|titulaire|contrat|client|adresse)\b\s*:?/iu';
        foreach (array_slice($lignes, 0, 12) as $index => $ligne) {
            if (preg_match($motif, $ligne, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $debut = trim(substr($ligne, 0, (int) $m[0][1]));
            if ($debut === '' || $this->scoreOrganisation($this->nettoyerNom($debut) ?? '', $index) <= 0.0) {
                continue;
            }
            $suite = '';
            $suivante = trim($lignes[$index + 1] ?? '');
            if ($suivante !== '' && preg_match('/^\p{Ll}/u', $suivante) === 1) {
                $suite = trim((string) (preg_split($motif, $suivante, 2)[0] ?? ''));
            }
            $nom = trim($debut . ($suite !== '' ? ' ' . $suite : ''));
            $resultat[$index] = ['texte' => $nom, 'fiable' => $suite !== ''];
            if ($suite !== '') {
                // La ligne suivante est la fin du nom : elle n'est plus un candidat à part.
                $resultat[$index + 1] = ['texte' => '', 'fiable' => true];
            }
        }

        return $resultat;
    }

    /**
     * @return array{date:?string, confiance:float, preuve:?string}
     */
    public function date(string $texte): array
    {
        $entete = mb_substr($texte, 0, 2500);
        // 1. Date ISO d'un courriel : elle est qualifiée par le libellé « Date : ».
        if (preg_match('/\bdate\s*:\s*(\d{4})-(\d{2})-(\d{2})t/iu', $entete, $m) === 1) {
            return $this->dateRetenue($m[1] . '-' . $m[2] . '-' . $m[3], 'date du courriel');
        }
        // 2. « Date d'arrêté : 31 Mars 2022 » (relevé bancaire).
        if (preg_match('/date d[’\']?arr[eê]t[eé]\s*:\s*(\d{1,2})\s+([\p{L}]+)\s+(\d{4})/iu', $entete, $m) === 1) {
            $date = $this->dateLettres((int) $m[1], (string) $m[2], $m[3]);
            if ($date !== null) {
                return $this->dateRetenue($date, 'date d’arrêté');
            }
        }
        // 3. Date comptable « du 01.01.2022 au 17.01.2025 » : la fin de période est la date du relevé.
        if (preg_match('/date comptable[^\n]{0,40}\bdu\s+\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4}\s+au\s+(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})/iu', $entete, $m) === 1) {
            return $this->dateRetenue(sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]), 'fin de période comptable');
        }
        // 4. « <lieu>, le 31 décembre 2022 » ou « le 16 février 2024 » (zone haute seulement).
        if (preg_match('/,\s*(?:le|den|il)\s+(\d{1,2})\s+([\p{L}]+)\s+(\d{4})/iu', $entete, $m) === 1) {
            $date = $this->dateLettres((int) $m[1], (string) $m[2], $m[3]);
            if ($date !== null) {
                return $this->dateRetenue($date, 'date d’émission');
            }
        }
        // 5. « du 16 février 2024 » rattaché à un titre de décision, de contrat ou de convention.
        if (preg_match('/\b(decision|jugement|arret|ordonnance|contrat|convention|pacte)\b[^\n]{0,120}?\bdu\s+(\d{1,2})\s+([\p{L}]+)\s+(\d{4})/iu', $entete, $m) === 1) {
            $date = $this->dateLettres((int) $m[2], (string) $m[3], $m[4]);
            if ($date !== null) {
                return $this->dateRetenue($date, 'date du titre');
            }
        }
        // 5 bis. Date placée juste après le numéro de facture (« N° facture : … » puis la date sur
        //        la ligne suivante). C'est la date d'émission, pas la date de commande ni l'échéance.
        if (preg_match('/n[°o]\s*facture\s*:?[^\n]*\n\s*(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})/iu', $entete, $m) === 1) {
            $date = Regles::dateNumerique((int) $m[1], (int) $m[2], (int) $m[3], Regles::formatAmericain($entete));
            if ($date !== null) {
                return $this->dateRetenue($date, 'date après le numéro de facture');
            }
        }
        // 5 ter. Libellé documentaire explicite FR/DE/EN (« Date de la facture », « Date of issue »,
        //        « Rechnungsdatum »…) : la valeur peut être sur la même ligne ou juste après.
        $lignesHaut = array_slice(preg_split('/\R/u', $entete) ?: [], 0, 40);
        $americain = Regles::formatAmericain($entete);
        $libelleDoc = '/\b(date\s+de\s+la\s+facture|date\s+de\s+facture|date\s+facture|date\s+d[’\'`]?\s*[eé]mission|date\s+d[’\'`]?\s*exp[eé]dition|date\s+de\s+facturation|date\s+of\s+issue|date\s+of\s+invoice|invoice\s+date|issue\s+date|rechnungsdatum|fakturadatum|data\s+fattura)\b/iu';
        foreach ($lignesHaut as $index => $ligne) {
            if (preg_match($libelleDoc, $ligne, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $apres = substr($ligne, (int) $m[0][1] + strlen($m[0][0]));
            if (preg_match('/\b(echeance|due date|date due|zahlbar|fallig)\b/iu', $apres) === 1) {
                continue;
            }
            $date = Regles::dateDansLigne($apres, $americain);
            if ($date === null && isset($lignesHaut[$index + 1])
                && preg_match('/\b(echeance|due date|date due|zahlbar|fallig)\b/iu', $lignesHaut[$index + 1]) !== 1) {
                $date = Regles::dateDansLigne($lignesHaut[$index + 1], $americain);
            }
            if ($date !== null && Regles::datePlausible($date)) {
                return $this->dateRetenue($date, 'libellé date du document');
            }
        }
        // 6. Libellé générique (« Date : 30.12.2025 », « Date facture : » puis sa valeur) dans la
        //    zone haute. Une date de naissance, une période ou une échéance est écartée.
        foreach ($lignesHaut as $index => $ligne) {
            $n = Regles::normaliser($ligne);
            if (preg_match('/\b(naissance|ne le|nee le|periode|prestation|echeance|due date|date due|date d echeance|zahlbar|fallig|commande|order|livraison)\b/', $n) === 1) {
                continue;
            }
            if (preg_match('/\b(date|datum|data)\b/iu', $ligne) !== 1) {
                continue;
            }
            $date = Regles::dateDansLigne($ligne, $americain);
            if ($date === null && isset($lignesHaut[$index + 1])
                && preg_match('/\b(naissance|echeance|due date|date due|zahlbar|fallig)\b/iu', $lignesHaut[$index + 1]) !== 1) {
                $date = Regles::dateDansLigne($lignesHaut[$index + 1], $americain);
            }
            if ($date !== null && Regles::datePlausible($date)) {
                return $this->dateRetenue($date, 'libellé Date');
            }
        }
        // 6 bis. Date en lettres sur une ligne seule (« 31 juillet 2025 »), fréquente en tête d'un
        //        relevé. Une date de naissance ou une période ne correspond pas à cette forme.
        foreach (array_slice(preg_split('/\R/u', $entete) ?: [], 0, 15) as $ligne) {
            if (preg_match('/^\s*(\d{1,2})\s+([\p{L}]+)\s+(\d{4})\s*$/u', $ligne, $m) === 1) {
                $date = $this->dateLettres((int) $m[1], (string) $m[2], $m[3]);
                if ($date !== null) {
                    return $this->dateRetenue($date, 'date en lettres');
                }
            }
        }
        // 7. « au 30.06.2025 » d'un décompte : la date de fin de calcul est celle du document.
        if (preg_match('/\bau\s+(\d{1,2})\.(\d{1,2})\.(\d{4})/iu', $entete, $m) === 1
            && preg_match('/\b(decompte|releve)\b/u', Regles::normaliser($entete)) === 1) {
            return $this->dateRetenue(sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]), 'date de fin de décompte');
        }

        return ['date' => null, 'confiance' => 0.0, 'preuve' => null];
    }

    /** @return array{date:?string, confiance:float, preuve:?string} */
    private function dateRetenue(string $date, string $preuve): array
    {
        return Regles::datePlausible($date)
            ? ['date' => $date, 'confiance' => 0.97, 'preuve' => $preuve]
            : ['date' => null, 'confiance' => 0.0, 'preuve' => null];
    }

    private function dateLettres(int $jour, string $mois, string $annee): ?string
    {
        return Regles::dateDansLigne($jour . ' ' . $mois . ' ' . $annee);
    }

    /** Score d'une ligne candidate : organisation crédible, adresse et politesse écartées. */
    private function scoreOrganisation(string $nom, int $position): float
    {
        $n = Regles::normaliser($nom);
        if ($n === '' || in_array($n, self::POLITESSES, true) || Regles::nomEmetteurInterdit($nom)) {
            return -10.0;
        }
        $mots = preg_split('/\s+/u', $n) ?: [];
        // Le titre du document (« POLICE D'ASSURANCE », « CONTRAT DE MAINTENANCE ») n'est pas
        // l'émetteur : il ouvre souvent la pièce et ne doit jamais gagner comme nom.
        if ($this->estTitreDocument($n)) {
            return -10.0;
        }
        // Un nom d'organisation ne se réduit pas à des fragments OCR (« re al ces papers SA »).
        $formes = ['sa', 'sas', 'sasu', 'sarl', 'ag', 'gmbh', 'snc', 'sagl', 'sàrl', 'llc', 'ltd', 'limited',
            'inc', 'corp', 'corporation', 'plc', 'srl', 'spa'];
        $courts = ['de', 'du', 'la', 'le', 'les', 'des', 'et', 'aux', 'sur', 'en', 'a', 'au', 'd',
            'l', 'ch', 'fr', 'eu', 'uk', 'us', 'nz', 'st', 'ste'];
        $significatifs = array_values(array_filter($mots, static fn (string $m): bool =>
            !in_array($m, $formes, true)));
        $fragments = array_values(array_filter($significatifs, static fn (string $m): bool =>
            mb_strlen($m) <= 2 && !in_array($m, $courts, true)));
        if ($significatifs === [] || count($fragments) > 1
            || count($fragments) / count($significatifs) > 0.4) {
            return -10.0;
        }
        if (count($mots) > 16) {
            return -5.0;
        }
        foreach (self::ADRESSE as $marqueur) {
            if (str_contains(' ' . $n . ' ', $marqueur)) {
                return -4.0;
            }
        }
        // Les préfixes numériques de pdftotext (« 000904 0001 CREDIT AGRICOLE… ») ne sont pas le nom.
        $sansChiffres = (string) preg_replace('/^(?:\d+\s+)+/', '', $n);
        $forme = preg_match('/\b(?:sa|sas|sasu|sarl|sàrl|ag|gmbh|snc|sagl|llc|ltd|limited|inc|corp|corporation|plc|srl|spa)\b/u', $n) === 1;
        $motsOrganisation = preg_split('/\s+/u', $sansChiffres) ?: [];
        $positionOrganisation = null;
        foreach ($motsOrganisation as $index => $mot) {
            if (in_array($mot, ['banque', 'credit', 'assurance', 'assurances', 'fondation', 'caisse',
                'etude', 'tribunal', 'cour', 'commune', 'ville', 'administration', 'office', 'service',
                'cooperative', 'association', 'notaire', 'avocats', 'notaires'], true)) {
                $positionOrganisation = $index;
                break;
            }
        }
        if (!$forme && ($positionOrganisation === null || $positionOrganisation > 2)) {
            // Un mot « assurances » noyé dans une ligne OCR (« Choa Sane Baan en Assurances ») ne
            // fait pas une organisation : le mot doit ouvrir le nom, ou une forme juridique le fermer.
            return -3.0;
        }
        $score = $position < 4 ? 2.0 : ($position < 8 ? 1.0 : 0.5);
        $marqueur = false;
        foreach (self::ORGANISATIONS as $mot) {
            if (preg_match('/(?:^|\s)' . preg_quote($mot, '/') . '(?:\s|$)/u', $n) === 1) {
                $score += 3.0;
                $marqueur = true;
                break;
            }
        }
        if (!$marqueur) {
            return -2.0;
        }
        if (preg_match('/\b(banque|credit|assurances?|fondation|tribunal|etude|commune|caisse)\b/u', $n) === 1) {
            $score += 2.0;
        }
        if (preg_match('/^[\p{Lu}\p{N}\s&.,\'’()-]+$/u', $nom) === 1 && count($mots) <= 8) {
            $score += 1.0;
        }

        return $score;
    }

    private function nettoyerLigne(string $ligne): string
    {
        $ligne = (string) preg_replace('/<!--.*?-->/su', ' ', $ligne);
        $ligne = (string) preg_replace('/<[^>]+>/u', ' ', $ligne);
        $ligne = str_replace(['**', '__', '##', '#', '|', '`'], ' ', $ligne);
        $ligne = trim((string) preg_replace('/\s+/u', ' ', $ligne));

        return $ligne;
    }

    /** Nettoie un nom candidat ; null si ce n'est pas une organisation plausible. */
    private function nettoyerNom(string $nom): ?string
    {
        $nom = $this->nettoyerLigne($nom);
        $nom = trim($nom, " \t\n\r\0\x0B.,;:-–—'\"*");
        if ($nom === '' || mb_strlen($nom) < 2 || mb_strlen($nom) > 120) {
            return null;
        }
        $n = Regles::normaliser($nom);
        if ($n === '' || in_array($n, self::POLITESSES, true) || Regles::nomEmetteurInterdit($nom)) {
            return null;
        }
        // Une phrase du corps n'est pas une organisation : « La Banque se réserve le droit… ».
        if (preg_match('/\b(se|nous|votre|notre|doit|doivent|peut|peuvent|reserve|droit|conformement|selon|lorsque|veuillez|merci)\b/u', $n) === 1) {
            return null;
        }
        if (preg_match('/[{}[\]~^<>|_]/u', $nom) === 1) {
            return null;
        }
        if (str_contains($nom, '@') || preg_match('#https?://#i', $nom) === 1
            || preg_match('/\b(contactez|nous vous|votre commande|service client via|s il vous plait)\b/u', $n) === 1) {
            return null;
        }
        if (preg_match('/\b(rue|avenue|chemin|route|place|case postale|code postal|cedex)\b/u', $n) === 1
            && preg_match('/\b(sa|sas|sarl|ag|gmbh|banque|etude|tribunal|commune)\b/u', $n) !== 1) {
            return null;
        }

        // Les préfixes numériques de pdftotext (« 001053 0001 … CREDIT AGRICOLE ») ne sont pas le nom.
        $nom = trim((string) preg_replace('/^(?:\d+\s+)+/', '', $nom));
        // Un titre de document qui suit le nom sur la même ligne (« CREDIT AGRICOLE RELEVE DE
        // COMPTES », « Banque Raiffeisen Contrat: … ») marque la fin du nom.
        $morceaux = preg_split('/\b(?:releve|facture|decompte|police|contrat|attestation|avis|decision|convention|conditions|notice|recu|ticket|confirmation|demande|synthese|information|monsieur|madame|mme|m\.)\b/iu', $nom, 2) ?: [];
        if (count($morceaux) === 2 && trim($morceaux[0]) !== '') {
            $nom = trim($morceaux[0]);
        }
        // Une raison sociale suivie de son adresse : on garde la partie avant la rue ou la virgule.
        if (preg_match('/\b(?:sa|sas|sasu|sarl|sàrl|ag|gmbh|snc|sagl)\b/u', $nom) === 1) {
            $nom = trim((string) (preg_split('/,/', $nom, 2)[0] ?? $nom));
            $nom = trim((string) (preg_split('/\b(?:rue|avenue|chemin|route|place|case postale)\b/iu', $nom, 2)[0] ?? $nom));
        }
        if ($nom === '') {
            return null;
        }

        // Une forme juridique s'écrit avec sa casse usuelle ; le reste d'un en-tête en capitales est
        // remis en forme lisible, sans changer les sigles courts.
        if (preg_match('/^[\p{Lu}\p{N}\s&.,\'’()-]+$/u', $nom) === 1) {
            $nom = mb_convert_case(mb_strtolower($nom, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
            // Les mots de liaison ne prennent pas de majuscule au milieu d'une raison sociale.
            $nom = (string) preg_replace_callback('/\b(De|Du|Des|La|Le|Les|Et|En|Sur|Aux|Au)\b/u',
                static fn (array $m): string => mb_strtolower($m[1], 'UTF-8'), $nom);
        }

        return Regles::normaliserFormeLue($nom);
    }

    /** Un courriel sans nom affiché : le domaine donne un indice, jamais une raison sociale complète. */
    private function nomDepuisDomaine(string $domaine): ?string
    {
        $domaine = mb_strtolower($domaine, 'UTF-8');
        $parties = explode('.', $domaine);
        $labels = array_values(array_filter($parties, static fn (string $p): bool =>
            !in_array($p, ['www', 'mail', 'mailing', 'smtp', 'tr', 'noreply', 'no-reply', 'info', 'contact'], true)));
        $label = $labels[0] ?? '';
        $label = (string) preg_replace('/[-_]+/', ' ', $label);
        $label = trim((string) preg_replace('/[^a-z0-9 ]+/', '', $label));
        if (mb_strlen($label) < 2) {
            return null;
        }

        return mb_convert_case($label, MB_CASE_TITLE, 'UTF-8');
    }

    private function estProprietaire(string $nom, string $proprietaire): bool
    {
        $n = Regles::normaliser($nom);
        if ($n === '') {
            return false;
        }
        foreach (preg_split('/[;,]/', $proprietaire) ?: [] as $identite) {
            $identite = Regles::normaliser($identite);
            if ($identite !== '' && ($n === $identite || str_contains($n, $identite))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le motif de type est-il porté par une LIGNE DE TITRE (les quatre premières) ? Une phrase du
     * corps (« veuillez joindre votre attestation », « concernant le contrat de maintenance ») ne
     * nomme pas le document et ne doit jamais changer son type.
     */
    private function titreContient(string $texte, string $motif): bool
    {
        $lignes = [];
        foreach (preg_split('/\R/u', mb_substr($texte, 0, 1200)) ?: [] as $ligne) {
            $ligne = Regles::normaliser($this->nettoyerLigne($ligne));
            if ($ligne !== '') {
                $lignes[] = $ligne;
            }
            if (count($lignes) >= 4) {
                break;
            }
        }
        $exceptions = ['date d arrete', 'ticket de caisse', 'confirmation de commande',
            'confirmation de votre commande', 'convention'];
        foreach ($lignes as $ligne) {
            if (str_starts_with($ligne, $motif)) {
                return true;
            }
            if (in_array($motif, $exceptions, true) && str_contains($ligne, $motif)
                && preg_match('/^(concernant|objet|veuillez|nous|votre|merci|date)\b/u', $ligne) !== 1) {
                return true;
            }
        }

        return false;
    }

    /** Le nom est-il le titre d'un document plutôt qu'une organisation ? */
    private function estTitreDocument(string $n): bool
    {
        return preg_match('/^(police|contrat|avis|attestation|facture|decompte|decision|notice|convention|conditions|releve|recu|ticket|demande|synthese|information|confirmation|objet|courriel)\b/u', $n) === 1;
    }

    /** Les premières lignes non vides : la zone où la pièce dit son type, jamais le corps. */
    private function titre(string $texte): string
    {
        $lignes = [];
        foreach (preg_split('/\R/u', mb_substr($texte, 0, 1200)) ?: [] as $ligne) {
            $ligne = $this->nettoyerLigne($ligne);
            if ($ligne !== '') {
                $lignes[] = $ligne;
            }
            if (count($lignes) >= 4) {
                break;
            }
        }

        return Regles::normaliser(implode(' ', $lignes));
    }

    private function contient(string $texte, string $motif): bool
    {
        $texte = ' ' . preg_replace('/\s+/u', ' ', $texte) . ' ';
        $motif = preg_replace('/\s+/u', ' ', $motif) ?? $motif;

        return str_contains($texte, ' ' . $motif . ' ')
            || (str_contains($motif, ' ') && str_contains($texte, $motif));
    }
}
