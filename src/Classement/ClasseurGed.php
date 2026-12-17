<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;
use Ged\Contrats\Classeur;
use Ged\Socle\Emetteurs;
use Ged\Socle\Nomenclature;
use PDO;
use Throwable;

/**
 * Le classeur de la GED : il propose type, émetteur, titre, date, montant et étiquettes pour une pièce,
 * et ne valide seul que sur une preuve corroborée (règle `typeCorrobore` de GEDv1) :
 *
 *   1. une habitude de l'émetteur (N choix humains identiques), OU BIEN
 *   2. une IA à confiance ≥ seuil (CLASSEMENT_SEUIL, défaut 0,85) qui propose le même type qu'un indice
 *      du texte — l'IA ET la règle/habitude, jamais l'un sans l'autre ;
 *   3. dans tous les cas, émetteur et date d'émission crédibles, corroborés par l'IA et la pièce.
 *
 * Un mot-clé seul reste une suggestion ; l'IA absente, en panne ou en désaccord laisse la pièce dans
 * « À traiter » avec sa raison (« IA indisponible », « IA et texte divergent : IA=…, texte=… »).
 * L'IA ne force jamais un type sans indice dans le texte. « Autre » n'est jamais validé seul, et un
 * Document RH exige que le propriétaire de la GED (GED_ORGANISATION) figure dans la pièce.
 */
final class ClasseurGed implements Classeur
{
    private readonly ClientIa $ia;
    private readonly Habitudes $habitudes;
    private readonly Apprentissage $apprentissage;
    private readonly Correspondances $correspondances;
    private readonly EnteteDocument $entete;
    private readonly Emetteurs $emetteurs;
    private readonly float $seuil;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        ?ClientIa $ia = null,
        ?Habitudes $habitudes = null,
        ?Apprentissage $apprentissage = null,
        // Faux pour un reclassement à blanc : proposer() ne doit alors RIEN écrire (pas même le
        // registre des destinataires, qui est une mémoire d'apprentissage).
        private readonly bool $enregistrerDestinataires = true,
        ?Correspondances $correspondances = null,
        ?EnteteDocument $entete = null,
        // Rejeu de CONTRÔLE avec le moteur local : force l'IA même quand l'apprentissage sait déjà
        // répondre, pour mesurer ce que le modèle apporte sur un fonds existant.
        private readonly bool $forcerIa = false,
    ) {
        $local = ClientCompatibleOpenAi::depuisConfig($config);
        $this->ia = $ia ?? ($local->disponible() ? $local : new InfomaniakClient($config));
        $this->habitudes = $habitudes ?? new Habitudes($pdo);
        $this->apprentissage = $apprentissage ?? new Apprentissage($config, $pdo);
        $this->correspondances = $correspondances ?? new Correspondances($config);
        $this->entete = $entete ?? new EnteteDocument();
        $this->emetteurs = new Emetteurs($config);
        $this->seuil = Seuil::depuis($config);
    }

    /**
     * @param array<string, mixed> $analyse
     * @return array{titre:?string, type:?string, emetteur:?string, date:?string, montant:?float, devise:?string,
     *   etiquettes:list<string>, dossier:?string, suggestions:list<array<string, mixed>>,
     *   confiance:float, source:string, preuve:string,
     *   justifications:array<string, array<string, mixed>>, valide:bool, raison:?string}
     *   `dossier` n'est renseigné que pour une règle de dossier EXPLICITE : le dossier dérivé reste
     *   une suggestion (`suggestions`), que le dépôt recalcule depuis type, émetteur et date.
     */
    public function proposer(string $texte, array $analyse, string $nomFichier): array
    {
        $proprietaire = $this->identitesProprietaire();
        $enteteLecture = $this->entete->lire($texte, $nomFichier, $proprietaire);
        $indiceRegle = Regles::typeEtPreuve($texte);
        // Correspondances explicites configurées dans les métadonnées : elles priment sur le modèle
        // appris et sur les règles ordinaires, comme les règles « matching » de Paperless-ngx.
        // Les règles conditionnées par un émetteur sont évaluées APRÈS la lecture de l'émetteur.
        $correspondanceEmetteur = $this->correspondances->pourChamp($texte, 'emetteur');
        $destinatairesConnus = $this->habitudes->destinatairesConnus();
        // Annuaire des émetteurs déjà validés par un humain ET registre du fonds (`.ged/emetteurs.json`) :
        // un nom connu est reconnu dans l'en-tête même si l'OCR en donne un préfixe, une variante ou
        // une autre forme juridique (AG/SA/GmbH).
        $emetteursConnus = $this->emetteursConnus();
        $emetteurRegle = Regles::lireEmetteur($texte, $proprietaire, $destinatairesConnus, $emetteursConnus);
        $types = $this->typesDuFonds();

        // Signature apprise (IBAN/CHE/TVA) : quand aucun nom n'est lisible, un identifiant imprimé près
        // du nom dans les pièces validées rappelle l'émetteur de l'annuaire, sans IA ni règle par cœur.
        $emetteurIdentifie = null;
        $emetteurApprisChamp = null;
        if ($emetteurRegle === null) {
            $identifie = $this->apprentissage->emetteurParIdentifiant($texte);
            if ($identifie !== null) {
                $emetteurIdentifie = $identifie['valeur'];
            } else {
                $candidat = $this->apprentissage->classerChamp(
                    Apprentissage::CHAMP_EMETTEUR, $texte, $emetteursConnus, 0.65,
                );
                if ($candidat !== null && Regles::nomSeLit($texte, (string) $candidat['valeur'])
                    && Regles::emetteurCredible((string) $candidat['valeur'])) {
                    $emetteurApprisChamp = (string) $candidat['valeur'];
                }
            }
        }
        // CORRESPONDANT APPRIS : un nom qu'un humain a validé, reconnu tel quel dans la pièce. Il passe
        // AVANT la règle et avant l'IA — c'est la mémoire du fonds, pas une heuristique (le
        // « correspondent » de Paperless). Les habitudes de type passent elles aussi avant l'IA.
        $emetteurCorrespondant = $this->habitudes->emetteurApprisDansTexte($texte);
        $emetteurAppris = $emetteurCorrespondant
            ?? ($emetteurRegle === null ? ($emetteurIdentifie ?? $emetteurApprisChamp) : null);
        $emetteurAvantIa = $emetteurAppris ?? $emetteurRegle;
        // Un alias fusionné par l'administrateur se résout vers son émetteur canonique, pour que
        // l'habitude et le rangement restent sous le même correspondant.
        if ($emetteurAvantIa !== null) {
            $emetteurAvantIa = $this->emetteurs->resoudre($emetteurAvantIa);
        }
        $habitude = $emetteurAvantIa !== null
            ? $this->habitudes->habitude($emetteurAvantIa, Habitudes::CHAMP_TYPE) : null;
        $apprise = $habitude === null ? $this->apprentissage->classer($texte, $types) : null;

        // L'IA est consultée dès qu'elle est disponible : même quand l'apprentissage ou une
        // habitude connaît le type, l'émetteur, la date et le montant doivent être confirmés par
        // une source indépendante (IA + lecture de l'en-tête/règles). Toute panne se replie sans bloquer.
        $reponseIa = null;
        if (($this->forcerIa || $this->ia->disponible()) && trim($texte) !== '') {
            try {
                $reponseIa = $this->ia->classer($texte, $nomFichier, $types);
            } catch (Throwable $e) {
                // Le classement continue sans IA ; la panne est nommée dans le journal, jamais muette.
                error_log('classement : IA sans réponse — ' . $e->getMessage());
                $reponseIa = null;
            }
        }
        $emetteurIa = Regles::emetteurIaCredible($texte, $reponseIa?->emetteur, $proprietaire, $destinatairesConnus);
        // L'IA peut reconnaître le logo ou le pied de page ; une validation seule demandera ensuite que
        // ce nom soit corroboré par la lecture ou une habitude.
        // Le texte garde sa casse et sa forme canonique : l'IA est une confirmation, pas un nom de dossier
        // concurrent (AG/SA/GmbH/Sàrl doivent aboutir au même correspondant).
        $emetteur = $emetteurAvantIa ?? $emetteurIa;
        // La source de l'émetteur est nommée pour la justification par champ (règle, annuaire,
        // identifiant appris, classifieur de champ, habitude, IA ou correspondance explicite).
        $emetteurSource = 'regle';
        if ($emetteurCorrespondant !== null) {
            // Nom validé par un humain, retrouvé dans la pièce : source la plus forte après une
            // correspondance explicite, avant la règle.
            $emetteurSource = 'habitude';
        } elseif ($emetteurRegle === null) {
            if ($emetteurIdentifie !== null) {
                $emetteurSource = 'identifiant';
            } elseif ($emetteurApprisChamp !== null) {
                $emetteurSource = 'apprentissage';
            } elseif ($emetteurAppris !== null) {
                $emetteurSource = 'habitude';
            } elseif ($emetteurIa !== null) {
                $emetteurSource = 'ia';
            }
        }
        // L'émetteur n'est corroboré que par l'accord de l'IA avec la lecture de l'en-tête ou des
        // règles : une mémoire d'apprentissage (nom validé, identifiant, champ appris) propose un
        // nom, elle ne prouve jamais le champ à elle seule.
        $emetteurIndependant = $emetteurRegle;
        if ($emetteurIndependant === null && $enteteLecture['emetteur'] !== null
            && Regles::emetteurCredible($enteteLecture['emetteur'], $proprietaire)) {
            $emetteurIndependant = $enteteLecture['emetteur'];
        }
        $emetteurCorrobore = $emetteurIa !== null && $emetteurIndependant !== null
            && Regles::emetteursCorrespondent($emetteurIa, $emetteurIndependant);
        $emetteurExplicite = false;
        if ($correspondanceEmetteur !== null) {
            $emetteur = $correspondanceEmetteur['valeur'];
            $emetteurSource = 'correspondance';
            $emetteurCorrobore = true;
            $emetteurExplicite = true;
        }
        // En-tête structuré : il complète une lecture absente ou disqualifiée (« Bien cordialement »
        // n'est pas un émetteur) et remplace une lecture de règle qui ne correspond pas à la ligne
        // d'organisation réellement lue, quand cette ligne est sûre (score ≥ 0,8). Une correspondance
        // explicite et l'annuaire gardent la priorité.
        $enteteRemplace = $emetteur === null || !Regles::emetteurCredible($emetteur, $proprietaire)
            || ($emetteurSource === 'regle' && $enteteLecture['emetteur_confiance'] >= 0.8
                && !Regles::emetteursCorrespondent($emetteur, $enteteLecture['emetteur']));
        if ($correspondanceEmetteur === null && $enteteLecture['emetteur'] !== null
            && $enteteRemplace && Regles::emetteurCredible($enteteLecture['emetteur'], $proprietaire)) {
            $emetteur = $enteteLecture['emetteur'];
            $emetteurSource = 'entete';
            $emetteurCorrobore = $emetteurIa !== null && Regles::emetteursCorrespondent($emetteurIa, $emetteur);
        }
        // Résolution canonique : la source (règle, IA, en-tête, correspondance) peut avoir lu un alias
        // mémorisé à la fusion ; la pièce passe sous l'émetteur canonique.
        if ($emetteur !== null) {
            $emetteur = $this->emetteurs->resoudre($emetteur);
        }
        // Garde de SORTIE, quelle que soit la source : une règle peut encore rendre une ligne de pied
        // de page (« Bien cordialement ») ou une consigne (« Contactez notre service client… »). Une
        // phrase n'est jamais un émetteur ; mieux vaut un émetteur vide, que l'écran nommera.
        if ($emetteur !== null && !Regles::emetteurCredible($emetteur, $proprietaire)) {
            $emetteur = null;
            $emetteurSource = 'aucun';
            $emetteurCorrobore = false;
        }

        if ($habitude === null && $emetteurAvantIa === null && $emetteur !== null) {
            $habitude = $this->habitudes->habitude($emetteur, Habitudes::CHAMP_TYPE);
        }

        // Règles explicites conditionnées par l'émetteur : elles ont été écrites par une correction
        // humaine. Elles sont évaluées maintenant, une fois l'émetteur de la pièce connu, et restent
        // prioritaires sur l'habitude, l'apprentissage et l'IA. Les règles de dossier et d'étiquettes
        // sont évaluées plus bas, une fois le TYPE de la pièce stabilisé (condition type des règles
        // apprises) et la DATE lue (marqueur `{année}`).
        $correspondanceType = $this->correspondances->pourChamp($texte, 'type', $emetteur);

        $type = null;
        $source = 'regle';
        $preuve = null;
        $confiance = 0.0;
        $valide = false;
        $raison = null;
        $typeCorrobore = false;
        $validationParHabitude = false;
        $validationParApprentissage = false;
        $validationParCorrespondance = false;

        if ($correspondanceType !== null && Regles::typeDansNomenclature($correspondanceType['valeur'], $types)) {
            $type = $correspondanceType['valeur'];
            $source = 'correspondance';
            $preuve = Correspondances::raison($correspondanceType);
            $confiance = (float) $correspondanceType['score'];
            $valide = true;
            $typeCorrobore = true;
            $validationParCorrespondance = true;
        } elseif ($habitude !== null && !Regles::estAutre((string) $habitude['valeur'])) {
            // L'habitude vaut preuve à elle seule : trois choix humains identiques ont déjà tranché.
            $type = (string) $habitude['valeur'];
            $source = 'habitude';
            $preuve = 'habitude : appris de ' . $habitude['choix'] . ' validations, même type pour cet émetteur';
            $confiance = (float) $habitude['confiance'];
            $valide = true;
            $typeCorrobore = true;
            $validationParHabitude = true;
        } elseif ($apprise !== null) {
            // Arbitrage hybride : un marqueur EXPLICITE d'en-tête (« CONFIRMATION DE COMMANDE »,
            // « CONTRAT », « ATTESTATION »…) tranche le type. Le classifieur appris reste la source
            // quand l'en-tête est muet, ambigu ou compatible (Facture/Décompte, Police/Contrat).
            $typeRegle = $indiceRegle['type'] ?? null;
            $regleEnteteForte = $indiceRegle !== null
                && $indiceRegle['confiance'] >= 0.90
                && $typeRegle !== null
                && !Regles::estAutre($typeRegle)
                && !Regles::memeType($typeRegle, 'Courrier')
                && !Regles::memeType($typeRegle, $apprise['type'])
                && !Regles::typesCompatibles($typeRegle, $apprise['type']);
            if ($regleEnteteForte) {
                $type = $typeRegle;
                $source = 'regle+apprentissage';
                $preuve = 'en-tête « ' . $indiceRegle['preuve'] . ' » + ' . $apprise['preuve'];
                $confiance = max($indiceRegle['confiance'], (float) $apprise['score']);
                $valide = true;
                $typeCorrobore = true;
                $validationParApprentissage = true;
            } else {
                // Le classifieur de texte a été entraîné par les validations humaines.
                $type = $apprise['type'];
                $source = 'apprentissage';
                $preuve = $apprise['preuve'];
                $confiance = $apprise['score'];
                // « Autre » reste une PROPOSITION : elle aide le contrôleur, elle ne range jamais seule.
                $valide = !Regles::estAutre($type);
                $typeCorrobore = true;
                $validationParApprentissage = $valide;
                if (!$valide) {
                    $raison = '« Autre » n’est jamais validé seul';
                }
            }
        } else {
            $typeTexte = $indiceRegle['type'] ?? null;
            $typeIa = $reponseIa?->type;
            // Règle `typeCorrobore` : l'IA doit corroborer un indice DU MÊME TYPE dans le texte.
            // Une famille commune (Police d'assurance / Contrat) n'est pas une preuve du sous-type :
            // elle sert seulement à expliquer la suggestion à l'humain, jamais à ranger seule.
            $iaCorrobore = $indiceRegle !== null
                && $typeIa !== null
                && $reponseIa->confiance >= $this->seuil
                && Regles::memeType($typeIa, $typeTexte);

            if ($iaCorrobore) {
                $type = Regles::typeLePlusPrecis($typeIa, $typeTexte);
                $source = 'ia';
                $preuve = 'ia + ' . $indiceRegle['preuve'];
                $confiance = max($indiceRegle['confiance'], $reponseIa->confiance);
                $valide = true;
                $typeCorrobore = true;
            } elseif ($indiceRegle !== null) {
                // Un mot-clé seul reste une suggestion : jamais de rangement automatique.
                $type = $typeTexte;
                $source = 'regle';
                $preuve = $indiceRegle['preuve'];
                $confiance = $indiceRegle['confiance'];
                if ($reponseIa === null) {
                    $raison = 'IA indisponible';
                } elseif ($typeIa === null) {
                    $raison = 'IA sans type : le texte seul ne valide pas';
                } elseif (!Regles::memeType($typeIa, $typeTexte) && Regles::typesCompatibles($typeIa, $typeTexte)) {
                    // Le type IA reste visible (il peut guider le contrôleur), mais le seul dénominateur
                    // commun est le parent. Sans indice propre du sous-type, aucune validation seule.
                    $type = Regles::typeLePlusPrecis($typeIa, $typeTexte);
                    $source = 'ia';
                    $confiance = $reponseIa->confiance;
                    $raison = 'sous-type IA à contrôler : ' . $typeIa . ' sans indice propre dans le texte (texte=' . $typeTexte . ')';
                } elseif (!Regles::memeType($typeIa, $typeTexte)) {
                    // Une règle ne peut jamais afficher un score supérieur à celui de l'IA qu'elle
                    // contredit : le contrôleur voit la plus basse des deux confiances.
                    $confiance = min($indiceRegle['confiance'], $reponseIa->confiance);
                    $raison = 'IA et texte divergent : IA=' . $typeIa . ', texte=' . $typeTexte;
                } else {
                    $raison = 'confiance IA insuffisante (' . round($reponseIa->confiance, 2) . ' < ' . $this->seuil . ')';
                }
            } elseif ($typeIa !== null) {
                $type = $typeIa;
                $source = 'ia';
                $confiance = $reponseIa->confiance;
                $raison = 'le type proposé par l’IA n’a aucun indice dans le texte';
            } else {
                $raison = 'aucun indice de type dans le texte';
            }
        }
        if ($type === null) {
            // Une pièce sans marqueur ne disparaît jamais de la taxonomie. Le repli est visible au
            // contrôleur, non validé automatiquement faute de preuve de type.
            $type = 'Courrier';
            $source = 'regle';
            $preuve = 'repli Courrier : aucun marqueur de type';
            $confiance = 0.0;
            $raison = 'type à contrôler : aucun marqueur de type dans le texte';
        }

        // En-tête structuré : le type que la pièce écrit en tête (ou que son nom annonce) corrige un
        // repli générique ou un indice de corps trompeur. Une correspondance explicite, une habitude
        // ou un modèle appris gardent la priorité : l'utilisateur et son historique font foi.
        if ($enteteLecture['type'] !== null && $enteteLecture['type_confiance'] >= 0.86
            && $correspondanceType === null && $habitude === null && $apprise === null
            && $preuve !== 'fragment de décision'
            && !Regles::preuvePrecise($preuve)
            && !Regles::memeType($type, 'Document RH')
            && (($source === 'regle' && !Regles::memeType($type, $enteteLecture['type']))
                || ($enteteLecture['type_confiance'] >= 0.95 && !Regles::memeType($type, $enteteLecture['type'])))) {
            $type = $enteteLecture['type'];
            $source = 'entete';
            $preuve = (string) $enteteLecture['type_preuve'];
            $confiance = max($confiance, $enteteLecture['type_confiance']);
            $typeCorrobore = true;
        }

        // Un GRAND LIVRE est un état comptable INTERNE : le mot « facture » de ses colonnes ne le
        // type pas, et la société qui le tient n'est pas un émetteur externe (constat 12:15). Le
        // nom de fichier est testé aussi : une extraction peut commencer par son tableau.
        if (Regles::estGrandLivre($texte) || Regles::estGrandLivre($nomFichier)) {
            $type = 'Autre';
            $source = 'entete';
            $preuve = 'grand livre';
            $confiance = max($confiance, 0.9);
            $valide = false;
            $typeCorrobore = false;
            $emetteur = null;
            $emetteurSource = 'aucun';
            $emetteurCorrobore = false;
            $raison = 'état comptable interne (grand livre) : aucun émetteur externe';
        }

        // Une décision a une juridiction pour émetteur. Si l'en-tête la nomme, elle remplace une
        // société citée dans le corps (le dossier de la décision n'est pas celui d'une partie).
        if (Regles::memeType($type, 'Décision') && $enteteLecture['emetteur'] !== null
            && Regles::emetteurInstitutionnel($enteteLecture['emetteur'])
            && ($emetteur === null || !Regles::emetteurInstitutionnel($emetteur))) {
            $emetteur = $enteteLecture['emetteur'];
            $emetteurSource = 'entete';
            $emetteurCorrobore = true;
        }

        // Un jugement n'a qu'une juridiction pour émetteur : une partie, une société ou une étude
        // citée dans le corps ne crée jamais le dossier de la décision.
        if (Regles::memeType($type, 'Décision') && !$emetteurExplicite && $emetteur !== null && !Regles::emetteurInstitutionnel($emetteur)) {
            $emetteur = null;
            $emetteurCorrobore = false;
            if ($valide) {
                $valide = false;
                $raison = 'émetteur de décision non institutionnel : à contrôler';
            }
        }

        // Un type absent de la nomenclature active n'est jamais rabattu vers « Autre » : on garde le
        // type LU (le rapport le propose à l'administrateur) et la pièce reste à contrôler. Rabattre
        // effacerait l'information métier et ferait perdre Relevé/Décompte/Courrier.
        if (!Regles::typeDansNomenclature($type, $types)) {
            $valide = false;
            $raison = 'type « ' . $type . ' » absent de la nomenclature : à ajouter';
        }

        // Une date ne vient jamais seule de l'IA ni des dates de corps que l'OCR extrait sans contexte.
        // Le parseur de facture est une seconde source structurée, après l'en-tête documentaire.
        $dateLue = Regles::dateDocument($texte, $type);
        $dateAnalyse = $this->dateFacture($analyse);
        $dateRegle = $dateLue ?? $dateAnalyse;
        $dateSource = $dateLue !== null ? 'regle' : 'analyse';
        $dateIa = Regles::datePlausible($reponseIa?->date) ? $reponseIa?->date : null;
        $dateDocument = $dateRegle;
        // Date qualifiée de l'en-tête : elle complète une date absente (courriel), corrige la date
        // d'émission d'un décompte, ou remplace une date de commande par la date de facture lue
        // juste après le numéro de facture.
        if ($enteteLecture['date'] !== null && $enteteLecture['date_confiance'] >= 0.9
            && ($dateDocument === null
                || (Regles::memeType($type, 'Décompte')
                    && str_contains((string) $enteteLecture['date_preuve'], 'décompte'))
                || (Regles::memeType($type, 'Facture')
                    && str_contains((string) $enteteLecture['date_preuve'], 'numéro de facture')))) {
            $dateDocument = $enteteLecture['date'];
            $dateRegle = $enteteLecture['date'];
            $dateSource = 'entete';
        }
        // Une date absente reste absente : le dépôt la rangera sous Sans_date, jamais sous l'année du jour.
        // Valider seul exige les DEUX sources : une date absente n'est pas une concordance. La date
        // lue reste proposée pour aider l'humain, mais ne suffit pas au rangement automatique.
        $dateCorroboree = $dateRegle !== null && $dateIa !== null && $dateRegle === $dateIa;
        // Montant lu par les règles ou l'analyse structurée (QR/XML), indépendamment de l'IA et de
        // l'apprentissage : c'est la seconde source qui confirme le total à payer.
        $montantRegle = $this->montantAnalyse($analyse) ?? $this->montantTexte($texte, $type);
        $montantIa = $reponseIa?->montant;
        $montantCorrobore = self::montantConfirme($montantIa, $montantRegle, $validationParApprentissage);

        // Trois validations humaines du même émetteur constituent la preuve métier d'apprentissage :
        // elles rendent cet émetteur crédible et autorisent la quatrième pièce même hors-ligne ou sans
        // date OCR. Le tri automatique, lui, n'appelle jamais retenirChoix().
        if ($validationParHabitude) {
            // validationParHabitude n'est vrai que si $habitude existe, et $habitude n'existe que si
            // $emetteur !== null (voir plus haut) : l'émetteur est donc toujours renseigné ici.
            $emetteurCorrobore = true;
            $dateCorroboree = true;
        } elseif ($validationParApprentissage) {
            // Le classifieur appris propose le TYPE (et le dossier) ; il ne valide jamais seul
            // l'émetteur, la date ni le montant. Ces trois champs exigent l'accord de l'IA et de la
            // lecture de l'en-tête/règles, indépendante de l'apprentissage.
            $emetteurCorrobore = $emetteur !== null && $emetteurIa !== null && $emetteurIndependant !== null
                && Regles::emetteursCorrespondent($emetteurIa, $emetteurIndependant)
                && Regles::emetteursCorrespondent($emetteur, $emetteurIndependant);
            $dateCorroboree = $dateDocument !== null && $dateIa !== null && $dateDocument === $dateIa
                && $dateRegle !== null && $dateRegle === $dateIa;
        } elseif ($validationParCorrespondance) {
            // Une correspondance explicite est une décision de l'administrateur : le type et l'émetteur
            // sont prouvés par le motif ; la date doit rester lue dans la pièce.
            $emetteurCorrobore = $emetteur !== null;
            $dateCorroboree = $dateRegle !== null;
        }

        if ($valide && Regles::estAutre($type)) {
            $valide = false;
            $raison = '« Autre » n’est jamais validé seul';
        }
        if ($valide && Regles::memeType($type, 'Document RH') && !Regles::proprietaireDansTexte($texte, $proprietaire)) {
            $valide = false;
            $raison = 'document RH mais le propriétaire (GED_ORGANISATION) ne figure pas dans la pièce';
        }
        if ($valide && $confiance < $this->seuil) {
            $valide = false;
            $raison = 'confiance insuffisante (' . round($confiance, 2) . ' < ' . $this->seuil . ')';
        }
        if ($valide && !$typeCorrobore) {
            $valide = false;
            $raison = 'type à contrôler : IA et règle/habitude ne concordent pas';
        }
        if ($valide && !$emetteurCorrobore) {
            $valide = false;
            $raison = $emetteur === null ? 'émetteur non crédible : aucune source lisible corroborée'
                : 'émetteur à contrôler : IA et texte ne concordent pas';
        }
        if ($valide && !$dateCorroboree) {
            $valide = false;
            $raison = $dateRegle === null || $dateIa === null
                ? 'date à contrôler : date crédible absente dans l’IA ou le document'
                : 'date à contrôler : IA et document ne concordent pas';
        }
        if ($valide && !$montantCorrobore) {
            $valide = false;
            $raison = 'montant à contrôler : IA et document ne concordent pas';
        }
        if ($valide && ($emetteur === null || $dateDocument === null || !Regles::datePlausible($dateDocument))) {
            // Garde finale du lot v5 : aucune pièce n'est validable sans émetteur NI date crédible,
            // même si une habitude ou le classifieur appris a tranché le type.
            $valide = false;
            $raison = $emetteur === null
                ? 'émetteur absent : aucune pièce n’est validable sans émetteur'
                : ($dateDocument === null
                    ? 'date absente : aucune pièce n’est validable sans date'
                    : 'date non crédible : aucune pièce n’est validable sans date crédible');
        }
        if ($valide && trim((string) $preuve) === '') {
            $valide = false;
            $raison = 'preuve automatique absente';
        }
        // Preuve STRUCTURÉE hors IA (relevé, facture, reçu, décompte, décision) : elle n'est active
        // que si l'installation le demande (`CLASSEMENT_PREUVE_STRUCTUREE=1`) et exige type, émetteur
        // et date concordants dans la pièce. Par défaut, la pièce reste à contrôler comme avant.
        if (!$valide && EnteteDocument::activee($this->config)
            && $this->entete->preuve($enteteLecture, $texte)
            && Regles::memeType($type, $enteteLecture['type'])
            && $emetteur !== null && $dateDocument !== null
            && Regles::typeDansNomenclature($type, $types)
            && !Regles::estAutre($type) && !Regles::memeType($type, 'Document RH')) {
            $valide = true;
            $typeCorrobore = true;
            $emetteurCorrobore = true;
            $dateCorroboree = true;
            $source = 'preuve';
            $confiance = max($confiance, 0.97);
            $preuve = 'preuve structurée : ' . (string) $enteteLecture['type_preuve'];
            $raison = null;
        }
        if (!$valide && $raison === null) {
            $raison = 'à contrôler';
        }

        // Mémoire d'apprentissage : jamais écrite par un reclassement à blanc (lecture seule).
        if ($this->enregistrerDestinataires) {
            $this->habitudes->retenirDestinataires(Regles::lireDestinataires($texte), $nomFichier);
        }

        $titreRegle = Regles::titrePiece($texte, $type, $emetteur, $dateDocument, $nomFichier);
        // Le nom de fichier n'est pas un titre : l'IA le recopie parfois (« 005 », « 003 »).
        $titreSource = Regles::titreUtilisable($reponseIa?->titre, $nomFichier) ? 'ia' : 'regle';
        $titre = $titreSource === 'ia' ? $reponseIa?->titre : $titreRegle;
        if (!Regles::titreUtilisable($titre, $nomFichier)) {
            $titre = $titreRegle;
            $titreSource = 'regle';
        }

        // Montant proposé AVANT les justifications : le volet « Pourquoi ? » relie aussi le montant à
        // sa ligne réelle (« Total CHF 1 254.00 »), pas seulement le type, l'émetteur, la date, le titre.
        $montant = $reponseIa->montant ?? $montantRegle;
        // Devise lue dans la pièce, jamais supposée : les relevés EUR s'affichaient « Montant CHF ».
        // L'analyse QR d'une facture peut la porter ; sinon la ligne du montant tranche.
        $devise = $this->deviseAnalyse($analyse) ?? Regles::deviseDuTexte($texte, $montant);

        // Justification par champ (point 3) : source ET passage réel de la pièce. Un champ sans
        // valeur n'a pas de passage inventé ; l'écran peut montrer d'où vient chaque proposition.
        $justifications = [];
        if ($type !== '') {
            $passageType = Regles::passageDe($texte, $type);
            if ($passageType === null && is_string($indiceRegle['preuve'] ?? null)) {
                foreach (preg_split('/[^\p{L}\p{N}]+/u', $indiceRegle['preuve']) ?: [] as $mot) {
                    if (mb_strlen($mot) >= 4 && ($passageType = Regles::passageDe($texte, $mot)) !== null) {
                        break;
                    }
                }
            }
            $justifications['type'] = ['source' => $source, 'passage' => $passageType];
        }
        if ($emetteur !== null) {
            $justifications['emetteur'] = ['source' => $emetteurSource,
                'passage' => Regles::passageDe($texte, $emetteur)];
        }
        if ($dateDocument !== null) {
            $justifications['date'] = ['source' => $dateSource,
                'passage' => Regles::passageDeDate($texte, $dateDocument)];
        }
        if (is_string($titre) && trim($titre) !== '') {
            $justifications['titre'] = ['source' => $titreSource,
                'passage' => Regles::passageDuTitre($texte, $titre)];
        }
        if ($montant !== null) {
            $justifications['montant'] = ['source' => 'regle',
                'passage' => Regles::passageDuMontant($texte, $montant)];
        }
        $raison = self::raisonAvecPassage($raison, $justifications);

        // Règles explicites de dossier et d'étiquettes : évaluées après le type stabilisé et la date
        // lue. Une règle apprise peut porter « type ET émetteur » et un dossier avec `{année}`.
        $correspondanceDossier = $this->correspondances->pourChamp($texte, 'dossier', $emetteur, $type);
        $correspondancesEtiquettes = $this->correspondances->pourChampToutes($texte, 'etiquettes', $emetteur, $type);
        $correspondanceEtiquettes = $correspondancesEtiquettes[0] ?? null;
        $dossierExplicite = $correspondanceDossier !== null
            ? Correspondances::resoudreDossier((string) $correspondanceDossier['valeur'], $dateDocument)
            : null;

        // ---- Suggestion expliquée, champ par champ (lot v5-suggestion-regles) -------------------
        // Chaque valeur montre sa SOURCE et une raison courte. Les règles explicites de
        // l'utilisateur passent avant l'habitude, l'apprentissage et l'IA.
        $habitudeDossier = $emetteur !== null ? $this->habitudes->habitude($emetteur, Habitudes::CHAMP_DOSSIER) : null;
        $habitudeEtiquettes = $emetteur !== null ? $this->habitudes->habitude($emetteur, Habitudes::CHAMP_ETIQUETTES) : null;

        $etiquettes = $reponseIa->etiquettes
            ?? $this->etiquettesApprises($texte, $emetteur !== null ? $this->etiquettesHabitude($emetteur) : [],
                $correspondanceEtiquettes !== null ? $correspondanceEtiquettes['valeur'] : null);
        $etiquettes = array_values(array_unique(array_map('strval', $etiquettes)));
        $raisonsEtiquettes = [];
        if ($correspondancesEtiquettes !== []) {
            $decidees = [];
            foreach ($correspondancesEtiquettes as $regle) {
                $tag = trim((string) $regle['valeur']);
                if ($tag === '' || in_array(mb_strtolower($tag, 'UTF-8'), $decidees, true)) {
                    continue;
                }
                if (($regle['action'] ?? Correspondances::AJOUTER) === Correspondances::RETIRER) {
                    $etiquettes = array_values(array_filter($etiquettes,
                        static fn (string $e): bool => mb_strtolower($e, 'UTF-8') !== mb_strtolower($tag, 'UTF-8')));
                    $raisonsEtiquettes[$tag] = Correspondances::raison($regle);
                } else {
                    if (!in_array($tag, $etiquettes, true)) {
                        $etiquettes[] = $tag;
                    }
                    $raisonsEtiquettes[$tag] = Correspondances::raison($regle);
                }
                $decidees[] = mb_strtolower($tag, 'UTF-8');
            }
        }
        if ($correspondancesEtiquettes !== []) {
            $etiquettesSource = 'regle';
            $etiquettesRaison = implode(' ; ', array_values(array_unique($raisonsEtiquettes)));
        } elseif ($reponseIa?->etiquettes !== null && $reponseIa->etiquettes !== []) {
            $etiquettesSource = 'ia';
            $etiquettesRaison = 'IA : étiquettes proposées pour cette pièce';
        } elseif ($habitudeEtiquettes !== null) {
            $etiquettesSource = 'habitude';
            $etiquettesRaison = 'habitude : ' . $habitudeEtiquettes['choix'] . ' pièces de ' . $emetteur . ' classées ainsi';
        } elseif ($etiquettes !== []) {
            $etiquettesSource = 'apprentissage';
            $etiquettesRaison = 'apprentissage : étiquettes des pièces déjà validées';
        } else {
            $etiquettesSource = 'contenu';
            $etiquettesRaison = 'contenu : aucune étiquette distinctive lue';
        }
        foreach ($etiquettes as $etiquette) {
            $raisonsEtiquettes[$etiquette] ??= $etiquettesRaison;
        }

        $dossierPropose = $dossierExplicite;
        if ($dossierPropose === null) {
            $emetteurDossier = $emetteur !== null ? Regles::nomEmetteurCanonique($emetteur) : null;
            $prevu = Reclassement::cheminPrevu(
                ['type' => $type, 'emetteur' => $emetteurDossier, 'date' => $dateDocument],
                'document.pdf',
            );
            $dossierPropose = dirname($prevu) === '.' ? '' : dirname($prevu);
        }
        if ($correspondanceDossier !== null) {
            $dossierSource = 'regle';
            $dossierRaison = Correspondances::raison($correspondanceDossier);
        } elseif ($habitudeDossier !== null) {
            $dossierSource = 'habitude';
            $dossierRaison = 'habitude : ' . $habitudeDossier['choix'] . ' pièces de ' . $emetteur . ' rangées ainsi';
        } else {
            $dossierSource = 'contenu';
            $dossierRaison = 'dérivé : catégorie ' . ($type !== '' ? $type : 'inconnue')
                . ($emetteur !== null ? ' + émetteur' : '')
                . ($dateDocument !== null ? ' + date' : ' (sans date)');
        }

        $raisonType = match ($source) {
            'correspondance' => (string) $preuve,
            'habitude' => 'habitude : ' . (int) $habitude['choix'] . ' pièces de ' . $emetteur . ' classées ainsi',
            'apprentissage', 'regle+apprentissage' => 'apprentissage : motifs du texte déjà validés — ' . $preuve,
            'ia' => 'IA : confiance ' . (int) round(((float) ($reponseIa->confiance ?? $confiance)) * 100) . ' % + ' . $preuve,
            default => 'contenu : « ' . $preuve . ' »',
        };
        $suggestions = [
            ['champ' => 'type', 'libelle' => 'Catégorie', 'valeur' => $type, 'source' => $source,
                'raison' => $raisonType, 'regle_id' => (string) ($correspondanceType['id'] ?? '')],
            ['champ' => 'dossier', 'libelle' => 'Dossier', 'valeur' => $dossierPropose, 'source' => $dossierSource,
                'raison' => $dossierRaison, 'regle_id' => (string) ($correspondanceDossier['id'] ?? '')],
            ['champ' => 'etiquettes', 'libelle' => 'Étiquettes', 'valeur' => implode(', ', $etiquettes),
                'valeurs' => $etiquettes, 'source' => $etiquettesSource, 'raison' => $etiquettesRaison,
                'raisons' => $raisonsEtiquettes,
                'regles_ids' => array_map(static fn (array $r): string => (string) $r['id'],
                    $correspondancesEtiquettes)],
        ];

        return [
            'titre' => $titre,
            'type' => $type,
            'emetteur' => $emetteur,
            'date' => $dateDocument,
            // `??` traite déjà le récepteur null comme une valeur absente : le `?->` était superflu.
            // `$montant` est calculé plus haut (avant les justifications) : IA, puis analyse QR, puis texte.
            'montant' => $montant,
            // Devise ISO lue dans la pièce (CHF, EUR…), null si aucune : l'écran n'invente pas « CHF ».
            'devise' => $devise,
            // `$etiquettes` part de l'IA, puis de l'apprentissage et de l'habitude, et reçoit enfin les
            // règles d'étiquettes explicites (ajout/retrait) : même valeur que la suggestion ci-dessous.
            'etiquettes' => $etiquettes,
            // Seul un DOSSIER EXPLICITE (règle utilisateur) est imposé au dépôt. Le dossier dérivé
            // reste une suggestion : le dépôt le recalcule depuis le type, l'émetteur et la date,
            // pour qu'une correction de type ne range jamais la pièce dans l'ancien dossier.
            'dossier' => $dossierExplicite,
            'suggestions' => $suggestions,
            'confiance' => round($confiance, 2),
            'source' => $source,
            'preuve' => $preuve,
            'justifications' => $justifications,
            'valide' => $valide,
            'raison' => $raison,
        ];
    }

    /**
     * Accole à la raison d'un « à contrôler » le passage du champ qu'elle nomme. La justification
     * demandée par la mission est « champ -> passage de la pièce », pas une étiquette abstraite.
     *
     * @param array<string, array{source:string, passage:?string}> $justifications
     */
    private static function raisonAvecPassage(?string $raison, array $justifications): ?string
    {
        if ($raison === null) {
            return null;
        }
        $libelles = ['type' => 'du type', 'emetteur' => 'de l’émetteur', 'date' => 'de la date', 'titre' => 'du titre'];
        $champ = 'type';
        $basse = mb_strtolower($raison, 'UTF-8');
        foreach (['emetteur' => ['émetteur', 'emetteur'], 'date' => ['date'], 'titre' => ['titre']] as $cle => $mots) {
            foreach ($mots as $mot) {
                if (str_contains($basse, $mot)) {
                    $champ = $cle;
                    break 2;
                }
            }
        }
        $libelle = $libelles[$champ];
        $passage = trim((string) ($justifications[$champ]['passage'] ?? ''));
        if ($passage === '') {
            return $raison;
        }

        return $raison . ' — passage ' . $libelle . ' : « ' . $passage . ' »';
    }

    /**
     * Le montant est-il confirmé par une source indépendante de l'apprentissage ?
     *
     * - quand l'apprentissage a proposé le type, les deux sources (IA et lecture) doivent exister
     *   et concorder (ou toutes deux être absentes : un document sans montant reste valide) ;
     * - sinon, deux montants lus et divergents interdisent la validation ; un document sans
     *   montant lisible reste classable (lettre, contrat, attestation).
     */
    private static function montantConfirme(?float $montantIa, ?float $montantRegle, bool $apprentissage): bool
    {
        if ($apprentissage) {
            if ($montantIa === null && $montantRegle === null) {
                return true;
            }
            if ($montantIa === null || $montantRegle === null) {
                return false;
            }

            return abs($montantIa - $montantRegle) < 0.005;
        }
        if ($montantIa !== null && $montantRegle !== null) {
            return abs($montantIa - $montantRegle) < 0.005;
        }

        return true;
    }

    /**
     * Date de facture lue par le moteur d'ingestion (invoice_date). L'échéance (due_date) n'est
     * jamais prise pour la date du document.
     *
     * @param array<string, mixed> $analyse
     */
    private function dateFacture(array $analyse): ?string
    {
        $facture = $analyse['facture'] ?? [];
        if (!is_array($facture)) {
            return null;
        }
        foreach (['invoice_date', 'issue_date'] as $cle) {
            if (is_string($facture[$cle] ?? null) && Regles::datePlausible($facture[$cle])) {
                return $facture[$cle];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $analyse */
    private function montantAnalyse(array $analyse): ?float
    {
        $montant = $analyse['facture']['amount'] ?? null;

        return is_numeric($montant) ? (float) $montant : null;
    }

    /**
     * Devise lue par l'analyse d'une facture (QR, XML), si elle en porte une.
     *
     * @param array<string, mixed> $analyse
     */
    private function deviseAnalyse(array $analyse): ?string
    {
        $devise = strtoupper(trim((string) ($analyse['facture']['currency'] ?? '')));

        return preg_match('/^[A-Z]{3}$/', $devise) === 1 ? $devise : null;
    }

    /** Le total TTC lu dans la pièce, pour une facture ou une note de crédit. */
    private function montantTexte(string $texte, ?string $type): ?float
    {
        if (!Regles::memeType($type, 'Facture') && !Regles::memeType($type, 'Note de crédit')) {
            return null;
        }

        return Regles::montantTotalTtc($texte);
    }

    /**
     * Étiquettes proposées par le classifieur de champ, complétées par l'habitude de l'émetteur.
     *
     * @param list<string> $habitude
     * @return list<string>
     */
    private function etiquettesApprises(string $texte, array $habitude, ?string $explicite = null): array
    {
        $etiquettes = $habitude;
        if ($explicite !== null && trim($explicite) !== '' && !in_array($explicite, $etiquettes, true)) {
            $etiquettes[] = $explicite;
        }
        $apprise = $this->apprentissage->classerChamp(Apprentissage::CHAMP_ETIQUETTES, $texte, [], 0.60);
        if ($apprise !== null) {
            $valeur = trim((string) $apprise['valeur']);
            if ($valeur !== '' && !in_array($valeur, $etiquettes, true)) {
                $etiquettes[] = $valeur;
            }
        }

        return $etiquettes;
    }

    /** @return list<string> */
    private function etiquettesHabitude(string $emetteur): array
    {
        $h = $this->habitudes->habitude($emetteur, Habitudes::CHAMP_ETIQUETTES);
        if ($h === null || trim((string) $h['valeur']) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', (string) $h['valeur'])),
            static fn (string $v): bool => $v !== ''));
    }

    /** @return list<string> */
    private function typesDuFonds(): array
    {
        try {
            $nomenclature = new Nomenclature($this->config);
            // Pas de registre du tout (fonds antérieur à V2-04, banc isolé) : repli compatible.
            // Dès qu'une nomenclature existe, ses types ACTIFS font foi et rien d'autre n'est proposé.
            if (!$nomenclature->existe()) {
                return Regles::typesConnus();
            }
            $types = $nomenclature->types();
            if ($types !== []) {
                return $types;
            }
        } catch (Throwable $e) {
            // Registre momentanément indisponible : repli compatible, jamais une erreur d'ingestion.
            error_log('classement : registre des types indisponible — ' . $e->getMessage());
        }

        return Regles::typesConnus();
    }

    /**
     * Identité(s) du propriétaire du fonds, séparées par « ; » : l'organisation configurée, le nom de
     * la GED et le domaine de l'expéditeur de courriel. Un document adressé au propriétaire ne doit
     * jamais le proposer comme émetteur.
     */
    private function identitesProprietaire(): string
    {
        $identites = [];
        foreach (['GED_ORGANISATION', 'GED_NOM', 'GED_MAIL_EXPEDITEUR_NOM', 'GED_ORGANISATION_ADRESSE',
            'GED_ADRESSE', 'GED_ADRESSE_LIGNE', 'GED_ADRESSE_LIGNE1', 'GED_ADRESSE_LIGNE2'] as $cle) {
            $valeur = trim((string) $this->config->get($cle, ''));
            if ($valeur !== '') {
                $identites[] = $valeur;
            }
        }
        $expediteur = trim((string) $this->config->get('GED_MAIL_EXPEDITEUR', ''));
        if (preg_match('/@([A-Z0-9.\-]+\.[A-Z]{2,})/iu', $expediteur, $trouve) === 1) {
            $labels = array_reverse(explode('.', mb_strtolower($trouve[1], 'UTF-8')));
            foreach ($labels as $position => $label) {
                if ($position === 0) {
                    continue;   // extension
                }
                $mots = array_values(array_filter(preg_split('/[-_]+/', $label) ?: [],
                    static fn (string $mot): bool => mb_strlen($mot) >= 3));
                if ($mots !== []) {
                    $identites[] = implode(' ', array_map(
                        static fn (string $mot): string => mb_convert_case($mot, MB_CASE_TITLE, 'UTF-8'),
                        $mots,
                    ));
                    break;
                }
            }
        }

        return implode('; ', array_values(array_unique($identites)));
    }

    /**
     * Annuaire des émetteurs connus : les choix humains du classement et le registre du fonds.
     * Un registre absent ou illisible ne bloque jamais la proposition.
     *
     * @return list<string>
     */
    private function emetteursConnus(): array
    {
        $connus = $this->habitudes->emetteursConnus();
        try {
            foreach ($this->emetteurs->lister() as $emetteur) {
                $connus[] = $emetteur['nom'];
                foreach ($emetteur['variantes'] as $variante) {
                    $connus[] = $variante;
                }
            }
        } catch (Throwable $e) {
            error_log('classement : registre des émetteurs indisponible — ' . $e->getMessage());
        }
        $connus = array_values(array_filter(array_map('trim', $connus), static fn (string $nom): bool => $nom !== ''));

        return array_values(array_unique($connus));
    }
}
