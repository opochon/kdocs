<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Socle\Nomenclature;

/**
 * Règles de lecture du texte d'une pièce, sans IA et sans base.
 *
 * - L'émetteur est un nom institutionnel lisible dans la pièce (en-tête ou pied de page), jamais une
 *   ligne OCR isolée ; le propriétaire de la GED n'est jamais l'émetteur : c'est le destinataire.
 * - Un type n'est reconnu que sur un indice fort dans le texte (typeCorrobore de GEDv1) ; « Autre »
 *   n'est jamais proposé, et aucun indice ne donne jamais « Autre ».
 * - Le pliage des accents est fait par une table maison : l'iconv local translittère « É » en « E' ».
 */
final class Regles
{
    /** Indices forts, du plus spécifique au plus générique. Un contrat de travail est RH, pas Contrat. */
    private const INDICES = [
        'Document RH' => ['attestation de travail', 'certificat de travail', 'fiche de paie', 'bulletin de paie',
            'contrat de travail', 'decompte de salaire', 'employeur', 'lohn'],
        'Avis d’impôt' => ['avis d impot', 'bordereau d impot', 'taxation fiscale', 'steuerveranlagung', 'steuerrechnung', 'avviso fiscale'],
        'Police d’assurance' => ['police assurance', 'police d assurance', 'versicherungspolice', 'versicherungsschein',
            'polizza assicurativa', 'polizza', 'police automobile', 'police accident', 'avis de prime',
            'numero de police', 'numéro de police', 'prime annuelle', 'couverture assurance', 'assure'],
        'Décision' => ['decision', 'decisione', 'decision administrative', 'decision judiciaire', 'decision sur',
            'jugement', 'arret', 'ordonnance', 'verfugung', 'bescheid', 'sentenza', 'provvedimento'],
        'Décompte' => ['decompte', 'decompte de prestations', 'abrechnung', 'abrechnung leistungen', 'conteggio', 'conteggio prestazioni'],
        'Relevé' => ['releve', 'releve de compte', 'releve bancaire', 'extrait', 'extrait de compte',
            'kontoauszug', 'auszug', 'estratto conto', 'estratto'],
        'Attestation' => ['attestation', 'attestation fiscale', 'attestation annuelle', 'bescheinigung', 'steuerbescheinigung', 'attestazione', 'certificazione'],
        'Note de crédit' => ['note de credit', 'gutschrift', 'credit note'],
        'Facture' => ['facture veterinaire', 'facture vétérinaire', 'facture', 'invoice', 'rechnung', 'fattura', 'avis de paiement', 'net a payer'],
        'Contrat' => ['gage hypothecaire', 'gage hypothécaire', 'convention hypothecaire', 'convention hypothécaire',
            'contrat', 'convention', 'avenant', 'soussign', 'les parties', 'vertrag', 'police'],
        'Reçu' => ['recu', 'quittance', 'ticket', 'quittung', 'encaisse', 'paye le'],
        // La nature d'un envoi prime seulement en l'absence d'un marqueur de pièce métier.
        'Courrier' => ['convocation', 'demande de documents', 'rappel', 'communication',
            'confirmation de commande', 'accuse de reception', 'lettre d information'],
    ];

    /** Sous-cas dont le libellé désigne la pièce, même si une colonne OCR cite un autre type. */
    private const INDICES_PRECIS = [
        'Facture' => ['facture veterinaire', 'facture vétérinaire'],
        'Contrat' => ['gage hypothecaire', 'gage hypothécaire', 'convention hypothecaire', 'convention hypothécaire',
            'conditions generales de vente', 'conditions générales de vente', 'conditions generales', 'cgv'],
        // Un mot « police » ou « contrat » cité dans une écriture ne transforme pas sa nature.
        'Courrier' => ['notice technique', 'correction de notice', 'memoire d avocat', 'mémoire d avocat',
            'confirmation de commande', 'accuse de reception'],
        'Décision' => ['ecritures judiciaires', 'écritures judiciaires'],
        'Décompte' => ['decompte de prestations', 'décompte de prestations', 'pharmacie', 'participation'],
    ];

    private const INDICE_COURRIER = 'concerne';
    private const CONF_FORTE = 0.92;
    private const CONF_COURRIER = 0.82;

    /** Mots trop courts ou trop génériques pour identifier un émetteur. */
    private const MOTS_VIDES = ['sa', 'sarl', 'sagl', 'ag', 'gmbh', 'snc', 'holding', 'les', 'des', 'du', 'de', 'la', 'le', 'the'];

    /** Des mots de service n'identifient jamais à eux seuls une organisation. */
    private const MOTS_EMETTEUR_GENERIQUES = ['banque', 'service', 'assurance', 'assurances', 'relation', 'client',
        'clients', 'contact', 'center', 'centre', 'customer', 'care'];

    /** Une ligne qui commence par un de ces mots est un en-tête d'organisation, pas un titre de pièce. */
    private const MOTS_ENTETE_ORGANISATION = ['tribunal', 'cour', 'office', 'commune', 'administration', 'caisse',
        'fondation', 'association', 'banque', 'banques', 'assurances', 'assurance', 'fiduciaire', 'regie',
        'atelier', 'clinique', 'garage', 'papeterie', 'steueramt', 'steuerverwaltung', 'amministrazione',
        'fornitore', 'krankenkasse', 'mobilier', 'netpro', 'bricolux', 'alpina', 'muster'];

    /** Un titre de pièce ne devient jamais un nom d'émetteur. */
    private const MOTS_TITRE_PIECE = ['ticket', 'quittance', 'attestation', 'certificat', 'decision', 'jugement',
        'ordonnance', 'avis', 'decompte', 'releve', 'contrat', 'convention', 'avenant', 'conditions', 'demande', 'police',
        'confirmation de commande', 'facture', 'recu', 'note de credit', 'rechnung', 'abrechnung', 'fattura',
        'gutschrift', 'bescheinigung', 'steuerveranlagung', 'avviso'];

    /**
     * Formes juridiques complètes : SASU/SAS avant SA, sinon « S.A. » mangerait le début de « S.A.S.U ».
     * Une ligne qui en porte une est une organisation, jamais une phrase.
     */
    private const FORMES_JURIDIQUES = '(?<![\p{L}])(?:s\.?\s?a\.?\s?s\.?\s?u|s\.?\s?a\.?\s?s|s\.?\s?a\.?\s?r\.?\s?l|sàrl|sarl|sagl|eurl|sprl|sci|snc|s\.?\s?a|ag|gmbh)(?![\p{L}])';

    /** Un libellé de produit ou de garantie n'est pas une organisation. */
    private const MOTS_PRODUIT = ['assurance habitation', 'assurance emprunteur', 'assurance maladie', 'assurance menage',
        'assurance vehicule', 'assurance vehicules', 'assurances vehicules', 'assurance auto', 'assurance vie',
        'assurance responsabilite', 'assurance accessoires', 'assurance et accessoires',
        'protection juridique', 'prime assurance', 'prime annuelle', 'prime mensuelle',
        'frais bancaires', 'interets hypothecaires', 'capital de'];

    /** Mots d'adresse : une ligne qui en porte un n'est pas un nom d'organisation entier. */
    private const MOTS_ADRESSE = ['rue', 'route', 'avenue', 'chemin', 'place', 'allee', 'quai', 'boulevard',
        'case postale', 'postfach', 'zone industrielle', 'zone commerciale', 'zi', 'tel', 'telephone', 'fax',
        'iban', 'tva', 'ide', 'rcs', 'capital', 'siège', 'siege', 'web', 'internet', 'e-mail', 'email'];

    /** Domaines de fonction : jamais le nom d'un émetteur. */
    private const DOMAINES_FONCTION = ['noreply', 'no-reply', 'mailing', 'info', 'contact', 'confirmation',
        'commande', 'service', 'client', 'newsletter', 'notification', 'nepasrepondre'];

    /** Un déterminant ou un possessif devant un mot de type en fait une référence, pas la nature de la pièce. */
    private const MOTS_REFERENCE_OBJET = ['votre', 'vos', 'notre', 'nos', 'mon', 'ma', 'mes', 'ton', 'ta', 'tes',
        'son', 'sa', 'ses', 'leur', 'leurs', 'le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'd', 'ce', 'cette',
        'ces', 'aucun', 'aucune'];

    /** Contexte sans lequel le mot « décision » n'est qu'un mot de commerce ou de service. */
    private const CONTEXTE_JURIDIQUE = ['tribunal', 'cour', 'juge', 'judiciaire', 'justice', 'administratif',
        'administrative', 'amministrativa', 'amministrativo', 'recours', 'autorite', 'loi', 'article', 'code', 'poursuites', 'faillite', 'penal',
        'penale', 'amende', 'voie de droit', 'appel', 'sentenza', 'tribunale', 'provvedimento', 'verfugung',
        'bescheid', 'gericht', 'amt'];

    private const PLIAGE = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'ć' => 'c', 'č' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i', 'į' => 'i',
        'ñ' => 'n', 'ń' => 'n', 'ň' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ō' => 'o', 'œ' => 'oe',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ū' => 'u', 'ů' => 'u',
        'ý' => 'y', 'ÿ' => 'y',
        'ß' => 'ss', 'š' => 's', 'ś' => 's', 'ş' => 's', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z',
        'đ' => 'd', 'ð' => 'd', 'þ' => 'th', 'ł' => 'l',
    ];

    /**
     * Repli quand le fonds n'a AUCUNE nomenclature : le jeu livré par le Socle, étendu des types que
     * les règles savent lire (relevé, décompte, décision…). Dès qu'une nomenclature existe, elle fait
     * foi : un type absent n'est pas inventé, il est nommé et proposé au rapport.
     *
     * @return list<string>
     */
    public static function typesConnus(): array
    {
        return array_values(array_unique(array_merge(Nomenclature::TYPES_DEFAUT, array_keys(self::INDICES))));
    }

    /** Minuscules, sans accents, espaces simples — pour comparer noms et indices. */
    public static function normaliser(string $s): string
    {
        $t = mb_strtolower($s, 'UTF-8');
        $t = strtr($t, self::PLIAGE);
        $t = preg_replace('/[^a-z0-9]+/', ' ', $t) ?? '';

        return trim((string) preg_replace('/\s+/', ' ', $t));
    }

    /**
     * Recoud un mot coupé par la mise en page : un trait d'union (ou une césure logicielle) en fin de
     * ligne ne sépare pas le mot. « RELE-\nVÉ » redevient « RELEVÉ », sans toucher aux traits d'union
     * internes (« sous-signé »).
     */
    private static function recollerMotsCoupes(string $texte): string
    {
        $texte = preg_replace('/\x{00AD}\s*/u', '', $texte) ?? $texte;

        return (string) preg_replace('/[-\x{2010}\x{2011}]\s*\R\s*/u', '', $texte);
    }

    public static function memeType(?string $a, ?string $b): bool
    {
        $na = $a !== null ? self::normaliser($a) : '';

        return $na !== '' && $na === ($b !== null ? self::normaliser($b) : '');
    }

    /** « Autre », « divers », « inconnu » ne sont pas des classements : jamais validés seuls. */
    public static function estAutre(?string $type): bool
    {
        return $type !== null && in_array(self::normaliser($type), ['autre', 'autres', 'divers', 'inconnu', 'aucun'], true);
    }

    /**
     * Le type que le texte désigne, avec l'indice qui le prouve. Null si le texte ne dit rien.
     *
     * @return array{type:string, preuve:string, confiance:float}|null
     */
    public static function typeEtPreuve(string $texte): ?array
    {
        // Un mot coupé en fin de ligne (« RELE-\nVÉ ») ou une césure OCR ne cache pas le type.
        $texte = self::recollerMotsCoupes($texte);
        $entete = self::zoneEntete($texte);
        // Un relevé bancaire se reconnaît à ses marques (IBAN, solde, période, compte), pas seulement
        // au mot « relevé » : une banque peut titrer « Votre compte en un coup d'œil ».
        $bancaire = self::releveBancaire($entete);
        if ($bancaire !== null) {
            return $bancaire;
        }

        // Le titre de la pièce (zone haute) fait foi : un mot du corps (« décompte des frais »,
        // « la décision rendue », « votre contrat ») ne doit pas effacer ce que la pièce dit d'elle-même.
        $resultat = self::chercherTypeEntete($entete);
        if ($resultat !== null) {
            return $resultat;
        }

        // Hors en-tête, seuls les indices non ambigus comptent (expressions entières, libellés
        // normalisés). Un mot générique isolé dans une phrase du corps n'est jamais une preuve de type.
        return self::chercherType(self::normaliser($texte), false);
    }

    /**
     * Un relevé bancaire est reconnu par au moins deux marques concordantes (IBAN, solde, période,
     * compte, opérations). Un titre « RELEVÉ DE COMPTE » reste lu par les indices ordinaires ; ce
     * détecteur couvre les titres qui ne disent pas leur nom, et il ne prend jamais le pas sur une
     * facture, une police, un contrat, une attestation ou une décision explicites.
     *
     * @return array{type:string, preuve:string, confiance:float}|null
     */
    private static function releveBancaire(string $entete): ?array
    {
        $n = self::normaliser($entete);
        foreach (['facture', 'police d assurance', 'contrat', 'attestation', 'avis d impot', 'recu',
            'note de credit', 'decision', 'jugement', 'ordonnance', 'decompte de prestations',
            'document rh', 'certificat de travail'] as $marqueur) {
            if (self::contientMot($n, $marqueur)) {
                return null;
            }
        }

        $indices = [];
        if (preg_match('/\biban\b/', $n) === 1) {
            $indices[] = 'IBAN';
        }
        if (preg_match('/\bsolde\b/', $n) === 1) {
            $indices[] = 'solde';
        }
        if (preg_match('/\bperiode\b.*\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4}.*\b(?:au|bis)\b/', $n) === 1) {
            $indices[] = 'période';
        }
        if (preg_match('/\bcompte\s+(?:courant|bancaire|n[°o]|\d)/', $n) === 1) {
            $indices[] = 'compte';
        }
        if (preg_match('/\b(?:debit|credit|operations|virements)\b/', $n) === 1) {
            $indices[] = 'opérations';
        }
        if (count($indices) < 2) {
            return null;
        }

        return ['type' => 'Relevé', 'preuve' => 'relevé bancaire : ' . implode(' + ', $indices),
            'confiance' => self::CONF_FORTE];
    }

    /**
     * L'en-tête se lit LIGNE PAR LIGNE : le premier titre lisible tranche. Un « RELEVÉ DE COMPTE »
     * en deuxième ligne gagne donc sur un « Décompte des frais » plus bas, et une ligne « Concerne »
     * fait un courrier avant qu'une phrase du corps ne cite un contrat ou une décision.
     *
     * @return array{type:string, preuve:string, confiance:float}|null
     */
    private static function chercherTypeEntete(string $entete): ?array
    {
        $objetSansType = false;
        $marqueurMetier = self::porteMarqueurPieceMetier(self::normaliser($entete));
        foreach (preg_split('/\R/', $entete) ?: [] as $ligne) {
            // Une ligne de tableau porte plusieurs colonnes : « **Facture** » dans une cellule est un
            // titre de pièce, même si la ligne entière est longue (« mise en page en colonnes »).
            $morceaux = [$ligne];
            foreach (explode('|', $ligne) as $cellule) {
                if (trim($cellule) !== '') {
                    $morceaux[] = $cellule;
                }
            }
            foreach (array_values(array_unique($morceaux)) as $morceau) {
                $n = self::normaliser($morceau);
                if ($n === '') {
                    continue;
                }
                $mots = preg_split('/\s+/', $n) ?: [];
                $titre = preg_match('/^(?:concerne|objet|betreff|oggetto)\b/', $n) === 1;
                $objet = $titre ? (string) preg_replace('/^(?:concerne|objet|betreff|oggetto)\s*:?\s*/', '', $n) : '';
                $courte = $titre || (mb_strlen(trim($morceau)) <= 80 && count($mots) <= 8);
                // « TRIBUNAL DE POLICE MODELE » ou « PAPETERIE ... SA » est un en-tête d'organisation :
                // le mot « police » ou « caisse » n'y désigne pas la nature de la pièce.
                $enteteOrganisation = self::ligneEstEnteteOrganisation($n);
                foreach (self::INDICES_PRECIS as $type => $indices) {
                    foreach ($indices as $indice) {
                        if (!self::contientMot($n, $indice) || self::indiceEstReferenceObjet($objet, $indice)
                            || ($type === 'Décision' && !self::contexteJuridique($entete))) {
                            continue;
                        }

                        return ['type' => $type, 'preuve' => $indice, 'confiance' => self::CONF_FORTE];
                    }
                }
                foreach (self::INDICES as $type => $indices) {
                    if ($type === 'Courrier' || $enteteOrganisation) {
                        continue;
                    }
                    foreach ($indices as $indice) {
                        // Une ligne de titre longue (« FACTURE No 2026-118 Date : … ») commence par
                        // le type : ce n'est pas un mot de corps, c'est le titre de la pièce.
                        if ((!$courte && !str_contains($indice, ' ') && !self::indiceEnTeteDeLigne($n, $indice))
                            || !self::contientMot($n, $indice) || self::indiceEstReferenceObjet($objet, $indice)) {
                            continue;
                        }
                        if ($type === 'Décision' && !self::contexteJuridique($entete)) {
                            continue;
                        }

                        return ['type' => $type, 'preuve' => $indice, 'confiance' => self::CONF_FORTE];
                    }
                }
                if ($titre && self::objetCiteUnType($objet)) {
                    // « Objet : votre contrat habitation » cite un contrat, il ne fait pas de la pièce un
                    // contrat : c'est la nature d'un envoi. Un objet qui ne cite AUCUN type garde le
                    // comportement historique (suggestion de courrier, mais pas de validation seule).
                    $objetSansType = true;
                }
                if ($courte && !$marqueurMetier && self::contientMot($n, self::INDICE_COURRIER)) {
                    return ['type' => 'Courrier', 'preuve' => self::INDICE_COURRIER, 'confiance' => self::CONF_COURRIER];
                }
                if (($courte || self::indiceEnTeteDeLigne($n, 'confirmation de commande'))
                    && !$marqueurMetier && !$enteteOrganisation) {
                    foreach (self::INDICES['Courrier'] as $indice) {
                        if (self::contientMot($n, $indice)) {
                            return ['type' => 'Courrier', 'preuve' => $indice, 'confiance' => self::CONF_FORTE];
                        }
                    }
                }
            }
        }
        if ($objetSansType) {
            return ['type' => 'Courrier', 'preuve' => 'objet', 'confiance' => self::CONF_COURRIER];
        }

        return null;
    }

    private static function ligneEstEnteteOrganisation(string $n): bool
    {
        foreach (self::MOTS_ENTETE_ORGANISATION as $mot) {
            if ($n === $mot || str_starts_with($n, $mot . ' ')) {
                return true;
            }
        }

        return false;
    }

    /** « votre contrat » cite un contrat, il ne fait pas de la pièce un contrat. */
    private static function indiceEstReferenceObjet(string $objet, string $indice): bool
    {
        if ($objet === '' || !self::contientMot($objet, $indice)) {
            return false;
        }
        $position = strpos(' ' . $objet . ' ', ' ' . $indice . ' ');
        if ($position === false || $position === 0) {
            return false;
        }
        $avant = trim(substr(' ' . $objet . ' ', 0, $position));
        if ($avant === '') {
            return false;
        }
        $mots = preg_split('/\s+/', $avant) ?: [];

        return in_array((string) end($mots), self::MOTS_REFERENCE_OBJET, true);
    }

    /** L'objet cite-t-il un mot de type (même refusé comme référence) ? */
    private static function objetCiteUnType(string $objet): bool
    {
        if ($objet === '') {
            return false;
        }
        foreach ([self::INDICES_PRECIS, self::INDICES] as $familles) {
            foreach ($familles as $type => $indices) {
                if ($type === 'Courrier') {
                    continue;
                }
                foreach ($indices as $indice) {
                    if (self::contientMot($objet, $indice)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** « Décision » n'est un type que dans un contexte juridique ; « arrêt de travail » ne l'est pas. */
    private static function contexteJuridique(string $texte): bool
    {
        $n = self::normaliser($texte);
        if (preg_match('/\b(?:arret de travail|ordonnance medicale|prescription medicale)\b/', $n) === 1) {
            return false;
        }
        foreach (self::CONTEXTE_JURIDIQUE as $mot) {
            if (self::contientMot($n, $mot)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{type:string, preuve:string, confiance:float}|null */
    private static function chercherType(string $n, bool $entete): ?array
    {
        if ($n === '') {
            return null;
        }
        foreach (self::INDICES_PRECIS as $type => $indices) {
            foreach ($indices as $indice) {
                if (self::indiceUtilisable($indice, $entete) && self::contientMot($n, $indice)) {
                    if ($type === 'Décision' && !self::contexteJuridique($n)) {
                        continue;
                    }

                    return ['type' => $type, 'preuve' => $indice, 'confiance' => self::CONF_FORTE];
                }
            }
        }
        foreach (self::INDICES as $type => $indices) {
            if ($type === 'Courrier') {
                continue;
            }
            foreach ($indices as $indice) {
                if (self::indiceUtilisable($indice, $entete) && self::contientMot($n, $indice)) {
                    if ($type === 'Décision' && !self::contexteJuridique($n)) {
                        continue;
                    }

                    return ['type' => $type, 'preuve' => $indice, 'confiance' => self::CONF_FORTE];
                }
            }
        }
        // La nature d'envoi ne prime que si la pièce ne porte pas déjà un marqueur métier.
        if (!self::porteMarqueurPieceMetier($n)) {
            foreach (self::INDICES['Courrier'] as $indice) {
                if (self::indiceUtilisable($indice, $entete) && self::contientMot($n, $indice)) {
                    return ['type' => 'Courrier', 'preuve' => $indice, 'confiance' => self::CONF_FORTE];
                }
            }
        }
        if ($entete && self::contientMot($n, self::INDICE_COURRIER)) {
            return ['type' => 'Courrier', 'preuve' => self::INDICE_COURRIER, 'confiance' => self::CONF_COURRIER];
        }

        return null;
    }

    /** Un indice isolé n'est retenu que dans l'en-tête ou s'il est assez spécifique hors en-tête. */
    private static function indiceUtilisable(string $indice, bool $entete): bool
    {
        return $entete || str_contains($indice, ' ') || in_array($indice, [
            'facture veterinaire', 'facture vétérinaire', 'kontoauszug', 'steuerveranlagung',
            'steuerrechnung', 'avviso fiscale', 'versicherungsschein', 'polizza assicurativa',
            'gutschrift', 'quittung', 'pharmacie', 'participation',
        ], true);
    }

    /**
     * La ligne COMMENCE par le mot de type (« FACTURE No 2026-118 Date : … ») : c'est son titre, même
     * si la ligne est longue. Un mot cité au milieu d'une phrase du corps ne bénéficie pas de ce droit.
     */
    private static function indiceEnTeteDeLigne(string $texteNormalise, string $indice): bool
    {
        return $texteNormalise === $indice || str_starts_with($texteNormalise, $indice . ' ');
    }

    /** Les dix premières lignes non vides (≤ 900 caractères) : l'en-tête lisible d'une pièce. */
    private static function zoneEntete(string $texte): string
    {
        $lignes = [];
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            if (trim($ligne) !== '') {
                $lignes[] = $ligne;
            }
            if (count($lignes) >= 10 || mb_strlen(implode("\n", $lignes)) >= 900) {
                break;
            }
        }

        return implode("\n", $lignes);
    }

    /** L'indice qui corrobore un type donné, ou null : c'est la preuve exigée avant de valider seul. */
    public static function indiceType(string $texte, ?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $r = self::typeEtPreuve($texte);

        return $r !== null && self::memeType($r['type'], $type) ? $r['preuve'] : null;
    }

    /**
     * L'émetteur lu dans les zones textuelles de la pièce : titre puis lignes. Une ligne ne suffit pas
     * si elle n'a pas les marqueurs d'une organisation. Cela laisse remonter un logo/pied de page lu par
     * OCR, mais écarte « KKK KK », « Adresse principal: » et les phrases de corps.
     *
     * @param list<string> $destinatairesConnus
     */
    public static function lireEmetteur(string $texte, string $proprietaire = '', array $destinatairesConnus = []): ?string
    {
        // Seule la première page compte, et seulement sa zone haute (en-tête) ou son pied de page :
        // une phrase du corps n'est jamais une raison sociale. Un émetteur vide vaut mieux qu'un faux.
        $page = explode("\f", $texte, 2)[0];
        $lignes = preg_split('/\R/', $page) ?: [];
        $utiles = [];
        foreach ($lignes as $index => $ligne) {
            if (trim($ligne) !== '') {
                $utiles[] = $index;
            }
        }
        if ($utiles === []) {
            return null;
        }
        $entete = array_slice($utiles, 0, 12);
        $pied = count($utiles) > 12 ? array_slice($utiles, -8) : [];
        $destinataires = array_merge(self::lireDestinataires(implode("\n", array_map(
            static fn (int $i): string => $lignes[$i], $entete,
        ))), $destinatairesConnus);

        // Un courriel ne porte souvent son expéditeur QUE dans l'adresse « De : … » : le nom affiché
        // du message est alors le nom commercial recherché dans le texte (jamais le domaine brut).
        $courriel = self::emetteurDuCourriel($page, $proprietaire, $destinataires);
        if ($courriel !== null) {
            return $courriel;
        }

        foreach ([$entete, $pied] as $zone) {
            $morceau = implode("\n", array_map(static fn (int $i): string => $lignes[$i], $zone));
            foreach (['/\*\*(.+?)\*\*/s', '/^#{1,6}\s+(.+)$/m'] as $motif) {
                if (preg_match_all($motif, $morceau, $m)) {
                    foreach ($m[1] as $brut) {
                        $candidat = self::extraireOrganisation($brut);
                        if (!self::estDestinataire($candidat, $destinataires) && self::candidatEmetteur($candidat, $proprietaire)) {
                            return $candidat;
                        }
                    }
                }
            }
            foreach ($zone as $position => $indexLigne) {
                $ligne = $lignes[$indexLigne];
                $morceaux = [$ligne];
                foreach (explode('|', $ligne) as $cellule) {
                    if (trim($cellule) !== '') {
                        $morceaux[] = $cellule;
                    }
                }
                foreach (array_values(array_unique($morceaux)) as $morceauLigne) {
                    $candidat = self::extraireOrganisation($morceauLigne);
                    if ($candidat === '' || self::estDestinataire($candidat, $destinataires)) {
                        continue;
                    }
                    if (self::candidatEmetteur($candidat, $proprietaire)) {
                        return $candidat;
                    }
                    // Marque suivie de son adresse (« Megamart / Rue de l'Exemple 34 ») ou d'une mention
                    // légale (« Bricolux Modèle - … - S.A.S.U au capital… ») : c'est un émetteur réel,
                    // même sans forme juridique sur la même ligne.
                    if (self::candidatMarque($candidat, $proprietaire, $lignes, $indexLigne, $destinataires)) {
                        return self::canonicaliserEmetteur($candidat);
                    }
                }
            }
        }

        return null;
    }

    /**
     * L'émetteur d'un courriel : le domaine de l'expéditeur donne un jeton (« modele-merlin ») ; on
     * cherche dans le texte la forme affichée qui correspond (« MODELE MERLIN »). Un domaine brut
     * n'est jamais un nom de dossier, et un domaine de fonction (noreply, mailing…) est ignoré.
     *
     * @param list<string> $destinataires
     */
    private static function emetteurDuCourriel(string $texte, string $proprietaire, array $destinataires): ?string
    {
        foreach (self::jetonsDuCourriel($texte) as $jeton) {
            $forme = self::formeLueDansTexte($texte, $jeton);
            if ($forme !== null && !self::estDestinataire($forme, $destinataires)
                && self::candidatMarque($forme, $proprietaire, preg_split('/\R/', $texte) ?: [], 0, $destinataires, true)) {
                return self::canonicaliserEmetteur($forme);
            }
        }

        return null;
    }

    /**
     * L'émetteur d'un lot dont un courriel ne donne que le domaine : le jeton du domaine est cherché
     * dans TOUTES les pièces du lot (« exemple-magasin » → « Exemple Magasin » sur une page suivante).
     *
     * @param list<string> $textes
     */
    public static function emetteurCourrielDuLot(array $textes): ?string
    {
        $jetons = [];
        foreach ($textes as $texte) {
            foreach (self::jetonsDuCourriel($texte) as $jeton) {
                $jetons[$jeton] = true;
            }
        }
        foreach (array_keys($jetons) as $jeton) {
            foreach ($textes as $texte) {
                $forme = self::formeLueDansTexte($texte, $jeton);
                if ($forme !== null) {
                    return self::canonicaliserEmetteur($forme);
                }
            }
        }

        return null;
    }

    /**
     * Les jetons de marque portés par l'en-tête « Courriel — De : … » : le domaine est découpé en
     * labels, et l'on écarte les domaines de fonction (noreply, mailing, contact…).
     *
     * @return list<string>
     */
    private static function jetonsDuCourriel(string $texte): array
    {
        if (preg_match('/Courriel[^\n]{0,80}?De\s*:\s*(?:[^<>\s]*<)?([A-Z0-9._%+\-]+@([A-Z0-9.\-]+\.[A-Z]{2,}))/iu', $texte, $m) !== 1) {
            return [];
        }
        $labels = array_reverse(explode('.', mb_strtolower($m[2], 'UTF-8')));
        $jetons = [];
        foreach ($labels as $position => $label) {
            if ($position === 0) {
                continue;   // extension
            }
            $jeton = str_replace(' ', '', self::normaliser(str_replace(['-', '_'], ' ', $label)));
            if ($jeton !== '' && !in_array($jeton, self::DOMAINES_FONCTION, true)) {
                $jetons[] = $jeton;
            }
        }

        return array_values(array_unique($jetons));
    }

    /**
     * La forme affichée d'une marque dans le texte, à partir du jeton du domaine : une suite de mots
     * dont la concaténation normalisée égale le jeton. « modelemerlin » donne « MODELE MERLIN ».
     */
    private static function formeLueDansTexte(string $texte, string $jeton): ?string
    {
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            if (preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’\-&.]*/u', $ligne, $m) === false) {
                continue;
            }
            $tokens = $m[0];
            foreach ($tokens as $debut => $token) {
                $concat = '';
                for ($fin = $debut; $fin < count($tokens) && $fin < $debut + 5; $fin++) {
                    $concat .= str_replace(' ', '', self::normaliser((string) $tokens[$fin]));
                    if ($concat === $jeton) {
                        $forme = trim(implode(' ', array_slice($tokens, $debut, $fin - $debut + 1)));
                        // Une forme tout en minuscules n'est qu'un fragment d'adresse : on préfère
                        // l'occurrence affichée (majuscules, casse commerciale) plus loin dans le texte.
                        if (preg_match('/^\p{Lu}/u', $forme) === 1) {
                            return $forme;
                        }
                    }
                    if (mb_strlen($concat) > mb_strlen($jeton)) {
                        break;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Une marque plausible : pas une phrase, pas un libellé de produit, pas une adresse, pas un nom de
     * personne ; elle est corroborée par une adresse ou une mention légale voisine. Une marque d'un seul
     * mot doit en plus se répéter dans la pièce (logo + pied de page) — « Mégamart » oui, « France » non.
     *
     * @param list<string>            $lignes
     * @param list<string>            $destinataires
     */
    private static function candidatMarque(string $candidat, string $proprietaire, array $lignes, int $indexLigne, array $destinataires, bool $domaine = false): bool
    {
        $candidat = trim($candidat);
        if ($candidat === '' || mb_strlen($candidat) < 2 || mb_strlen($candidat) > 80) {
            return false;
        }
        if (preg_match('/\d|@|:/u', $candidat) === 1 || str_contains($candidat, '..')) {
            return false;
        }
        $motsCandidat = preg_split('/\s+/', trim($candidat)) ?: [];
        if (self::emetteurRessemblePhrase($candidat) && !self::estMajusculesOrganisation($candidat)
            && count($motsCandidat) > 1) {
            return false;
        }
        // Une marque d'un seul mot (« Mégamart ») passe le filtre de phrase plus bas, avec la preuve
        // qu'elle se répète dans la pièce et qu'une adresse la suit.
        if (preg_match('/^(monsieur|madame|mme|m\.|mr\.|mlle|situation de)\b/iu', $candidat) === 1) {
            return false;
        }
        // Un mot générique seul (« INFORMATION », « COMMUNICATION », « Crédit » d'une colonne de
        // tableau) n'est pas une marque. Un jeton d'un ou deux caractères non plus.
        if (count($motsCandidat) === 1) {
            $seul = self::normaliser($candidat);
            if (mb_strlen($seul) < 3 || in_array($seul, ['information', 'informations', 'communication',
                'avis', 'note', 'message', 'courrier', 'document', 'documents', 'page', 'date', 'total',
                'merci', 'objet', 'concerne', 'service', 'contact', 'credit', 'debit', 'poste', 'solde',
                'montant', 'compte', 'numero', 'reference', 'iban', 'tva', 'client', 'adresse', 'facture',
                'contrat', 'releve', 'decompte', 'annexe', 'liste'], true)) {
                return false;
            }
        }
        $n = self::normaliser($candidat);
        if ($n === '' || in_array($n, ['france', 'suisse', 'belgique', 'italie', 'allemagne', 'europe'], true)) {
            return false;
        }
        // Un fragment de phrase commençant par une préposition ou un article n'est pas une marque.
        if (preg_match('/^(adresse|adresse principale|si |la |le |les |nous |vous |votre |notre |mon |ma |mes |ton |ta |tes |d |de |du |des |en |pour |avec |a |au |aux |chez |par |sur |donnees relatives)\b/', $n) === 1
            || preg_match('/\b(en|de|des|ces)\s+(assurance|assurances|banque|banques|service|services)\b/', $n) === 1) {
            return false;
        }
        $motsBruts = preg_split('/\s+/', $n) ?: [];
        $particules = ['de', 'du', 'des', 'la', 'le', 'd', 'van', 'von', 'del', 'di', 'et', 'sa', 'ag', 'sarl', 'sagl', 'gmbh'];
        if (array_filter($motsBruts, static fn (string $mot): bool => strlen($mot) <= 2 && !in_array($mot, $particules, true)) !== []) {
            return false;
        }
        foreach (self::MOTS_PRODUIT as $produit) {
            if ($n === $produit || str_starts_with($n, $produit . ' ')) {
                return false;
            }
        }
        foreach (self::MOTS_ADRESSE as $mot) {
            if ($n === $mot || str_starts_with($n, $mot . ' ')) {
                return false;
            }
        }
        foreach (self::MOTS_TITRE_PIECE as $motif) {
            if ($n === $motif || str_starts_with($n, $motif . ' ')) {
                return false;
            }
        }
        // « Copie Ticket de caisse numérique » : un libellé de pièce précédé de « copie ».
        if (preg_match('/^copie\s/', $n) === 1) {
            return false;
        }
        $destinataires = array_map(static fn (string $d): string => self::normaliser($d), $destinataires);
        if (in_array($n, $destinataires, true)) {
            return false;
        }
        $p = self::normaliser($proprietaire);
        if ($p !== '' && ($n === $p || str_contains($n, $p) || str_contains($p, $n))) {
            return false;
        }
        $mots = preg_split('/\s+/', $n) ?: [];
        if (count($mots) > 6) {
            return false;
        }
        $institution = self::contientMarqueInstitutionnelle($n);
        $forme = self::aUneFormeJuridique($candidat);
        $majuscules = self::estMajusculesOrganisation($candidat);
        // Une forme juridique dans un bruit OCR ne suffit pas : la ligne doit passer le filtre
        // complet des émetteurs (mots courts, prépositions, vocabulaire de type…).
        if ($forme && !self::candidatEmetteur($candidat, $proprietaire)) {
            return false;
        }
        if ($institution || $forme || $majuscules || $domaine) {
            return count($mots) > 1 || $majuscules || $institution;
        }
        if (!self::contexteAdresseOuForme($lignes, $indexLigne)) {
            return false;
        }
        // Sans forme juridique ni marque institutionnelle, seule une marque RÉPÉTÉE dans la pièce
        // (logo, pied de page, domaine) est un émetteur. Un bloc destinataire ou un nom de personne,
        // qui n'apparaît qu'une fois, ne crée pas un dossier.
        return preg_match('/^\p{Lu}/u', $candidat) === 1
            && self::occurrencesDansLignes($candidat, $lignes) >= 2;
    }

    /**
     * La zone autour de la ligne porte une adresse ou une mention légale.
     *
     * @param list<string> $lignes
     */
    private static function contexteAdresseOuForme(array $lignes, int $indexLigne): bool
    {
        $contexte = implode("\n", array_slice($lignes, max(0, $indexLigne), 3));
        if (self::aUneFormeJuridique($contexte)) {
            return true;
        }
        if (preg_match('/\b(?:rue|route|avenue|chemin|place|allee|allée|quai|boulevard|case postale|postfach|zi|zone industrielle|zone commerciale)\b/iu', $contexte) === 1) {
            return true;
        }

        return preg_match('/(?:\b\d{4,5}\s+\p{L})|(?:\bCH-\d{4}\b)/u', $contexte) === 1;
    }

    /** @param list<string> $lignes */
    private static function occurrencesDansLignes(string $candidat, array $lignes): int
    {
        $n = self::normaliser($candidat);
        $compte = 0;
        foreach ($lignes as $ligne) {
            $nLigne = self::normaliser($ligne);
            $cherche = ' ' . $n . ' ';
            $position = $n === '' ? false : strpos(' ' . $nLigne . ' ', $cherche);
            if ($position === false) {
                continue;
            }
            // Une occurrence collée à un code postal ou suivie d'un mot de rue est une ADRESSE,
            // pas la marque (« 25000 Besançon », « Besançon Rue … »).
            $avant = substr(' ' . $nLigne . ' ', max(0, (int) $position - 8), 8);
            $apres = substr(' ' . $nLigne . ' ', (int) $position + strlen($cherche) - 1, 20);
            if (preg_match('/\b\d{4,5}\s*$/', $avant) === 1
                || preg_match('/^\s*(?:rue|route|avenue|chemin|place|allee|quai|boulevard)\b/', $apres) === 1) {
                continue;
            }
            $compte++;
        }

        return $compte;
    }

    /** Une raison sociale écrite en majuscules (au moins deux mots) : jamais une phrase de corps. */
    private static function estMajusculesOrganisation(string $nom): bool
    {
        $lettres = preg_match_all('/\p{L}/u', $nom);
        $majuscules = preg_match_all('/\p{Lu}/u', $nom);
        if ($lettres === false || $majuscules === false || $lettres < 4 || $majuscules < $lettres * 0.8) {
            return false;
        }
        $mots = preg_split('/\s+/', self::normaliser($nom)) ?: [];

        // Des mots ENTIÈREMENT génériques (« BANQUE & ASSURANCES ») ne font pas une organisation :
        // il faut au moins un mot distinctif, comme pour tout nom d'émetteur.
        return count($mots) >= 2 && self::motsSignificatifs($nom) !== []
            && self::contientMarqueInstitutionnelle(self::normaliser($nom));
    }

    /** Une organisation (banque, caisse, étude, autorité…) sans forme juridique explicite. */
    private static function contientMarqueInstitutionnelle(string $n): bool
    {
        return preg_match('/\b(banque|banques|assurance|assurances|credit|caisse|mutuelle|raiffeisen|cler|postfinance|ubs|bcv|office|commune|canton|tribunal|cour|justice|etude|notaire|avocat|fiduciaire|energie|energies|poste|administration|departement|hopital|clinique|steueramt|steuerverwaltung|verwaltung|amministrazione|fiscale|amt|gericht|tribunale)\b/', $n) === 1;
    }

    private static function aUneFormeJuridique(string $nom): bool
    {
        return preg_match('/' . self::FORMES_JURIDIQUES . '/iu', $nom) === 1;
    }

    /** Une ligne qui commence par un mot d'adresse est une adresse, pas une marque. */
    private static function commenceParMotAdresse(string $n): bool
    {
        foreach (self::MOTS_ADRESSE as $mot) {
            if ($n === $mot || str_starts_with($n, $mot . ' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Un émetteur DÉJÀ ENREGISTRÉ est-il crédible ? Oui pour une raison sociale, une forme juridique,
     * un nom propre ou une marque ; non pour une phrase, une date ou un fragment de pied de page.
     * Sert au reclassement : on ne remplace pas un nom crédible par rien.
     */
    public static function emetteurCredible(?string $nom): bool
    {
        $nom = trim((string) $nom);
        if ($nom === '' || mb_strlen($nom) < 2 || mb_strlen($nom) > 100) {
            return false;
        }
        if (preg_match('/\d|@|https?:/iu', $nom) === 1) {
            return false;
        }
        if (!self::emetteurRessemblePhrase($nom)) {
            return true;
        }

        // Un nom propre ou une marque d'un seul mot (« Mégamart ») reste un nom : le filtre de phrase est
        // plus strict que la règle de conservation. Les libellés génériques restent refusés.
        $n = self::normaliser($nom);
        if (in_array($n, ['information', 'assurance', 'facture', 'contrat', 'releve', 'decompte', 'attestation',
            'decision', 'courrier', 'autre', 'divers', 'page', 'date', 'total', 'france', 'suisse'], true)) {
            return false;
        }

        return preg_match('/^\p{Lu}[\p{L}\'’\-]{2,}$/u', $nom) === 1;
    }

    /**
     * Une ligne qui ressemble à une phrase (verbe conjugué, longueur, ponctuation de phrase, pronoms)
     * n'est jamais une raison sociale. Le filtre est volontairement large : mieux vaut un émetteur vide.
     */
    public static function emetteurRessemblePhrase(string $nom): bool
    {
        $nom = trim($nom);
        if ($nom === '') {
            return true;
        }
        $n = self::normaliser($nom);
        $mots = $n !== '' ? (preg_split('/\s+/', $n) ?: []) : [];
        if ($mots === [] || count($mots) > 8 || mb_strlen($nom) > 100) {
            return true;
        }
        if (preg_match('/[!?;]$/u', $nom) === 1) {
            return true;
        }
        if (str_ends_with($nom, '.') && preg_match('/(?:s\.?\s*a\.?|a\.?\s*g\.?|sàrl\.?|gmbh\.?)$/iu', $nom) !== 1) {
            return true;
        }
        // Un libellé de produit ou de garantie (« Assurance habitation », « Prime assurance
        // emprunteur ») n'est pas une organisation, même s'il contient un mot institutionnel.
        if (!self::aUneFormeJuridique($nom)) {
            foreach (self::MOTS_PRODUIT as $produit) {
                if ($n === $produit || str_starts_with($n, $produit . ' ')) {
                    return true;
                }
            }
        }
        if (preg_match('/(?:^|\s)(contactez|contact|envoyez|veuillez|merci|consultez|cliquez|demandez|adressez|telephonez|appelez|informez|sachez|notez|rendez|requier|requiert|consultation|concernant|relatif|selon|nous|vous|notre|votre|nos|vos|mes|mon|ma)(?:\s|$)/u', $n) === 1) {
            return true;
        }
        // Une mention de service ou de pied de page n'est jamais une raison sociale, même courte.
        if (preg_match('/\b(formulaire|via|disposition|horaires?|mentions? legales?|conditions? generales?|pour toute question|en cas de|nous contacter|rendez vous|du lundi au vendredi|service relation|service client|service clientele|reclamations?)\b/', $n) === 1) {
            return true;
        }
        if (str_contains($nom, ',') && count($mots) >= 4) {
            return true;
        }
        $institution = preg_match('/\b(services|service|offices|office|communes|commune|comune|canton|tribunal|cour|justice|etudes|etude|banques|banque|assurances|assurance|fondations|fondation|associations|association|administration|departement|caisse|mutuelle|hopital|clinique|avocat|notaire|fiduciaire|societe|entreprise|atelier|groupe|steueramt|steuerverwaltung|verwaltung|amministrazione|fiscale|amt|gericht|tribunale)\b/u', $n) === 1;
        $liaisons = preg_match_all('/\b(le|la|les|de|du|des|et|ou|au|aux|pour|par|sur|dans|avec|sans|ce|cette|ces|il|elle|ils|elles|on|est|sont|a|ont)\b/u', $n);
        if (!$institution && $liaisons >= 4 && count($mots) >= 6) {
            return true;
        }
        // Un mot significatif seul n'est pas une raison sociale, sauf jeton de marque en capitales
        // (« CSS Assurance ») ou institution reconnue (« Assurances du Rivage SA »). Aucun mot
        // significatif (« Assurance véhicules ») n'est jamais un émetteur.
        $significatifs = count(self::motsSignificatifs($nom));
        if ($significatifs === 0) {
            return true;
        }
        // Une forme juridique (Sàrl, SA, SAS…) est à elle seule la preuve d'une organisation, même
        // quand le nom distinctif est un seul mot (« Comptaline Sàrl »). Sans elle, un mot significatif
        // seul reste un libellé de produit (« Assurance véhicules ») et n'est jamais un émetteur.
        if ($significatifs < 2 && !self::contientJetonDeMarque($nom) && !$institution
            && !self::aUneFormeJuridique($nom)) {
            return true;
        }

        return false;
    }

    private static function contientJetonDeMarque(string $nom): bool
    {
        foreach (preg_split('/\s+/', $nom) ?: [] as $mot) {
            $mot = trim($mot, " .,;:!?'’()[]{}");
            if (preg_match('/^[A-ZÀ-ÖØ-Þ][A-ZÀ-ÖØ-Þ0-9&.\-]{1,}$/u', $mot) === 1
                && !in_array(self::normaliser($mot), self::MOTS_VIDES, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> Noms situés dans le bloc postal du destinataire, jamais des émetteurs. */
    public static function lireDestinataires(string $texte): array
    {
        $lignes = preg_split('/\R/', mb_substr($texte, 0, 1200)) ?: [];
        $resultat = [];
        foreach ($lignes as $i => $ligne) {
            $candidat = self::extraireOrganisation($ligne);
            if ($candidat === '' || !self::candidatEmetteur($candidat, '')) {
                continue;
            }
            $voisines = implode("\n", array_slice($lignes, $i + 1, 3));
            $avant = implode("\n", array_slice($lignes, max(0, $i - 2), min(2, $i)));
            $apresMadameMonsieur = preg_match('/\b(madame|monsieur)\b/ui', $avant) === 1;
            $blocPostal = preg_match('/\b(rue|route|avenue|chemin|place|allee|allée)\b/ui', $voisines) === 1
                && preg_match('/(?m)^\s*\d{4}\s+\p{L}/u', $voisines) === 1;
            // Un bloc postal anonyme n'est une destination que si un autre en-tête institutionnel
            // apparaît ensuite : cela évite de rejeter l'adresse normale d'un expéditeur seul.
            $autreEntete = false;
            if ($blocPostal) {
                foreach (array_slice($lignes, $i + 1, 20) as $decalage => $suivante) {
                    // Un champ étiqueté (« Employeur : … », « Client : … ») n'est pas un second en-tête.
                    if (str_contains($suivante, ':')) {
                        continue;
                    }
                    $autre = self::extraireOrganisation($suivante);
                    // Un second bloc postal voisin d'une civilité est le DESTINATAIRE, pas un
                    // expéditeur : sans cette distinction, l'en-tête de l'expéditeur était pris pour
                    // un destinataire et le bloc du destinataire devenait l'émetteur du document.
                    if ($autre !== '' && self::candidatEmetteur($autre, '') && !self::memeType($autre, $candidat)
                        && !self::lignePorteCivilite($lignes, $i + 1 + $decalage)) {
                        $autreEntete = true;
                        break;
                    }
                }
            }
            if ($apresMadameMonsieur || ($blocPostal && $autreEntete)) {
                $resultat[] = $candidat;
            }
        }

        return array_values(array_unique($resultat));
    }

    /**
     * La ligne voisine (deux avant, deux après) porte une formule de civilité : le bloc est un
     * destinataire. Sert à ne pas compter le bloc du destinataire comme « autre en-tête » quand on
     * cherche l'expéditeur.
     *
     * @param list<string> $lignes
     */
    private static function lignePorteCivilite(array $lignes, int $index): bool
    {
        foreach ([$index - 2, $index - 1, $index + 1, $index + 2] as $voisine) {
            if (isset($lignes[$voisine])
                && preg_match('/\b(?:madame|monsieur|mme)\b/ui', (string) $lignes[$voisine]) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le type est-il ACTIF dans la nomenclature du fonds ?
     *
     * @param list<string> $types
     */
    public static function typeDansNomenclature(?string $type, array $types): bool
    {
        if ($type === null || $types === []) {
            return false;
        }
        foreach ($types as $connu) {
            if (self::memeType($type, (string) $connu)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Repli d'un type absent de la nomenclature : la famille la plus proche qui existe, sinon un
     * type générique actif. Le type lu n'est jamais remplacé silencieusement : le classeur le nomme.
     *
     * @param list<string> $types
     */
    public static function repliNomenclature(string $type, array $types): ?string
    {
        $familles = [
            'Facture' => ['Facture'],
            'Note de crédit' => ['Note de crédit', 'Facture'],
            'Décompte' => ['Décompte', 'Facture', 'Correspondance'],
            'Relevé' => ['Relevé', 'Correspondance', 'Facture'],
            'Police d’assurance' => ['Police d’assurance', 'Contrat'],
            'Avis d’impôt' => ['Avis d’impôt', 'Facture'],
            'Attestation' => ['Attestation', 'Document RH'],
            'Décision' => ['Décision', 'Correspondance', 'Courrier'],
            'Reçu' => ['Reçu', 'Facture'],
            'Document RH' => ['Document RH', 'Attestation'],
            'Contrat' => ['Contrat'],
            'Courrier' => ['Courrier', 'Correspondance'],
        ];
        foreach ($familles[$type] ?? [$type] as $candidat) {
            if (self::typeDansNomenclature($candidat, $types)) {
                return $candidat;
            }
        }
        foreach (['Correspondance', 'Courrier', 'Autre'] as $generique) {
            if (self::typeDansNomenclature($generique, $types)) {
                return $generique;
            }
        }

        return $types[0] ?? null;
    }

    /** Deux noms qui désignent le même dossier métier (un type précis et son type parent). */
    public static function typesCompatibles(?string $a, ?string $b): bool
    {
        if (self::memeType($a, $b)) {
            return true;
        }
        $paire = [self::normaliser((string) $a), self::normaliser((string) $b)];
        sort($paire);

        return in_array($paire, [
            ['decompte', 'facture'],
            ['contrat', 'police d assurance'],
            ['attestation', 'document rh'],
            ['avis d impot', 'facture'],
        ], true);
    }

    /** Parmi deux membres d'une même famille, garder le sous-type utile à l'utilisateur. */
    public static function typeLePlusPrecis(?string $a, ?string $b): ?string
    {
        if (self::memeType($a, $b)) {
            return $a;
        }
        foreach ([['Décompte', 'Facture'], ['Police d’assurance', 'Contrat'], ['Attestation', 'Document RH'], ['Avis d’impôt', 'Facture']] as [$precis, $parent]) {
            if (self::typesCompatibles($a, $b) && (self::memeType($a, $precis) || self::memeType($b, $precis))
                && (self::memeType($a, $parent) || self::memeType($b, $parent))) {
                return $precis;
            }
        }

        return $a ?? $b;
    }

    /**
     * Une proposition IA est crédible seulement si son nom est lisible et ressemble à une organisation.
     *
     * @param list<string> $destinatairesConnus
     */
    public static function emetteurIaCredible(string $texte, ?string $nom, string $proprietaire = '', array $destinatairesConnus = []): ?string
    {
        if ($nom === null) {
            return null;
        }
        $candidat = self::canonicaliserEmetteur(self::nettoyer($nom));

        $destinataires = array_merge(self::lireDestinataires($texte), $destinatairesConnus);

        return !self::estDestinataire($candidat, $destinataires)
            && self::candidatEmetteur($candidat, $proprietaire) && self::nomSeLit($texte, $candidat) ? $candidat : null;
    }

    /**
     * Destinataire connu : OCR toléré à deux lettres, préfixes postaux sans valeur métier ignorés.
     *
     * @param list<string> $destinataires
     */
    private static function estDestinataire(string $candidat, array $destinataires): bool
    {
        $normalise = static function (string $nom): string {
            $nom = preg_replace('/^\s*(?:(?:situation\s+de)|madame|monsieur|mme|m\.)\s+/ui', '', $nom) ?? $nom;

            return self::normaliser($nom);
        };
        $candidat = $normalise($candidat);
        if ($candidat === '') {
            return false;
        }
        foreach ($destinataires as $destinataire) {
            $destinataire = $normalise((string) $destinataire);
            if ($destinataire === '') {
                continue;
            }
            if ($candidat === $destinataire) {
                return true;
            }
            // Deux substitutions OCR sur un nom d'entreprise suffisamment long ne créent pas un émetteur.
            if (min(strlen($candidat), strlen($destinataire)) >= 8 && levenshtein($candidat, $destinataire) <= 2) {
                return true;
            }
        }

        return false;
    }

    /** Le nom se lit-il vraiment dans le texte ? (le modèle recopie volontiers un nom de sa liste) */
    public static function nomSeLit(string $texte, string $nom): bool
    {
        $mots = self::motsSignificatifs($nom);
        if ($mots === [] || trim($texte) === '') {
            return false;
        }

        $texteMots = self::motsSignificatifs($texte);

        return array_values(array_diff($mots, $texteMots)) === [];
    }

    /** Rapproche IA/texte sans être piégé par casse, accents, ponctuation ou forme juridique. */
    public static function emetteursCorrespondent(?string $a, ?string $b): bool
    {
        $motsA = self::motsSignificatifs((string) $a);
        $motsB = self::motsSignificatifs((string) $b);
        if ($motsA === [] || $motsB === []) {
            return false;
        }
        if (self::memeType($a, $b)) {
            return true;
        }
        $communs = array_values(array_intersect($motsA, $motsB));
        if ($communs === []) {
            return false;
        }

        // Une inclusion complète (p. ex. « Banque du Lac SA » / « Banque du Lac AG ») est une
        // concordance. Un seul mot générique a déjà été exclu par motsSignificatifs().
        return array_values(array_diff($motsA, $motsB)) === [] || array_values(array_diff($motsB, $motsA)) === [];
    }

    /**
     * Une forme juridique ne doit pas créer un deuxième dossier. En l'absence d'un premier choix
     * humain déjà mémorisé, la forme suisse francophone est le repli commun : AG/S.A. -> SA,
     * Sarl -> Sàrl. GmbH reste GmbH : rapprocher n'autorise jamais à traduire une forme juridique.
     */
    public static function canonicaliserEmetteur(string $nom): string
    {
        $nom = self::nettoyer($nom);
        $nom = preg_replace_callback('/\b(s\.?\s*a\.?|ag|sàrl|sarl|gmbh)\b/ui', static function (array $m): string {
            $forme = self::normaliser($m[1]);

            return in_array($forme, ['s a', 'sa', 'ag'], true) ? 'SA' : ($forme === 'gmbh' ? 'GmbH' : 'Sàrl');
        }, $nom) ?? $nom;

        return trim((string) preg_replace('/\s+/', ' ', $nom));
    }

    /** Un Document RH n'est valide que si le propriétaire de la GED (GED_ORGANISATION) figure dans la pièce. */
    public static function proprietaireDansTexte(string $texte, string $proprietaire): bool
    {
        return trim($proprietaire) !== '' && self::nomSeLit($texte, $proprietaire);
    }

    /**
     * La date d'émission : une date suisse située dans une ligne qui la qualifie (« <lieu>, le … »,
     * « Date d'émission : … », « Date : … »). Une date de naissance, une période de prestation ou un
     * millésime historique ne peuvent donc pas gagner parce qu'ils apparaissent plus haut dans l'OCR.
     */
    public static function dateEnTete(string $texte): ?string
    {
        $lignes = preg_split('/\R/', mb_substr($texte, 0, 2000)) ?: [];
        $dernierIndiceFacture = -99;
        $ligneDocument = 0;
        $contexteDate = 0;
        foreach ($lignes as $index => $ligne) {
            $normalise = self::normaliser($ligne);
            if (preg_match('/\b(naissance|ne le|nee le|periode|prestation|depuis|archive|ancien(?:ne)?)\b/', $normalise) === 1) {
                continue;
            }
            if (trim($normalise) !== '') {
                $ligneDocument++;
            }
            if (preg_match('/\b(facture|invoice|rechnung|fattura)\b|\bn[°o]\s*[a-z0-9]/iu', $ligne) === 1) {
                $dernierIndiceFacture = $index;
            }
            if (preg_match('/\b(date(?:\s+de\s+facture)?|datum|rechnungsdatum|data(?:\s+fattura)?)\b/ui', $ligne) === 1) {
                // Dans les scans, le libellé est souvent dans une colonne et la valeur juste dessous.
                $contexteDate = 2;
            }
            if (preg_match('/\b(echeance|échéance|due date|zahlbar|scadenza)\b/u', $ligne) === 1) {
                continue;
            }
            if (preg_match('/\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})\b/', $ligne, $m) === 1) {
                $estDateDocument = preg_match('/\b(date|datum|data|rechnungsdatum)\b|,\s*le\s+\d{1,2}[.\/-]|\b(?:le|den|il)\s+\d{1,2}[.\/-]/iu', $ligne) === 1
                    || $contexteDate > 0 || $ligneDocument <= 6 || $index - $dernierIndiceFacture <= 2;
                if ($estDateDocument) {
                    $date = sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
                    if (checkdate((int) $m[2], (int) $m[1], (int) $m[3]) && self::datePlausible($date)) {
                        return $date;
                    }
                }
            }
            if (preg_match('/(?:(?:,\s*|\b)(?:le|den|il)\s+)?(\d{1,2})(?:er|e|ème|eme|\.)?\s+([a-zà-ÿ]{3,})\.?\s+(\d{4})\b/iu', $ligne, $m) === 1
                && ($contexteDate > 0 || $index - $dernierIndiceFacture <= 2
                    || preg_match('/(?:,\s*|\b)(?:le|den|il)\s+/iu', $ligne) === 1)) {
                $mois = self::mois($m[2]);
                if ($mois !== null) {
                    $date = sprintf('%04d-%02d-%02d', (int) $m[3], $mois, (int) $m[1]);
                    if (checkdate($mois, (int) $m[1], (int) $m[3]) && self::datePlausible($date)) {
                        return $date;
                    }
                }
            }
            if ($contexteDate > 0) {
                $contexteDate--;
            }
        }

        return null;
    }

    /**
     * Date du document selon son type : la fin de période pour un relevé, sinon la date d'émission
     * qualifiée, jamais la première date rencontrée dans le texte.
     */
    public static function dateDocument(string $texte, ?string $type = null): ?string
    {
        $fin = self::dateFinPeriode($texte);
        if ($fin !== null && ($type === null || self::memeType($type, 'Relevé') || self::memeType($type, 'Décompte'))) {
            return $fin;
        }
        $emission = self::dateEmission($texte);
        if ($emission !== null) {
            return $emission;
        }

        // Pour les autres types, une période de prestation n'est jamais la date du document.
        return self::dateEnTete($texte);
    }

    /** Fin d'une période « du 01.01.2022 au 17.01.2025 » (FR/DE/IT/EN, tiret ou « au/bis »). */
    public static function dateFinPeriode(string $texte): ?string
    {
        $motifs = [
            '/\b(?:du|vom|dal|from|période|periode|zeitraum)\b[^\d]{0,30}(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4})\s*(?:au|bis|al|to|[-–])\s*(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4})\b/iu',
            '/\b(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4})\s*(?:au|bis|al|to|[-–])\s*(\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4})\b/iu',
        ];
        foreach ($motifs as $motif) {
            if (preg_match($motif, $texte, $m) === 1) {
                $date = self::dateChiffres($m[2]);
                if (self::datePlausible($date)) {
                    return $date;
                }
            }
        }

        return null;
    }

    /** Date explicitement qualifiée (« Date d'émission », « Rechnungsdatum », « <lieu>, le … »). */
    public static function dateEmission(string $texte): ?string
    {
        foreach (preg_split('/\R/', mb_substr($texte, 0, 2000)) ?: [] as $ligne) {
            $normalise = self::normaliser($ligne);
            if (preg_match('/\b(naissance|ne le|nee le|periode|prestation|depuis|archive|ancien(?:ne)?|echeance|due date|zahlbar)\b/', $normalise) === 1) {
                continue;
            }
            $qualifiee = preg_match('/\b(date\s*(?:d\s*emission|de\s*facture|d\s*envoi)?|datum|rechnungsdatum|data\s*fattura|invoice date)\b/ui', $ligne) === 1
                || preg_match('/,\s*le\s+\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4}/ui', $ligne) === 1;
            if (!$qualifiee) {
                continue;
            }
            if (preg_match('/\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})\b/', $ligne, $m) === 1) {
                $date = sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
                if (self::datePlausible($date)) {
                    return $date;
                }
            }
            if (preg_match('/(?:(?:,\s*|\b)(?:le|den|il)\s+)?(\d{1,2})(?:er|e|ème|eme|\.)?\s+([a-zà-ÿ]{3,})\.?\s+(\d{4})\b/iu', $ligne, $m) === 1) {
                $mois = self::mois($m[2]);
                if ($mois !== null) {
                    $date = sprintf('%04d-%02d-%02d', (int) $m[3], $mois, (int) $m[1]);
                    if (self::datePlausible($date)) {
                        return $date;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Total TTC d'une facture lu dans le texte. Les lignes « sous-total », « TVA » et « acompte » ne
     * sont jamais prises pour le total ; le dernier montant de la ligne « Total TTC » l'emporte.
     */
    public static function montantTotalTtc(string $texte): ?float
    {
        $meilleur = null;
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            $n = self::normaliser($ligne);
            if (preg_match('/\b(sous total|sous-total|total ht|total hors taxe|tva|acompte|solde|rabais|remise)\b/', $n) === 1) {
                continue;
            }
            if (preg_match('/\b(total ttc|montant total|total a payer|total general|net a payer|gesamtbetrag|totale)\b/', $n) !== 1) {
                continue;
            }
            $montants = self::montantsDeLigne($ligne);
            if ($montants !== []) {
                $meilleur = end($montants);
            }
        }
        if ($meilleur !== null) {
            return $meilleur;
        }
        // Dernier repli : une ligne « Total » simple, hors sous-total et TVA.
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            $n = self::normaliser($ligne);
            if (preg_match('/\btotal\b/', $n) === 1 && preg_match('/\b(sous total|sous-total|total ht|tva)\b/', $n) !== 1) {
                $montants = self::montantsDeLigne($ligne);
                if ($montants !== []) {
                    return end($montants);
                }
            }
        }

        return null;
    }

    /** @return list<float> */
    private static function montantsDeLigne(string $ligne): array
    {
        if (preg_match_all('/(?:CHF|EUR|€)?\s*(\d{1,3}(?:[ \x{00A0}\'’.]\d{3})*(?:[.,]\d{2})|\d+[.,]\d{2})/u', $ligne, $m) === false) {
            return [];
        }
        $montants = [];
        foreach ($m[1] as $brut) {
            $valeur = self::parseMontant((string) $brut);
            if ($valeur !== null && $valeur > 0) {
                $montants[] = $valeur;
            }
        }

        return $montants;
    }

    private static function parseMontant(string $brut): ?float
    {
        $brut = str_replace([' ', "\u{00A0}", "'", '’'], '', trim($brut));
        if ($brut === '') {
            return null;
        }
        $dernierPoint = strrpos($brut, '.');
        $derniereVirgule = strrpos($brut, ',');
        if ($dernierPoint !== false && $derniereVirgule !== false) {
            // Le séparateur le plus à droite est le décimal.
            $brut = $dernierPoint > $derniereVirgule
                ? str_replace(',', '', $brut)
                : str_replace('.', '', str_replace(',', '.', $brut));
        } elseif ($derniereVirgule !== false) {
            $brut = str_replace(',', '.', $brut);
        } elseif ($dernierPoint !== false && strlen(substr($brut, $dernierPoint + 1)) === 3) {
            // 1.234 : séparateur de milliers suisse.
            $brut = str_replace('.', '', $brut);
        }

        return is_numeric($brut) ? (float) $brut : null;
    }

    private static function dateChiffres(string $valeur): ?string
    {
        if (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/', trim($valeur), $m) !== 1) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
    }

    /** Date documentaire acceptable : du 01.01.1990 à aujourd'hui + 31 jours inclus. */
    public static function datePlausible(?string $date): bool
    {
        if ($date === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }
        $valeur = new \DateTimeImmutable($date);
        $minimum = new \DateTimeImmutable('1990-01-01');
        $maximum = (new \DateTimeImmutable('today'))->modify('+31 days');

        return $valeur >= $minimum && $valeur <= $maximum;
    }

    /**
     * Première date lisible dans TOUT le texte de la pièce, dans l'esprit du `parse_date` de
     * Paperless-ngx : on parcourt le texte de gauche à droite et l'on retient la première forme
     * reconnue et plausible. Contrairement à `dateEnTete()`, qui qualifie une date d'en-tête, cette
     * lecture accepte tout le texte (les vecteurs de parité rejouent l'analyse Paperless) et reconnaît
     * FR/DE/IT/EN, mois en toutes lettres ou abrégés, ordinaux anglais et années sur deux chiffres.
     * Un nombre de six ou huit chiffres collés (« 130218 », « 20180213 ») n'est jamais une date.
     */
    public static function dateDansTexte(string $texte): ?string
    {
        $motif = '/(?:\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4}|\d{2})\b)'
            . '|(?:\b(\d{1,2})(?:st|nd|rd|th)?[.\- \/]+(\p{L}{3,9})\.?[.\- \/]+(\d{4})\b)'
            . '|(?:\b(\p{L}{3,9})\s+(\d{1,2}),\s*(\d{4})\b)'
            . '|(?:\b(\p{L}{3,9})\s+(\d{4})\b)/iu';

        if (preg_match_all($motif, $texte, $trouves, PREG_SET_ORDER) === false) {
            return null;
        }
        foreach ($trouves as $trouve) {
            $date = self::interpreterDate($trouve);
            if ($date !== null && self::datePlausible($date)) {
                return $date;
            }
        }

        return null;
    }

    /**
     * Traduit une correspondance de `dateDansTexte()` en ISO ; null si la forme n'est pas une date.
     *
     * @param array<int, string> $trouve
     */
    private static function interpreterDate(array $trouve): ?string
    {
        $jour = (string) ($trouve[1] ?? '');
        if ($jour !== '') {
            return self::dateIso((int) $jour, (int) ($trouve[2] ?? 0), self::anneeComplete((string) ($trouve[3] ?? '')));
        }
        $jour = (string) ($trouve[4] ?? '');
        if ($jour !== '') {
            return self::dateIso((int) $jour, self::mois((string) ($trouve[5] ?? '')) ?? 0, (int) ($trouve[6] ?? 0));
        }
        $mois = (string) ($trouve[7] ?? '');
        if ($mois !== '') {
            return self::dateIso((int) ($trouve[8] ?? 0), self::mois($mois) ?? 0, (int) ($trouve[9] ?? 0));
        }
        $mois = (string) ($trouve[10] ?? '');
        if ($mois !== '') {
            return self::dateIso(1, self::mois($mois) ?? 0, (int) ($trouve[11] ?? 0));
        }

        return null;
    }

    /** Une date ISO seulement si le jour et le mois existent vraiment (jour 1 pour un mois seul). */
    private static function dateIso(int $jour, int $mois, int $annee): ?string
    {
        if ($mois < 1 || $mois > 12 || !checkdate($mois, $jour, $annee)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $annee, $mois, $jour);
    }

    /** Une année sur deux chiffres : 18 -> 2018, 98 -> 1998 (comme dateparser/Paperless). */
    private static function anneeComplete(string $annee): int
    {
        if (strlen($annee) === 2) {
            $valeur = (int) $annee;

            return $valeur < 70 ? 2000 + $valeur : 1900 + $valeur;
        }

        return (int) $annee;
    }

    /**
     * Le titre de la pièce : ligne « Concerne », sinon le numéro (facture, note de crédit, reçu…),
     * sinon type + émetteur + date. Un numéro PUREMENT numérique (« 005 », « 2026-222 ») n'est pas
     * un titre : on lit alors la ligne de titre de la pièce, sinon type + émetteur + date. Jamais le
     * nom du fichier ni du lot d'ingestion.
     */
    public static function titrePiece(string $texte, ?string $type, ?string $emetteur, ?string $date): ?string
    {
        // Une ligne de titre de la pièce (« CONFIRMATION DE COMMANDE N° NET-… », « FACTURE N° AE-… »)
        // décrit mieux la pièce que la référence seule : le numéro ne dit pas ce qu'est le document.
        // Un relevé est identifié par sa banque et sa période : un titre générique (« RELEVE DE
        // COMPTE ») perdrait ces deux informations, on garde donc type + émetteur + date.
        $ligne = self::ligneTitre($texte);
        if ($ligne !== null && !self::memeType($type, 'Relevé')) {
            return $ligne;
        }

        // Repli : le numéro de la pièce, seulement quand aucune ligne de titre n'a été lue. Un numéro
        // PUREMENT numérique ne dit rien de la nature du document ; la ligne de titre est alors exigée.
        if (!self::memeType($type, 'Relevé')
            && preg_match('/\b(?:N°|Nr\.|No\.)\s*([A-Z0-9][A-Z0-9\-\/\.]{2,})/iu', $texte, $m) === 1) {
            $numero = trim($m[1], " \t\n\r\0\x0B.,-/");
            if ($numero !== '' && self::titreUtilisable($numero)) {
                return mb_substr($numero, 0, 200);
            }
        }
        // À défaut de ligne de titre et de numéro, l'objet de la lettre (« Objet : … ») décrit la pièce
        // mieux que le repli type + émetteur + date. Une phrase de service reste écartée par
        // titreUtilisable().
        if (preg_match('/^\s*[#>*_\s]*(?:Concerne|Objet|Betreff|Oggetto)\s*:\s*(.+?)\s*$/mi', $texte, $m) === 1) {
            $t = self::nettoyer($m[1]);
            if ($t !== '' && self::titreUtilisable($t)) {
                return mb_substr($t, 0, 200);
            }
        }
        $morceaux = [];
        foreach ([$type, $emetteur, $date] as $valeur) {
            if ($valeur !== null && trim($valeur) !== '') {
                $morceaux[] = trim($valeur);
            }
        }

        return $morceaux !== [] ? mb_substr(implode(' ', $morceaux), 0, 200) : null;
    }

    /** La première ligne d'en-tête qui nomme la pièce (« FACTURE N° … », « CONFIRMATION DE COMMANDE … »). */
    private static function ligneTitre(string $texte): ?string
    {
        $lignes = [];
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            if (trim($ligne) !== '') {
                $lignes[] = $ligne;
            }
            if (count($lignes) > 20) {
                break;
            }
        }
        foreach ($lignes as $i => $ligne) {
            $suivante = isset($lignes[$i + 1]) ? self::nettoyer($lignes[$i + 1]) : null;
            // Une ligne de tableau porte plusieurs colonnes : le titre vit souvent dans UNE cellule
            // (« |Facture N° 7516998335|Date : …| »). Nettoyer la ligne entière collerait la date au
            // titre ; on essaie donc les cellules avant la ligne complète.
            $candidats = [];
            if (str_contains($ligne, '|')) {
                $cellules = [];
                foreach (explode('|', $ligne) as $cellule) {
                    if (trim($cellule) !== '') {
                        $cellules[] = $cellule;
                    }
                }
                foreach ($cellules as $position => $cellule) {
                    $candidats[] = [$cellule, $cellules[$position + 1] ?? $suivante];
                }
            }
            $candidats[] = [$ligne, $suivante];
            foreach ($candidats as [$brut, $apresBrut]) {
                $t = self::nettoyer($brut);
                $apres = $apresBrut !== null ? self::nettoyer($apresBrut) : null;
                if (!self::ligneEstTitre($t, $apres)) {
                    continue;
                }
                // « N° 2026-222 » : le libellé du numéro n'est pas le titre.
                $t = trim((string) preg_replace('/\b(?:N°|Nr\.|No\.)\s*/iu', '', $t));
                if ($t !== '' && self::titreUtilisable($t)) {
                    return mb_substr($t, 0, 200);
                }
            }
        }

        return null;
    }

    /**
     * Une ligne de titre COMMENCE par un mot de type de pièce ; un en-tête d'organisation qui le
     * contient (« TRIBUNAL DE POLICE MODELE », « PAPETERIE … SA ») ou une phrase du corps ne
     * deviennent jamais un titre. Un titre d'un seul mot (« JUGEMENT ») n'est admis que s'il est
     * seul au-dessus d'une ligne de date, et non s'il ouvre une phrase.
     */
    private static function ligneEstTitre(string $ligne, ?string $suivante = null): bool
    {
        if ($ligne === '' || mb_strlen($ligne) > 80) {
            return false;
        }
        // Phrase (ponctuation finale) ou organisation (forme juridique) : pas un titre de pièce.
        if (preg_match('/[.!?;:]\s*$/u', $ligne) === 1
            || preg_match('/\b(?:SA|Sàrl|Sarl|AG|GmbH|Sagl)\b/ui', $ligne) === 1) {
            return false;
        }
        $n = self::normaliser($ligne);
        $mots = preg_split('/\s+/', $n) ?: [];
        if (count($mots) < 1 || count($mots) > 12) {
            return false;
        }
        $commenceParType = false;
        foreach (self::MOTS_TITRE_PIECE as $motif) {
            if ($n === $motif || str_starts_with($n, $motif . ' ')) {
                $commenceParType = true;
                break;
            }
        }
        if (!$commenceParType) {
            return false;
        }
        if (count($mots) === 1) {
            return $suivante !== null && self::ligneEstDate($suivante);
        }

        return true;
    }

    /** Une ligne de date (« Modeleville, le 5 mars 2026 », « 07.05.2026 ») sous un titre seul. */
    private static function ligneEstDate(string $ligne): bool
    {
        return preg_match('/\b\d{1,2}(?:er)?\.?\s+[[:alpha:]\.]{3,12}\s+\d{4}\b/ui', $ligne) === 1
            || preg_match('/\b\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}\b/u', $ligne) === 1;
    }

    /** Un titre réduit à une date OCR ou à un nombre nu n'est pas un titre de pièce. */
    public static function titreUtilisable(?string $titre, ?string $nomFichier = null): bool
    {
        $titre = trim((string) $titre);
        if ($titre === '' || self::titrePurementNumerique($titre)) {
            return false;
        }
        if ($nomFichier !== null && trim($nomFichier) !== '') {
            $stem = pathinfo($nomFichier, PATHINFO_FILENAME);
            if ($stem !== '' && self::normaliser($titre) === self::normaliser($stem)) {
                return false;
            }
        }
        // Une référence seule (« NET-2026-0087 », « AP-401 ») ne dit pas ce qu'est la pièce : le
        // numéro est un identifiant, pas un titre. La ligne de titre ou le repli type + émetteur
        // + date décrivent le document.
        if (self::referenceSeule($titre)) {
            return false;
        }

        return preg_match('/^\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}$/', $titre) !== 1
            && preg_match('/^\d{4}[.\/-]\d{1,2}[.\/-]\d{1,2}$/', $titre) !== 1;
    }

    /**
     * Un titre DÉJÀ POSÉ sur une instance est utilisable : un nom de fichier lisible (« Confirmation
     * de commande et CGV Magasin.pdf ») est un vrai titre, seul un nom brut (« 005.pdf », « scan001 »,
     * une référence) n'en est pas un. À la différence de `titreUtilisable`, un titre égal au nom du
     * fichier n'est pas rejeté en bloc : c'est la règle du reclassement (on ne dégrade pas l'existant).
     */
    public static function titreExistantUtilisable(?string $titre, ?string $nomFichier = null): bool
    {
        $titre = trim((string) $titre);
        if (!self::titreUtilisable($titre)) {
            return false;
        }
        if ($nomFichier === null || trim($nomFichier) === '') {
            return true;
        }
        $stem = pathinfo($nomFichier, PATHINFO_FILENAME);
        if ($stem === '' || self::normaliser($titre) !== self::normaliser($stem)) {
            return true;
        }

        return !self::nomFichierBrut($stem);
    }

    /** « 005 », « scan001 », « IMG_2024 », « document 12 » : un nom de fichier ne dit rien de la pièce. */
    private static function nomFichierBrut(string $stem): bool
    {
        $stem = trim($stem);
        if ($stem === '' || self::titrePurementNumerique($stem) || self::referenceSeule($stem)) {
            return true;
        }
        $n = self::normaliser($stem);

        return preg_match('/^(?:scan|scanner|img|image|photo|document|doc|piece|pj|file|fichier|sans titre|nouveau|new|dossier|screenshot|capture)[ _-]*\d*$/', $n) === 1
            || preg_match('/^[a-f0-9]{16,}$/', $n) === 1;
    }

    /**
     * Un titre générique de repli : « Contrat 2016-04-27 », « Autre 2022-03-04 ». Il ne remplace JAMAIS
     * un titre lisible de l'instance ; il peut seulement être remplacé par un titre lu dans la pièce.
     */
    public static function titreGenerique(?string $titre): bool
    {
        $titre = trim((string) $titre);
        if ($titre === '' || preg_match('/\s+\d{4}-\d{2}-\d{2}$/u', $titre) !== 1) {
            return false;
        }
        $prefixe = trim((string) preg_replace('/\s+\d{4}-\d{2}-\d{2}$/u', '', $titre));
        if ($prefixe === '') {
            return true;
        }
        $normalise = self::normaliser($prefixe);
        foreach (array_unique(array_merge(Nomenclature::TYPES_DEFAUT, self::typesConnus())) as $type) {
            $typeNormalise = self::normaliser($type);
            if ($typeNormalise !== '' && ($normalise === $typeNormalise || str_starts_with($normalise, $typeNormalise . ' '))) {
                return true;
            }
        }

        // Un libellé court (≤ 4 mots) sans mot de liaison ni verbe est un repli type + date.
        $mots = preg_split('/\s+/', $normalise) ?: [];

        return count($mots) <= 4 && preg_match('/\b(?:le|la|les|de|du|des|et|a|au|aux|pour|sur|dans|avec|par|en)\b/', $normalise) !== 1;
    }

    /** « NET-2026-0087 », « AP-401 » : un jeton de référence, sans mot qui nomme la pièce. */
    private static function referenceSeule(string $titre): bool
    {
        $titre = trim($titre);

        return preg_match('/^[A-Z0-9]{1,6}(?:[-\/.][A-Z0-9]{1,12})+$/iu', $titre) === 1
            && preg_match('/\d/', $titre) === 1
            && preg_match('/\s/u', $titre) !== 1;
    }

    /** « 005 », « 2026-222 », « 12-345-678 » : un nombre, pas un titre. */
    public static function titrePurementNumerique(?string $titre): bool
    {
        $titre = trim((string) $titre);

        return $titre !== '' && preg_match('/^[\d\s.,\-\/]+$/', $titre) === 1;
    }

    private static function contientMot(string $texteNormalise, string $indice): bool
    {
        return $texteNormalise !== '' && str_contains(' ' . $texteNormalise . ' ', ' ' . $indice . ' ');
    }

    private static function nettoyer(string $ligne): string
    {
        $ligne = preg_replace('/[\p{Z}]+/u', ' ', $ligne) ?? $ligne;
        $ligne = preg_replace('/[`*#_>|]+/', ' ', $ligne) ?? '';

        $ligne = trim((string) preg_replace('/\s+/', ' ', $ligne));
        // Débris de reconnaissance au début d'un logo/pied de page : on ne les garde que s'ils
        // précèdent une vraie raison sociale, contrôlée ensuite par candidatEmetteur().
        $ligne = preg_replace('/^(?:(?:\[[^\]]{0,30}\]|\([^)]{0,30}\)|[^\p{L}\p{N}]+)\s*|(?:xx|ee|ooo|lll)\s+)+/iu', '', $ligne) ?? $ligne;

        return trim($ligne);
    }

    /** Une lettre ne masque pas une police, une facture ou un décompte qu'elle accompagne. */
    private static function porteMarqueurPieceMetier(string $texteNormalise): bool
    {
        foreach (['Police d’assurance', 'Facture', 'Décompte'] as $type) {
            foreach (self::INDICES[$type] as $indice) {
                if (self::contientMot($texteNormalise, $indice)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Extrait une raison sociale d'une ligne de logo/pied de page, sans conserver IBAN, IDE ou colonnes. */
    private static function extraireOrganisation(string $ligne): string
    {
        $ligne = self::nettoyer($ligne);
        if ($ligne === '' || preg_match('/\bpopulation\s+per\.?\b/ui', $ligne) === 1) {
            return '';
        }
        // Une ligne de tableau : la première cellule non vide porte le logo/la marque.
        if (str_contains($ligne, '|')) {
            foreach (explode('|', $ligne) as $cellule) {
                if (trim($cellule) !== '') {
                    $ligne = trim($cellule);
                    break;
                }
            }
        }
        // « S.A. LEROY MERLIN FRANCE - Capital… » : la forme juridique ouvre la mention légale, elle
        // n'est pas le nom. On garde le nom qui la suit.
        $sansForme = preg_replace('/^(?:' . self::FORMES_JURIDIQUES . ')[.]?\s+/iu', '', $ligne) ?? $ligne;
        if (trim($sansForme) !== '') {
            $ligne = trim($sansForme);
        }
        // Un pied de page est une suite de segments : « Bricolux Modèle - 30-32 rue… - S.A.S.U… ».
        // Le premier segment court et sans chiffre est la marque ; les suivants sont l'adresse.
        $segments = preg_split('/\s+[-–—]\s+/u', $ligne) ?: [];
        if (count($segments) > 1) {
            $premier = trim((string) $segments[0]);
            if ($premier !== '' && preg_match('/\d/u', $premier) !== 1
                && count(preg_split('/\s+/', $premier) ?: []) <= 6
                && !self::commenceParMotAdresse(self::normaliser($premier))) {
                $ligne = $premier;
            }
        }
        // Une colonne d'adresse collée à la marque : « Papeterie du Lac SA ZI Les Marinières ».
        $coupe = preg_split('/\s+(?=(?:ZI|Z\.I\.|zone industrielle|zone commerciale|rue|route|avenue|chemin|place|quai|boulevard|case postale|postfach|tel|téléphone|telephone|fax|tva|iban|ide|rcs|capital)\b)/iu', $ligne, 2);
        if (($coupe[0] ?? '') !== '' && trim((string) $coupe[0]) !== $ligne) {
            $ligne = trim((string) $coupe[0]);
        }
        // Une localité collée derrière la marque (« Bricolux Modèle VILLEMODELE ») : un jeton tout en
        // majuscules après deux mots d'une ligne en casse mixte est une adresse, pas la marque.
        $motsLigne = preg_split('/\s+/', $ligne) ?: [];
        $casseMixte = preg_match('/\p{Ll}/u', $ligne) === 1 && preg_match('/\p{Lu}/u', $ligne) === 1;
        if ($casseMixte && count($motsLigne) > 2 && count($motsLigne) <= 5) {
            foreach ($motsLigne as $position => $mot) {
                if ($position >= 2 && preg_match('/^[\p{Lu}\p{N}&.\-]{4,}$/u', $mot) === 1
                    && preg_match('/^(?:SA|AG|GMBH|SARL|SAGL|SNC)$/u', $mot) !== 1) {
                    // « CLINIQUE … DES PRES GmbH » : le jeton en majuscules fait partie du nom quand
                    // une forme juridique le suit. « Bricolux Modèle VILLEMODELE ZI … » : non.
                    $suivant = (string) ($motsLigne[$position + 1] ?? '');
                    if ($suivant !== '' && preg_match('/^(?:SA|AG|GmbH|SARL|Sàrl|SAGL|SNC|EURL)\.?$/iu', $suivant) === 1) {
                        continue;
                    }
                    $ligne = trim(implode(' ', array_slice($motsLigne, 0, $position)));
                    break;
                }
            }
        }
        // Une ligne d'adresse, de date, de référence ou de destinataire n'est pas une raison sociale,
        // même si elle contient une forme juridique après un libellé.
        if (preg_match('/\b(destinataire|lieu|date|reference|référence)\b/ui', $ligne) === 1) {
            return '';
        }
        // Une mention légale de pied de page garde sa raison sociale après le libellé :
        // « Mentions légales : Bricolux Modèle SA, CHE-… » → « Bricolux Modèle SA ».
        // Un champ étiqueté (« Client : … », « Employeur : … ») n'est jamais l'émetteur.
        if (str_contains($ligne, ':')) {
            $prefixe = trim((string) substr($ligne, 0, (int) strrpos($ligne, ':')));
            $apres = trim((string) substr($ligne, (int) strrpos($ligne, ':') + 1));
            if (preg_match('/\b(mentions? legales?|editeur|societe|siege)\b/', self::normaliser($prefixe)) === 1) {
                return self::raisonSocialeDansLigne($apres);
            }

            return self::raisonSocialeDansLigne($prefixe);
        }
        $ligne = self::rognerBruitEnTete($ligne);
        $extrait = self::raisonSocialeDansLigne($ligne);
        if ($extrait !== '') {
            return $extrait;
        }
        // Les glyphes résiduels dans un nom sont un signe OCR, pas une raison sociale. Une ponctuation
        // de raison sociale usuelle reste admise (apostrophe, trait d'union, barre et esperluette).
        if (preg_match('/[^\p{L}\p{N}\s\'’\.\-&\/]/u', $ligne) === 1
            || preg_match('/\b(lieu|date|reference|référence|votre|vos)\b/ui', $ligne) === 1) {
            return '';
        }

        return self::canonicaliserEmetteur($ligne);
    }

    /**
     * Cherche une raison sociale terminée par une forme juridique (SA, AG, Sàrl, GmbH) DANS une ligne
     * bruitée : « Contactez … BRICOLUX MODELE SA … » ou « Bricolux Modèle SA, CHE-… ». On remonte les
     * mots capitalisés (ou en majuscules) avant la forme, en s'arrêtant au premier mot de phrase.
     */
    private static function raisonSocialeDansLigne(string $ligne): string
    {
        if (preg_match_all('/' . self::FORMES_JURIDIQUES . '/iu', $ligne, $formes, PREG_OFFSET_CAPTURE) === false) {
            return '';
        }
        $meilleur = '';
        foreach ($formes[0] as [$forme, $offset]) {
            $avant = substr($ligne, 0, (int) $offset);
            $mots = preg_split('/\s+/u', trim($avant)) ?: [];
            $gardes = [];
            $significatifs = 0;
            for ($i = count($mots) - 1; $i >= 0 && count($gardes) < 6; $i--) {
                $mot = trim((string) $mots[$i], " \t\n\r\0\x0B.,;:()[]{}«»\"'’");
                if ($mot === '') {
                    break;
                }
                if (preg_match('/[^\p{L}\p{N}\'’\-&\/]/u', $mot) === 1) {
                    break;
                }
                $n = self::normaliser($mot);
                if ($mot === '/' || $mot === '&' || in_array($n, ['de', 'du', 'des', 'la', 'le', 'd', 'van', 'von', 'del', 'di', 'et'], true)) {
                    array_unshift($gardes, $mot);
                    continue;
                }
                $capitale = preg_match('/^[\p{Lu}\p{Lt}]/u', $mot) === 1;
                $majuscules = preg_match('/^[\p{Lu}\p{N}&.\-]+$/u', $mot) === 1;
                if (!$capitale && !$majuscules) {
                    break;
                }
                array_unshift($gardes, $mot);
                $significatifs++;
            }
            if ($significatifs === 0) {
                continue;
            }
            $candidat = trim(implode(' ', $gardes) . ' ' . $forme);
            if (mb_strlen($candidat) > mb_strlen($meilleur)
                && preg_match('/[^\p{L}\p{N}\s\'’\.\-&\/]/u', $candidat) !== 1) {
                $meilleur = $candidat;
            }
        }

        return $meilleur !== '' ? self::canonicaliserEmetteur($meilleur) : '';
    }

    private static function mois(string $nom): ?int
    {
        static $mois = [
            'janvier' => 1, 'januar' => 1, 'gennaio' => 1, 'january' => 1, 'jan' => 1,
            'fevrier' => 2, 'februar' => 2, 'febbraio' => 2, 'february' => 2, 'feb' => 2,
            'mars' => 3, 'marz' => 3, 'marzo' => 3, 'march' => 3, 'mar' => 3,
            'avril' => 4, 'april' => 4, 'aprile' => 4, 'apr' => 4,
            'mai' => 5, 'maggio' => 5, 'may' => 5,
            'juin' => 6, 'juni' => 6, 'giugno' => 6, 'june' => 6, 'jun' => 6,
            'juillet' => 7, 'juli' => 7, 'luglio' => 7, 'july' => 7, 'jul' => 7,
            'aout' => 8, 'august' => 8, 'agosto' => 8, 'aug' => 8,
            'septembre' => 9, 'september' => 9, 'settembre' => 9, 'sept' => 9, 'sep' => 9,
            'octobre' => 10, 'oktober' => 10, 'ottobre' => 10, 'october' => 10, 'oct' => 10,
            'novembre' => 11, 'november' => 11, 'nov' => 11,
            'decembre' => 12, 'dezember' => 12, 'dicembre' => 12, 'december' => 12, 'dec' => 12,
        ];

        return $mois[self::normaliser($nom)] ?? null;
    }

    private static function candidatEmetteur(string $candidat, string $proprietaire): bool
    {
        if (mb_strlen($candidat) < 3 || mb_strlen($candidat) > 100 || self::emetteurRessemblePhrase($candidat)) {
            return false;
        }
        if (preg_match('/\d/', $candidat) === 1 || str_contains($candidat, ':') || str_contains($candidat, '@') || str_contains(mb_strtolower($candidat), 'http')) {
            return false;
        }
        if (count(preg_split('/\s+/', $candidat) ?: []) < 2) {
            return false;
        }
        $n = self::normaliser($candidat);
        if ($n === '') {
            return false;
        }
        if (str_starts_with($n, 'nom du destinataire')) {
            return false;
        }
        if (preg_match('/^(adresse|adresse principale|la banque se reserve|la banque se reserve le droit|page|si |la |le |les |nous |vous |votre |notre |mon |ma |mes |ton |ta |tes |d |de |du |des |en |pour |avec |a |au |aux |chez |par |sur |donnees relatives)\b/', $n) === 1
            || preg_match('/^(service\s+(?:relation\s+)?client(?:ele|s)?|contact\s+cent(?:er|re)|contact\s+cent(?:er|re)\s+service)\b/', $n) === 1) {
            return false;
        }
        $mots = preg_split('/\s+/', $n) ?: [];
        $particules = ['de', 'du', 'des', 'la', 'le', 'd', 'van', 'von', 'del', 'di', 'et', 'sa', 'ag', 'sarl', 'sagl', 'gmbh'];
        if (in_array($mots[0] ?? '', ['en', 'de', 'des', 'ces'], true)
            || array_filter($mots, static fn (string $mot): bool => strlen($mot) <= 2 && !in_array($mot, $particules, true)) !== []) {
            return false;
        }
        if (preg_match('/\b(en|de|des|ces)\s+(assurance|assurances|banque|banques|service|services)\b/', $n) === 1) {
            return false;
        }
        if (preg_match('/^(requier|requiert|memoire|notice)\b/', $n) === 1
            || preg_match('/^assurance\s+(?:et|accessoires)\b/', $n) === 1) {
            return false;
        }
        $vocabulaireType = ['assurance', 'assurances', 'vehicule', 'vehicules', 'automobile', 'police', 'contrat',
            'convention', 'facture', 'releve', 'attestation', 'communication', 'rappel', 'accessoires'];
        if (array_filter($mots, static fn (string $mot): bool => !in_array($mot, $vocabulaireType, true)
            && !in_array($mot, self::MOTS_VIDES, true)) === []) {
            return false;
        }
        if (array_filter($mots, static fn (string $mot): bool => !in_array($mot, self::MOTS_EMETTEUR_GENERIQUES, true)) === []) {
            return false;
        }
        if (count(array_filter($mots, static fn (string $mot): bool => strlen($mot) === 1)) >= 2) {
            return false;
        }
        foreach (array_merge(['concerne', 'objet', 'page ', 'date ', 'total', 'article'], self::MOTS_TITRE_PIECE) as $motif) {
            if (str_starts_with($n, $motif)) {
                return false;
            }
        }
        $p = self::normaliser($proprietaire);
        if ($p !== '' && (str_contains($n, $p) || str_contains($p, $n))) {
            return false;
        }

        // Une raison sociale, une autorité ou une marque institutionnelle : sans ce signal, une ligne OCR
        // quelconque ne doit pas devenir un dossier du fonds. SAS/SASU/SNC sont des formes juridiques
        // au même titre que SA/Sàrl : les omettre effaçait les mentions légales « … , SAS au capital ».
        if (preg_match('/\b(sa|sas|sasu|snc|sarl|sagl|ag|gmbh|association|fondation|fondazione|commune|comune|canton|service|office|banque|assurance|credit|caisse|mutuelle|raiffeisen|cler|postfinance|ubs|bcv|energie|energies|poste|tribunal|cour|justice|etude|administration|departement|hopital|clinique|avocat|notaire|fiduciaire|societe|entreprise|atelier|groupe|steueramt|steuerverwaltung|verwaltung|amministrazione|fiscale|amt|gericht|tribunale)\b/', $n) !== 1) {
            return false;
        }

        return true;
    }

    /** Retire de petits débris OCR initiaux seulement s'il reste une raison sociale structurée. */
    private static function rognerBruitEnTete(string $ligne): string
    {
        $mots = preg_split('/\s+/', $ligne) ?: [];
        while (count($mots) > 2) {
            $premier = self::normaliser((string) $mots[0]);
            if (in_array($premier, ['en', 'de', 'des', 'ces', 're', 'al', 'le', 'la', 'du'], true)
                || strlen($premier) > 2) {
                break;
            }
            $reste = implode(' ', array_slice($mots, 1));
            // Ne rogne pas une phrase arbitraire : il faut ensuite une forme institutionnelle et au
            // moins deux mots lisibles avant/avec celle-ci.
            if (preg_match('/\b(s\.?\s*a\.?|ag|sàrl|sarl|gmbh|fondation|association|banque|assurance|office|energie)\b/ui', $reste) !== 1
                || count(array_filter(explode(' ', self::normaliser($reste)), static fn (string $mot): bool => strlen($mot) >= 3)) < 2) {
                break;
            }
            array_shift($mots);
        }

        return implode(' ', $mots);
    }

    /** @return list<string> */
    private static function motsSignificatifs(string $valeur): array
    {
        $mots = array_filter(explode(' ', self::normaliser($valeur)), static function (string $mot): bool {
            return strlen($mot) >= 3 && !in_array($mot, self::MOTS_VIDES, true)
                && !in_array($mot, self::MOTS_EMETTEUR_GENERIQUES, true);
        });
        $mots = array_map(static function (string $mot): string {
            return strlen($mot) > 4 && str_ends_with($mot, 's') ? substr($mot, 0, -1) : $mot;
        }, $mots);

        return array_values(array_unique($mots));
    }
}
