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
        'Relevé' => ['releve', 'releve de compte', 'releve de comptes', 'releves de comptes', 'releve bancaire',
            'extrait', 'extrait de compte', 'extraits de compte', 'kontoauszug', 'auszug', 'estratto conto', 'estratto'],
        'Attestation' => ['attestation', 'attestation fiscale', 'attestation annuelle', 'bescheinigung', 'steuerbescheinigung', 'attestazione', 'certificazione'],
        'Note de crédit' => ['note de credit', 'gutschrift', 'credit note'],
        'Facture' => ['facture veterinaire', 'facture vétérinaire', 'facture', 'invoice', 'rechnung', 'fattura', 'avis de paiement', 'net a payer'],
        'Contrat' => ['gage hypothecaire', 'gage hypothécaire', 'convention hypothecaire', 'convention hypothécaire',
            'contrat', 'convention', 'avenant', 'vertrag', 'police'],
        'Reçu' => ['recu', 'quittance', 'ticket', 'quittung', 'encaisse', 'paye le'],
        // Une confirmation de commande est une pièce métier, pas un simple courrier.
        'Confirmation de commande' => ['confirmation de commande', 'confirmation commande', 'confirmation de votre commande',
            'confirmation de reception de votre commande', 'bon de commande', 'commande confirmee', 'accuse de reception de commande'],
        // La nature d'un envoi prime seulement en l'absence d'un marqueur de pièce métier.
        'Courrier' => ['convocation', 'demande de documents', 'rappel', 'communication',
            'accuse de reception', 'lettre d information'],
    ];

    /** Sous-cas dont le libellé désigne la pièce, même si une colonne OCR cite un autre type. */
    private const INDICES_PRECIS = [
        'Facture' => ['facture veterinaire', 'facture vétérinaire'],
        // Une confirmation de commande passe AVANT le contrat : les conditions générales de vente
        // qui l'accompagnent citent « conditions generales de vente » sans faire de la pièce un
        // contrat — c'est la commande confirmée qui est la pièce.
        'Confirmation de commande' => ['confirmation de commande', 'confirmation commande', 'bon de commande',
            'confirmation de reception de votre commande', 'accuse de reception de commande'],
        'Contrat' => ['gage hypothecaire', 'gage hypothécaire', 'convention hypothecaire', 'convention hypothécaire',
            'conditions generales de vente', 'conditions générales de vente', 'conditions generales', 'cgv'],
        // Un mot « police » ou « contrat » cité dans une écriture ne transforme pas sa nature.
        'Courrier' => ['notice technique', 'correction de notice', 'memoire d avocat', 'mémoire d avocat',
            'accuse de reception'],
        'Décision' => ['ecritures judiciaires', 'écritures judiciaires'],
        'Décompte' => ['decompte de prestations', 'décompte de prestations'],
    ];

    private const INDICE_COURRIER = 'concerne';
    private const CONF_FORTE = 0.92;
    private const CONF_COURRIER = 0.82;

    /** Mots trop courts ou trop génériques pour identifier un émetteur. */
    private const MOTS_VIDES = ['sa', 'sas', 'sasu', 'sarl', 'sagl', 'ag', 'gmbh', 'snc', 'llc', 'ltd', 'limited',
        'inc', 'corp', 'corporation', 'plc', 'srl', 'spa', 'eurl', 'sprl', 'sci', 'holding', 'les', 'des', 'du', 'de',
        'la', 'le', 'the'];

    /** Pays et territoires : un nom de pays n'est jamais une raison sociale. */
    private const PAYS_EMETTEUR = ['suisse', 'switzerland', 'schweiz', 'svizzera', 'svizra', 'france', 'frankreich',
        'germany', 'allemagne', 'deutschland', 'irlande', 'ireland', 'italie', 'italy', 'italia', 'autriche', 'austria',
        'osterreich', 'belgique', 'belgium', 'belgien', 'pays bas', 'netherlands', 'nederland', 'holland',
        'luxembourg', 'espagne', 'spain', 'espana', 'portugal', 'royaume uni', 'united kingdom', 'uk', 'england',
        'angleterre', 'great britain', 'etats unis', 'united states', 'united states of america', 'usa', 'canada',
        'europe', 'monaco', 'liechtenstein', 'andorre', 'andorra', 'suede', 'sweden', 'norvege', 'norway',
        'danemark', 'denmark', 'finlande', 'finland', 'pologne', 'poland', 'hongrie', 'hungary', 'grece', 'greece',
        'roumanie', 'romania', 'slovaquie', 'slovenie', 'croatie', 'serbie', 'turquie', 'turkey', 'russie', 'russia',
        'chine', 'china', 'japon', 'japan', 'inde', 'india', 'bresil', 'brazil', 'mexique', 'mexico', 'australie',
        'australia', 'nouvelle zelande', 'new zealand', 'afrique du sud', 'south africa'];

    /** Villes seules : une localité d'adresse n'est jamais une raison sociale. */
    private const VILLES_EMETTEUR = ['geneve', 'lausanne', 'zurich', 'berne', 'bern', 'bale', 'basel', 'lucerne',
        'luzern', 'lugano', 'neuchatel', 'la chaux de fonds', 'le locle', 'crissier', 'renens', 'nyon', 'montreux',
        'vevey', 'morges', 'yverdon', 'yverdon les bains', 'fribourg', 'sion', 'saint gallen', 'st gallen',
        'winterthur', 'winterthour', 'bienne', 'biel', 'delemont', 'schaffhouse', 'schaffhausen', 'glattpark',
        'opfikon', 'bachenbulach', 'goppingen', 'paris', 'lyon', 'marseille', 'bordeaux', 'toulouse', 'lille',
        'nantes', 'strasbourg', 'nice', 'rennes', 'grenoble', 'annecy', 'annemasse', 'chamonix', 'berlin', 'munich',
        'munchen', 'hamburg', 'francfort', 'frankfurt', 'cologne', 'koln', 'stuttgart', 'dusseldorf', 'duesseldorf',
        'leipzig', 'dresde', 'dresden', 'vienne', 'wien', 'salzbourg', 'salzburg', 'milan', 'milano', 'rome', 'roma',
        'turin', 'torino', 'florence', 'firenze', 'londres', 'london', 'manchester', 'dublin', 'new york',
        'san francisco', 'los angeles', 'chicago', 'boston', 'seattle', 'amsterdam', 'bruxelles', 'brussels',
        'madrid', 'barcelone', 'barcelona', 'lisbonne', 'lisbon', 'stockholm', 'oslo', 'copenhague', 'copenhagen',
        'helsinki', 'varsovie', 'warsaw', 'prague', 'budapest', 'athenes', 'athens', 'istanbul', 'tokyo', 'pekin',
        'beijing', 'shanghai', 'singapour', 'singapore', 'sydney', 'toronto', 'montreal', 'vancouver'];

    /** Mots génériques qui ne désignent jamais une organisation à eux seuls. */
    private const MOTS_GENERIQUES_INTERDITS = ['facture', 'factures', 'invoice', 'invoices', 'rechnung', 'rechnungen',
        'fattura', 'fatture', 'quittung', 'recu', 'contrat', 'contrats', 'releve', 'decompte', 'attestation',
        'decision', 'courrier', 'correspondance', 'document', 'documents', 'piece', 'pieces', 'dossier', 'fichier',
        'page', 'pages', 'date', 'datum', 'data', 'total', 'subtotal', 'sous total', 'tva', 'vat', 'mwst', 'ust',
        'taxe', 'taxes', 'tax', 'montant', 'amount', 'quantite', 'qty', 'quantity', 'prix', 'price', 'description',
        'numero', 'number', 'reference', 'ref', 'client', 'customer', 'fournisseur', 'supplier', 'adresse', 'address',
        'compte', 'account', 'iban', 'bic', 'swift', 'banque', 'service', 'assurance', 'assurances', 'information',
        'informations', 'communication', 'message', 'avis', 'note', 'objet', 'concerne', 'merci', 'bonjour',
        'cordialement', 'salutations', 'payable', 'payable par', 'payable a', 'payable au', 'payable by', 'payable to',
        'bill to', 'ship to', 'sold to', 'invoice to', 'deliver to', 'remittance', 'payment', 'paiement',
        'reglement', 'echeance', 'due', 'issue', 'destinataire', 'expediteur', 'emetteur', 'organisation',
        'societe', 'entreprise', 'groupe', 'atelier', 'agence', 'cabinet', 'etude', 'office', 'direction',
        'departement', 'division', 'equipe', 'contact', 'support', 'sales', 'ventes', 'achats', 'comptabilite',
        'facturation', 'billing', 'livraison', 'delivery', 'commande', 'order', 'confirmation', 'note de credit',
        'avoir', 'bon de commande', 'conditions generales', 'cgv', 'mentions legales', 'impression', 'printed',
        'powered', 'www', 'http', 'email', 'e mail', 'telephone', 'tel', 'fax'];

    /** Libellés de formulaire ou de section qui ne sont jamais un émetteur. */
    private const LIBELLES_FORMULAIRE = ['payable par', 'payable a', 'payable au', 'payable by', 'payable to',
        'compte payable a', 'compte payable', 'a payer par', 'a payer jusqu', 'date limite', 'bill to', 'ship to',
        'sold to', 'invoice to', 'deliver to', 'adresse de facturation', 'adresse de livraison', 'facture a',
        'facturer a', 'livrer a', 'livraison a', 'destinataire', 'client', 'customer', 'compte client',
        'customer account', 'remaining balance due', 'remaining balance', 'balance due', 'amount due',
        'amount payable', 'total due', 'montant du', 'montant a payer', 'net a payer', 'total a payer',
        'total de la facture', 'total facture', 'total ttc', 'total ht', 'sous total', 'subtotal', 'sub total',
        'tax total', 'taxe total', 'vat total', 'tva total', 'montant total', 'montant tva', 'montant ht',
        'invoice', 'invoice number', 'invoice date', 'date of issue', 'date due', 'date de facture',
        'date de la facture', 'date facture', 'date d echeance', 'date d emission', 'date d expedition',
        'rechnungsdatum', 'falligkeitsdatum', 'rechnung', 'rechnung nr', 'facture n', 'facture no', 'numero de facture',
        'no de facture', 'n de facture', 'no de client', 'votre no de client', 'numero de client',
        'description', 'quantite', 'qty', 'prix', 'price', 'unit price', 'prix unitaire', 'pu ht', 'reference',
        'numero', 'num', 'page', 'tva', 'vat', 'mwst', 'nummer', 'konto', 'kontonummer', 'kunde', 'kundennummer',
        'zahlbar durch', 'zahlbar an', 'zahlbar bis', 'fallig', 'betrag', 'gesamtbetrag', 'rechnungsbetrag',
        'empfangsschein', 'zahlteil', 'beschreibung', 'anzahl', 'preis', 'gesamt', 'zwischensumme', 'summe',
        'data fattura', 'totale', 'imponibile', 'iva', 'descrizione', 'quantita', 'from', 'to', 'de', 'a', 'objet',
        'subject', 'tel', 'telephone', 'fax', 'email', 'e mail', 'web', 'www', 'attn', 'attention',
        'a l attention', 'for', 'vat registration', 'vat number', 'tva number', 'numero de tva', 'n de tva',
        'che', 'ide', 'rcs', 'siret', 'iban', 'bic', 'swift', 'place', 'ship', 'bill', 'payment', 'paiement',
        'terms', 'conditions', 'notes', 'memo', 'remarque', 'message'];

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
        'confirmation de commande', 'facture', 'invoice', 'bill', 'recu', 'note de credit', 'rechnung', 'abrechnung',
        'fattura', 'gutschrift', 'bescheinigung', 'steuerveranlagung', 'avviso'];

    /**
     * Formes juridiques complètes : SASU/SAS avant SA, sinon « S.A. » mangerait le début de « S.A.S.U ».
     * Une ligne qui en porte une est une organisation, jamais une phrase.
     */
    private const FORMES_JURIDIQUES = '(?<![\p{L}])(?:s\.?\s?a\.?\s?s\.?\s?u|s\.?\s?a\.?\s?s|s\.?\s?a\.?\s?r\.?\s?l|sàrl|sarl|sagl|eurl|sprl|sci|snc|s\.?\s?a|limited|ltd|llc|inc|corporation|corp|plc|srl|s\.?r\.?l|spa|s\.?p\.?a|gmbh|mbh|ag)(?![\p{L}])';

    /** Un libellé de produit ou de garantie n'est pas une organisation. */
    private const MOTS_PRODUIT = ['assurance habitation', 'assurance emprunteur', 'assurance maladie', 'assurance menage',
        'assurance vehicule', 'assurance vehicules', 'assurances vehicules', 'assurance auto', 'assurance vie',
        'assurance responsabilite', 'assurance accessoires', 'assurance et accessoires',
        'protection juridique', 'prime assurance', 'prime annuelle', 'prime mensuelle',
        'frais bancaires', 'interets hypothecaires', 'capital de'];

    /**
     * Formules de politesse : lignes de pied de page, jamais un émetteur. Comparées sur la forme
     * normalisée (sans accents ni casse), telles qu'elles sortent d'un « Bien cordialement ».
     */
    private const FORMULES_POLITESSE = ['bien cordialement', 'cordialement', 'bien a vous', 'salutations',
        'meilleures salutations', 'salutations distinguees', 'sinceres salutations', 'avec nos salutations',
        'bonne reception', 'au plaisir', 'bonjour', 'bonsoir'];

    /**
     * Mots de NATURE de pièce : une ligne qui COMMENCE par l'un d'eux décrit le document, pas son
     * émetteur (« CONTRAT D'ASSURANCE », « NOTICE D'INFORMATION »). Une forme juridique (SA, Sàrl)
     * reste une preuve d'organisation et lève la garde.
     */
    private const MOTS_NATURE = ['contrat', 'convention', 'police', 'notice', 'conditions', 'facture', 'decompte',
        'releve', 'attestation', 'decision', 'jugement', 'arret', 'ordonnance', 'confirmation', 'quittance',
        'recu', 'avis', 'extrait', 'bordereau', 'certificat', 'formulaire',
        // Intertitres de dossier : « SYNTHÈSE POUR VALIDATION » était lu comme un émetteur par le
        // lecteur .docx (constat 14:20). Ce sont des têtes de partie, jamais une raison sociale.
        'synthese', 'sommaire', 'introduction', 'conclusion', 'validation', 'note de service'];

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
        'administrative', 'amministrativa', 'amministrativo', 'recours', 'autorite', 'loi', 'article', 'code',
        'poursuites', 'faillite', 'penal', 'penale', 'amende', 'voie de droit', 'appel', 'sentenza', 'tribunale',
        'provvedimento', 'verfugung', 'bescheid', 'gericht', 'amt',
        // Vocabulaire ordinaire d'une décision ou d'un jugement : il prouve la nature juridique de la
        // pièce même quand le titre ne contient pas le mot « décision ».
        'considerant', 'requerant', 'requerante', 'requis', 'requise', 'requete', 'audience', 'conclusions',
        'dispositif', 'depens', 'provisio', 'mesures protectrices', 'union conjugale', 'contribution d entretien',
        'jurisprudence', 'atf', 'autorite parentale', 'procedure', 'demandeur', 'defendeur', 'defenderesse',
        'prestation', 'entretien', 'jugement', 'arret', 'cour d appel', 'premier juge', 'tribunal civil',
        'tribunal regional', 'juge delegue'];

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

    /**
     * Clé canonique d'un CORRESPONDANT (HE-062) : au-delà de la casse et des accents, on enlève les
     * formes juridiques finales (SA, Sàrl, SAS, AG, GmbH, SRL…) et les espaces/ponctuations. « Brico
     * Dépôt », « Bricodepot » et « BRICO DÉPÔT SAS » désignent ainsi le même correspondant, sans
     * fusionner deux noms réellement différents.
     */
    public static function cleCorrespondant(string $nom): string
    {
        $n = self::normaliser($nom);
        $n = (string) preg_replace('/[^a-z0-9]+/', ' ', $n);
        $mots = array_values(array_filter(explode(' ', trim($n)), static fn (string $m): bool => $m !== ''));
        $formes = ['sa', 'sarl', 'sas', 'sasu', 'eurl', 'snc', 'ag', 'gmbh', 'srl', 'ltd', 'limited', 'inc'];
        while ($mots !== [] && in_array((string) end($mots), $formes, true)) {
            array_pop($mots);
        }

        return implode('', $mots);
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
     * Le passage de la pièce qui porte un terme proposé : la première ligne (débarrassée des marques
     * markdown) dont la forme normalisée contient le terme normalisé. C'est TOUJOURS un extrait réel du
     * document, borné, jamais un libellé fabriqué pour les besoins de l'écran.
     */
    public static function passageDe(string $texte, ?string $terme, int $longueur = 160): ?string
    {
        $recherche = self::normaliser(trim((string) $terme));
        if ($recherche === '' || $texte === '') {
            return null;
        }
        // Le passage cherché est un en-tête ou un pied de page : inutile de parcourir un scan de
        // plusieurs milliers de lignes quand le terme n'y est pas.
        foreach (array_slice(preg_split('/\R/u', $texte) ?: [], 0, 2000) as $ligne) {
            $propre = trim((string) preg_replace('/[`*#_>|]+/u', ' ', $ligne));
            $propre = trim((string) preg_replace('/\s+/u', ' ', $propre));
            if ($propre === '') {
                continue;
            }
            $normalisee = self::normaliser($propre);
            if ($normalisee !== '' && str_contains(' ' . $normalisee . ' ', ' ' . $recherche . ' ')) {
                return mb_strlen($propre) > $longueur
                    ? mb_substr($propre, 0, max(1, $longueur - 1)) . '…'
                    : $propre;
            }
        }

        return null;
    }

    /**
     * Le passage qui porte une date documentaire, quelle que soit sa forme imprimée (ISO, JJ.MM.AAAA,
     * JJ/MM/AAAA ou « 5 janvier 2026 »). Aucune date devinée : seule une forme réellement écrite répond.
     */
    public static function passageDeDate(string $texte, ?string $dateIso, int $longueur = 160): ?string
    {
        if ($dateIso === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateIso, $m) !== 1) {
            return null;
        }
        $jour = (int) $m[3];
        $mois = (int) $m[2];
        $annee = $m[1];
        $moisLettres = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août',
            'septembre', 'octobre', 'novembre', 'décembre'];
        $variantes = [
            $dateIso,
            sprintf('%02d.%02d.%04d', $jour, $mois, $annee),
            sprintf('%02d/%02d/%04d', $jour, $mois, $annee),
            sprintf('%d.%d.%d', $jour, $mois, $annee),
            sprintf('%d/%d/%d', $jour, $mois, $annee),
            sprintf('%d %s %s', $jour, $moisLettres[$mois] ?? '', $annee),
        ];
        foreach (array_unique($variantes) as $variante) {
            $passage = self::passageDe($texte, $variante, $longueur);
            if ($passage !== null) {
                return $passage;
            }
        }

        return null;
    }

    /**
     * Le passage qui porte un TITRE composé : la ligne qui contient le plus de mots significatifs du
     * titre (le titre peut être « Facture PS-2026-101 » alors que la pièce écrit « FACTURE N° PS-2026-101 »).
     * Toujours un extrait réel, borné, jamais un rapprochement approximatif arbitraire.
     */
    public static function passageDuTitre(string $texte, ?string $titre, int $longueur = 160): ?string
    {
        $entier = self::passageDe($texte, $titre, $longueur);
        if ($entier !== null) {
            return $entier;
        }
        $mots = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', trim((string) $titre)) ?: [] as $mot) {
            $normalise = self::normaliser($mot);
            if (mb_strlen($normalise) >= 4) {
                $mots[$normalise] = true;
            }
        }
        if ($mots === []) {
            return null;
        }
        $meilleur = null;
        $meilleurScore = 0;
        $cible = count($mots);
        foreach (array_slice(preg_split('/\R/u', $texte) ?: [], 0, 600) as $ligne) {
            $propre = trim((string) preg_replace('/[`*#_>|]+/u', ' ', $ligne));
            $propre = trim((string) preg_replace('/\s+/u', ' ', $propre));
            if ($propre === '') {
                continue;
            }
            $normalisee = ' ' . self::normaliser($propre) . ' ';
            $score = 0;
            foreach (array_keys($mots) as $mot) {
                if (str_contains($normalisee, ' ' . $mot . ' ')) {
                    $score++;
                }
            }
            if ($score > $meilleurScore) {
                $meilleurScore = $score;
                $meilleur = $propre;
                if ($score === $cible) {
                    break;   // la ligne porte tous les mots du titre : inutile de continuer
                }
            }
        }
        if ($meilleur === null) {
            return null;
        }

        return mb_strlen($meilleur) > $longueur
            ? mb_substr($meilleur, 0, max(1, $longueur - 1)) . '…'
            : $meilleur;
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
        if ($na === '') {
            return false;
        }
        $nb = $b !== null ? self::normaliser($b) : '';
        if ($na === $nb) {
            return true;
        }
        // Un seul vocabulaire pour une lettre : le type ratifié « Correspondance » et le type ajouté
        // « Courrier » désignent la même pièce. Sans cela la mesure compte faux et la nomenclature
        // crée deux dossiers pour une même nature.
        $synonymes = ['courrier' => 'correspondance'];

        return ($synonymes[$na] ?? '') === $nb || ($synonymes[$nb] ?? '') === $na;
    }

    /** La preuve est-elle un indice PRÉCIS (sous-cas qui nomme la pièce : « confirmation de commande »,
     *  « conditions generales de vente »…) ? Un tel indice ne se laisse pas remplacer par l'en-tête. */
    public static function preuvePrecise(?string $preuve): bool
    {
        $preuve = trim((string) $preuve);
        if ($preuve === '') {
            return false;
        }
        foreach (self::INDICES_PRECIS as $indices) {
            foreach ($indices as $indice) {
                if (self::normaliser($indice) === self::normaliser($preuve)) {
                    return true;
                }
            }
        }

        return false;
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
        // FRAGMENT DE DÉCISION : une page isolée d'un jugement n'a pas d'en-tête à typer, mais son
        // texte est saturé de vocabulaire de procédure (« requérant », « considérant », « audience »,
        // « tribunal »). Sans cette règle, ces pages tombent dans un type lu au hasard du corps.
        // Une lettre qui CITE une procédure est protégée par ses marques propres (objet, madame/
        // monsieur, n/réf) : c'est une pièce de correspondance, pas un jugement.
        $fragment = self::normaliser(mb_substr($texte, 0, 2500));
        // Les marques d'une LETTRE ne valent que dans la tête de la pièce : « l'objet du litige »
        // au milieu d'un jugement n'en fait pas une correspondance.
        $lettre = preg_match('/\bobjet\s*:|\bmadame\s*,|\bmonsieur\s*,|\bn\s*\/\s*ref\b/iu', mb_substr($texte, 0, 400)) === 1;
        $decisionNommee = preg_match('/\b(requerant|considerant|statuant|prononce|condamne)\b/u', $fragment) === 1;
        $marquesDistinctes = 0;
        foreach (['tribunal', 'cour', 'arret', 'jugement', 'ordonnance', 'audience', 'requerant', 'requete',
            'procedure', 'considerant', 'statuant'] as $mot) {
            if (preg_match('/\b' . $mot . '/u', $fragment) === 1) {
                $marquesDistinctes++;
            }
        }
        $entete = self::zoneEntete($texte);
        // Un grand livre est un état comptable interne, pas une facture : le mot « facture » de ses
        // colonnes ne le type pas. La mention doit être un TITRE court (première ligne), jamais une
        // phrase de décision qui cite « le grand livre de la société… ».
        if (self::estGrandLivre($texte)) {
            return ['type' => 'Autre', 'preuve' => 'grand livre', 'confiance' => self::CONF_FORTE];
        }
        // Un relevé bancaire se reconnaît à ses marques (IBAN, solde, période, compte), pas seulement
        // au mot « relevé » : une banque peut titrer « Votre compte en un coup d'œil ».
        $bancaire = self::releveBancaire($entete);
        if ($bancaire !== null) {
            return $bancaire;
        }
        if (!$lettre && $decisionNommee && $marquesDistinctes >= 2) {
            return ['type' => 'Décision', 'preuve' => 'fragment de décision', 'confiance' => self::CONF_COURRIER];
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
        $enteteNormalise = self::normaliser($entete);
        // Une LETTRE (objet explicite, formule d'appel, référence) cite volontiers un tribunal, une
        // audience, une requête : son vocabulaire de procédure décrit l'affaire, il ne titre pas la
        // pièce. Le garde vaut pour la tête de la pièce, pas pour une phrase du corps.
        $lettre = preg_match('/\bobjet\s*:|\bmadame\s*,|\bmonsieur\s*,|\bn\s*\/\s*ref\b/iu', mb_substr($entete, 0, 400)) === 1;
        // Le vocabulaire de procédure tranche avant la ligne « les parties » d'un contrat, mais
        // seulement avec AU MOINS DEUX marques : une pièce qui cite un tribunal ou une requête
        // (extrait comptable, lettre) n'est pas un jugement pour autant.
        $marquesProcedure = 0;
        $marques = ['considerant', 'requerant', 'requerante', 'dispositif', 'voie de droit', 'depens',
            'audience', 'conclusions', 'juge delegue', 'premier juge'];
        foreach (preg_split('/\R/', $entete) ?: [] as $ligneProcedure) {
            $ligneProcedure = self::normaliser($ligneProcedure);
            if ($ligneProcedure === '') {
                continue;
            }
            foreach ($marques as $marque) {
                if (!self::contientMot($ligneProcedure, $marque)) {
                    continue;
                }
                // Une marque noyée dans une longue phrase (« extrait établi pour le Tribunal sur
                // requête ») décrit un contexte, elle ne titre pas un jugement.
                $enTete = self::indiceEnTeteDeLigne($ligneProcedure, $marque);
                if (mb_strlen($ligneProcedure) <= 120 || $enTete) {
                    $marquesProcedure++;
                    break;
                }
            }
        }
        if (!$lettre && $marquesProcedure >= 2 && self::contexteJuridique($enteteNormalise)) {
            return ['type' => 'Décision', 'preuve' => 'vocabulaire de procédure', 'confiance' => self::CONF_FORTE];
        }
        // FRAGMENT DE DÉCISION traité plus haut, sur le texte entier : ici on ne dispose que de l'en-tête.
        $marqueurMetier = self::porteMarqueurPieceMetier($enteteNormalise);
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
                // Les libellés de métadonnées citent un contrat sans définir la pièce.
                if (preg_match('/^date\s+(?:du|de)\s+(?:contrat|police)\b/', $n) === 1) {
                    continue;
                }
                // Un renvoi vers les CGV en ligne ne titre pas la pièce « Contrat ».
                if (preg_match('/^(?:nos|les) conditions generales\b.*\b(?:disponibles|consultables)\b/', $n) === 1) {
                    continue;
                }
                // « Contrat: 10208-0237 », « Compte: CH17 … » : un libellé suivi d'une valeur
                // numérique est une référence de dossier/compte, pas la nature de la pièce.
                if (preg_match('/^\s*(?:contrat|police|facture|releve|decompte|decision|attestation|recu|compte|client|dossier|contrat)\s*:\s*\d/iu', $morceau) === 1) {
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
                        // Un mot unique (« participation », « pharmacie ») n'est un indice de titre
                        // que sur une ligne courte ou en tête de ligne ; noyé dans une phrase, c'est
                        // un mot de corps.
                        if (!$courte && !str_contains($indice, ' ') && !self::indiceEnTeteDeLigne($n, $indice)) {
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

    /**
     * Les premières lignes non vides (≤ 2 200 caractères) : l'en-tête lisible d'une pièce. Un relevé
     * bancaire place souvent son titre après le bloc d'adresse, au-delà des dix premières lignes.
     */
    private static function zoneEntete(string $texte): string
    {
        $lignes = [];
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            if (trim($ligne) !== '') {
                $lignes[] = $ligne;
            }
            if (count($lignes) >= 24 || mb_strlen(implode("\n", $lignes)) >= 2200) {
                break;
            }
        }

        return implode("\n", $lignes);
    }

    /**
     * Indices de reconnaissance d'un type, tels que le classeur les applique. Lecture seule, pour
     * l'écran Métadonnées : les mêmes libellés servent à classer et à documenter un type.
     *
     * @return list<string>
     */
    public static function indicesPourType(string $type): array
    {
        $recherche = self::normaliser($type);
        foreach (self::INDICES as $nom => $indices) {
            if (self::normaliser($nom) === $recherche) {
                return $indices;
            }
        }

        return [];
    }

    /**
     * L'émetteur lu dans les zones textuelles de la pièce : titre puis lignes. Une ligne ne suffit pas
     * si elle n'a pas les marqueurs d'une organisation. Cela laisse remonter un logo/pied de page lu par
     * OCR, mais écarte « KKK KK », « Adresse principal: » et les phrases de corps.
     *
     * @param list<string> $destinatairesConnus
     * @param list<string> $emetteursConnus
     */
    public static function lireEmetteur(string $texte, string $proprietaire = '', array $destinatairesConnus = [], array $emetteursConnus = []): ?string
    {
        // Un grand livre est un état interne : la société en tête n'est pas un émetteur externe.
        if (self::estGrandLivre($texte)) {
            return null;
        }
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
        // Un texte d'ingestion peut contenir plusieurs pages jointes par un simple saut de ligne :
        // le pied de page utile (mentions légales, QR-facture, « Payable à ») peut être plus loin
        // que les huit dernières lignes. On garde une zone basse bornée, hors en-tête.
        $pied = count($utiles) > 12 ? array_values(array_diff(array_slice($utiles, -25), $entete)) : [];
        $destinataires = array_merge(self::lireDestinataires($page, $proprietaire), $destinatairesConnus);

        /** @var list<array{nom:string, cle:string, position:int, plein:bool, score:float, origine?:string}> $candidats */
        $candidats = [];
        if ($emetteursConnus !== []) {
            $connu = self::chercherEmetteurConnu($lignes, $entete, $emetteursConnus, $destinataires);
            if ($connu !== null) {
                $candidats[] = $connu + ['origine' => 'annuaire'];
            }
        }
        $regle = self::candidatRegle($lignes, $entete, $pied, $destinataires, $proprietaire);
        if ($regle !== null) {
            $candidats[] = $regle + ['origine' => 'regle'];
        }
        // Un courriel ne porte souvent son expéditeur QUE dans l'adresse « De : … » : le nom affiché
        // du message est alors le nom commercial recherché dans le texte (jamais le domaine brut).
        $courriel = self::emetteurDuCourriel($page, $proprietaire, $destinataires);
        if ($courriel !== null) {
            $candidats[] = ['nom' => $courriel, 'cle' => self::normaliser($courriel), 'position' => 0,
                'plein' => true, 'score' => 1.0, 'origine' => 'courriel'];
        }

        $choisi = self::choisirEmetteur($candidats);

        // Repli 1 : un émetteur DÉJÀ VALIDÉ peut n'apparaître que dans une mention légale ou un pied
        // de page (« SA MARQUE FICTIVE France - Service Clients… »). On le cherche sur toute la page,
        // mais seulement avec une preuve d'organisation (forme juridique, domaine, tout début de page).
        if ($emetteursConnus !== []) {
            $connuPage = self::chercherEmetteurConnuPage($lignes, $emetteursConnus, $destinataires);
            if ($connuPage !== null) {
                if ($choisi === null) {
                    $choisi = $connuPage['nom'];
                } elseif (str_starts_with($connuPage['cle'], self::normaliser($choisi) . ' ') && $connuPage['plein']) {
                    // Un nom d'annuaire plus complet (« Marque Fictive France ») absorbe son préfixe.
                    $choisi = $connuPage['nom'];
                }
            }
        }
        // Repli 2 : le domaine d'un courriel de la pièce, rapproché de sa forme affichée.
        if ($choisi === null) {
            $choisi = self::emetteurDuDomaine($page, $proprietaire, $destinataires);
        }

        // Garde de sortie : selon leur source (règle, en-tête, domaine, annuaire), un pays, une
        // ville, un libellé de formulaire, un mot générique ou le propriétaire ne sort jamais.
        if ($choisi !== null && !self::emetteurCredible($choisi, $proprietaire)) {
            $choisi = null;
        }
        if ($choisi !== null) {
            // Une forme juridique ajoutée à un nom d'annuaire ne crée pas une variante :
            // « MARQUE FICTIVE SAS » se rapporte à « Marque Fictive » déjà validé.
            $cle = self::normaliser($choisi);
            $cles = array_map(static fn (string $c): string => self::normaliser($c), $emetteursConnus);
            foreach ($emetteursConnus as $connu) {
                $connu = self::normaliser($connu);
                if ($connu !== '' && !in_array($cle, $cles, true)
                    && preg_match('/^' . preg_quote($connu, '/') . '\s+(?:sa|sas|sasu|sarl|ag|gmbh|snc|sagl)$/', $cle) === 1) {
                    return self::jolieForme($connu);
                }
            }
        }

        return $choisi;
    }

    /**
     * Choisit entre l'annuaire, la règle et l'adresse du courriel. La POSITION dans l'en-tête tranche
     * d'abord : l'émetteur est en tête, le destinataire ou un nom cité plus bas ne doit pas gagner.
     * Un nom plus complet (super-ensemble) l'emporte sur son préfixe, et une forme juridique ajoutée
     * à un nom d'annuaire ne crée pas une variante (« MARQUE FICTIVE SAS » → « Marque Fictive »).
     *
     * @param list<array{nom:string, cle:string, position:int, plein:bool, score:float, origine?:string}> $candidats
     */
    private static function choisirEmetteur(array $candidats): ?string
    {
        $candidats = array_values(array_filter($candidats, static fn (array $c): bool => trim($c['nom']) !== '' && $c['cle'] !== ''));
        if ($candidats === []) {
            return null;
        }
        // Un nom complet (ou plus spécifique) absorbe son préfixe, même apparu un peu plus haut.
        foreach ($candidats as $i => $candidat) {
            foreach ($candidats as $j => $autre) {
                if ($i === $j) {
                    continue;
                }
                if (($autre['origine'] ?? '') === 'annuaire'
                    && str_starts_with($autre['cle'], $candidat['cle'] . ' ') && $autre['plein']) {
                    unset($candidats[$i]);
                    continue 2;
                }
            }
        }
        // Une forme juridique ajoutée à un nom d'annuaire n'est pas une nouvelle organisation.
        foreach ($candidats as $i => $candidat) {
            foreach ($candidats as $j => $autre) {
                if ($i === $j || ($autre['origine'] ?? '') !== 'annuaire') {
                    continue;
                }
                if (preg_match('/^' . preg_quote($autre['cle'], '/') . '\s+(?:sa|sas|sasu|sarl|ag|gmbh|snc|sagl)$/', $candidat['cle']) === 1) {
                    unset($candidats[$i]);
                    continue 2;
                }
            }
        }
        $candidats = array_values($candidats);
        $priorite = ['annuaire' => 0, 'courriel' => 1, 'regle' => 2];
        usort($candidats, static function (array $a, array $b) use ($priorite): int {
            return [$a['position'], $priorite[$a['origine'] ?? 'regle'] ?? 9, -$a['score'], -mb_strlen($a['cle'])]
                <=> [$b['position'], $priorite[$b['origine'] ?? 'regle'] ?? 9, -$b['score'], -mb_strlen($b['cle'])];
        });

        return $candidats[0]['nom'];
    }

    /**
     * Premier candidat crédible des règles historiques, avec sa position dans l'en-tête. La position
     * permet de ne pas laisser un nom cité plus bas (client, destinataire, partie au procès) écraser
     * l'en-tête réel.
     *
     * @param list<string> $lignes
     * @param list<int>    $entete
     * @param list<int>    $pied
     * @param list<string> $destinataires
     * @return array{nom:string, cle:string, position:int, plein:bool, score:float}|null
     */
    private static function candidatRegle(array $lignes, array $entete, array $pied, array $destinataires, string $proprietaire): ?array
    {
        $zonesDestinataires = self::indexLignesDestinataires($lignes, $entete, $destinataires);
        foreach ([$entete, $pied] as $zone => $indices) {
            $morceau = implode("\n", array_map(static fn (int $i): string => $lignes[$i], $indices));
            foreach (['/\*\*(.+?)\*\*/s', '/^#{1,6}\s+(.+)$/m'] as $motif) {
                if (preg_match_all($motif, $morceau, $m)) {
                    foreach ($m[1] as $brut) {
                        $candidat = self::extraireOrganisation($brut);
                        if (!self::estDestinataire($candidat, $destinataires) && self::candidatEmetteur($candidat, $proprietaire)) {
                            return ['nom' => $candidat, 'cle' => self::normaliser($candidat),
                                'position' => $zone === 0 ? 0 : 100, 'plein' => true, 'score' => 0.0];
                        }
                    }
                }
            }
            foreach ($indices as $position => $indexLigne) {
                if ($zone === 0 && isset($zonesDestinataires[$indexLigne])) {
                    continue;
                }
                $ligne = $lignes[$indexLigne];
                $minuscule = preg_match('/^\p{Ll}/u', trim($ligne)) === 1;
                // Un fragment de corps commence par une minuscule ; une raison sociale lue par OCR
                // peut aussi commencer par un débris en minuscules (« xx Assurances … SA ») : la
                // forme juridique ou la marque institutionnelle la rend légitime.
                if (($minuscule && !self::aUneFormeJuridique($ligne)
                        && !self::contientMarqueInstitutionnelle(self::normaliser($ligne)))
                    || self::ligneSuitUnePhrase($lignes, $indexLigne)) {
                    continue;
                }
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
                    if (self::candidatEmetteur($candidat, $proprietaire)
                        || self::candidatMarque($candidat, $proprietaire, $lignes, $indexLigne, $destinataires)) {
                        return ['nom' => $candidat, 'cle' => self::normaliser($candidat),
                            'position' => $zone === 0 ? (int) $position : 100 + (int) $position,
                            'plein' => true, 'score' => 0.0];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Rapproche l'en-tête de l'annuaire des émetteurs validés. Seul l'en-tête est consulté (jamais le
     * pied de page ni une phrase du corps), et les lignes du bloc destinataire sont ignorées.
     *
     * @param list<string> $lignes
     * @param list<int>    $entete
     * @param list<string> $connus
     * @param list<string> $destinataires
     * @return array{nom:string, cle:string, position:int, plein:bool, score:float}|null
     */
    private static function chercherEmetteurConnu(array $lignes, array $entete, array $connus, array $destinataires): ?array
    {
        $zonesDestinataires = self::indexLignesDestinataires($lignes, $entete, $destinataires);
        /** @var list<array{nom:string, cle:string, position:int, plein:bool, score:float}> $candidats */
        $candidats = [];
        foreach ($entete as $position => $indexLigne) {
            if (isset($zonesDestinataires[$indexLigne])) {
                continue;
            }
            $ligne = self::partieExpediteur($lignes[$indexLigne]);
            $normalisee = self::normaliser($ligne);
            if ($normalisee === '') {
                continue;
            }
            // Une ligne qui commence par une minuscule, ou qui suit une phrase inachevée, est la
            // suite d'un texte du corps, pas un en-tête — sauf adresse électronique ou mention légale.
            if ((preg_match('/^\p{Ll}/u', trim($ligne)) === 1 || self::ligneSuitUnePhrase($lignes, $indexLigne))
                && preg_match('/@|www\.|https?:\/\//iu', $ligne) !== 1) {
                continue;
            }
            $nombreMots = count(preg_split('/\s+/', $normalisee) ?: []);
            foreach ($connus as $cle) {
                $cle = trim(self::normaliser($cle));
                if ($cle === '') {
                    continue;
                }
                $jetons = preg_split('/\s+/', $cle) ?: [];
                $score = 0.0;
                $plein = false;
                if (self::contientMot($normalisee, $cle)) {
                    $score = 4.0 + count($jetons);
                    $plein = true;
                } elseif (self::domaineContientCle($ligne, $cle)) {
                    $score = 3.5 + count($jetons);
                    $plein = true;
                } else {
                    $score = self::scorePrefixeConnu($ligne, $normalisee, $cle, $jetons);
                    if ($score <= 0) {
                        // Bruit OCR sur un nom DÉJÀ VALIDÉ : « ENERG1E » pour « ENERGIE », une
                        // lettre doublée, un accent perdu. Jamais sur les mots courts ni isolés.
                        $score = self::scoreFlouConnu($normalisee, $cle);
                    }
                }
                if ($score <= 0) {
                    continue;
                }
                // Une phrase de corps n'est pas un en-tête : un nom complet noyé dans une longue
                // phrase n'est retenu que s'il ouvre la ligne (marque en tête de pièce).
                if ($plein && $nombreMots > 18 && !str_starts_with($normalisee, $cle)
                    && mb_strpos($normalisee, $cle) > 25) {
                    continue;
                }
                $forme = self::formeDeLaCle($ligne, $cle);
                if ($forme === null && $score === 1.5 && in_array('sarl', $jetons, true)) {
                    // « Carte Visa Karbonic » ne porte que le nom distinctif d'une société à
                    // responsabilité limitée : la forme n'est pas écrite, on ne l'invente pas.
                    $forme = self::jolieForme((string) $jetons[0]);
                }
                $candidats[] = ['nom' => $forme ?? self::jolieForme($cle), 'cle' => $cle,
                    'position' => (int) $position, 'plein' => $plein, 'score' => $score];
            }
        }
        if ($candidats === []) {
            return null;
        }
        // Un nom complet plus spécifique absorbe son préfixe (« Brico Dépôt » vs « Brico Dépôt Dijon »).
        foreach ($candidats as $i => $candidat) {
            foreach ($candidats as $j => $autre) {
                if ($i === $j) {
                    continue;
                }
                if (str_starts_with($autre['cle'], $candidat['cle'] . ' ') && $autre['plein']) {
                    unset($candidats[$i]);
                    continue 2;
                }
            }
        }
        $candidats = array_values($candidats);
        usort($candidats, static fn (array $a, array $b): int =>
            [$a['position'], -$a['score'], -mb_strlen($a['cle'])]
            <=> [$b['position'], -$b['score'], -mb_strlen($b['cle'])]);

        return $candidats[0];
    }

    /**
     * Score d'un préfixe distinctif de l'annuaire : deux mots suffisent pour une raison sociale
     * composée ; un seul mot n'est accepté que s'il est l'acronyme affiché en majuscules ou le nom
     * distinctif d'une forme juridique (« Comptaline Sàrl » → « Comptaline »).
     *
     * @param list<string> $jetons
     */
    private static function scorePrefixeConnu(string $ligne, string $normalisee, string $cle, array $jetons): float
    {
        $juridiques = ['sa', 'sarl', 'ag', 'gmbh', 'snc', 'sas', 'sasu', 'sagl'];
        $significatifs = array_values(array_filter($jetons, static fn (string $j): bool => !in_array($j, $juridiques, true)));
        $nombreMots = count(preg_split('/\s+/', $normalisee) ?: []);
        $total = count($significatifs);
        for ($longueur = $total; $longueur >= 2; $longueur--) {
            $prefixe = implode(' ', array_slice($significatifs, 0, $longueur));
            if (!self::contientMot($normalisee, $prefixe)
                || !($nombreMots <= 15 || str_starts_with($normalisee, $prefixe))) {
                continue;
            }
            if ($longueur < $total) {
                // Un préfixe PARTIEL ne doit pas absorber une autre raison sociale qui commence par
                // les mêmes mots (« FIDUCIAIRE DU PERSONNEL… » pris pour « FIDUCIAIRE DU COTEAU… »).
                // On exige que le texte s'arrête sur le préfixe ou poursuive avec le mot suivant du
                // nom connu, jamais avec un mot différent.
                $motif = '/(?<![a-z0-9])' . preg_quote($prefixe, '/') . '(?![a-z0-9])/u';
                $compatible = false;
                if (preg_match_all($motif, $normalisee, $trouves, PREG_OFFSET_CAPTURE) > 0) {
                    foreach ($trouves[0] as $trouve) {
                        $occurrence = (string) $trouve[0];
                        $position = (int) $trouve[1];
                        $reste = trim(substr($normalisee, $position + strlen($occurrence)));
                        $prochain = $reste === '' ? '' : explode(' ', $reste)[0];
                        if ($prochain === '' || $prochain === $significatifs[$longueur]) {
                            $compatible = true;
                            break;
                        }
                    }
                }
                if (!$compatible) {
                    continue;
                }
            }

            return 2.0 + $longueur;
        }
        // Acronyme affiché en majuscules : « ACME Assurances » se lit « ACME » dans l'en-tête.
        $premier = $significatifs[0] ?? '';
        if (count($significatifs) >= 2 && mb_strlen($premier) >= 2 && mb_strlen($premier) <= 4
            && preg_match('/\b' . preg_quote($premier, '/') . '\b/u', $normalisee) === 1
            && preg_match('/\b' . preg_quote(mb_strtoupper($premier), '/') . '\b/u', $ligne) === 1) {
            return 4.2;
        }
        // Nom distinctif unique suivi d'une forme juridique (« Comptaline Sàrl »).
        if (count($significatifs) === 1 && count($jetons) > 1 && mb_strlen($significatifs[0]) >= 5
            && self::contientMot($normalisee, $significatifs[0])
            && ($nombreMots <= 12 || mb_strpos($normalisee, $significatifs[0]) <= 20)) {
            return 1.5;
        }

        return 0.0;
    }

    /**
     * Rapprochement OCR d'un nom DÉJÀ VALIDÉ : mêmes mots significatifs, une seule substitution
     * admise au total. « ALPINA ENERG1E AG » rejoint « Alpina Energie SA ». Jamais un mot court,
     * jamais un nom d'un seul mot : le bruit ne crée pas un émetteur.
     */
    private static function scoreFlouConnu(string $normalisee, string $cle): float
    {
        $juridiques = ['sa', 'sarl', 'ag', 'gmbh', 'snc', 'sas', 'sasu', 'sagl'];
        $motsLigne = array_values(array_filter(preg_split('/\s+/', $normalisee) ?: [],
            static fn (string $mot): bool => mb_strlen($mot) >= 4 && !in_array($mot, $juridiques, true)));
        $motsCle = array_values(array_filter(preg_split('/\s+/', $cle) ?: [],
            static fn (string $mot): bool => mb_strlen($mot) >= 4 && !in_array($mot, $juridiques, true)));
        if (count($motsCle) < 2 || count($motsLigne) < count($motsCle)) {
            return 0.0;
        }
        $erreurs = 0;
        foreach ($motsCle as $position => $mot) {
            $distance = levenshtein($motsLigne[$position], $mot);
            if ($distance > 1) {
                return 0.0;
            }
            $erreurs += $distance;
        }

        return $erreurs <= 1 ? 1.0 + count($motsCle) - $erreurs : 0.0;
    }

    /** Le domaine d'un courriel ou d'une URL contient la clé sans espaces (« boutique-fictive »). */
    private static function domaineContientCle(string $ligne, string $cle): bool
    {
        if (preg_match('/@|www\.|https?:\/\//iu', $ligne) !== 1) {
            return false;
        }
        $compresse = str_replace(' ', '', $cle);
        if (mb_strlen($compresse) < 6) {
            return false;
        }

        return str_contains(str_replace(' ', '', self::normaliser($ligne)), $compresse);
    }

    /** La partie expéditrice d'une ligne de courriel (« De : … — À : … »). */
    private static function partieExpediteur(string $ligne): string
    {
        if (preg_match('/\bDe\s*:\s*(.*?)(?:\s+[—–-]\s+|\s+À\s*:|$)/iu', $ligne, $m) === 1) {
            return trim($m[1]);
        }

        return $ligne;
    }

    /**
     * Indices des lignes qui appartiennent au bloc destinataire : civilité, mention « À l'att. de »,
     * courrier recommandé, ou nom déjà connu comme destinataire. Elles ne portent jamais l'émetteur.
     *
     * @param list<string> $lignes
     * @param list<int>    $entete
     * @param list<string> $destinataires
     * @return array<int, true>
     */
    private static function indexLignesDestinataires(array $lignes, array $entete, array $destinataires): array
    {
        $index = [];
        foreach ($entete as $position => $indexLigne) {
            $n = self::normaliser($lignes[$indexLigne]);
            $civilite = preg_match('/\b(madame|monsieur|mme|mademoiselle)\b/', $n) === 1;
            $adresse = preg_match('/\b(a l att|a l attention|attention de|destinataire|par courrier|recommand|lettre suivie|courrier a)\b/', $n) === 1;
            if ($civilite || $adresse) {
                // Le bloc s'arrête à la première ligne vide ou à la première organisation :
                // l'en-tête de l'expéditeur qui suit ne doit pas être avalé par la civilité.
                self::marquerBlocDestinataire($lignes, $entete, $position, $adresse ? 6 : 3, $index);
            }
        }
        foreach ($destinataires as $destinataire) {
            $cle = self::normaliser($destinataire);
            if ($cle === '') {
                continue;
            }
            foreach ($entete as $position => $indexLigne) {
                if (self::contientMot(self::normaliser($lignes[$indexLigne]), $cle)) {
                    $suivante = $lignes[$entete[$position + 1] ?? -1] ?? '';
                    $adresse = preg_match('/\b(rue|route|avenue|chemin|place|allee|allée|case postale|postfach)\b/iu', $suivante) === 1
                        || preg_match('/^\s*\d{4}\s+\p{L}/u', $suivante) === 1;
                    $fin = $position + ($adresse ? 2 : 0);
                    for ($i = $position; $i <= min(count($entete) - 1, $fin); $i++) {
                        $index[$entete[$i]] = true;
                    }
                }
            }
        }

        return $index;
    }

    /**
     * Marque le bloc d'adresse qui suit une civilité ou une mention d'attention. Une ligne vide ou
     * une organisation (forme juridique, marque institutionnelle) ferme le bloc : sans cela, le nom
     * de l'expéditeur collé après le destinataire était exclu et la pièce restait sans émetteur.
     *
     * @param list<string>  $lignes
     * @param list<int>     $entete
     * @param array<int,true> $index
     */
    private static function marquerBlocDestinataire(array $lignes, array $entete, int $position, int $max, array &$index): void
    {
        $index[$entete[$position]] = true;
        $dernier = $entete[$position];
        $vus = 0;
        $nomVu = false;
        $adresseVue = false;
        for ($i = $position + 1; $i < count($entete) && $vus < $max; $i++) {
            $indexLigne = $entete[$i];
            $vide = false;
            for ($j = $dernier + 1; $j < $indexLigne; $j++) {
                if (trim($lignes[$j] ?? '') === '') {
                    $vide = true;
                    break;
                }
            }
            if ($vide) {
                break;
            }
            $courante = $lignes[$indexLigne];
            $n = self::normaliser($courante);
            if (preg_match('/^(objet|concerne|reference|date)\b/', $n) === 1) {
                break;
            }
            $forme = self::extraireOrganisation($courante);
            $estOrganisation = $forme !== '' && self::candidatEmetteur($forme, '');
            // Le PREMIER nom après la civilité est le destinataire (« Madame / Atelier … SA »).
            // Une organisation qui vient APRÈS une ligne d'adresse est l'expéditeur : le bloc
            // s'arrête avant elle (c'était le défaut : le bloc destinataire avalait l'émetteur).
            if ($estOrganisation) {
                if ($nomVu || $adresseVue) {
                    break;
                }
                $nomVu = true;
            } elseif (self::estNomPersonne($courante) && !$nomVu) {
                $nomVu = true;
            }
            if (preg_match('/\b(rue|route|avenue|chemin|place|allee|quai|boulevard|case postale|postfach)\b/ui', $courante) === 1
                || preg_match('/^\s*(?:CH-)?\d{4,5}\s+\p{L}/u', $courante) === 1) {
                $adresseVue = true;
            }
            $index[$indexLigne] = true;
            $dernier = $indexLigne;
            $vus++;
        }
    }

    /**
     * La ligne précédente est une phrase inachevée : la ligne courante en est la suite.
     *
     * @param list<string> $lignes
     */
    private static function ligneSuitUnePhrase(array $lignes, int $index): bool
    {
        $precedente = '';
        for ($i = $index - 1; $i >= 0; $i--) {
            if (trim($lignes[$i]) !== '') {
                $precedente = self::normaliser($lignes[$i]);
                break;
            }
        }
        if ($precedente === '') {
            return false;
        }

        return preg_match('/\b(?:de|du|des|la|le|les|un|une|au|aux|en|et|ou|que|qui|dont|avec|pour|sur|dans|sans|par|chez|depuis|selon|sous|vers|a|l|d)\s*$/', $precedente) === 1;
    }

    /** Une suite de libellés de colonnes n'est pas un émetteur. */
    private static function estEnteteDeTableau(string $normalisee): bool
    {
        $mots = preg_split('/\s+/', $normalisee) ?: [];
        $utiles = array_values(array_filter($mots, static fn (string $m): bool => mb_strlen($m) >= 3));
        if (count($utiles) < 3) {
            return false;
        }
        $entetes = ['mois', 'poste', 'montant', 'devise', 'releve', 'source', 'date', 'libelle', 'debit',
            'credit', 'solde', 'total', 'compte', 'numero', 'reference', 'description', 'quantite',
            'prix', 'unite', 'tva', 'client', 'adresse', 'facture', 'echeance', 'valeur', 'operation'];

        return array_values(array_diff($utiles, $entetes)) === [];
    }

    /** La forme exacte de la clé telle qu'elle est écrite dans la ligne, si elle y figure en entier. */
    private static function formeDeLaCle(string $ligne, string $cle): ?string
    {
        if (preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’\-&.]*/u', $ligne, $m) === false) {
            return null;
        }
        $jetons = $m[0];
        foreach ($jetons as $debut => $jeton) {
            $normalise = '';
            for ($fin = $debut; $fin < count($jetons) && $fin < $debut + 8; $fin++) {
                $normalise = trim($normalise . ' ' . self::normaliser((string) $jetons[$fin]));
                if ($normalise === $cle) {
                    return trim(implode(' ', array_slice($jetons, $debut, $fin - $debut + 1)));
                }
                if (mb_strlen($normalise) > mb_strlen($cle) + 2) {
                    break;
                }
            }
        }

        return null;
    }

    /** Forme lisible d'une clé d'annuaire quand le texte ne donne qu'un préfixe. */
    private static function jolieForme(string $cle): string
    {
        $juridiques = ['sa', 'sarl', 'ag', 'gmbh', 'snc', 'sas', 'sasu', 'sagl'];
        $mots = preg_split('/\s+/', trim($cle)) ?: [];

        return implode(' ', array_map(static function (string $mot) use ($juridiques): string {
            return in_array($mot, $juridiques, true)
                ? mb_strtoupper($mot, 'UTF-8')
                : mb_convert_case($mot, MB_CASE_TITLE, 'UTF-8');
        }, $mots));
    }

    /**
     * L'annuaire cherché sur TOUTE la première page, avec une preuve d'organisation : forme juridique
     * sur la ligne, domaine de courriel, ou nom en tout début de page. Une simple citation de corps
     * (« destinée à l’assureur cité ») ne suffit pas.
     *
     * @param list<string> $lignes
     * @param list<string> $connus
     * @param list<string> $destinataires
     * @return array{nom:string, cle:string, position:int, plein:bool, score:float}|null
     */
    private static function chercherEmetteurConnuPage(array $lignes, array $connus, array $destinataires): ?array
    {
        $candidats = [];
        foreach ($lignes as $position => $ligne) {
            $normalisee = self::normaliser($ligne);
            if ($normalisee === '') {
                continue;
            }
            foreach ($connus as $cle) {
                $cle = trim(self::normaliser($cle));
                if ($cle === '' || !self::contientMot($normalisee, $cle)) {
                    continue;
                }
                $preuve = self::aUneFormeJuridique($ligne)
                    || self::domaineContientCle($ligne, $cle)
                    || $position <= 8;
                if (!$preuve) {
                    continue;
                }
                $forme = self::formeDeLaCle($ligne, $cle) ?? self::jolieForme($cle);
                if (self::estDestinataire($forme, $destinataires)) {
                    continue;
                }
                $candidats[] = ['nom' => $forme, 'cle' => $cle, 'position' => (int) $position,
                    'plein' => true, 'score' => 10.0 + mb_strlen($cle)];
            }
        }
        if ($candidats === []) {
            return null;
        }
        usort($candidats, static fn (array $a, array $b): int =>
            [$a['position'], mb_strlen($a['cle']), -$a['score']]
            <=> [$b['position'], mb_strlen($b['cle']), -$b['score']]);

        return $candidats[0];
    }

    /**
     * L'émetteur lu dans le domaine d'un courriel ou d'un site web de la pièce : le libellé du domaine
     * (« marquefictive ») est rapproché de sa forme affichée (« MARQUE FICTIVE »). Les adresses de
     * courriel passent d'abord (l'expéditeur est une preuve plus directe qu'un site cité), puis les
     * URL. Un domaine de fonction (contact, noreply…) ne donne jamais un nom.
     *
     * @param list<string> $destinataires
     */
    private static function emetteurDuDomaine(string $page, string $proprietaire, array $destinataires): ?string
    {
        $domaines = [];
        if (preg_match_all('/[A-Z0-9._%+\-]+@([A-Z0-9.\-]+\.[A-Z]{2,})/iu', $page, $m) !== false) {
            foreach ($m[1] as $domaine) {
                $domaines[] = (string) $domaine;
            }
        }
        if (preg_match_all('/(?:https?:\/\/|www\.)([A-Z0-9.\-]+\.[A-Z]{2,})/iu', $page, $m) !== false) {
            foreach ($m[1] as $domaine) {
                $domaines[] = (string) $domaine;
            }
        }
        if ($domaines === []) {
            return null;
        }
        $lignes = preg_split('/\R/', $page) ?: [];
        foreach (array_unique($domaines) as $domaine) {
            $labels = array_reverse(explode('.', mb_strtolower((string) $domaine, 'UTF-8')));
            foreach ($labels as $position => $label) {
                if ($position === 0) {
                    continue;   // extension
                }
                $jeton = str_replace(' ', '', self::normaliser(str_replace(['-', '_'], ' ', (string) $label)));
                if (mb_strlen($jeton) < 4 || in_array($jeton, self::DOMAINES_FONCTION, true)
                    || in_array($jeton, self::PAYS_EMETTEUR, true) || in_array($jeton, self::VILLES_EMETTEUR, true)
                    || in_array($jeton, self::MOTS_GENERIQUES_INTERDITS, true)) {
                    continue;
                }
                $forme = self::formeLueDansTexte($page, $jeton);
                if ($forme !== null && !self::estDestinataire($forme, $destinataires)
                    && self::candidatMarque($forme, $proprietaire, $lignes, 0, $destinataires, true)) {
                    return $forme;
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
                if (!str_contains($forme, ' ') && !str_contains($forme, '.') && preg_match('/^\p{Lu}+$/u', $forme) === 1) {
                    $allongee = self::formeAvecFormeJuridique($texte, $forme);
                    if ($allongee !== null) {
                        return $allongee;
                    }
                }

                return $forme;
            }
        }

        // Courriel transféré : l'expéditeur d'origine n'est souvent qu'une adresse. Le domaine donne
        // alors la marque affichable (« alpina-energie » → « Alpina Energie »), jamais un domaine brut.
        $domaine = self::formeDuDomaineExpediteur($texte);
        if ($domaine !== null && !self::estDestinataire($domaine, $destinataires)
            && !self::estProprietaire($domaine, $proprietaire)
            && self::candidatMarque($domaine, $proprietaire, preg_split('/\R/', $texte) ?: [], 0, $destinataires, true)) {
            return self::formeAvecFormeJuridique($texte, $domaine) ?? $domaine;
        }

        return null;
    }

    /**
     * Adresses d'expéditeur trouvées dans les en-têtes « De : / From : », y compris dans un message
     * transféré. Le dernier en-tête est l'expéditeur d'origine ; sans transfert, le premier gagne.
     *
     * @return list<string> Domaines, dans l'ordre de préférence.
     */
    private static function domainesExpediteur(string $texte): array
    {
        $motif = '/(?:^|\n)\s*(?:>\s*)?(?:De|From|Expediteur|Expéditeur)\s*:\s*(?:[^<\n]*<)?([A-Z0-9._%+\-]+@([A-Z0-9.\-]+\.[A-Z]{2,}))/iu';
        if (preg_match_all($motif, $texte, $trouves, PREG_SET_ORDER) === false || $trouves === []) {
            return [];
        }
        $domaines = [];
        foreach ($trouves as $trouve) {
            $domaines[] = (string) $trouve[2];
        }
        $transfere = preg_match('/\b(message d origine|original message|transfere|forwarded|fwd)\b/iu', $texte) === 1;
        if ($transfere) {
            $domaines = array_reverse($domaines);
        }

        return array_values(array_unique($domaines));
    }

    /** Forme affichable d'un domaine d'expéditeur, sans domaine brut ni label de fonction. */
    private static function formeDuDomaineExpediteur(string $texte): ?string
    {
        $domaines = self::domainesExpediteur($texte);
        if ($domaines === []) {
            return null;
        }
        $labels = array_reverse(explode('.', mb_strtolower($domaines[0], 'UTF-8')));
        foreach ($labels as $position => $label) {
            if ($position === 0) {
                continue;   // extension
            }
            $mots = array_values(array_filter(
                preg_split('/[-_]+/', $label) ?: [],
                static fn (string $mot): bool => mb_strlen($mot) >= 2
                    && !in_array(self::normaliser($mot), self::DOMAINES_FONCTION, true),
            ));
            if ($mots !== []) {
                return self::jolieForme(implode(' ', $mots));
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
                    return $forme;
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
        $domaines = self::domainesExpediteur($texte);
        if ($domaines === []) {
            return [];
        }
        $labels = array_reverse(explode('.', mb_strtolower($domaines[0], 'UTF-8')));
        $jetons = [];
        foreach ($labels as $position => $label) {
            if ($position === 0) {
                continue;   // extension
            }
            $jeton = str_replace(' ', '', self::normaliser(str_replace(['-', '_'], ' ', $label)));
            if ($jeton !== '' && !in_array($jeton, self::DOMAINES_FONCTION, true)) {
                $jetons[] = $jeton;
                if ($position === 1 && $labels[0] !== '') {
                    $jetons[] = $jeton . $labels[0];
                }
            }
        }
        $jetons = array_values(array_unique($jetons));
        usort($jetons, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $jetons;
    }

    /** Allonge un nom de marque seul (« GONSER ») avec la forme juridique lue sur sa ligne. */
    private static function formeAvecFormeJuridique(string $texte, string $forme): ?string
    {
        $cle = self::normaliser($forme);
        if ($cle === '') {
            return null;
        }
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            if (self::contientMot(self::normaliser($ligne), $cle)) {
                $societe = self::raisonSocialeDansLigne($ligne);
                if ($societe !== '' && self::contientMot(self::normaliser($societe), $cle)) {
                    return $societe;
                }
            }
        }

        return null;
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
        if (!$domaine && self::emetteurRessemblePhrase($candidat) && !self::estMajusculesOrganisation($candidat)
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
        if ($n === '' || self::nomEmetteurInterdit($candidat)
            || self::estEnteteDeTableau($n)) {
            return false;
        }
        // Un fragment de phrase commençant par une préposition ou un article n'est pas une marque.
        if (preg_match('/^(adresse|adresse principale|si |la |le |les |nous |vous |votre |notre |mon |ma |mes |ton |ta |tes |d |de |du |des |en |pour |avec |a |au |aux |chez |par |sur |donnees relatives)\b/', $n) === 1
            || preg_match('/\b(en|de|des|ces)\s+(assurance|assurances|banque|banques|service|services)\b/', $n) === 1) {
            return false;
        }
        $motsBruts = preg_split('/\s+/', $n) ?: [];
        $particules = ['de', 'du', 'des', 'la', 'le', 'd', 'van', 'von', 'del', 'di', 'et', 'sa', 'ag', 'sarl', 'sagl', 'gmbh'];
        foreach ($motsBruts as $mot) {
            if (strlen($mot) <= 2 && !in_array($mot, $particules, true)) {
                return false;
            }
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
        if (self::estProprietaire($candidat, $proprietaire)) {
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
            return count($mots) > 1 || $majuscules || $institution || ($domaine && mb_strlen($n) >= 4);
        }
        if (!self::contexteAdresseOuForme($lignes, $indexLigne)) {
            return false;
        }
        // Une marque TOUT EN MAJUSCULES, de deux mots, suivie d'une adresse, est un en-tête réel
        // (« MARQUE FICTIVE » + « 43, rue de l’Exemple »). On l'écarte si une AUTRE organisation à forme
        // juridique figure juste après : c'est alors le bloc destinataire (« FOYER SYNTHETIQUE » puis
        // « MARQUE FICTIVE AG »).
        if (count($mots) >= 2 && preg_match('/^\p{Lu}/u', $candidat) === 1
            && preg_match('/^\p{Lu}[\p{Lu}0-9&.\-\s]+$/u', $candidat) === 1
            && !self::autreOrganisationAvecForme($lignes, $indexLigne)) {
            return true;
        }

        // Sinon, seule une marque RÉPÉTÉE dans la pièce (logo, pied de page) est un émetteur.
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

    /**
     * Une autre organisation portant une forme juridique figure-t-elle dans les lignes voisines ?
     * Sert à distinguer l'émetteur d'un bloc destinataire qui le précède.
     *
     * @param list<string> $lignes
     */
    private static function autreOrganisationAvecForme(array $lignes, int $indexLigne): bool
    {
        for ($i = $indexLigne + 1; $i <= $indexLigne + 10 && isset($lignes[$i]); $i++) {
            $ligne = trim($lignes[$i]);
            if ($ligne === '') {
                continue;
            }
            if (preg_match('/\b\p{Lu}[\p{Lu}0-9&.\-]*(?:\s+\p{Lu}[\p{Lu}0-9&.\-]*){1,4}\s+(?:SA|SAS|SASU|SARL|Sàrl|AG|GmbH|SNC)\b/u', $ligne) === 1) {
                return true;
            }
            // Une autre raison sociale TOUT EN MAJUSCULES (« HORIZON ENERGIE ») est l'émetteur réel
            // du bloc qui suit ; les étiquettes de mentions légales ne comptent pas.
            if (preg_match('/^\p{Lu}[\p{Lu}0-9&.\-\s]{3,}$/u', $ligne) === 1
                && count(preg_split('/\s+/', trim($ligne)) ?: []) >= 2
                && preg_match('/^(?:RCS|TVA|SIRET|IBAN|CHE|N°|NO|CAPITAL|PAGE|TEL|FAX|EMAIL|WWW)\b/u', $ligne) !== 1) {
                return true;
            }
        }

        return false;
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
        return preg_match('/\b(service|services|banque|banques|assurance|assurances|credit|caisse|mutuelle|raiffeisen|cler|postfinance|ubs|bcv|office|commune|canton|tribunal|cour|justice|etude|notaire|avocat|fiduciaire|energie|energies|poste|administration|departement|hopital|clinique|steueramt|steuerverwaltung|verwaltung|amministrazione|fiscale|amt|gericht|tribunale)\b/', $n) === 1;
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
     * Un nom qui n'est jamais un émetteur : pays, ville, libellé de formulaire, mot générique, ou
     * combinaison de ces seuls mots avec une forme juridique (« Schweiz AG », « Switzerland »,
     * « Payable par », « Invoice »). La règle est générale, sans liste de fournisseurs.
     */
    public static function nomEmetteurInterdit(string $nom): bool
    {
        $n = self::normaliser($nom);
        if ($n === '') {
            return true;
        }
        if (in_array($n, self::PAYS_EMETTEUR, true)
            || in_array($n, self::VILLES_EMETTEUR, true)
            || in_array($n, self::MOTS_GENERIQUES_INTERDITS, true)
            || self::estLibelleFormulaire($n)) {
            return true;
        }
        // Un fragment en minuscule sans forme juridique (« d'assurance proposée ») n'est pas une
        // raison sociale. Une marque en minuscule suivie de sa forme (« marquefictive Schweiz AG »)
        // reste acceptée.
        if (!self::aUneFormeJuridique($nom) && preg_match('/^\p{Ll}/u', trim($nom)) === 1) {
            return true;
        }
        $mots = preg_split('/\s+/', $n) ?: [];
        $liaisons = ['et', 'and', 'und', 'e', 'y', 'of', 'the', 'der', 'die', 'das'];
        $utiles = array_values(array_filter($mots, static fn (string $mot): bool =>
            !in_array($mot, self::MOTS_VIDES, true) && !in_array($mot, $liaisons, true)));
        if ($utiles === []) {
            return true;
        }
        foreach ($utiles as $mot) {
            if (in_array($mot, self::PAYS_EMETTEUR, true)
                || in_array($mot, self::VILLES_EMETTEUR, true)
                || in_array($mot, self::MOTS_GENERIQUES_INTERDITS, true)) {
                continue;
            }

            return false;
        }

        return true;
    }

    private static function estLibelleFormulaire(string $n): bool
    {
        foreach (self::LIBELLES_FORMULAIRE as $libelle) {
            if ($n === $libelle || str_starts_with($n, $libelle . ' ')) {
                return true;
            }
        }
        if (preg_match('/\b(payable par|payable a|payable au|payable by|payable to|bill to|ship to|sold to|invoice to|deliver to|amount due|balance due|remaining balance|total due|date due|date of issue|date de la facture|date de facture|rechnungsdatum)\b/', $n) === 1
            && !self::aUneFormeJuridique($n) && !self::contientMarqueInstitutionnelle($n)) {
            return true;
        }

        return false;
    }

    /**
     * Un émetteur DÉJÀ ENREGISTRÉ est-il crédible ? Oui pour une raison sociale, une forme juridique,
     * un nom propre ou une marque ; non pour une phrase, une date, un pays, une ville, un libellé de
     * formulaire, un mot générique, le propriétaire du fonds ou un fragment de pied de page.
     * Sert au reclassement : on ne remplace pas un nom crédible par rien.
     */
    public static function emetteurCredible(?string $nom, string $proprietaire = ''): bool
    {
        $nom = trim((string) $nom);
        if ($nom === '' || mb_strlen($nom) < 2 || mb_strlen($nom) > 100) {
            return false;
        }
        if (preg_match('/\d|@|https?:/iu', $nom) === 1) {
            return false;
        }
        if (self::nomEmetteurInterdit($nom) || self::estProprietaire($nom, $proprietaire)) {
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
     * La pièce est-elle un grand livre (état comptable interne) ? La société nommée en tête le
     * tient, elle ne l'émet pas : ce nom n'est jamais un émetteur externe.
     *
     * Seule la PREMIÈRE ligne non vide compte : une lettre qui cite « l'extrait du grand livre
     * 2026 » au milieu de son texte reste une lettre. Le nom de fichier et le titre sont testés par
     * l'appelant (une extraction de grand livre peut commencer directement par son tableau).
     */
    public static function estGrandLivre(string $texte): bool
    {
        foreach (preg_split('/\R/u', mb_substr($texte, 0, 2000)) ?: [] as $ligne) {
            $ligne = self::normaliser($ligne);
            if ($ligne === '') {
                continue;
            }
            // Un TITRE de grand livre est court et commence par la mention ; une phrase de décision
            // qui cite « le Grand livre de la société … » au milieu d'une longue ligne n'en est pas un.
            if (mb_strlen($ligne) > 150) {
                return false;
            }
            $position = preg_match('/\b(?:extrait (?:du|de) )?grand livre\b/u', $ligne, $trouve, PREG_OFFSET_CAPTURE);

            return $position === 1 && (int) $trouve[0][1] <= 60;
        }

        return false;
    }

    /**
     * Un nom d'émetteur peut-il NOMMER un dossier de rangement ? Règle unique, partagée par le
     * dépôt (`DepotFichiers::cheminRangement`) et le reclassement à blanc
     * (`Reclassement::cheminPrevu`) : ce que la simulation annonce est exactement ce que
     * l'application écrit.
     *
     * Oui pour une raison sociale crédible, y compris sans forme juridique (« Banque Exemple »,
     * « Bricolux ») et pour une marque d'un seul mot (« Mégamart »). Non pour une phrase, un
     * libellé de service, un fragment ou une ligne qui commence par une préposition ou un pronom.
     */
    public static function emetteurPeutNommerDossier(string $nom): bool
    {
        $nom = trim($nom);
        if (!self::emetteurCredible($nom)) {
            return false;
        }
        $normalise = mb_strtolower($nom, 'UTF-8');
        if (preg_match('/^(si|la|le|les|nous|vous|nom du destinataire|adresse|page|de|du|des|en|pour|avec|a|au|aux|chez|par|sur)\b/iu', $normalise) === 1) {
            return false;
        }
        if (preg_match('/^(service\s+(?:relation\s+)?client(?:ele|s)?|contact\s+cent(?:er|re)|contact\s+cent(?:er|re)\s+service)\b/iu', $normalise) === 1) {
            return false;
        }

        return true;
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
        // « Bien cordialement », « Salutations distinguées » : formule de politesse, jamais un nom.
        if (in_array($n, self::FORMULES_POLITESSE, true)) {
            return true;
        }
        // La longueur et les marqueurs de phrase sont jugés par ligneRessemblePhrase() : une
        // administration longue (« Service des automobiles et de la navigation ») reste un nom.
        if ($mots === [] || mb_strlen($nom) > 100 || self::ligneRessemblePhrase($nom)) {
            return true;
        }
        if (preg_match('/[!?;]$/u', $nom) === 1) {
            return true;
        }
        // Une QUALITÉ DE PERSONNE suivie d'un rattachement n'est pas une raison sociale : « associé de
        // la société Exemple Sàrl » (constat du 09.12) était accepté parce que
        // « société » faisait croire à une institution et que la phrase restait courte. Un nom
        // d'entreprise ne se lit jamais « Associé de… », « Gérant de… », « Avocat de… ».
        if (preg_match('/^(?:l |la |le )?(associe|associee|gerant|gerante|administrateur|administratrice'
            . '|directeur|directrice|representant|representante|president|presidente|avocat|avocate'
            . '|mandataire|fondateur|fondatrice)\s+(?:de|du|des|d|chez|pour)\s/u', $n) === 1) {
            return true;
        }
        if (str_ends_with($nom, '.') && preg_match('/(?:s\.?\s*a\.?|a\.?\s*g\.?|sàrl\.?|gmbh\.?)$/iu', $nom) !== 1) {
            return true;
        }
        // Un libellé de produit ou de garantie (« Assurance habitation », « Prime assurance
        // emprunteur ») n'est pas une organisation, même s'il contient un mot institutionnel.
        if (!self::aUneFormeJuridique($nom)) {
            foreach (self::MOTS_NATURE as $nature) {
                if ($n === $nature || str_starts_with($n, $nature . ' ')) {
                    return true;
                }
            }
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
        // Une virgule de séparation de phrase est un signe de phrase ; celle de la forme anglaise
        // « Nom, Limited » fait partie du nom et ne doit pas faire rejeter une raison sociale de
        // quatre mots (« Atelier Boréal Fictif, Limited »).
        $sansVirguleForme = preg_replace(
            '/,\s*(?=(?:Limited|Ltd|LLC|Inc|Corp|Corporation)\b)/iu',
            ' ',
            $nom,
        ) ?? $nom;
        if (str_contains($sansVirguleForme, ',') && count($mots) >= 4) {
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

    /**
     * Une LIGNE de pied de page est-elle une phrase ? On la juge avant d'extraire une raison
     * sociale : « Votre équipe X SA vous remercie » contient « X SA », mais ce n'est pas un nom.
     * Les mentions légales structurées (capital, siège, CHE/IDE, TVA) restent une preuve d'identité.
     */
    private static function ligneRessemblePhrase(string $ligne): bool
    {
        $ligne = trim($ligne);
        if ($ligne === '') {
            return true;
        }
        $n = self::normaliser($ligne);
        if ($n === '') {
            return true;
        }
        if (preg_match('/\b(au capital|siege social|rcs|tva|ide)\b/', $n) === 1
            || preg_match('/\bche\b/', $n) === 1) {
            return false;
        }
        // « Contactez … BRICOLUX MODELE SA via le formulaire » : la mention légale porte un vrai nom.
        if (preg_match('/\b(contactez|via le formulaire)\b/', $n) === 1 && self::aUneFormeJuridique($ligne)) {
            return false;
        }
        $mots = preg_split('/\s+/', $n) ?: [];
        if (preg_match('/[!?;]$/u', $ligne) === 1) {
            return true;
        }
        // Un pied de page qui parle au destinataire est une phrase, pas un nom.
        if (preg_match('/\b(nous|vous|votre|vos|notre|nos|mon|ma|mes|ton|ta|tes|leur|leurs|je|tu)\b/u', $n) === 1) {
            return true;
        }
        // Verbes conjugués que l'on rencontre dans les formules de pied de page.
        if (preg_match('/\b(remercie|remercions|accompagne|accompagnons|informe|informons|invite|invitons|prie|prions|souhaite|souhaitons|reste|restons|tient|tenons|met|mettons|dispose|disposons|propose|proposons|offre|offrons|assure|assurons|garantit|couvre|couvrons|verse|versons|facture|facturons|rappelle|rappelons|signale|signalons|constate|constatons|note|notons|adresse|adressons|contacte|contactez|envoyez|veuillez|merci|consultez|cliquez|demandez|telephonez|appelez|informez|sachez|rendez|dit|disent)\b/u', $n) === 1) {
            return true;
        }
        // Formules commerciales, même sans verbe conjugué.
        if (preg_match('/\b(partenaire de confiance|a votre ecoute|a votre disposition|au service de|pour toute question|n hesitez pas|du lundi au vendredi|service clientele|service client|relation client|mentions legales|conditions generales)\b/u', $n) === 1) {
            return true;
        }
        // Une raison sociale longue (« Service des automobiles et de la navigation ») ou une
        // adresse collée à une forme juridique n'est pas une phrase : seuls les marqueurs
        // ci-dessus la condamnent.
        if (count($mots) > 6 && !self::aUneFormeJuridique($ligne)
            && !self::contientMarqueInstitutionnelle($n)) {
            return true;
        }

        return str_contains($ligne, ',') && count($mots) >= 4 && !self::aUneFormeJuridique($ligne);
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

    /**
     * Noms situés dans le bloc du destinataire : civilité, mention « À l'attention de », propriétaire
     * configuré du fonds, ou dernier bloc d'organisation avant le corps de la lettre. Ces noms ne
     * sont jamais des émetteurs.
     *
     * @return list<string>
     */
    public static function lireDestinataires(string $texte, string $proprietaire = ''): array
    {
        $lignes = preg_split('/\R/', mb_substr($texte, 0, 1600)) ?: [];
        $resultat = [];

        // 1. Le propriétaire du fonds est le destinataire par nature : son nom, où qu'il soit dans
        //    l'en-tête, ne devient jamais un dossier d'émetteur.
        foreach (self::identitesProprietaire($proprietaire) as $alias) {
            foreach ($lignes as $ligne) {
                // Une ligne de contact (« support@… opochon@… ») cite le domaine du propriétaire
                // sans être un bloc destinataire : la retenir comme nom ferait passer un fragment
                // de cette ligne (« support », nom de l'émetteur voisin) pour un destinataire.
                if (preg_match('/@|https?:\/\/|www\./iu', $ligne) === 1) {
                    continue;
                }
                if (self::nomSeLit($ligne, $alias)) {
                    $forme = self::extraireOrganisation($ligne);
                    $resultat[] = $forme !== '' ? $forme : trim($ligne);
                    break;
                }
            }
        }

        // 2. Bloc précédé d'une civilité ou d'une mention d'attention. Le nom personnel est retenu
        //    même s'il n'a pas de forme juridique : c'est le destinataire, pas une organisation.
        foreach ($lignes as $i => $ligne) {
            $n = self::normaliser($ligne);
            if (preg_match('/\b(madame|monsieur|mme|mademoiselle|a l attention|a l att|attention de|destinataire|par courrier|recommand)\b/', $n) !== 1) {
                continue;
            }
            $cible = $i;
            if (preg_match('/\b(madame|monsieur|mme|mademoiselle)\b/', $n) === 1
                && count(preg_split('/\s+/', $n) ?: []) <= 2) {
                for ($j = $i + 1; $j < count($lignes) && $j <= $i + 3; $j++) {
                    if (trim($lignes[$j]) !== '') {
                        $cible = $j;
                        break;
                    }
                }
            }
            $nom = self::nomDestinataire($lignes[$cible]);
            if ($nom !== '') {
                $resultat[] = $nom;
            }
        }

        // 2 bis. Blocs introduits par un libellé de formulaire (« Bill to », « Payable par »,
        // « Zahlbar durch », « Destinataire »…) : le nom qui suit est le destinataire, jamais
        // l'émetteur. « Payable à » / « Zahlbar an » désignent au contraire le bénéficiaire
        // (l'émetteur dans une QR-facture) et ne sont donc pas des libellés de destinataire.
        $libelleDestinataire = '/\b(bill\s+to|ship\s+to|sold\s+to|invoice\s+to|deliver\s+to|payable\s+par|payable\s+by|zahlbar\s+durch|rechnung\s+an|fatturare\s+a|facturer\s+a|facture\s+a|destinataire|adresse\s+de\s+facturation|adresse\s+de\s+livraison)\b/iu';
        $toutesLignes = preg_split('/\R/', $texte) ?: [];
        foreach ($toutesLignes as $i => $ligne) {
            if (preg_match($libelleDestinataire, $ligne, $trouve, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $apres = trim((string) substr($ligne, (int) $trouve[0][1] + strlen($trouve[0][0])));
            $apres = trim($apres, " \t:;-–—");
            $nom = '';
            if ($apres !== '' && preg_match('/\d/', $apres) !== 1 && !self::nomEmetteurInterdit($apres)) {
                $nom = $apres;
            }
            if ($nom === '') {
                for ($j = $i + 1; $j < count($toutesLignes) && $j <= $i + 3; $j++) {
                    $candidat = trim($toutesLignes[$j]);
                    if ($candidat === '') {
                        continue;
                    }
                    if (preg_match('/\d/', $candidat) === 1 || self::nomEmetteurInterdit($candidat)) {
                        continue;
                    }
                    $nom = $candidat;
                    break;
                }
            }
            if ($nom !== '') {
                $forme = self::extraireOrganisation($nom);
                $resultat[] = $forme !== '' ? $forme : $nom;
            }
        }

        // 3. Organisations de l'en-tête. Le premier bloc est l'expéditeur ; le dernier bloc avant
        //    « Objet / Concerne / Date » est le destinataire. Deux blocs collés (adresse fenêtre)
        //    donnent le premier comme destinataire.
        $candidats = [];
        $entete = 0;
        foreach ($lignes as $i => $ligne) {
            if (trim($ligne) === '') {
                continue;
            }
            if (++$entete > 16) {
                break;
            }
            $nom = self::extraireOrganisation($ligne);
            if ($nom !== '' && !self::estProprietaire($nom, $proprietaire) && self::candidatEmetteur($nom, '')) {
                $candidats[$i] = $nom;
            }
        }
        if (count($candidats) >= 2) {
            $indices = array_keys($candidats);
            $premier = $indices[0];
            $second = $indices[1];
            $suivante = self::ligneSuivanteNonVide($lignes, $second);
            // Un second bloc immédiatement suivi d'un marqueur de PIÈCE (« COMMUNICATION »,
            // « FACTURE »…) est l'expéditeur ; le premier bloc est alors le destinataire.
            if ($suivante !== null && self::ligneEstMarqueurDePiece($lignes[$suivante])) {
                $resultat[] = $candidats[$premier];
            } else {
                $corps = self::debutDuCorps($lignes);
                if ($corps !== null) {
                    $dernier = null;
                    foreach ($candidats as $i => $nom) {
                        if ($i < $corps) {
                            $dernier = $nom;
                        }
                    }
                    if ($dernier !== null && $dernier !== $candidats[$premier]) {
                        $resultat[] = $dernier;
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($resultat, static fn (string $n): bool => trim($n) !== '')));
    }

    /** @return list<string> Identités du propriétaire, séparées par « ; », « | » ou un saut de ligne. */
    private static function identitesProprietaire(string $proprietaire): array
    {
        $identites = [];
        foreach (preg_split('/[;|\n]+/', $proprietaire) ?: [] as $morceau) {
            $morceau = trim($morceau);
            if ($morceau !== '') {
                $identites[] = $morceau;
            }
        }

        return array_values(array_unique($identites));
    }

    /** Le nom désigne-t-il le propriétaire du fonds (ou l'une de ses identités configurées) ? */
    public static function estProprietaire(string $nom, string $proprietaire): bool
    {
        $n = self::normaliser($nom);
        if ($n === '') {
            return false;
        }
        foreach (self::identitesProprietaire($proprietaire) as $alias) {
            $p = self::normaliser($alias);
            if ($p !== '' && ($n === $p || str_contains($n, $p) || (mb_strlen($n) >= 5 && str_contains($p, $n)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Index de la première ligne du corps (objet, référence ou date), s'il est visible.
     *
     * @param list<string> $lignes
     */
    private static function debutDuCorps(array $lignes): ?int
    {
        foreach ($lignes as $i => $ligne) {
            if ($i < 2) {
                continue;
            }
            $n = self::normaliser($ligne);
            if (preg_match('/^(objet|concerne|reference|date)\b/', $n) === 1
                || preg_match('/,\s*(?:le|den|il)\s+\d/u', $ligne) === 1) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Index de la prochaine ligne non vide après $depuis, ou null.
     *
     * @param list<string> $lignes
     */
    private static function ligneSuivanteNonVide(array $lignes, int $depuis): ?int
    {
        for ($i = $depuis + 1; $i < count($lignes); $i++) {
            if (trim($lignes[$i]) !== '') {
                return $i;
            }
        }

        return null;
    }

    /** Une ligne qui nomme la NATURE de la pièce : elle ouvre le corps, après l'émetteur. */
    private static function ligneEstMarqueurDePiece(string $ligne): bool
    {
        $n = self::normaliser($ligne);
        if ($n === '') {
            return false;
        }

        return preg_match('/^(communication|facture|releve|decompte|contrat|decision|police|attestation|confirmation|courrier|avis|recu|quittance|jugement|convocation|rappel|demande de documents|note de credit|bulletin de paie|certificat)\b/', $n) === 1;
    }

    /** Un nom de personne (deux à quatre mots capitalisés), jamais une adresse ni un libellé. */
    private static function estNomPersonne(string $nom): bool
    {
        $nom = trim($nom);
        if (mb_strlen($nom) < 4 || mb_strlen($nom) > 60 || preg_match('/\d|@|:/u', $nom) === 1) {
            return false;
        }
        $mots = preg_split('/\s+/', $nom) ?: [];
        if (count($mots) < 2 || count($mots) > 4) {
            return false;
        }
        foreach ($mots as $mot) {
            if (preg_match('/^\p{Lu}[\p{L}\'’\-]+$/u', $mot) !== 1) {
                return false;
            }
        }

        return !self::contientMarqueInstitutionnelle(self::normaliser($nom)) && !self::aUneFormeJuridique($nom);
    }

    /** Nom du destinataire sur une ligne, personnel ou organisationnel. */
    private static function nomDestinataire(string $ligne): string
    {
        $sansCivilite = trim((string) preg_replace('/^\s*(?:madame|monsieur|mme|mademoiselle)\s+/iu', '', $ligne));
        $nom = self::extraireOrganisation($sansCivilite);
        if ($nom !== '' && (self::candidatEmetteur($nom, '') || self::estNomPersonne($nom))) {
            return $nom;
        }

        return self::estNomPersonne($sansCivilite) ? $sansCivilite : '';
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

        $destinataires = array_merge(self::lireDestinataires($texte, $proprietaire), $destinatairesConnus);

        // Une marque sans forme juridique peut être reconnue indépendamment dans l'en-tête
        // et son domaine. Exiger encore un mot institutionnel ici rejetait alors la même
        // marque proposée par l'IA. La concordance doit être exacte ; aucun nom n'est inventé.
        $organisation = self::candidatEmetteur($candidat, $proprietaire);
        if (!$organisation && self::emetteurCredible($candidat, $proprietaire)) {
            $lu = self::lireEmetteur($texte, $proprietaire, $destinatairesConnus);
            $cle = static fn (string $nom): string => trim((string) preg_replace(
                '/^(?:sa|sas|sasu|sarl|ag|gmbh|snc|sagl)\s+|\s+(?:sa|sas|sasu|sarl|ag|gmbh|snc|sagl)$/',
                '', self::normaliser(self::canonicaliserEmetteur($nom)),
            ));
            $organisation = $lu !== null && $cle($lu) !== '' && $cle($lu) === $cle($candidat);
        }
        return !self::estDestinataire($candidat, $destinataires)
            && $organisation && self::nomSeLit($texte, $candidat) ? $candidat : null;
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
            // Un destinataire inscrit sans forme juridique (« bureau fictif » face à « Bureau Fictif Sàrl »)
            // reste le même bloc : l'inclusion en mots entiers suffit pour l'exclure.
            if (min(strlen($candidat), strlen($destinataire)) >= 4
                && (str_contains(' ' . $candidat . ' ', ' ' . $destinataire . ' ')
                    || str_contains(' ' . $destinataire . ' ', ' ' . $candidat . ' '))) {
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

    /**
     * Normalise la PONCTUATION d'une forme juridique lue sans la traduire : « S.A. » devient « SA »,
     * « S.A.R.L. » devient « Sàrl », mais « AG » reste « AG » et « GmbH » reste « GmbH ».
     */
    public static function normaliserFormeLue(string $nom): string
    {
        $nom = self::nettoyer($nom);
        $remplacements = [
            '/\bS\s*\.?\s*A\s*\.?\s*R\s*\.?\s*L\s*\.?(?!\p{L})/iu' => 'Sàrl',
            '/\bS\s*\.?\s*A\s*\.?\s*S\s*\.?\s*U\s*\.?(?!\p{L})/iu' => 'SASU',
            '/\bS\s*\.?\s*A\s*\.?\s*S\s*\.?(?!\p{L})/iu' => 'SAS',
            '/\bS\s*\.?\s*A\s*\.?(?!\p{L})/iu' => 'SA',
            '/\bSarl\b/iu' => 'Sàrl',
            '/\bSagl\b/iu' => 'SAGL',
        ];
        foreach ($remplacements as $motif => $forme) {
            $nom = (string) preg_replace($motif, $forme, $nom);
        }

        return trim((string) preg_replace('/\s+/', ' ', $nom));
    }

    /**
     * Forme CANONIQUE D'AFFICHAGE d'un émetteur (classement, fiche, nom de dossier) : la ponctuation
     * des formes juridiques est normalisée sans traduire la forme lue, les espaces autour d'une
     * virgule sont stables, et une raison sociale lue TOUT EN CAPITALES par l'OCR/IA retrouve une
     * casse lisible (« FIDUCIAL WINBIZ SA » -> « Fiducial Winbiz SA », « STARLINK INTERNET SERVICES
     * LIMITED » -> « Starlink Internet Services Limited »). Une casse déjà mixte est conservée telle
     * quelle (« synaforce Schweiz AG », « AlpineDC SA »), et la virgule d'« Anthropic Ireland,
     * Limited » n'est jamais perdue : deux lectures de casse ou de ponctuation différentes convergent
     * ainsi vers le même nom de dossier.
     */
    public static function nomEmetteurCanonique(string $nom): string
    {
        $nom = self::normaliserFormeLue($nom);
        $nom = trim((string) preg_replace('/\s*,\s*/u', ', ', $nom));
        if ($nom === '') {
            return '';
        }
        $sansFormes = preg_replace(
            '/\b(?:S\.?A\.?|AG|SAS|SASU|Sàrl|Sarl|SAGL|GmbH|Ltd|Limited|LLC|Inc|Corp|SNC|EURL|SRL)\b/ui',
            '',
            $nom,
        ) ?? $nom;
        if (preg_match('/\p{L}/u', $sansFormes) !== 1
            || preg_match('/\p{Lu}/u', $sansFormes) !== 1
            || preg_match('/\p{Ll}/u', $sansFormes) === 1) {
            return $nom;
        }
        $formes = [
            'SA' => 'SA', 'AG' => 'AG', 'SAS' => 'SAS', 'SASU' => 'SASU', 'SARL' => 'Sàrl',
            'SÀRL' => 'Sàrl', 'SAGL' => 'SAGL', 'GMBH' => 'GmbH', 'LTD' => 'Ltd',
            'LIMITED' => 'Limited', 'LLC' => 'LLC', 'INC' => 'Inc', 'CORP' => 'Corp',
            'SNC' => 'SNC', 'EURL' => 'EURL', 'SRL' => 'SRL',
        ];
        $morceaux = preg_split('/(\s+|, )/u', $nom, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$nom];
        foreach ($morceaux as $index => $morceau) {
            $propre = trim($morceau);
            if ($propre === '' || $propre === ',') {
                continue;
            }
            $majuscule = mb_strtoupper($propre, 'UTF-8');
            if (isset($formes[$majuscule])) {
                $morceaux[$index] = $formes[$majuscule];
                continue;
            }
            // Sigles courts (BCV, RDM, etc.) : la casse haute est leur forme lisible.
            if (preg_match('/^[\p{Lu}\p{N}&]{1,3}$/u', $propre) === 1) {
                continue;
            }
            $morceaux[$index] = preg_replace_callback(
                '/[\p{L}]+/u',
                static fn (array $m): string => mb_convert_case(mb_strtolower($m[0], 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
                $morceau,
            ) ?? $morceau;
        }

        return trim(implode('', $morceaux));
    }

    /** L'émetteur d'un jugement est une juridiction, pas une partie ou une société citée. */
    public static function emetteurInstitutionnel(?string $nom): bool
    {
        if ($nom === null || trim($nom) === '') {
            return false;
        }
        $n = self::normaliser($nom);

        return preg_match('/\b(tribunal|cour|justice|juge|autorite|administration|commune|comune|comuni|canton|office|ministere|prefecture)\b/', $n) === 1;
    }

    /** Un Document RH n'est valide que si le propriétaire de la GED (GED_ORGANISATION) figure dans la pièce. */
    public static function proprietaireDansTexte(string $texte, string $proprietaire): bool
    {
        foreach (self::identitesProprietaire($proprietaire) as $alias) {
            if (self::nomSeLit($texte, $alias)) {
                return true;
            }
        }

        return false;
    }

    /**
     * La date d'émission : une date suisse située dans une ligne qui la qualifie (« <lieu>, le … »,
     * « Date d'émission : … », « Date : … »). Une date de naissance, une période de prestation ou un
     * millésime historique ne peuvent donc pas gagner parce qu'ils apparaissent plus haut dans l'OCR.
     */
    public static function dateEnTete(string $texte): ?string
    {
        $extraitDate = mb_substr($texte, 0, 3500);
        $lignes = preg_split('/\R/', $extraitDate) ?: [];
        $americain = self::formatAmericain($extraitDate);
        $dernierIndiceFacture = -99;
        $ligneDocument = 0;
        $contexteDate = 0;
        $contexteEcheance = 0;
        foreach ($lignes as $index => $ligne) {
            $normalise = self::normaliser($ligne);
            if (self::referenceSansDate($normalise)) {
                continue;
            }
            if (preg_match('/\b(naissance|ne le|nee le|periode|prestation|depuis|archive|ancien(?:ne)?|retrait|livraison prevue|prochaine echeance|date du contrat)\b/', $normalise) === 1) {
                continue;
            }
            if (preg_match('/\b(reglement|rgpd|directive|loi|code|article|conforme|conformement|libertes?)\b/', $normalise) === 1
                && preg_match('/\d/', $normalise) === 1) {
                continue;
            }
            $decoupe = self::decouperEcheance($ligne, $americain);
            if ($decoupe['echeance']) {
                $contexteEcheance = 1;
                continue;
            }
            $ligne = $decoupe['ligne'];
            $normalise = self::normaliser($ligne);
            if ($contexteEcheance > 0) {
                $contexteEcheance--;
                if (preg_match('/\b(date de facture|date de la facture|invoice date|date of issue|date of invoice|issue date|date d emission|rechnungsdatum|fakturadatum|date facture)\b/', $normalise) !== 1) {
                    continue;
                }
            }
            if (trim($normalise) !== '') {
                $ligneDocument++;
            }
            if (preg_match('/\b(facture|invoice|rechnung|fattura)\b|\bn[°o]\s*[a-z0-9]/iu', $ligne) === 1) {
                $dernierIndiceFacture = $index;
            }
            if (preg_match('/\b(date(?:\s+(?:de\s+la\s+|de\s+)?facture)?|date\s+of\s+issue|date\s+of\s+invoice|invoice\s+date|issue\s+date|datum|rechnungsdatum|fakturadatum|data(?:\s+fattura)?)\b/ui', $ligne) === 1) {
                // Dans les scans, le libellé est souvent dans une colonne et la valeur juste dessous.
                $contexteDate = 2;
            }
            if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})(?!\d)/', $ligne, $mi) === 1
                && preg_match('/\b(date|datum|data|rechnungsdatum)\b|\bcommande\b/iu', $ligne) === 1) {
                $date = sprintf('%04d-%02d-%02d', (int) $mi[1], (int) $mi[2], (int) $mi[3]);
                if (checkdate((int) $mi[2], (int) $mi[3], (int) $mi[1]) && self::datePlausible($date)) {
                    return $date;
                }
            }
            if (preg_match('/\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})(?!\d)/', $ligne, $m) === 1) {
                $estDateDocument = preg_match('/\b(date|datum|data|rechnungsdatum|facture|invoice|commande)\b|,\s*le\s+\d{1,2}[.\/-]|\b(?:le|den|il|du)\s+\d{1,2}[.\/-]|\(\s*\d{1,2}[.\/-]/iu', $ligne) === 1
                    || $contexteDate > 0 || $ligneDocument <= 6 || $index - $dernierIndiceFacture <= 2;
                if ($estDateDocument) {
                    $date = self::dateNumerique((int) $m[1], (int) $m[2], (int) $m[3], $americain);
                    if ($date !== null && self::datePlausible($date)) {
                        return $date;
                    }
                }
            }
            if (preg_match('/(?:(?:,\s*|\b|\(\s*)(?:le|den|il|du)\s+)?(\d{1,2})(?:er|e|ème|eme|\.)?\s+([a-zà-ÿ]{3,})\.?,?\s+(\d{4})\b/iu', $ligne, $m) === 1
                && ($contexteDate > 0 || $index - $dernierIndiceFacture <= 2
                    || preg_match('/(?:,\s*|\b|\()(?:le|den|il|du)\s+/iu', $ligne) === 1)) {
                $mois = self::mois($m[2]);
                if ($mois !== null) {
                    $date = sprintf('%04d-%02d-%02d', (int) $m[3], $mois, (int) $m[1]);
                    if (checkdate($mois, (int) $m[1], (int) $m[3]) && self::datePlausible($date)) {
                        return $date;
                    }
                }
            }
            if (preg_match('/\b([a-zà-ÿ]{3,})\.?\s+(\d{1,2})(?:st|nd|rd|th|er|e|ème|eme|\.)?,?\s+(\d{4})\b/iu', $ligne, $m) === 1
                && ($contexteDate > 0 || $index - $dernierIndiceFacture <= 2
                    || preg_match('/\b(?:date|datum|invoice|rechnung|facture)\b/iu', $ligne) === 1)) {
                $mois = self::mois($m[1]);
                if ($mois !== null) {
                    $date = sprintf('%04d-%02d-%02d', (int) $m[3], $mois, (int) $m[2]);
                    if (checkdate($mois, (int) $m[2], (int) $m[3]) && self::datePlausible($date)) {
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
        // Une pièce sans nature métier sûre (Autre) ou un jugement ne portent une date que si elle est
        // QUALIFIÉE (lieu + le, titre + du, libellé Date). Une date de corps y est un événement cité
        // (audience, requête, naissance) : mieux vaut pas de date qu'une date fausse.
        if (self::estAutre($type)) {
            // « Autre » n'a pas de nature métier : on ne retient qu'une date qualifiée du HAUT de la
            // pièce (les lettres datées plus bas ne sont pas la date du document).
            return self::dateEnTeteStricte($texte, 10);
        }
        if (self::memeType($type, 'Décision')) {
            return self::dateEnTeteStricte($texte, 25) ?? self::datePiedDecision($texte);
        }
        $emission = self::dateEmission($texte);
        $fin = self::dateFinPeriode($texte);
        // « Date d'arrêté : 31 mars 2025 » : c'est LA date du relevé — jamais le début de la période
        // couverte, et elle prime sur la fin de période (« du 01.01.2022 au 17.01.2025 »).
        $arrete = self::dateArrete($texte);
        if ($arrete !== null) {
            return $arrete;
        }
        // Un décompte porte une date d'émission explicite (« <lieu>, le 1 juillet 2025 ») qui prime
        // sur la fin de la période de prestation.
        if (self::memeType($type, 'Décompte') && $emission !== null) {
            return $emission;
        }
        if ($fin !== null && ($type === null || self::memeType($type, 'Relevé') || self::memeType($type, 'Décompte'))) {
            return $fin;
        }
        if ($emission !== null) {
            return $emission;
        }
        // Un relevé sans période ni date qualifiée n'a pas de date : le premier nombre d'un tableau
        // d'opérations n'est pas la date du document.
        if (self::memeType($type, 'Relevé')) {
            return self::dateEnTeteStricte($texte, 12);
        }

        // Pour les autres types, une période de prestation n'est jamais la date du document.
        return self::dateEnTete($texte);
    }

    /**
     * Date d'en-tête STRICTE : seules les formes qualifiées comptent (« <lieu>, le 17.11.2026 »,
     * titre de décision suivi de « du 16 février 2024 », libellé Date des premières lignes).
     * Aucune date de corps n'est retenue : c'est la garde d'une pièce « Autre » ou d'un jugement.
     */
    public static function dateEnTeteStricte(string $texte, int $maxLignes = 25): ?string
    {
        $vues = 0;
        $precedente = '';
        foreach (preg_split('/\R/', mb_substr($texte, 0, 3500)) ?: [] as $ligne) {
            // Le moteur OCR conserve les emphases Markdown autour de « du <date> ».
            $ligne = str_replace(['**', '__'], '', $ligne);
            if (trim($ligne) === '') {
                continue;
            }
            $vues++;
            if ($vues > max(1, $maxLignes)) {
                break;
            }
            $normalisee = self::normaliser($ligne);
            if (self::referenceSansDate($normalisee)) {
                continue;
            }
            // « <lieu>, le <date> » : qualification la plus fiable, même sur une ligne chargée.
            // On lit la date QUI SUIT « le », pas la première de la ligne (une période peut précéder).
            // Une PHRASE de corps (« l'audience du 8 juin 2023, le tribunal a… ») n'est pas une date
            // de document : la forme qualifiée tient sur une ligne courte, pas au milieu d'un paragraphe.
            if (mb_strlen($ligne) <= 80 && preg_match('/,\s*(?:le|den|il)\s+(.+)$/ui', $ligne, $apresLe) === 1) {
                $date = self::dateDansLigne($apresLe[1]);
                if ($date !== null) {
                    return $date;
                }
            }
            // Titre de décision/contrat suivi de « du <date> » sur la MÊME ligne (« Arrêt du
            // 16 février 2024 ») : c'est la date de l'acte. Le titre doit OUVRIR la ligne : une
            // phrase de corps (« à l'encontre de la décision du 16 octobre 2024 ») ne compte pas.
            if (preg_match('/^\s*[#*\s]*(decision|jugement|arret|ordonnance|contrat|convention|pacte)\b[^\n]{0,80}?\bdu\s+(.+)$/ui', $ligne, $m) === 1) {
                $date = self::dateDansLigne($m[2]);
                if ($date !== null) {
                    return $date;
                }
            }
            // Titre de décision/contrat suivi de « du <date> » sur la ligne suivante.
            // Formes propres aux decisions : « Arrete le 3 mars 2025 », « Notifie le 4 mars 2025 »,
            // « Seance du 3 mars 2025 ». La ligne doit etre COURTE : une phrase de corps qui cite
            // une seance ou une notification n'est pas la date de l'acte.
            if (mb_strlen($ligne) <= 100
                && preg_match('/\b(arr[e\x{00EA}\x{00E9}]t[e\x{00E9}]|notifi[e\x{00E9}]e?|s[e\x{00E9}]ance)\b[^\n]{0,45}?\b(?:le|du)\s+(.+)$/ui', $ligne, $qualifiee) === 1) {
                $date = self::dateDansLigne($qualifiee[2]);
                if ($date !== null) {
                    return $date;
                }
            }
            if (preg_match('/^\s*du\s+\d{1,2}/ui', $ligne) === 1
                && preg_match('/\b(decision|jugement|arret|ordonnance|contrat|convention)\b/', $precedente) === 1) {
                $date = self::dateDansLigne($ligne);
                if ($date !== null) {
                    return $date;
                }
            }
            // Libellé explicite dans les toutes premières lignes (jamais une phrase de corps).
            if ($vues <= 12 && preg_match('/\b(date|datum|data)\b/ui', $ligne) === 1
                && preg_match('/\b(naissance|ne le|nee le|periode|prestation|depuis|reglement|rgpd|loi|article|echeance|originaire|requete|audience)\b/', $normalisee) !== 1) {
                $date = self::dateDansLigne($ligne);
                if ($date !== null) {
                    return $date;
                }
            }
            $precedente = $normalisee;
        }

        return null;
    }

    /**
     * La date d'arrêté d'un relevé ou d'un décompte (« Date d'arrêté : 31 mars 2025 »), lue dans les
     * premières lignes. C'est LA date du document : le début de la période couverte ne l'est jamais,
     * et elle prime sur la fin de période (« du 01.01.2022 au 17.01.2025 »).
     */
    /**
     * Date du PIED d'une décision (HE-061) : les jugements MPUC portent souvent « Jugement du
     * 12 septembre 2024 » ou « Arrêté le … » dans les dernières lignes, sans date en tête. On ne lit
     * que les qualificatifs d'acte sur les dernières lignes, jamais une citation du corps.
     */
    public static function datePiedDecision(string $texte): ?string
    {
        $lignes = preg_split('/\R/', mb_substr($texte, -4000)) ?: [];
        foreach (array_slice($lignes, -14) as $ligne) {
            $ligne = str_replace(['**', '__'], '', $ligne);
            if (trim($ligne) === '' || self::referenceSansDate(self::normaliser($ligne))) {
                continue;
            }
            if (preg_match('/\b(jugement|arr[e\x{00E9}]t|d[e\x{00E9}]cision|ordonnance)\b[^\n]{0,80}?\bdu\s+(.+)$/ui', $ligne, $m) !== 1
                && preg_match('/\b(arr[e\x{00EA}\x{00E9}]t[e\x{00E9}]|notifi[e\x{00E9}]e?|s[e\x{00E9}]ance)\b[^\n]{0,60}?\b(?:le|du)\s+(.+)$/ui', $ligne, $m) !== 1) {
                continue;
            }
            $date = self::dateDansLigne($m[2]);
            if ($date !== null && self::datePlausible($date)) {
                return $date;
            }
        }

        return null;
    }
    public static function dateArrete(string $texte): ?string
    {
        foreach (array_slice(preg_split('/\R/', mb_substr($texte, 0, 3500)) ?: [], 0, 25) as $ligne) {
            $ligne = str_replace(['**', '__'], '', $ligne);
            if (preg_match('/\bdate\s*d[’\'`]?\s*arr[eê]t[eé]/iu', $ligne) !== 1) {
                continue;
            }
            $date = self::dateDansLigne($ligne);
            if ($date !== null && self::datePlausible($date)) {
                return $date;
            }
        }

        return null;
    }

    /** Fin d'une période « du 01.01.2022 au 17.01.2025 » (FR/DE/IT/EN, tiret ou « au/bis »). */    public static function dateFinPeriode(string $texte): ?string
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
        $extrait = mb_substr($texte, 0, 3500);
        $americain = self::formatAmericain($extrait);
        $meilleure = null;
        $meilleurScore = -1;
        $contexteScore = 0;
        $contexteRestant = 0;
        $contexteEcheance = 0;
        $precedente = '';
        foreach (preg_split('/\R/', $extrait) ?: [] as $ligne) {
            $normalise = self::normaliser($ligne);
            if ($normalise === '') {
                continue;
            }
            if (self::referenceSansDate($normalise)) {
                $precedente = '';
                continue;
            }
            // Certaines colonnes PDF sont extraites valeur puis libellé. Seule une ligne
            // entièrement constituée d'une date peut être rattachée au libellé « Date ».
            if (preg_match('/^date\s*:?$/', trim($normalise)) === 1
                && preg_match('/^\d{1,2}[.\/-]\d{1,2}[.\/-](?:\d{4}|\d{2})$/', $precedente) === 1
                && $meilleurScore < 2) {
                $candidate = self::dateDansLigne($precedente, $americain);
                if ($candidate !== null) {
                    $meilleure = $candidate;
                    $meilleurScore = 2;
                }
            }
            if (trim($ligne) !== '') {
                $precedente = trim($ligne);
            }
            $decoupe = self::decouperEcheance($ligne, $americain);
            if ($decoupe['echeance']) {
                $contexteEcheance = 1;
                continue;
            }
            $ligne = $decoupe['ligne'];
            $normalise = self::normaliser($ligne);
            // En-têtes de tableau et périodes de prestation : ce ne sont pas des dates de document.
            $libelleDocument = preg_match('/\b(date de facture|date de la facture|date facture|invoice date|date of issue|date of invoice|issue date|date d emission|date d expedition|rechnungsdatum|fakturadatum|date de facturation)\b/', $normalise) === 1;
            if (!$libelleDocument && preg_match('/\b(start date|end date|date de debut|date de fin|periode|period|description|quantite|quantity|unit price|prix unitaire|livraison prevue)\b/', $normalise) === 1) {
                $contexteRestant = 0;
                continue;
            }
            if (preg_match('/\b(naissance|ne le|nee le|periode|prestation|depuis|archive|ancien(?:ne)?|retrait|livraison prevue|prochaine echeance|originaire|marie|mariee|epoux|epouse)\b/', $normalise) === 1) {
                continue;
            }
            if ($contexteEcheance > 0) {
                $contexteEcheance--;
                if (preg_match('/\b(date de facture|date de la facture|invoice date|date of issue|date of invoice|issue date|date d emission|rechnungsdatum|fakturadatum|date facture)\b/', $normalise) !== 1) {
                    continue;
                }
            }
            // Une date citée par une norme (RGPD, loi, directive, code, règlement) n'est pas la date
            // de la pièce : « Règlement (UE) 2016/679 du 27 avril 2016 » ne date pas la commande.
            if (preg_match('/\b(reglement|rgpd|directive|loi|code|article|conforme|conformement|libertes?)\b/', $normalise) === 1
                && preg_match('/\d/', $normalise) === 1) {
                continue;
            }
            $score = 0;
            // Une date entre parenthèses (« (5 novembre 2024) ») est une date d'acte explicite.
            if (preg_match('/\(\s*\d{1,2}(?:er|e|\.)?\s+[a-zà-ÿ]{3,}\.?\s+\d{4}/iu', $ligne) === 1) {
                $score = 2;
            } elseif (preg_match('/\b(date\s*(?:d\s*expedition|(?:de\s*)?(?:la\s+)?facture|de\s+facturation|d\s*emission|d\s*envoi)|rechnungsdatum|fakturadatum|invoice\s+date|date\s+of\s+issue|date\s+of\s+invoice|issue\s+date|data\s+fattura|invoice\s+dated)\b/ui', $ligne) === 1) {
                $score = 3;
            } elseif (preg_match('/\b(date du contrat|date de contrat|datum vertrag)\b/ui', $ligne) === 1) {
                $score = 1;
            } elseif (preg_match('/\b(date|datum|data)\b/ui', $ligne) === 1
                || preg_match('/,\s*le\s+\d{1,2}/ui', $ligne) === 1) {
                $score = 2;
            }
            if ($score === 0 && $contexteRestant > 0) {
                $score = $contexteScore;
                $contexteRestant--;
            } elseif ($score > 0 && self::dateDansLigne($ligne, $americain) === null) {
                $contexteScore = $score;
                // Une colonne de facture peut intercaler « N° client » et le numéro
                // de facture entre le libellé Date facture et sa valeur.
                $contexteRestant = 3;
                continue;
            }
            if ($score === 0) {
                continue;
            }
            $date = self::dateDansLigne($ligne, $americain);
            if ($date !== null && $score > $meilleurScore) {
                $meilleure = $date;
                $meilleurScore = $score;
            }
        }

        return $meilleure;
    }

    /** Un numéro de dossier ne date pas la pièce, même s'il contient JJ.MM.AAAA. */
    private static function referenceSansDate(string $ligne): bool
    {
        return preg_match('/^\s*(?:ref\b|reference\b|dossier\b)/', $ligne) === 1
            && preg_match('/\b(date|datum|data)\b/', $ligne) !== 1;
    }

    /**
     * Isole la partie d'une ligne antérieure à une mention d'échéance. Si la ligne porte d'abord
     * une date de document (« Date : 05.01.2026 Échéance : 30 jours »), cette date reste lisible ;
     * sinon la ligne entière est une échéance et ne doit pas dater le document.
     *
     * @return array{ligne:string, echeance:bool}
     */
    private static function decouperEcheance(string $ligne, bool $americain): array
    {
        $motif = '/\b(?:[eé]ch[eé]ance|due\s+date|date\s+due|date\s+d[’\'`]?\s*[eé]ch[eé]ance|zahlbar|f[äa]llig(?:keitsdatum)?|scadenza|payable\s+au|payable\s+jusqu|a\s+payer\s+jusqu|date\s+limite)\b/iu';
        if (preg_match($motif, $ligne, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return ['ligne' => $ligne, 'echeance' => false];
        }
        $avant = substr($ligne, 0, (int) $m[0][1]);
        if (preg_match('/\b(date|datum|data|rechnungsdatum|fakturadatum)\b/iu', $avant) === 1
            && self::dateDansLigne($avant, $americain) !== null) {
            return ['ligne' => $avant, 'echeance' => false];
        }

        return ['ligne' => $ligne, 'echeance' => true];
    }

    /** Première date plausible d'une ligne : ISO, JJ.MM.AAAA, JJ/MM/AAAA, MM/JJ/AAAA ou 5 novembre 2024. */
    public static function dateDansLigne(string $ligne, bool $americain = false): ?string
    {
        if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})(?!\d)/', $ligne, $m) === 1) {
            $date = sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3]);
            if (checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && self::datePlausible($date)) {
                return $date;
            }
        }
        if (preg_match('/\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})(?!\d)/', $ligne, $m) === 1) {
            $date = self::dateNumerique((int) $m[1], (int) $m[2], (int) $m[3], $americain);
            if ($date !== null && self::datePlausible($date)) {
                return $date;
            }
        }
        // Année sur deux chiffres (« 28/02/25 ») : 00-79 → 20xx, 80-99 → 19xx, puis fenêtre plausible.
        if (preg_match('/\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{2})(?!\d)/', $ligne, $m) === 1) {
            $annee = (int) $m[3];
            $annee += $annee < 80 ? 2000 : 1900;
            $date = self::dateNumerique((int) $m[1], (int) $m[2], $annee, $americain);
            if ($date !== null && self::datePlausible($date)) {
                return $date;
            }
        }
        if (preg_match('/(\d{1,2})(?:er|e|ème|eme|st|nd|rd|th|\.)?\s+([a-zà-ÿ]{3,})\.?,?\s+(\d{4})\b/iu', $ligne, $m) === 1) {
            $mois = self::mois($m[2]);
            if ($mois !== null) {
                $date = sprintf('%04d-%02d-%02d', (int) $m[3], $mois, (int) $m[1]);
                if (checkdate($mois, (int) $m[1], (int) $m[3]) && self::datePlausible($date)) {
                    return $date;
                }
            }
        }
        // Mois d'abord (« November 9, 2026 », « Nov. 9th, 2026 ») : format américain ou européen.
        if (preg_match('/\b([a-zà-ÿ]{3,})\.?\s+(\d{1,2})(?:st|nd|rd|th|er|e|ème|eme|\.)?,?\s+(\d{4})\b/iu', $ligne, $m) === 1) {
            $mois = self::mois($m[1]);
            if ($mois !== null) {
                $date = sprintf('%04d-%02d-%02d', (int) $m[3], $mois, (int) $m[2]);
                if (checkdate($mois, (int) $m[2], (int) $m[3]) && self::datePlausible($date)) {
                    return $date;
                }
            }
        }

        return null;
    }

    /**
     * Le texte porte-t-il une date numérique sans ambiguïté au format américain (MM/JJ/AAAA, second
     * nombre > 12) ? Sert à lire aussi les dates ambiguës du même document (« 10/1/2026 » = 1er oct.).
     */
    public static function formatAmericain(string $texte): bool
    {
        return preg_match('/\b(?:1[0-2]|0?[1-9])\/(?:1[3-9]|2\d|3[01])\/\d{4}\b/', $texte) === 1;
    }

    /**
     * Interprète deux nombres d'une date numérique. Un second nombre > 12 bascule en MM/JJ ; un
     * premier nombre > 12 reste en JJ/MM ; si les deux sont ≤ 12, le contexte américain décide,
     * sinon l'usage européen (JJ/MM) s'applique.
     */
    public static function dateNumerique(int $premier, int $second, int $annee, bool $americain = false): ?string
    {
        if ($premier < 1 || $second < 1 || $annee < 1000 || $annee > 2999) {
            return null;
        }
        if ($premier > 12 && $second <= 12) {
            $jour = $premier;
            $mois = $second;
        } elseif ($second > 12 && $premier <= 12) {
            $jour = $second;
            $mois = $premier;
        } elseif ($americain) {
            $mois = $premier;
            $jour = $second;
        } else {
            $jour = $premier;
            $mois = $second;
        }
        if ($mois > 12 || !checkdate($mois, $jour, $annee)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $annee, $mois, $jour);
    }

    /**
     * Total TTC d'une facture lu dans le texte. Le libellé du total à payer (« Total TTC », « Montant
     * dû », « Amount due », « Rechnungsbetrag », « Total CHF inkl. MwSt. »…) prime sur les sous-totaux,
     * la TVA, les quantités et les prix unitaires, dans toutes les langues du corpus.
     */
    public static function montantTotalTtc(string $texte): ?float
    {
        $lignes = preg_split('/\R/', $texte) ?: [];
        $meilleur = null;
        $meilleurRang = 0;
        foreach ($lignes as $ligne) {
            if (self::ligneMontantExclue($ligne)) {
                continue;
            }
            $rang = self::rangLigneTotal($ligne);
            if ($rang === 0) {
                continue;
            }
            $montants = self::montantsDeLigne($ligne);
            if ($montants === []) {
                continue;
            }
            $valeur = $montants[count($montants) - 1];
            if ($rang >= $meilleurRang) {
                $meilleur = $valeur;
                $meilleurRang = $rang;
            }
        }
        // Colonnes extraites montant puis libellé (« 368.90 » puis « Total CHF inkl. MwSt. ») :
        // le montant est sur la dernière ligne non vide qui précède le libellé de total.
        $precedente = '';
        foreach ($lignes as $ligne) {
            if (trim($ligne) === '') {
                continue;
            }
            if (self::ligneMontantExclue($ligne)) {
                $precedente = $ligne;
                continue;
            }
            $rang = self::rangLigneTotal($ligne);
            if ($rang > 0 && self::montantsDeLigne($ligne) === [] && self::ligneEstMontantSeul($precedente)) {
                $montants = self::montantsDeLigne($precedente);
                $valeur = $montants !== [] ? end($montants) : false;
                if ($valeur !== false && $rang >= $meilleurRang) {
                    $meilleur = $valeur;
                    $meilleurRang = $rang;
                }
            }
            $precedente = $ligne;
        }

        return $meilleur;
    }

    /** Une ligne de sous-total, de TVA, de remise ou de quantité n'est jamais le total à payer. */
    private static function ligneMontantExclue(string $ligne): bool
    {
        $n = self::normaliser($ligne);
        if ($n === '') {
            return true;
        }
        $totalAvecTaxes = preg_match('/\b(total|montant|amount|prix|betrag|gesamt|importe|totale)\b/', $n) === 1
            && preg_match('/\b(ttc|inkl|inklusive|incl|toutes taxes|avec tva|with tax|including tax|including vat|brutto|brut|all taxes)\b/', $n) === 1;
        if ($totalAvecTaxes) {
            return false;
        }
        // Un libellé de total explicite reste un total même si la ligne porte aussi une mention de
        // TVA ou de numéro de TVA avant lui (« VAT Number: Total $172.80 »).
        if (preg_match('/\btotal\b/', $n) === 1
            && preg_match('/\b(sous total|subtotal|sub total|zwischensumme|total ht|total hors taxe|total excl|excluding tax|excl tax|total net|net total|montant ht|montant hors taxe|montant tva|total tva|total taxe|taxe total|tax total|vat total|tva total|total tax|total vat|montant de tva|dont tva)\b/', $n) !== 1) {
            return false;
        }
        if (preg_match('/\b(sous total|subtotal|sub total|zwischensumme|total ht|total hors taxe|total excl|excluding tax|excl tax|total net|net total|montant ht|montant hors taxe|montant tva|total tva|total taxe|taxe total|tax total|vat total|tva total|total tax|total vat|montant de tva|dont tva|remise|rabais|discount|acompte|deposit|credit|solde|unit price|prix unitaire|pu ht)\b/', $n) === 1) {
            return true;
        }
        if (preg_match('/^(?:tva|vat|mwst|ust|taxe|tax|iva)\b/', $n) === 1) {
            return true;
        }

        return false;
    }

    /** Rang d'un libellé de total : 4 = total à payer explicite, 2 = total ou montant simple. */
    private static function rangLigneTotal(string $ligne): int
    {
        $n = self::normaliser($ligne);
        if ($n === '') {
            return 0;
        }
        if (preg_match('/\b(total|montant|amount|prix|betrag|gesamt|importe|totale)\b/', $n) === 1
            && preg_match('/\b(ttc|inkl|inklusive|incl|toutes taxes|avec tva|with tax|including tax|including vat|brutto|brut)\b/', $n) === 1) {
            return 4;
        }
        if (preg_match('/\b(total a payer|montant a payer|montant du|total du|net a payer|total de la facture|total facture|total de tous les|total general|total global|amount due|amount payable|total due|balance due|remaining balance due|remaining balance|total amount|grand total|invoice total|rechnungsbetrag|gesamtbetrag|endbetrag|zahlbetrag|totale fattura|importo totale|importo dovuto|total a pagar)\b/', $n) === 1) {
            return 4;
        }
        if (preg_match('/\b(montant total|montant facture|prix total|total|totale|gesamt|summe|betrag|amount)\b/', $n) === 1
            || preg_match('/\bmontant\b/', $n) === 1) {
            return 2;
        }

        return 0;
    }

    /** La ligne ne porte qu'un montant, éventuellement précédé ou suivi de sa devise. */
    private static function ligneEstMontantSeul(string $ligne): bool
    {
        if (trim($ligne) === '' || self::montantsDeLigne($ligne) === []) {
            return false;
        }
        $reste = preg_replace('/\b(?:CHF|EUR|USD|GBP|Fr\.?|SFr\.?)\b/iu', '', $ligne) ?? $ligne;
        $reste = str_replace(['€', '$', '£', " ", "\t", "\u{00A0}", "'", '’'], '', $reste);

        return preg_match('/^\d[\d.,\-]*$/', trim($reste)) === 1;
    }

    /**
     * La devise d'un montant, lue dans la pièce — jamais supposée. Les relevés en EUR étaient affichés
     * « Montant CHF » : ici on cherche le code ou le symbole, en donnant plus de poids à la ligne qui
     * porte réellement le montant retenu. Aucune devise trouvée = null (l'écran n'affiche alors que le
     * nombre, il n'invente pas « CHF »).
     */
    public static function deviseDuTexte(string $texte, ?float $montant = null): ?string
    {
        $poids = [];
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            $devise = self::deviseDeLigne($ligne);
            if ($devise === null) {
                continue;
            }
            $lourd = $montant !== null && self::lignePorteMontant($ligne, $montant) ? 5 : 1;
            $poids[$devise] = ($poids[$devise] ?? 0) + $lourd;
        }
        if ($poids === []) {
            return null;
        }
        arsort($poids);

        return (string) array_key_first($poids);
    }

    /** Le code ou le symbole d'une devise sur une ligne, ou null. */
    private static function deviseDeLigne(string $ligne): ?string
    {
        if (preg_match('/(?<![\p{L}])(CHF|EUR|USD|GBP)(?![\p{L}])/iu', $ligne, $trouve) === 1) {
            return strtoupper($trouve[1]);
        }
        if (str_contains($ligne, '€')) {
            return 'EUR';
        }
        // Une pièce écrit souvent le mot entier : « relevé en euros », « montant en francs ».
        if (preg_match('/(?<![\p{L}])(euros?)(?![\p{L}])/iu', $ligne) === 1) {
            return 'EUR';
        }
        if (preg_match('/(?<![\p{L}])(francs?)(?![\p{L}])/iu', $ligne) === 1) {
            return 'CHF';
        }
        if (preg_match('/(?<![\p{L}])(dollars?)(?![\p{L}])/iu', $ligne) === 1) {
            return 'USD';
        }
        if (str_contains($ligne, '£')) {
            return 'GBP';
        }
        if (str_contains($ligne, '$')) {
            return 'USD';
        }
        if (preg_match('/(?<![\p{L}])(SFr\.?|Fr\.)(?![\p{L}])/u', $ligne) === 1) {
            return 'CHF';
        }

        return null;
    }

    /** La ligne porte-t-elle le montant, dans l'une des écritures suisses ou internationales ? */
    private static function lignePorteMontant(string $ligne, float $montant): bool
    {
        foreach (self::montantsDeLigne($ligne) as $vu) {
            if (abs($vu - $montant) < 0.005) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le passage qui porte un montant proposé, dans les écritures suisses et internationales
     * (« 1 254.00 », « 1'254.00 », « 1.254,00 »). Toujours un extrait RÉEL de la pièce, jamais un
     * libellé fabriqué.
     */
    public static function passageDuMontant(string $texte, ?float $montant, int $longueur = 200): ?string
    {
        if ($montant === null || abs($montant) < 0.005) {
            return null;
        }
        $formats = array_unique([
            number_format($montant, 2, '.', ' '),
            number_format($montant, 2, '.', "'"),
            number_format($montant, 2, '.', "\u{00A0}"),
            number_format($montant, 2, '.', ''),
            number_format($montant, 2, ',', ' '),
            number_format($montant, 2, ',', "'"),
            number_format($montant, 2, ',', ''),
            number_format($montant, 0, '.', ' '),
        ]);
        foreach ($formats as $format) {
            $passage = self::passageDe($texte, $format, $longueur);
            if ($passage !== null) {
                return $passage;
            }
        }

        return null;
    }

    /** @return list<float> */
    private static function montantsDeLigne(string $ligne): array
    {
        if (preg_match_all('/(?:CHF|EUR|€)?\s*(-?\d{1,3}(?:[ \x{00A0}\'’.]\d{3})*(?:[.,]\d{2})|-?\d+[.,]\d{2})/u', $ligne, $m) === false) {
            return [];
        }
        $montants = [];
        foreach ($m[1] as $brut) {
            $valeur = self::parseMontant((string) $brut);
            if ($valeur !== null && abs($valeur) >= 0.005) {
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
    public static function titrePiece(
        string $texte,
        ?string $type,
        ?string $emetteur,
        ?string $date,
        ?string $nomFichier = null,
    ): ?string {
        // Un .docx porte souvent son vrai titre dans le corps (souvent sans mot de type : « Déterminations
        // MAT 2025-242 annotées »), alors que le nom du fichier est un identifiant technique. Le contenu
        // passe donc avant le repli type + émetteur + date.
        if ($nomFichier !== null
            && strtolower(pathinfo($nomFichier, PATHINFO_EXTENSION)) === 'docx') {
            $titreWord = self::titreContenuWord($texte, $type, $emetteur, $date);
            if ($titreWord !== null) {
                return $titreWord;
            }
        }
        // Le TYPE + le NUMÉRO de document priment : « Facture N° 2026-118 » (ou une ligne longue
        // « FACTURE No 2026-118 Date : … ») titre la pièce même quand elle porte d'autres mentions.
        // Un relevé est identifié par sa banque et sa période : un titre générique (« RELEVE DE
        // COMPTE ») perdrait ces deux informations, on garde donc type + émetteur + date.
        if (!self::memeType($type, 'Relevé')) {
            $typeNumero = self::titreTypeNumero($texte, $type);
            if ($typeNumero !== null) {
                return $typeNumero;
            }
        }
        // Une ligne de titre de la pièce (« CONFIRMATION DE COMMANDE N° NET-… », « FACTURE N° AE-… »)
        // décrit mieux la pièce que la référence seule : le numéro ne dit pas ce qu'est le document.
        // Un relevé est identifié par sa banque et sa période : un titre générique (« RELEVE DE
        // COMPTE ») perdrait ces deux informations, on garde donc type + émetteur + date.
        $ligne = self::ligneTitre($texte);
        // Une ligne réduite au type lui-même (« Décision », « Autre ») ou à un libellé de gabarit
        // (« Ticket », « Client », « Minute ») ne titre rien : on compose type + émetteur + date.
        $generique = $ligne !== null && in_array(self::normaliser($ligne), ['ticket', 'client', 'minute'], true);
        if ($ligne !== null && !self::memeType($type, 'Relevé') && !$generique
            && !self::memeType($ligne, $type) && self::titreUtilisable($ligne)) {
            return $ligne;
        }

        // Repli : le numéro de la pièce, seulement quand aucune ligne de titre n'a été lue. Un numéro
        // PUREMENT numérique ne dit rien de la nature du document ; la ligne de titre est alors exigée.
        if (!self::memeType($type, 'Relevé')
            && preg_match('/\b(?:N°|Nr\.|No\.)\s*([A-Z0-9][A-Z0-9\-\/\.]{2,})/iu', $texte, $m) === 1) {
            $numero = trim($m[1], " \t\n\r\0\x0B.,-/");
            if ($numero !== '' && self::titreRiche($numero)) {
                return mb_substr($numero, 0, 200);
            }
        }
        // À défaut de ligne de titre et de numéro, l'objet de la lettre (« Objet : … ») décrit la pièce
        // mieux que le repli type + émetteur + date. Une phrase de service reste écartée par
        // titreUtilisable().
        if (preg_match('/^\s*[#>*_\s]*(?:Concerne|Objet|Betreff|Oggetto)\s*:\s*(.+?)\s*$/mi', $texte, $m) === 1) {
            $t = self::nettoyer($m[1]);
            if ($t !== '' && self::titreRiche($t)) {
                return mb_substr($t, 0, 200);
            }
        }
        $morceaux = [];
        foreach ([$type, $emetteur, $date] as $valeur) {
            if ($valeur !== null && trim($valeur) !== '') {
                $morceaux[] = trim($valeur);
            }
        }
        $compose = $morceaux !== [] ? mb_substr(implode(' ', $morceaux), 0, 200) : null;
        if ($compose !== null && self::titreRiche($compose)) {
            return $compose;
        }

        // Une pièce sans émetteur ni date (page de jugement, extrait) : la première ligne
        // descriptive de la pièce est un vrai titre, à défaut le numéro de page la distingue.
        foreach (preg_split('/\R/', mb_substr($texte, 0, 2500)) ?: [] as $candidate) {
            $candidate = self::nettoyer($candidate);
            if ($candidate !== '' && self::titreRiche($candidate)
                && !self::ligneEstConditionsPaiement($candidate)
                && !self::memeType($candidate, $type) && !self::memeType($candidate, $emetteur)
                && !self::ligneEstDate($candidate)) {
                return mb_substr($candidate, 0, 200);
            }
        }
        if (preg_match('/^\s*[-–]?\s*(?:page\s*)?(\d{1,3})\s*[-–]?\s*$/mi', mb_substr($texte, 0, 1500), $m) === 1) {
            return trim((string) $type) . ' page ' . (int) $m[1];
        }

        return $compose;
    }

    /**
     * Titre lu dans le contenu d'un .docx : première ligne de titre plausible (ni en-tête
     * d'organisation, ni adresse, ni date, ni destinataire). Les en-têtes/pieds Word étant placés
     * en tête par `TexteBureautique`, ils sont écartés ici pour laisser le titre du corps.
     */
    private static function titreContenuWord(string $texte, ?string $type, ?string $emetteur, ?string $date): ?string
    {
        $lignes = [];
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            if (trim($ligne) !== '') {
                $lignes[] = $ligne;
            }
            if (count($lignes) >= 20) {
                break;
            }
        }
        foreach ($lignes as $ligne) {
            $candidat = self::nettoyer($ligne);
            $candidat = trim((string) preg_replace('/\b(?:N°|Nr\.|No\.)\s*/iu', '', $candidat));
            if ($candidat === '' || mb_strlen($candidat) > 120) {
                continue;
            }
            if (!self::titreRiche($candidat) || self::ligneEstDate($candidat)
                || self::memeType($candidat, $type)
                || ($emetteur !== null && self::normaliser($candidat) === self::normaliser($emetteur))
                || preg_match('/^\s*[\d\-•*]/u', $candidat) === 1
                || preg_match('/[.,;!?:]\s*$/u', $candidat) === 1
                || preg_match('/\b(?:SA|Sàrl|Sarl|AG|GmbH|Sagl)\b/ui', $candidat) === 1
                || preg_match('/\b(?:madame|monsieur|mme|mr|client|destinataire|rue|avenue|chemin|route|case postale|téléphone|telephone|mobile|fax|email|e-mail|courriel|iban)\b/ui', $candidat) === 1
                || str_contains($candidat, '@') || str_contains(mb_strtolower($candidat), 'http')
                || in_array(self::normaliser($candidat), ['ticket', 'client', 'minute'], true)) {
                continue;
            }
            $mots = preg_split('/\s+/', self::normaliser($candidat)) ?: [];
            if (count($mots) < 2 || count($mots) > 12) {
                continue;
            }
            if ($date !== null && self::normaliser($candidat) === self::normaliser($date)) {
                continue;
            }

            return mb_substr($candidat, 0, 200);
        }

        return null;
    }

    /**
     * Titre « type + numéro de document » lu dans les premières lignes, même quand la ligne est
     * longue (au-delà de 80 caractères, `ligneTitre()` l'écarte) ou mêlée à d'autres colonnes
     * (« FACTURE No 2026-118 Date : 15.11.2026 Client : … »). Le libellé du type garde sa casse
     * d'origine ; le numéro est celui qui suit « N° / No / Nr. / Numéro ».
     */
    private static function titreTypeNumero(string $texte, ?string $type): ?string
    {
        $lignes = [];
        foreach (preg_split('/\R/', $texte) ?: [] as $ligne) {
            if (trim($ligne) !== '') {
                $lignes[] = $ligne;
            }
            if (count($lignes) >= 40) {
                break;
            }
        }
        foreach ($lignes as $ligne) {
            if (self::ligneEstConditionsPaiement($ligne)) {
                continue;
            }
            if (preg_match('/(?<![\p{L}\p{N}])(?:N\s*[°o]\.?\s*|Nr\.?\s*|No\.\s+|No\s+|Num[eé]ro\s+)([A-Z0-9][A-Z0-9\-\/\.]{1,})/iu', $ligne, $trouve, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $numero = trim((string) $trouve[1][0], " \t\n\r\0\x0B.,-/");
            if ($numero === '') {
                continue;
            }
            $offset = (int) $trouve[0][1];
            $prefixe = self::nettoyer(substr($ligne, 0, $offset));
            $prefixe = trim((string) preg_replace('/[\s\-–—:,.]+$/u', '', $prefixe));
            if ($prefixe === '' || !self::prefixeEstType($prefixe, $type)) {
                continue;
            }
            $titre = trim($prefixe . ' ' . $numero);
            if (self::titreUtilisable($titre)) {
                return mb_substr($titre, 0, 200);
            }
        }

        return null;
    }

    /** Le préfixe d'une ligne de titre commence par le type de la pièce (ou un mot de type connu). */
    private static function prefixeEstType(string $prefixe, ?string $type): bool
    {
        $n = self::normaliser($prefixe);
        if ($n === '') {
            return false;
        }
        $typeNormalise = self::normaliser((string) $type);
        if ($typeNormalise !== '' && ($n === $typeNormalise || str_starts_with($n, $typeNormalise . ' '))) {
            return true;
        }
        foreach (self::MOTS_TITRE_PIECE as $motif) {
            if ($n === $motif || str_starts_with($n, $motif . ' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ligne de conditions de paiement ou d'IBAN : jamais un titre de pièce (elle commence par
     * « Payable à 30 jours », « Conditions de paiement », « IBAN … », etc.).
     */
    private static function ligneEstConditionsPaiement(string $ligne): bool
    {
        $n = self::normaliser($ligne);
        if ($n === '') {
            return false;
        }
        if (preg_match('/\biban\b/u', $n) === 1) {
            return true;
        }
        if (preg_match('/\b(?:conditions? de paiement|modalites? de paiement|delai de paiement|payable a \d+ jours?)\b/u', $n) === 1) {
            return true;
        }

        return preg_match('/^(?:payable|paiement|echeance|conditions?|modalites?|mode de paiement|virement|a payer|montant a payer|total a payer|net a payer|due date|payment|zahlbar|zahlungsbedingungen|scadenza|pagabile)\b/u', $n) === 1;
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
        if (self::ligneEstConditionsPaiement($ligne)) {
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
    /**
     * Un titre RICHE identifie la pièce sans être un libellé d'un seul mot : au moins deux mots
     * significatifs ou un nombre d'au moins trois chiffres. C'est le critère de composition ; il est
     * plus exigeant que `titreUtilisable()`, qui protège seulement contre le vide et les références.
     */
    public static function titreRiche(?string $titre): bool
    {
        if (!self::titreUtilisable($titre)) {
            return false;
        }
        $normalise = self::normaliser((string) $titre);
        $tokens = preg_split('/\s+/', $normalise) ?: [];
        $significatifs = array_filter($tokens, static fn (string $t): bool => mb_strlen($t) >= 3);

        return count($significatifs) >= 2 || preg_match('/\d{3,}/', $normalise) === 1;
    }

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
        if (self::conditionsDePaiement($titre)) {
            return false;
        }

        return preg_match('/^\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}$/', $titre) !== 1
            && preg_match('/^\d{4}[.\/-]\d{1,2}[.\/-]\d{1,2}$/', $titre) !== 1;
    }

    /**
     * « Payable à 30 jours. IBAN CH00… » : une ligne de conditions de paiement ou de coordonnées
     * bancaires est du pied de facture, pas le titre de la pièce. Jamais protégée par la règle de
     * conservation : le titre composé (« Facture 2026-118 ») la remplace.
     */
    private static function conditionsDePaiement(string $titre): bool
    {
        $n = self::normaliser($titre);
        if (preg_match('/\biban\b/u', $n) === 1) {
            return true;
        }

        return preg_match('/^(?:payable|paiement|reglement|a payer|conditions?\s+de\s+(?:paiement|reglement)|delai\s+de\s+(?:paiement|reglement)|echeance|net)\b.*\b(?:jours?|j|date|reception|comptant)\b/u', $n) === 1;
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

        if (preg_match('/^(?:scan|scanner|img|image|photo|document|doc|piece|pj|file|fichier|sans titre|nouveau|new|dossier|screenshot|capture)[ _-]*\d*$/', $n) === 1
            || preg_match('/^[a-f0-9]{16,}$/', $n) === 1) {
            return true;
        }
        // Nom technique (ex. « Determinations_MAT_2025_242_ANNOTE_sources_8 ») : soulignés à
        // répétition, segments en majuscules de code et chiffres. Le contenu donne mieux.
        $soulignes = substr_count($stem, '_');
        $segments = preg_split('/[_\-\s]+/u', $stem) ?: [];
        $segmentsCode = 0;
        foreach ($segments as $segment) {
            if ($segment !== '' && preg_match('/^[A-Z0-9]{2,}$/', $segment) === 1) {
                ++$segmentsCode;
            }
        }
        if ($soulignes >= 2 && preg_match('/\d/', $stem) === 1
            && ($segmentsCode >= 2 || mb_strlen($stem) >= 24)) {
            return true;
        }

        return preg_match('/[_\-]/', $stem) === 1 && !str_contains($stem, ' ')
            && preg_match('/[A-Z]{2,}.*\d|\d.*[A-Z]{2,}/', $stem) === 1;
    }

    /**
     * Un titre générique de repli : « Contrat 2016-04-27 », « Autre 2022-03-04 ». Il ne remplace JAMAIS
     * un titre lisible de l'instance ; il peut seulement être remplacé par un titre lu dans la pièce.
     */
    public static function titreGenerique(?string $titre): bool
    {
        $titre = trim((string) $titre);
        if ($titre === '') {
            return false;
        }
        // Un titre RÉDUIT au nom d'un type (« Courrier », « Facture ») ne dit rien de la pièce :
        // c'est un repli, remplaçable par un titre lu (constat 12:15 : un document n'avait que
        // « Courrier » pour titre).
        $seul = self::normaliser($titre);
        foreach (array_unique(array_merge(Nomenclature::TYPES_DEFAUT, self::typesConnus())) as $type) {
            if ($seul !== '' && $seul === self::normaliser($type)) {
                return true;
            }
        }
        if (preg_match('/\s+\d{4}-\d{2}-\d{2}$/u', $titre) !== 1) {
            return false;
        }
        $prefixe = trim((string) preg_replace('/\s+\d{4}-\d{2}-\d{2}$/u', '', $titre));
        if ($prefixe === '') {
            return true;
        }
        $normalise = self::normaliser($prefixe);
        foreach (array_unique(array_merge(Nomenclature::TYPES_DEFAUT, self::typesConnus())) as $type) {
            $typeNormalise = self::normaliser($type);
            // Seul « Type » nu est un repli. « Confirmation de commande Bricodépôt 2026-09-18 »
            // commence par un type mais porte un émetteur : c'est un vrai titre.
            if ($typeNormalise !== '' && $normalise === $typeNormalise) {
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
        // « c/o Maison Fictive Sàrl Case postale… » : le pli « aux soins de » précède la raison sociale.
        $ligne = trim((string) preg_replace('/^(?:c\s*\/\s*o|aux\s+soins\s+de|a\s+l\s+attention\s+de)\s+/iu', '', $ligne));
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
        // « S.A. MARQUE FICTIVE MODELE - Capital… » : la forme juridique ouvre la mention légale, elle
        // n'est pas le nom. On garde le nom qui la suit.
        $sansForme = preg_replace('/^(?:' . self::FORMES_JURIDIQUES . ')[.]?\s+/iu', '', $ligne) ?? $ligne;
        if (trim($sansForme) !== '') {
            $ligne = trim($sansForme);
        }
        // Une phrase de pied de page (« Votre équipe … vous remercie ») n'est pas une raison
        // sociale, même lorsqu'elle contient une forme juridique. Les mentions légales
        // (« … au capital de …, siège social …, CHE-… ») restent, elles, une preuve d'identité.
        if (self::ligneRessemblePhrase($ligne)) {
            return '';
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
                    // Un mot du NOM en capitales (« ATELIER DU PARC FICTIF GmbH ») n'est pas une
                    // localité : la coupe n'est faite que devant un marqueur d'adresse, ou pour un
                    // jeton assez long en fin de ligne (« VILLEMODELE »).
                    $adresseSuit = $suivant === '' || preg_match('/^(?:ZI|Z\.I\.|rue|route|avenue|chemin|place|quai|boulevard|case|postfach|CH-|\d)/iu', $suivant) === 1;
                    if (!$adresseSuit || ($suivant !== '' && mb_strlen($mot) < 8)) {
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

        return self::normaliserFormeLue($ligne);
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
            // La virgule qui précède une forme juridique ANGLAISE (« Anthropic Ireland, Limited »,
            // même suivie de « Bill to » sur la même ligne) fait partie du nom lisible. Pour les
            // formes continentales (« MODELE MARTEAU, SAS au capital… »), la virgule reste une
            // séparation de mention légale et n'est gardée que si la forme termine la ligne.
            $suffixe = trim(substr($ligne, (int) $offset + strlen($forme)), " \t\n\r\0\x0B.;:()[]{}«»\"'’");
            $formeAnglaise = preg_match('/^(?:limited|ltd|llc|inc|corp|corporation)$/iu', $forme) === 1;
            $garderVirgule = $suffixe === '' || $formeAnglaise;
            $mots = preg_split('/\s+/u', trim($avant)) ?: [];
            $gardes = [];
            $significatifs = 0;
            for ($i = count($mots) - 1; $i >= 0 && count($gardes) < 6; $i--) {
                $mot = trim((string) $mots[$i], " \t\n\r\0\x0B.;:()[]{}«»\"'’");
                $motSansVirgule = rtrim($mot, ',');
                if ($motSansVirgule === '') {
                    break;
                }
                if (preg_match('/[^\p{L}\p{N}\'’\-&\/]/u', $motSansVirgule) === 1) {
                    break;
                }
                $n = self::normaliser($motSansVirgule);
                $motPourNom = $garderVirgule ? $mot : $motSansVirgule;
                if ($motSansVirgule === '/' || $motSansVirgule === '&'
                    || in_array($n, ['de', 'du', 'des', 'la', 'le', 'd', 'van', 'von', 'del', 'di', 'et'], true)) {
                    array_unshift($gardes, $motPourNom);
                    continue;
                }
                $capitale = preg_match('/^[\p{Lu}\p{Lt}]/u', $motSansVirgule) === 1;
                $majuscules = preg_match('/^[\p{Lu}\p{N}&.\-]+$/u', $motSansVirgule) === 1;
                if (!$capitale && !$majuscules) {
                    break;
                }
                array_unshift($gardes, $motPourNom);
                $significatifs++;
            }
            if ($significatifs === 0) {
                continue;
            }
            $candidat = trim(implode(' ', $gardes) . ' ' . $forme);
            // Raison sociale dont le nom distinctif commence par une minuscule (« marquefictive
            // Schweiz AG ») : le mot de tête fait partie du nom quand la ligne est courte et
            // qu'il n'est ni un mot de phrase ni un libellé.
            $sansForme = trim(implode(' ', $gardes));
            $positionSansForme = $sansForme === '' ? false : strrpos($avant, $sansForme);
            if ($positionSansForme !== false) {
                $prefixe = trim(substr($avant, 0, $positionSansForme));
                $motsLigne = preg_split('/\s+/', trim($ligne)) ?: [];
                if ($prefixe !== '' && !str_contains($prefixe, ',') && count($motsLigne) <= 7) {
                    $motsPrefixe = preg_split('/\s+/', $prefixe) ?: [];
                    $accepte = count($motsPrefixe) <= 2;
                    foreach ($motsPrefixe as $motPrefixe) {
                        $np = self::normaliser($motPrefixe);
                        if ($np === '' || preg_match('/^\p{Ll}/u', $motPrefixe) !== 1
                            || preg_match('/\d/', $motPrefixe) === 1
                            || in_array($np, self::MOTS_VIDES, true)
                            || in_array($np, self::MOTS_NATURE, true)
                            || in_array($np, self::MOTS_PRODUIT, true)
                            || in_array($np, self::MOTS_ADRESSE, true)
                            || in_array($np, self::MOTS_GENERIQUES_INTERDITS, true)
                            || in_array($np, ['le', 'la', 'les', 'de', 'du', 'des', 'et', 'pour', 'avec', 'chez',
                                'votre', 'notre', 'nous', 'vous', 'contactez', 'veuillez', 'merci', 'service',
                                'client', 'date', 'total'], true)) {
                            $accepte = false;
                            break;
                        }
                    }
                    if ($accepte) {
                        $candidat = trim($prefixe . ' ' . $candidat);
                    }
                }
            }
            if (mb_strlen($candidat) > mb_strlen($meilleur)
                && preg_match('/[^\p{L}\p{N}\s\'’\.\-&\/,]/u', $candidat) !== 1) {
                $meilleur = $candidat;
            }
        }

        if ($meilleur === '') {
            return '';
        }
        $meilleur = (string) preg_replace('/\s*,\s*/u', ', ', $meilleur);

        return self::normaliserFormeLue($meilleur);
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
        if (mb_strlen($candidat) < 3 || mb_strlen($candidat) > 100 || self::emetteurRessemblePhrase($candidat)
            || self::nomEmetteurInterdit($candidat)) {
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
        if (self::estEnteteDeTableau($n)) {
            return false;
        }
        if (str_starts_with($n, 'nom du destinataire')) {
            return false;
        }
        if (preg_match('/^(adresse|adresse principale|la banque se reserve|la banque se reserve le droit|page|si |la |le |les |nous |vous |votre |notre |mon |ma |mes |ton |ta |tes |d |de |du |des |en |pour |avec |a |au |aux |chez |par |sur |donnees relatives)\b/', $n) === 1
            || preg_match('/^(service\s+(?:relation\s+)?client(?:ele|s)?|contact\s+cent(?:er|re)|contact\s+cent(?:er|re)\s+service)\b/', $n) === 1
            || preg_match('/^(?:service|departement|direction|division)\s+(?:du|de la|des|de)\s+(?:contentieux|juridique|comptabilite|finances|ressources humaines|ventes|achats|technique|informatique|personnel|marketing|direction|administration|clients?)\b/', $n) === 1) {
            return false;
        }
        $mots = preg_split('/\s+/', $n) ?: [];
        $particules = ['de', 'du', 'des', 'la', 'le', 'd', 'van', 'von', 'del', 'di', 'et', 'sa', 'ag', 'sarl', 'sagl',
            'gmbh', 'llc', 'ltd', 'limited', 'inc', 'corp', 'plc', 'srl', 'spa', 'snc', 'sas', 'sasu'];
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
        if (self::estProprietaire($candidat, $proprietaire)) {
            return false;
        }

        // Une raison sociale, une autorité ou une marque institutionnelle : sans ce signal, une ligne OCR
        // quelconque ne doit pas devenir un dossier du fonds. SAS/SASU/SNC sont des formes juridiques
        // au même titre que SA/Sàrl : les omettre effaçait les mentions légales « … , SAS au capital ».
        if (preg_match('/\b(sa|sas|sasu|snc|sarl|sagl|ag|gmbh|mbh|llc|ltd|limited|inc|corp|corporation|plc|srl|spa|association|fondation|fondazione|commune|comune|canton|service|office|banque|assurance|credit|caisse|mutuelle|raiffeisen|cler|postfinance|ubs|bcv|energie|energies|poste|tribunal|cour|justice|etude|administration|departement|hopital|clinique|avocat|notaire|fiduciaire|societe|entreprise|atelier|groupe|steueramt|steuerverwaltung|verwaltung|amministrazione|fiscale|amt|gericht|tribunale)\b/', $n) !== 1) {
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
