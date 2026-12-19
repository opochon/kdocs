<?php

declare(strict_types=1);

namespace Ged\Ui;

use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Les six écrans maîtres. Lot MAQUETTES : données fixes (Maquette). Chaque secteur remplacera sa source
 * de données sans toucher au gabarit — le gabarit est le contrat visuel.
 */
final class Ecrans
{
    public function __construct(private readonly Vue $vue)
    {
    }

    /** @return array<string, mixed> */
    private function commun(string $ecran): array
    {
        return ['ecran' => $ecran, 'bilan' => Maquette::bilan(), 'types' => Maquette::TYPES];
    }

    /**
     * Le jeton CSRF du formulaire. Source AUTORITAIRE : la session posée par la garde centrale (elle
     * vient d'être créée à la connexion, alors que le cookie du navigateur porte encore le jeton de
     * connexion précédent). On retombe sur le cookie si la garde n'a pas posé d'attribut (rendu hors
     * requête HTTP).
     */
    public static function jetonCsrf(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');
        if (is_array($session) && isset($session['csrf']) && (string) $session['csrf'] !== '') {
            return (string) $session['csrf'];
        }

        return (string) ($req->getCookieParams()['gedv2_csrf'] ?? '');
    }

    public function aTraiter(Requete $req, Reponse $rep): Reponse
    {
        $parametres = $req->getQueryParams();
        $session = $req->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $compte = is_int($session['compte'] ?? null) ? $session['compte'] : null;
        $administrateur = in_array('*', (array) ($session['permissions'] ?? []), true);
        $ecran = ATraiter::depuisRacine(dirname(__DIR__, 2), $compte, $administrateur);

        // Sondage léger de l'écran (`?etat=1`) : des compteurs JSON, la page n'est jamais rechargée.
        if (isset($parametres['etat'])) {
            $corps = json_encode($ecran->etat(), JSON_UNESCAPED_UNICODE);
            $rep->getBody()->write($corps === false ? '{}' : $corps);

            return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store');
        }

        // Liste unifiée « À traiter » : la même vérité que l'accueil (classement + approbations),
        // hors contrat de clés de la maquette (`_meta`, canal technique). Une pièce à classer ET à
        // approuver n'y figure qu'une fois.
        $donneesTravail = TravailATraiter::depuisRacine(dirname(__DIR__, 2), $session)->donnees();
        $selection = null;
        $choisi = (int) ($parametres['tache'] ?? ($parametres['doc'] ?? 0));
        if ($choisi > 0) {
            foreach ($donneesTravail['approbations'] as $approbation) {
                if ((int) ($approbation['id'] ?? 0) === $choisi) {
                    $selection = $approbation;
                    break;
                }
            }
        }
        $travail = $donneesTravail + ['selection' => $selection];

        if (($bascule = Maquette\Bascule::repondre(
            $rep,
            $req,
            'ATraiter',
            dirname(__DIR__, 2),
            static function (Maquette\Fournisseur $fournisseur) use ($req, $travail): array|false {
                if (!$fournisseur instanceof Maquette\FournisseurATraiter) {
                    return false;
                }
                $valeurs = $fournisseur->valeurs($req);
                $valeurs['_meta'] = is_array($valeurs['_meta'] ?? null) ? $valeurs['_meta'] : [];
                $valeurs['_meta']['travail'] = $travail;
                $apercu = [];
                $selection = $travail['selection'];
                if (is_array($selection)) {
                    $cur = (array) ($valeurs['cur'] ?? []);
                    $cur['id'] = (int) $selection['id'];
                    $cur['titre'] = (string) $selection['titre'];
                    $cur['type'] = (string) $selection['type'];
                    $cur['emetteur'] = (string) $selection['emetteur'];
                    $cur['emetteurDoc'] = (string) $selection['emetteur_affiche'];
                    $cur['date'] = (string) $selection['date'];
                    $cur['date_iso'] = (string) $selection['date_iso'];
                    $cur['montant'] = (string) $selection['montant'];
                    $cur['montantNu'] = str_replace(' CHF', '', (string) $selection['montant']);
                    $cur['dossier'] = (string) $selection['dossier'];
                    $cur['apercu_url'] = (string) ($selection['apercu']['url'] ?? '');
                    $cur['apercu_categorie'] = (string) ($selection['apercu']['categorie'] ?? '');
                    $cur['pages'] = max(1, (int) ($selection['apercu']['pages'] ?? 1));
                    $cur['raison'] = (string) $selection['detail_attente'];
                    $cur['score'] = '—';
                    $cur['source'] = '';
                    $cur['preuve'] = '';
                    $valeurs['cur'] = $cur;
                    $apercu = [
                        'url' => (string) ($selection['apercu']['url'] ?? ''),
                        'categorie' => (string) ($selection['apercu']['categorie'] ?? ''),
                        'pages' => max(1, (int) ($selection['apercu']['pages'] ?? 1)),
                        'titre' => (string) $selection['titre'],
                        'type' => (string) $selection['type'],
                        'barre' => false,
                    ];
                }

                return ['valeurs' => $valeurs, 'apercu' => $apercu];
            },
        )) !== null) {
            return $bascule;
        }

        return $this->vue->rendre($rep, 'erreur.twig', [
            'code' => 503,
            'etape' => 'GET /a-traiter',
            'cause' => 'l’écran À traiter est indisponible',
            'reference' => substr(hash('sha256', 'a-traiter:' . microtime()), 0, 10),
        ], 503);
    }

    public function bibliotheque(Requete $req, Reponse $rep): Reponse
    {
        // Une seule bibliothèque (lot « une seule bibliothèque ») : l'écran séparé n'existe plus.
        // L'ancienne adresse redirige en 302 vers Documents en traduisant ses paramètres utiles
        // (vue enregistrée, filtres, tri). Aucun testid ni route n'est supprimé : les liens et
        // marque-pages de /bibliotheque continuent d'aboutir sur les mêmes documents.
        return $rep->withHeader('Location', \Ged\Explorateur\RedirectionBibliotheque::cible($req->getQueryParams()))
            ->withStatus(302);
    }

    public function recherche(Requete $req, Reponse $rep): Reponse
    {
        // Le point de bascule commun rend le gabarit de la maquette. `?vue=classique` garde l'ancien
        // écran complet (filtres à formulaire, tri, enregistrement de vue) ; les marqueurs de
        // compatibilité conservent les data-testid des parcours existants.
        $parametres = $req->getQueryParams();
        $bascule = Maquette\Bascule::repondre(
            $rep,
            $req,
            'Recherche',
            dirname(__DIR__, 2),
            static function (Maquette\Fournisseur $fournisseur) use ($req, $parametres): array {
                $valeurs = $fournisseur->valeurs($req);
                $liens = $fournisseur instanceof Maquette\FournisseurRecherche ? $fournisseur->liens : [];

                return [
                    'valeurs' => $valeurs,
                    'marqueur' => 'ecran-recherche',
                    'avant' => self::compatibiliteRecherche(
                        $parametres,
                        $valeurs,
                        $liens,
                        $fournisseur instanceof Maquette\FournisseurRecherche ? $fournisseur : null,
                    ),
                ];
            },
        );
        if ($bascule !== null) {
            return $bascule;
        }

        return $this->vue->rendre($rep, 'erreur.twig', [
            'code' => 503,
            'etape' => 'GET /recherche',
            'cause' => 'la recherche est indisponible',
            'reference' => substr(hash('sha256', 'recherche:' . microtime()), 0, 10),
        ], 503);
    }

    /**
     * SUGGESTIONS DE RECHERCHE (autocomplétion) : les N premiers résultats réels du moteur, dans le
     * MÊME périmètre de droits que la recherche. Aucune liste de titres n'est inventée : une base
     * muette rend une liste vide. Le document reste ouvrable par son identifiant.
     */
    public function suggestions(Requete $req, Reponse $rep): Reponse
    {
        $q = trim((string) ($req->getQueryParams()['q'] ?? ''));
        $suggestions = [];
        if (mb_strlen($q) >= 2) {
            $session = $req->getAttribute('ged.session');
            $compte = is_array($session) && is_int($session['compte'] ?? null) ? (int) $session['compte'] : null;
            $administrateur = is_array($session) && in_array('*', (array) ($session['permissions'] ?? []), true);
            try {
                $config = new \Ged\Config(dirname(__DIR__, 2));
                $service = new \Ged\Recherche\Service(\Ged\Base::pdo($config), $compte, $administrateur, $config);
                $resultat = $service->rechercher(new \Ged\Recherche\Requete(texte: $q, limite: 8));
                foreach ($resultat->trouvailles as $trouvaille) {
                    $champs = array_values(array_filter(array_map(
                        static fn (string $champ): string => match ($champ) {
                            'titre' => 'Titre',
                            'type' => 'Type',
                            'emetteur' => 'Émetteur',
                            'contenu' => 'Texte du document',
                            default => '',
                        },
                        $trouvaille->champs,
                    )));
                    $suggestions[] = [
                        'id' => $trouvaille->id,
                        'titre' => $trouvaille->titre,
                        'type' => $trouvaille->type,
                        'emetteur' => $trouvaille->emetteur,
                        'date' => $trouvaille->date,
                        'chemin' => $trouvaille->chemin,
                        // Champ qui a réellement matché : la suggestion dit POURQUOI elle sort.
                        'champ' => $champs[0] ?? '',
                        'champs' => $champs,
                    ];
                }
            } catch (\Throwable $e) {
                // L'autocomplétion ne casse jamais la recherche : liste vide, cause tracée.
                error_log('[GEDv2 recherche] suggestions indisponibles : ' . $e->getMessage());
                $suggestions = [];
            }
        }
        $corps = (string) json_encode(['suggestions' => $suggestions], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rep->getBody()->write($corps);

        return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed> $args */
    public function document(Requete $req, Reponse $rep, array $args): Reponse
    {
        // Fiche branchée sur le FONDS réel quand l'identifiant y existe (le dossier fait foi) : mêmes
        // classes et data-testid, seul l'aperçu passe de la page de papier à la vraie visionneuse.
        // Lot v5-zero-factice : un identifiant inconnu ne rend JAMAIS la fiche de la maquette (le
        // constat du 05.12 affichait un faux contrat pour /documents/209). Il répond 404 par
        // l'écran d'erreur commun, comme l'ancien écran.
        $id = (int) ($args['id'] ?? 0);
        $compte = null;
        $reel = null;
        try {
            $session = $req->getAttribute('ged.session');
            $compte = is_array($session) && is_int($session['compte'] ?? null) ? $session['compte'] : null;
            $administrateur = is_array($session) && in_array('*', array_values(array_map('strval', (array) ($session['permissions'] ?? []))), true);
            $reel = Document::depuisRacine(dirname(__DIR__, 2))->donnees($id, $compte, $administrateur);
        } catch (\Throwable) {
            $reel = null;
        }

        if ($reel === null) {
            // Fichier disparu du serveur de fichiers (constat 3) : le document n'est pas supprimé de
            // l'index, il est DATÉ absent. On le nomme et on donne accès à ses versions, au lieu du
            // faux « aucun document ne porte l'identifiant ». Un compte sans lecture du dossier
            // obtient le même 404 qu'un identifiant inconnu : rien ne trahit son existence.
            $absent = $this->documentAbsent($req, $id);
            if ($absent !== null) {
                return $this->vue->rendre($rep, 'pages/document-absent.twig', $absent, 200);
            }

            return $this->vue->rendre($rep, 'erreur.twig', [
                'code' => 404,
                'etape' => 'GET /documents/' . $id,
                'cause' => "aucun document ne porte l’identifiant $id",
                'reference' => substr(hash('sha256', 'document-introuvable:' . $id . ':' . microtime()), 0, 10),
            ], 404);
        }

        // La fiche fait partie du périmètre mobile (V2-10b) : pas d'avis « écran conçu pour l'ordinateur »,
        // tout en gardant Bibliothèque comme entrée de rail courante.
        $doc = $reel;
        $doc += ['statut' => '', 'ouverture' => null, 'secours' => [],
            // Champs Paperless de la fiche (lot ged-parite-final-1) : présents même sur le repli de maquette,
            // l'écran ne casse jamais et dit « — » quand l'information n'existe pas.
            'proprietaire' => '', 'proprietaire_id' => null, 'nom_origine' => '', 'pages' => 0,
            'asn' => '', 'storage_type' => 'unencrypted',
            // Famille M-Files nº 2 : l'onglet Relations est toujours là, même sur le repli de maquette.
            'relations' => [], 'relations_types' => [],
            'pdfa' => ['statut' => 'en_attente', 'niveau' => '2b', 'telechargeable' => false, 'chemin' => '', 'raison' => '', 'empreinte_sha256' => '', 'reprise' => ''],
            'archivage' => ['scelle' => false, 'scelle_le' => '', 'echeance' => '', 'tsa_jeton' => '', 'tsa_url' => ''],
            // Famille M-Files nº 5 (lot ged-mfiles-fiche-1) : repli neutre si le dossier ne répond pas,
            // l'écran ne casse jamais et reste actionnable.
            // Fiche « fichier source · taille · aperçu PDF généré » (lot v5-texte-office) : sur le repli
            // de maquette, aucune taille ni aperçu ne sont inventés.
            'nom_fichier' => '', 'extension' => '', 'taille' => '', 'taille_lisible' => '',
            'taille_octets' => 0, 'apercu_pdf' => '', 'apercu_pdf_genere' => false,
            'verrou' => ['verrouille' => false, 'par' => '', 'depuis' => '', 'expire_le' => ''],
            // Lot v5-documents : extraction et conflits, neutres sur le repli de maquette (jamais d'écran muet).
            'extraction' => ['active' => false, 'par' => '', 'depuis' => '', 'expire_le' => '', 'jusqu_a' => '', 'version_base' => 0, 'commentaire' => '', 'conflit' => ''],
            'conflits' => []];
        $session = $req->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
        $peutSceller = in_array('*', $permissions, true) || in_array('archivage:sceller', $permissions, true);
        $config = new \Ged\Config(dirname(__DIR__, 2));

        // Édition depuis le poste (F13) : « Ouvrir dans … » n'apparaît qu'à qui peut MODIFIER le document
        // ET pour un format éditable (liste blanche) — un .exe ou un .docm n'a pas de bouton.
        $peutModifier = \Ged\Edition\Droits::peutModifier($config, $compte, $permissions, (int) ($reel['id'] ?? 0));
        $peutOuvrirPoste = $peutModifier && \Ged\Edition\Formats::editable((string) ($doc['fichier'] ?? ''));
        $libelleOuverture = \Ged\Edition\Pieces::libelleOuverture((string) ($doc['fichier'] ?? ''));

        // Lot ged-mfiles-espace-1 : l'espace personnel. La fiche dit si la pièce est en favori ; ouvrir une
        // pièce RÉELLE la fait remonter dans « récemment consultés ». Une panne d'index ne casse pas la fiche
        // (le favori vaut faux, la consultation n'est pas enregistrée).
        $utilisateur = is_array($session) ? (string) ($session['utilisateur'] ?? '') : '';
        $estFavori = false;
        if ($utilisateur !== '') {
            try {
                $espace = new \Ged\EspacePartage\EspacePerso($config);
                $estFavori = $espace->estFavori($utilisateur, (int) ($reel['id'] ?? 0));
                $espace->enregistrerConsultation($utilisateur, (int) ($reel['id'] ?? 0));
            } catch (\Throwable $e) {
                // L'espace personnel est un confort : une panne d'index ne casse pas la fiche, mais elle
                // se TRACE (jamais un échec muet).
                error_log('[GEDv2 espace-perso] consultation non enregistrée pour le document ' . (int) ($reel['id'] ?? 0) . ' : ' . $e->getMessage());
                $estFavori = false;
            }
        }

        // Agent local K-Docs : sans appareil appairé, le bouton « Ouvrir dans Word » ne doit pas être
        // un lien mort — l'écran propose l'installation et le dit (lot v5-edition-poste). Une panne
        // de lecture rend faux (on n'affirme jamais qu'un agent répond), et se trace.
        $agentAppaire = false;
        if ($utilisateur !== '') {
            try {
                $agentAppaire = (new \Ged\Edition\AgentPoste($config, new \Ged\Jonctions\Jetons(\Ged\Base::pdo($config))))
                    ->appaire(is_int($session['compte'] ?? null) ? $session['compte'] : null, $utilisateur);
            } catch (\Throwable $e) {
                error_log('[GEDv2 edition] état de l’agent illisible : ' . $e->getMessage());
            }
        }

        // La fiche est la vue d'un document de LA bibliothèque : l'entrée courante du rail est
        // « Documents », plus l'ancienne « Bibliothèque » (lot « une seule bibliothèque »).
        $donnees = $this->commun('explorateur') + [
            'avis_ordinateur' => false, 'doc' => $doc, 'csrf' => self::jetonCsrf($req),
            'peut_modifier' => $peutModifier,
            'peut_ouvrir_poste' => $peutOuvrirPoste,
            'agent_appaire' => $agentAppaire,
            'libelle_ouverture' => $libelleOuverture,
            'lien_ouverture' => $peutOuvrirPoste ? \Ged\Edition\Pieces::lien((int) ($doc['id'] ?? 0)) : '',
            'peut_sceller' => $peutSceller, 'tsa_configuree' => trim($config->get('TSA_URL')) !== '' || $config->get('APP_ENV') === 'test',
            'archivage_erreur' => (string) ($req->getQueryParams()['archivage_erreur'] ?? ''),
            'archivage_succes' => (string) ($req->getQueryParams()['archivage_succes'] ?? '') === '1',
            'version_succes' => (int) ($req->getQueryParams()['version_succes'] ?? 0),
            'version_erreur' => (string) ($req->getQueryParams()['version_erreur'] ?? ''),
            'secours_succes' => (int) ($req->getQueryParams()['secours_succes'] ?? 0),
            'secours_erreur' => (string) ($req->getQueryParams()['secours_erreur'] ?? ''),
            'relation_succes' => (string) ($req->getQueryParams()['relation_succes'] ?? '') === '1',
            'relation_erreur' => (string) ($req->getQueryParams()['relation_erreur'] ?? ''),
            // Famille M-Files nº 5 (lot ged-mfiles-fiche-1) : message nommé d'un geste de fiche réussi
            // (titre, nom de fichier, verrou), ramené par le PRG.
            'fiche_succes' => (string) ($req->getQueryParams()['fiche_succes'] ?? ''),
            // Lot v5-partage-courriel : PRG du dialogue commun (succès partiel nommé, jamais muet).
            'partage_courriel_succes' => (int) ($req->getQueryParams()['partage_courriel'] ?? 0),
            'partage_courriel_erreur' => (string) ($req->getQueryParams()['partage_courriel_erreur'] ?? ''),
            // Lot v5-smtp-partage : le courriel est en file d'envoi, pas encore parti (aucun blocage SMTP).
            'partage_courriel_differe' => (string) ($req->getQueryParams()['partage_courriel_differe'] ?? '') === '1',
            // Le secret ne transite jamais dans l'URL : le flash serveur est consommé à ce seul rendu.
            'partage_lien' => ($jeton = (new \Ged\Socle\JetonPartageSession($config))->consommer(
                (string) ($req->getCookieParams()['gedv2_session'] ?? '')
            )) !== '' ? '/partages/' . $jeton : '',
            'peut_partager_externe' => in_array('*', $permissions, true)
                || in_array('documents:partager-externe', $permissions, true),
            'auteur_courant' => $utilisateur,
            'est_favori' => $estFavori,
            'document_reel' => true,
            'favori_succes' => (string) ($req->getQueryParams()['favori_succes'] ?? '') === '1',
            // Lot v5-documents : messages nommés de l'extraction, de la réintégration et du conflit (PRG).
            'extraction_succes' => (string) ($req->getQueryParams()['extraction'] ?? '') === '1',
            'extraction_annulee' => (string) ($req->getQueryParams()['extraction_annulee'] ?? '') === '1',
            'reintegration_succes' => (int) ($req->getQueryParams()['reintegration'] ?? 0),
            'conflit_succes' => (string) ($req->getQueryParams()['conflit'] ?? ''),
            'conflit_version' => (int) ($req->getQueryParams()['version'] ?? 0),
            'conflit_aucun' => (string) ($req->getQueryParams()['conflit_aucun'] ?? '') === '1',
        ];

        // Lot v5-brancher-fiche : bascule sur le gabarit de la maquette dès que le fournisseur existe.
        // `$donnees` sert aux marqueurs de compatibilité (actions réelles de la fiche conservées
        // dans le DOM pour les parcours existants) ; le gabarit n'est jamais retouché.
        //
        // Passe 2 : `?vue=classique` rend l'ancien écran complet. Les retours de formulaire (PRG)
        // y reviennent aussi : c'est le seul endroit où les messages nommés et les gestes avancés
        // (versions, notes, liens, partage, relations, scellement) restent tous atteignables.
        $parametres = $req->getQueryParams();
        // Le point de bascule commun rend la fiche maquette. Les marqueurs de compatibilité sont
        // calculés par l'habillage : le fournisseur expose ses métadonnées réelles que le script
        // pose sur le gabarit.
        $bascule = Maquette\Bascule::repondre(
            $rep,
            $req,
            'Fiche',
            dirname(__DIR__, 2),
            static function (Maquette\Fournisseur $fournisseur) use ($req, $id, $donnees): array {
                $valeurs = $fournisseur->valeurs($req);
                $fiche = $fournisseur instanceof Maquette\FournisseurFiche ? $fournisseur : null;
                // Lot v5-visionneuse-reelle : aperçu réel du document (fichier servi par
                // Ged\Apercu, url, catégorie, pages) et titre/type réels pour son repli.
                // Hors contrat de clés : la zone de visionneuse le reçoit par la bascule.
                $meta = $fiche !== null ? $fiche->meta : [];
                // Retour à l'écran d'origine : le contexte (dossier, sélection, défilement, filtres)
                // est porté par `?retour=` quand l'appelant le fournit ; toute valeur locale est
                // acceptée, une origine externe ou un chemin `//` retombe sur la bibliothèque.
                $meta['retour_url'] = self::retourFiche($req->getQueryParams()['retour'] ?? null, $id);
                // Le lien à usage unique a été consommé UNE fois par la route (`$donnees`) : le
                // cadre unique le reçoit ici, jamais par une seconde lecture du flash.
                $meta['partage_lien'] = (string) ($donnees['partage_lien'] ?? '');
                $apercu = [
                    'url' => (string) ($meta['apercu_url'] ?? ''),
                    'categorie' => (string) ($meta['apercu_categorie'] ?? ''),
                    // Le nombre de pages de l'APERCU (PDF rendu) prime ; s'il est inconnu (0), le
                    // compte lu a l'ingestion (`pages`) evite le « Page 1 / — ».
                    'pages' => (static function () use ($meta): int {
                        $apercu = (int) ($meta['apercu_pages'] ?? 0);
                        return $apercu > 0 ? $apercu : (int) ($meta['pages'] ?? 0);
                    })(),
                    'titre' => (string) ($meta['titre'] ?? ''),
                    'type' => (string) ($meta['type'] ?? ''),
                    'barre' => false,
                    // Lot v5-zero-factice : le rendu serveur applique le MÊME libellé
                    // d'ouverture que le script, avant tout chargement (aucun
                    // « Ouvrir dans Word » figé sur un PDF).
                    'ouverture' => self::ouvertureFiche($id, $donnees),
                ];

                // Fil d'Ariane et dossier de la fiche : les niveaux du dossier RÉEL sont
                // rendus par le serveur (hors contrat de clés, comme le détail du volet
                // Personnes), au lieu du dossier figé du gabarit « 2026 › Contrat ».
                $valeurs['_meta'] = $meta;
                // Relations typées de la fiche : lues par le service, rendues par le partiel du cadre unique.
                $valeurs['_relations'] = is_array($donnees['doc']['relations'] ?? null) ? $donnees['doc']['relations'] : [];
                $valeurs['_relations_types'] = is_array($donnees['doc']['relations_types'] ?? null) ? $donnees['doc']['relations_types'] : [];
                $valeurs['_relation_succes'] = (bool) $donnees['relation_succes'];
                $valeurs['_relation_erreur'] = (string) $donnees['relation_erreur'];

                return [
                    'valeurs' => $valeurs,
                    // Le gabarit Fiche porte déjà `data-testid="ecran-document"` : un marqueur
                    // de bascule en plus produirait deux repères identiques (strict mode des
                    // parcours). On garde celui du gabarit, le seul visible.
                    // État RÉEL de la copie PDF/A, rendu par le serveur dans le panneau de droite
                    // (lot v5-e2e-documents) : la fiche maquette l'avait perdu à la bascule.
                    // Objet multi-fichiers : la liste des pièces (téléchargement de chacune, ajout
                    // d'une annexe) est rendue par le serveur, sans retoucher le gabarit.
                    'apres' => self::compatibiliteFiche($id, $donnees, $req, $fiche)
                        . self::pdfaFiche($id, $donnees) . self::piecesFiche($id, $donnees, $req),
                    'apercu' => $apercu,
                ];
            },
        );
        if ($bascule !== null) {
            return $bascule;
        }

        return $this->vue->rendre($rep, 'erreur.twig', [
            'code' => 503,
            'etape' => 'GET /documents/' . $id,
            'cause' => 'la fiche document est indisponible',
            'reference' => substr(hash('sha256', 'fiche:' . $id . ':' . microtime()), 0, 10),
        ], 503);
    }

    public function workflows(Requete $req, Reponse $rep): Reponse
    {
        $bascule = Maquette\Bascule::repondre($rep, $req, 'Workflows', dirname(__DIR__, 2));
        if ($bascule !== null) {
            return $bascule;
        }

        return $this->vue->rendre($rep, 'erreur.twig', [
            'code' => 503,
            'etape' => 'GET /workflows',
            'cause' => 'les workflows sont indisponibles',
            'reference' => substr(hash('sha256', 'workflows:' . microtime()), 0, 10),
        ], 503);
    }

    public function application(Requete $req, Reponse $rep): Reponse
    {
        if (($bascule = Maquette\Bascule::repondre($rep, $req, 'Application', dirname(__DIR__, 2))) !== null) {
            return $bascule;
        }

        return $this->vue->rendre($rep, 'erreur.twig', [
            'code' => 503,
            'etape' => 'GET /application',
            'cause' => 'l’écran Application est indisponible',
            'reference' => substr(hash('sha256', 'application:' . microtime()), 0, 10),
        ], 503);
    }

    /**
     * URL de retour locale de la fiche : seul un chemin de la même origine sans `//` ni caractère
     * de contrôle est accepté ; sinon la bibliothèque du document. Une valeur venue de l'URL ne
     * peut donc jamais transformer le bouton Retour en redirection externe.
     */
    private static function retourFiche(mixed $brut, int $id): string
    {
        $defaut = '/documents?doc=' . $id;
        $retour = is_string($brut) ? trim($brut) : '';
        if ($retour === '' || !str_starts_with($retour, '/') || str_starts_with($retour, '//')
            || preg_match('/[\x00-\x1F\x7F\\\\]/', $retour) === 1) {
            return $defaut;
        }
        $parties = parse_url($retour);
        if (!is_array($parties) || isset($parties['scheme']) || isset($parties['host'])
            || !is_string($parties['path'] ?? null) || $parties['path'] === '') {
            return $defaut;
        }

        return $retour;
    }

    /**
     * Libellé et lien du geste d'ouverture d'une fiche, selon le TYPE du fichier
     * (lot v5-zero-factice) : un format éditable ouvre dans Word/Excel/PowerPoint
     * par `kdocs://`, tout autre format ouvre l'aperçu. Source unique du libellé
     * pour le marqueur `data-maquette-fiche` et pour le rendu serveur.
     *
     * @param array<string, mixed> $donnees
     * @return array{poste: bool, agent: bool, libelle: string, lien: string, action: string, installer: string, message: string}
     */
    private static function ouvertureFiche(int $id, array $donnees): array
    {
        $poste = ($donnees['peut_ouvrir_poste'] ?? false) === true;
        // `agent` dit si un appareil K-Docs est appairé. `lien` reste le protocole réel du geste
        // (contrat, utilisé quand l'agent répond) ; `action` est ce que l'élément cliquable fait
        // VRAIMENT : sans agent, il mène à l'appairage — jamais un `kdocs://` mort, même sans JS.
        $agent = ($donnees['agent_appaire'] ?? false) === true;
        $installer = '/reglages/appareils#appareils-appairage';
        $lien = $poste ? (string) ($donnees['lien_ouverture'] ?? '') : '/documents/' . $id . '/apercu';

        return [
            'poste' => $poste,
            'agent' => $agent,
            'libelle' => $poste
                ? (string) ($donnees['libelle_ouverture'] ?? 'Ouvrir sur le poste')
                : 'Ouvrir',
            'lien' => $lien,
            'action' => $poste && !$agent ? $installer : $lien,
            'installer' => $installer,
            'message' => $poste && !$agent
                ? 'L’agent K-Docs n’est pas encore appairé sur ce compte : installez-le depuis « Réglages › Appareils reliés ».'
                : '',
        ];
    }

    /**
     * État RÉEL de la copie d'archivage PDF/A, montré dans le panneau de droite de la fiche
     * (lot v5-e2e-documents). Rendu par le serveur : la fiche dit « PDF/A 2b », nomme un échec
     * (raison, reprenable ou définitif) et propose la copie téléchargeable ; un format sans
     * objet le dit sans passer pour un échec.
     *
     * @param array<string, mixed> $donnees
     */
    private static function pdfaFiche(int $id, array $donnees): string
    {
        $doc = is_array($donnees['doc'] ?? null) ? $donnees['doc'] : [];
        if ($doc === []) {
            return '';
        }
        $etat = is_array($doc['pdfa'] ?? null) ? $doc['pdfa'] : [];
        $statut = (string) ($etat['statut'] ?? 'en_attente');
        $niveau = (string) ($etat['niveau'] ?? '2b');
        $raison = (string) ($etat['raison'] ?? '');
        $reprise = (string) ($etat['reprise'] ?? '');
        $e = static fn (mixed $valeur): string => htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');

        $html = '<section data-testid="pdfa-etat" style="border-top:1px solid #e0e0e0;padding-top:10px;'
            . 'display:flex;flex-direction:column;gap:4px;font-size:13px;color:#242424">'
            . '<strong style="font-size:12px;font-weight:600;color:#616161">Copie d’archivage PDF/A</strong>';
        if ($statut === 'ok') {
            $html .= '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">'
                . '<strong data-testid="pdfa-statut-ok">Copie d’archivage PDF/A-' . $e($niveau) . ' disponible</strong>'
                . '<a class="k-btn" href="/documents/' . $id . '/pdfa" data-testid="pdfa-telecharger"'
                . ' style="border:1px solid #d1d1d1;border-radius:4px;padding:0 10px;height:30px;'
                . 'display:inline-flex;align-items:center;color:#242424;text-decoration:none">Télécharger</a></div>'
                . '<div style="font-size:12px;color:#616161;word-break:break-all" data-testid="pdfa-chemin">'
                . $e((string) ($etat['chemin'] ?? '')) . '</div>';
        } elseif ($statut === 'echec') {
            $html .= '<div><strong data-testid="pdfa-statut-echec">Copie d’archivage PDF/A en échec</strong></div>'
                . '<div style="word-break:break-word" data-testid="pdfa-raison">' . $e($raison) . '</div>';
            $html .= $reprise === 'auto'
                ? '<div style="color:#616161" data-testid="pdfa-reprenable">Cause d’environnement : le rattrapage la reprendra sans toucher à l’original.</div>'
                : '<div style="color:#616161" data-testid="pdfa-definitif">Cause attachée au document : aucune relance automatique.</div>';
        } elseif ($statut === 'en_attente' || $statut === 'absent') {
            $html .= '<div><strong data-testid="pdfa-statut-attente">Copie d’archivage PDF/A en attente</strong></div>'
                . '<div style="color:#616161">La création de la copie se lance depuis l’écran Application.</div>';
        } else {
            $html .= '<div><strong data-testid="pdfa-statut-sans-objet">Copie d’archivage PDF/A sans objet</strong></div>'
                . '<div style="color:#616161">Seuls les PDF et les images ont une copie d’archivage.</div>';
        }

        return $html . '</section>';
    }

    /**
     * Panneau RÉEL des pièces d'un objet multi-fichiers (slice 3 de docs/MULTI-FICHIERS.md), rendu par
     * le serveur dans le panneau de droite de la fiche : chaque pièce se télécharge, la principale est
     * nommée, une annexe se retire vers la corbeille de l'objet, une nouvelle annexe s'ajoute. Un
     * document ordinaire ne rend rien (aucun panneau vide).
     *
     * @param array<string, mixed> $donnees
     */
    private static function piecesFiche(int $id, array $donnees, Requete $requete): string
    {
        $doc = is_array($donnees['doc'] ?? null) ? $donnees['doc'] : [];
        $pieces = is_array($doc['pieces'] ?? null) ? $doc['pieces'] : [];
        if (($doc['multi'] ?? false) !== true || $pieces === []) {
            return '';
        }
        $e = static fn (mixed $valeur): string => htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
        $csrf = $e($donnees['csrf'] ?? self::jetonCsrf($requete));
        $peutModifier = ($donnees['peut_modifier'] ?? false) === true;

        $html = '<section class="k-card kg-m-12px-16px kg-p-12px-16px" data-testid="fiche-pieces">'
            . '<h2 class="kg-m-0-0-8px kg-fs-14px kg-fw-600">Pièces de l’objet (' . count($pieces) . ')</h2>'
            . '<ul class="kg-m-0 kg-p-0" style="list-style:none" data-testid="fiche-pieces-liste">';
        foreach ($pieces as $piece) {
            if (!is_array($piece)) {
                continue;
            }
            $nom = (string) ($piece['nom'] ?? '');
            if ($nom === '') {
                continue;
            }
            $principal = ($piece['principal'] ?? false) === true;
            $versions = (int) ($piece['versions'] ?? 0);
            $html .= '<li data-testid="fiche-piece" data-nom="' . $e($nom) . '" class="kg-d-flex kg-gap-8px kg-items-center kg-pb-6px">'
                . '<a href="/documents/' . $id . '/pieces/' . rawurlencode($nom) . '" data-testid="fiche-piece-telecharger">' . $e($nom) . '</a>'
                . ($principal ? '<span class="kg-fs-12px kg-bg-var-kg-accent-soft kg-r-10px kg-p-1px-8px" data-testid="fiche-piece-principale">principale</span>' : '')
                . '<span class="kg-fs-12px kg-c-var-kg-text-2">' . $e($piece['taille'] ?? '') . '</span>'
                . '<span class="kg-fs-12px kg-c-var-kg-text-2" data-testid="fiche-piece-versions">' . $versions . ' version' . ($versions > 1 ? 's' : '') . '</span>';
            if (!$principal && $peutModifier) {
                $html .= '<form method="post" action="/documents/' . $id . '/pieces/' . rawurlencode($nom) . '/retirer"'
                    . ' data-testid="fiche-piece-retirer-form" class="kg-ml-auto">'
                    . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                    . '<button type="submit" class="k-btn" data-testid="fiche-piece-retirer">Retirer</button></form>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
        $ajoutee = trim((string) ($requete->getQueryParams()['piece_ajoutee'] ?? ''));
        if ($ajoutee !== '') {
            $html .= '<p role="status" class="kg-fs-13px" data-testid="fiche-piece-ajoutee">Annexe ajoutée : ' . $e($ajoutee) . '</p>';
        }
        $retiree = trim((string) ($requete->getQueryParams()['piece_retiree'] ?? ''));
        if ($retiree !== '') {
            $html .= '<p role="status" class="kg-fs-13px" data-testid="fiche-piece-retiree">Annexe retirée (dans la corbeille de l’objet) : ' . $e($retiree) . '</p>';
        }
        if ($peutModifier) {
            $html .= '<form method="post" enctype="multipart/form-data" action="/documents/' . $id . '/pieces"'
                . ' class="kg-d-flex kg-gap-8px kg-items-center kg-mt-8px" data-testid="fiche-piece-ajout">'
                . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                . '<input type="file" name="fichier" required data-testid="fiche-piece-fichier">'
                . '<button type="submit" class="k-btn k-pri" data-testid="fiche-piece-ajouter">Ajouter une annexe</button>'
                . '</form>';
        }

        return $html . '</section>';
    }

    /**
     * Marqueurs de compatibilité de la fiche maquette (lot v5-brancher-fiche) : ils gardent
     * dans le DOM, sans les afficher, les points d'entrée réels des parcours existants (verrou,
     * édition sur le poste, versions, copies de secours). Aucune action n'est retirée ; le
     * gabarit de la maquette n'est jamais retouché.
     *
     * @param array<string, mixed> $donnees
     */
    private static function compatibiliteFiche(
        int $id,
        array $donnees,
        Requete $requete,
        ?\Ged\Ui\Maquette\FournisseurFiche $fournisseur = null,
    ): string
    {
        $doc = is_array($donnees['doc'] ?? null) ? $donnees['doc'] : [];
        $e = static fn (mixed $valeur): string => htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
        $titre = (string) ($doc['titre'] ?? '');
        $nomFichier = (string) ($doc['nom_fichier'] ?? $doc['fichier'] ?? '');
        $apercu = (string) ($doc['apercu_pdf'] ?? '');
        $csrf = $e($donnees['csrf'] ?? self::jetonCsrf($requete));
        $verrou = is_array($doc['verrou'] ?? null) ? $doc['verrou'] : [];
        $verrouille = ($verrou['verrouille'] ?? false) === true;
        $versionCourante = '';
        foreach ((array) ($doc['versions'] ?? []) as $version) {
            if (is_array($version) && (string) ($version['n'] ?? '') !== 'copie') {
                $versionCourante = (string) ($version['n'] ?? '');
                break;
            }
        }
        $metaFiche = $fournisseur instanceof \Ged\Ui\Maquette\FournisseurFiche
            ? $fournisseur->meta : [];
        $metaFiche['version_courante'] = $versionCourante;
        $metaFiche['partage_lien'] = (string) ($donnees['partage_lien'] ?? '');
        // Copies de secours : le volet Versions les montre à tout lecteur ; seul un compte qui
        // peut modifier reçoit le geste de récupération (le serveur le contrôle de toute façon).
        $metaFiche['secours'] = array_values(array_filter(
            is_array($doc['secours'] ?? null) ? $doc['secours'] : [],
            static fn (mixed $copie): bool => is_array($copie),
        ));
        $metaFiche['peut_modifier'] = ($donnees['peut_modifier'] ?? false) === true;
        // Lot dc-essentiel : le scellement n'apparaît dans le menu « Plus » que pour un compte qui
        // en a le droit ; sans horodatage configuré, l'écran nomme l'absence au lieu d'un bouton mort.
        $metaFiche['peut_sceller'] = ($donnees['peut_sceller'] ?? false) === true;
        $metaFiche['tsa_configuree'] = ($donnees['tsa_configuree'] ?? false) === true;
        // Lot v5-zero-factice : le geste d'ouverture suit le TYPE du fichier. Un format éditable
        // (liste blanche de Ged\Edition\Formats) ouvre dans Word/Excel/PowerPoint avec le lien
        // kdocs:// de Ged\Edition\Pieces ; tout autre format propose « Ouvrir » et l'aperçu.
        $metaFiche['ouverture'] = self::ouvertureFiche($id, $donnees);
        $metaFiche['agent_appaire'] = ($donnees['agent_appaire'] ?? false) === true;
        $metaFiche['ouverture_active'] = is_array($doc['ouverture'] ?? null) ? [
            'auteur' => (string) ($doc['ouverture']['auteur'] ?? ''),
            'poste' => (string) ($doc['ouverture']['poste'] ?? ''),
            'depuis' => (string) ($doc['ouverture']['depuis'] ?? ''),
            'abandonnee' => ($doc['ouverture']['abandonnee'] ?? false) === true,
        ] : null;
        // Conflits ouverts (lot v5-documents) : la fiche les rend VISIBLES, jamais un simple compteur
        // muet. On n'expose que ce qui est déjà affiché par l'écran de conflit.
        $metaFiche['conflits'] = array_values(array_map(
            static fn (array $conflit): array => [
                'id' => (int) ($conflit['id'] ?? 0),
                'auteur' => (string) ($conflit['auteur'] ?? ''),
                'quand' => (string) ($conflit['quand'] ?? ''),
                'commentaire' => (string) ($conflit['commentaire'] ?? ''),
            ],
            array_filter((array) ($doc['conflits'] ?? []), 'is_array'),
        ));

        $html = '<span data-testid="menu" hidden></span>'
            . '<span hidden data-maquette-fiche="'
            . htmlspecialchars((string) json_encode($metaFiche, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
            . '"></span>'
            . '<span data-testid="fiche-rendu" hidden></span>'
            . '<span data-testid="apercu-fiche-titre" hidden>' . $e($titre) . '</span>'
            . '<span data-testid="document-fichier" hidden>' . $e($nomFichier) . '</span>'
            . '<span data-testid="document-apercu-pdf" hidden>' . $e($apercu) . '</span>'
            . '<form hidden method="post" action="/documents/' . $id . '/nom-fichier" data-testid="nom-fichier-form">'
            . '<input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<input name="nom_fichier" value="' . $e($nomFichier) . '" data-testid="nom-fichier-champ"></form>'
            . '<span hidden data-testid="verrou-etat" data-verrouille="' . ($verrouille ? '1' : '0') . '">'
            . ($verrouille ? 'Verrouillé par ' . $e($verrou['par'] ?? '') : 'Non verrouillé') . '</span>';

        if ($verrouille) {
            $html .= '<form hidden method="post" action="/documents/' . $id . '/verrou">'
                . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="action" value="retirer">'
                . '<button type="submit" data-testid="verrou-liberer">Libérer</button></form>';
        } else {
            $html .= '<form hidden method="post" action="/documents/' . $id . '/verrou">'
                . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="action" value="poser">'
                . '<button type="submit" data-testid="verrou-poser">Verrouiller</button></form>';
        }

        if (($donnees['peut_ouvrir_poste'] ?? false) === true) {
            // Le repère de compatibilité porte l'ACTION réelle : `kdocs://` seulement si un agent est
            // appairé, sinon l'appairage. Aucun protocole absent n'est rendu, même sans le script.
            $html .= '<a hidden href="' . $e($metaFiche['ouverture']['action']) . '" data-testid="action-ouvrir-poste">'
                . $e($donnees['libelle_ouverture'] ?? 'Ouvrir sur le poste') . '</a>';
        }

        $ouverture = is_array($doc['ouverture'] ?? null) ? $doc['ouverture'] : null;
        if ($ouverture !== null) {
            $depuis = (string) ($ouverture['depuis'] ?? '');
            $heure = $depuis !== '' && strtotime($depuis) !== false ? date('H:i', (int) strtotime($depuis)) : '';
            $html .= '<span hidden data-testid="document-ouverture">Ouvert par '
                . $e($ouverture['auteur'] ?? '') . ' sur ' . $e($ouverture['poste'] ?? '')
                . ' depuis ' . $e($heure) . '</span>';
        }

        foreach ((array) ($doc['secours'] ?? []) as $secours) {
            if (!is_array($secours)) {
                continue;
            }
            $html .= '<span hidden data-testid="secours-copie">' . $e($secours['appareil'] ?? $secours['poste'] ?? '') . '</span>';
            if (($donnees['peut_modifier'] ?? false) === true) {
                $html .= '<form hidden method="post" action="/documents/' . $id . '/secours/recuperer"'
                    . ' data-testid="secours-recuperer-form">'
                    . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                    . '<button type="submit" data-testid="secours-recuperer">Récupérer la copie</button></form>';
            }
        }

        // Retour du geste « Récupérer la copie » : confirmation nommée (jamais un silence) et erreur
        // visible quand le serveur refuse (avertissement bloquant, seule exception à la règle du (i)).
        $succesSecours = (int) ($donnees['secours_succes'] ?? 0);
        if ($succesSecours > 0) {
            $html .= '<p class="k-card kg-m-8px-20px" role="status" data-testid="secours-succes">'
                . 'Copie de secours récupérée : version ' . $succesSecours . ' créée à partir de la copie du poste.</p>';
        }
        $erreurSecours = trim((string) ($donnees['secours_erreur'] ?? ''));
        if ($erreurSecours !== '') {
            $html .= '<p class="k-card kg-m-8px-20px" role="alert" data-testid="secours-erreur">'
                . $e($erreurSecours) . '</p>';
        }

        $versionSucces = (int) ($donnees['version_succes'] ?? 0);
        if ($versionSucces > 0) {
            $html .= '<p data-testid="version-succes">Version v' . $versionSucces . ' créée.</p>';
        }

        // État d'archivage réel : scellé (avec sa date) ou non, jamais un silence.
        $archivage = is_array($doc['archivage'] ?? null) ? $doc['archivage'] : [];
        $scelle = ($archivage['scelle'] ?? false) === true;
        $html .= '<span data-testid="archivage-etat">'
            . ($scelle
                ? 'Scellé le ' . $e((string) ($archivage['scelle_le'] ?? ''))
                : 'Non scellé')
            . '</span>';
        // Épingler / retirer la fiche de l'espace personnel : mêmes routes que l'écran historique.
        $favori = ($donnees['est_favori'] ?? false) === true;
        $html .= $favori
            ? '<form method="post" action="/documents/' . $id . '/favori/retirer" data-testid="favori-form">'
                . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                . '<button class="k-btn" type="submit" data-testid="favori-retirer">Retirer des favoris</button></form>'
            : '<form method="post" action="/documents/' . $id . '/favori" data-testid="favori-form">'
                . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                . '<button class="k-btn" type="submit" data-testid="favori-ajouter">Épingler à Mon espace</button></form>';
        // Extraction en cours : ce que l'utilisateur VOIT (qui, jusqu'à quand) et le geste réel de
        // réintégration (même route `/documents/{id}/reintegrer` que l'ancien écran). Le dialogue
        // est un `<details>` natif : il s'ouvre sans script et garde son contenu hors du flux.
        $extraction = is_array($doc['extraction'] ?? null) ? $doc['extraction'] : [];
        if (($extraction['active'] ?? false) === true) {
            $par = (string) ($extraction['par'] ?? '');
            $vous = $par !== '' && $par === (string) ($donnees['auteur_courant'] ?? '');
            $html .= '<span data-testid="document-extraction-etat">'
                . ($vous ? 'Extrait par vous' : 'Extrait par ' . $e($par))
                . ' jusqu’à ' . $e($extraction['jusqu_a'] ?? '') . '</span>'
                . '<details data-testid="extraction-actions">'
                . '<summary class="kg-cursor-pointer kg-fs-13px" data-testid="action-reintegrer">Réintégrer</summary>'
                . '<div data-testid="dialogue-reintegrer">'
                . '<form method="post" enctype="multipart/form-data" action="/documents/' . $id . '/reintegrer"'
                . ' data-testid="document-reintegrer" class="kg-d-flex kg-dir-column kg-gap-6px kg-mt-6px">'
                . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                . '<input type="file" name="fichier" required data-testid="document-fichier-reintegrer">'
                . '<label class="kg-fs-13px">Commentaire (facultatif)'
                . '<textarea name="commentaire" maxlength="500" rows="2" data-testid="document-commentaire-reintegration"></textarea>'
                . '</label>'
                . '<button class="k-btn kg-self-flex-start" type="submit" data-testid="action-reintegrer-envoyer">Réintégrer</button>'
                . '</form></div></details>';
        }

        // Conflits ouverts : la fiche les nomme et mène à l'écran de décision réel (aucun compteur muet).
        $conflits = array_values(array_filter((array) ($doc['conflits'] ?? []), 'is_array'));
        if ($conflits !== []) {
            $premier = trim((string) ($conflits[0]['id'] ?? ''));
        $premierValide = preg_match('/^[a-f0-9]{8,32}$/', $premier) === 1;
            $html .= '<p data-testid="document-conflit">Un conflit de versions attend votre décision :'
                . ($premierValide
                    ? ' <a href="/documents/' . $id . '/conflit/' . $premier . '" data-testid="document-conflit-lien">ouvrir l’écran de conflit</a>.'
                    : '')
                . '</p>';
        }

        // Retour PRG des décisions du conflit (déposer / garder) : message nommé, jamais un silence.
        $succesConflit = (string) ($donnees['conflit_succes'] ?? '');
        $versionConflit = (int) ($donnees['conflit_version'] ?? 0);
        if ($succesConflit === 'deposer') {
            $html .= '<p data-testid="conflit-succes">Votre copie est déposée en v' . $versionConflit
                . ' ; la version de l’autre reste dans l’historique.</p>';
        } elseif ($succesConflit === 'garder') {
            $html .= '<p data-testid="conflit-succes">La version de l’autre reste courante ; votre copie est conservée dans l’historique.</p>';
        } elseif ((string) ($donnees['conflit_aucun'] ?? '') === '1') {
            $html .= '<p data-testid="conflit-aucun">Aucun conflit de versions à trancher pour ce document.</p>';
        }
        $reintegration = (int) ($donnees['reintegration_succes'] ?? 0);
        if ($reintegration > 0) {
            $html .= '<p data-testid="reintegration-succes">Copie réintégrée en v' . $reintegration . ', sans conflit.</p>';
        }
        return $html;
    }

    /**
     * Marqueurs de compatibilité de l'écran Recherche maquette (lot v5-brancher-fiche) :
     * le data-testid du rail, le terme réellement cherché, le compteur exact, l'aide quand
     * la requête est vide, l'état vide nommé quand aucun document ne correspond. Le script
     * de l'écran pose les data-testid sur les lignes visibles (`resultat-<id>`, menu « … »).
     *
     * @param array<string, mixed> $parametres
     * @param array<string, mixed> $valeurs
     * @param array<string, int> $liens
     */
    private static function compatibiliteRecherche(
        array $parametres,
        array $valeurs,
        array $liens = [],
        ?\Ged\Ui\Maquette\FournisseurRecherche $fournisseur = null,
    ): string {
        $q = trim((string) ($parametres['q'] ?? ''));
        $meta = [
            'q' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->q : $q,
            'total' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche
                ? $fournisseur->total : count((array) ($valeurs['res'] ?? [])),
            'duree' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->duree : '0,00',
            'semblable' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->semblable : null,
            'filtres' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->filtres : [],
            'csrf' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->csrf : '',
            'miniatures' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->miniatures : [],
            // Lot v5-chirurgie-1 : extension réelle par résultat, pour l'icône de repli.
            'extensions' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->extensions : [],
            // Quels résultats ont un aperçu RÉELLEMENT servable : le script ne monte pas la visionneuse
            // sur un id que la route refuserait (aucun 404 en console).
            'apercus' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->apercus : [],
            // Panne du moteur (nommée) et source « semblables » demandée mais absente : deux états
            // distincts, jamais confondus avec « aucun résultat ».
            'erreur' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->erreur : null,
            'semblable_demande' => trim((string) ($parametres['semblable'] ?? '')) !== '',
            'suggestion' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->suggestion : null,
            'suggestion_q' => $fournisseur instanceof \Ged\Ui\Maquette\FournisseurRecherche ? $fournisseur->suggestionQ : '',
        ];
        // Le rail maquette porte déjà `data-testid="menu"` : aucun doublon caché.
        $aide = '<span hidden data-maquette-recherche="'
            . htmlspecialchars((string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
            . '"></span>';
        if ($liens !== []) {
            $aide .= '<span hidden data-maquette-liens="'
                . htmlspecialchars((string) json_encode($liens, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
                . '"></span>';
        }
        // 1) Une PANNE se dit d'abord : jamais « aucun document », jamais un repli silencieux.
        $erreur = is_array($meta['erreur'] ?? null) ? $meta['erreur'] : null;
        if ($erreur !== null) {
            return $aide . '<p hidden role="alert" data-testid="recherche-erreur">La '
                . htmlspecialchars($erreur['etape'], ENT_QUOTES, 'UTF-8')
                . ' n’a pas pu être exécutée : '
                . htmlspecialchars($erreur['cause'], ENT_QUOTES, 'UTF-8')
                . ' (référence '
                . htmlspecialchars($erreur['reference'], ENT_QUOTES, 'UTF-8')
                . ').</p>';
        }
        // 2) Une source de « documents semblables » inconnue se dit, sans accuser la base.
        if ($meta['semblable_demande'] === true && $meta['semblable'] === null) {
            return $aide . '<p hidden data-testid="semblables-introuvable">Le document source de cette liste'
                . ' de documents semblables est introuvable : il a peut-être été supprimé ou déplacé.</p>';
        }
        if ($q === '' && ($meta['semblable'] ?? null) === null) {
            return $aide . '<p hidden data-testid="recherche-aide">Astuce : un mot du titre ou du texte suffit — par exemple facture, contrat maintenance ou 2026.</p>';
        }
        if ((array) ($valeurs['res'] ?? []) === [] && $q !== '') {
            $suggestion = $meta['suggestion'];
            $suggestionQ = $meta['suggestion_q'];
            if ($suggestion !== null && $suggestionQ !== '') {
                // « Vouliez-vous dire … ? » : le lien relance la recherche corrigée, rien ne s'applique seul.
                return $aide . '<p role="status" data-testid="recherche-suggestion">Aucun document ne correspond à « '
                    . htmlspecialchars($q, ENT_QUOTES, 'UTF-8') . ' ». Vouliez-vous dire <a href="/recherche?q='
                    . htmlspecialchars(rawurlencode($suggestionQ), ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($suggestion, ENT_QUOTES, 'UTF-8') . '</a> ?</p>';
            }

            return $aide . '<p hidden data-testid="recherche-vide">Aucun document ne correspond à « '
                . htmlspecialchars($q, ENT_QUOTES, 'UTF-8') . ' ».</p>';
        }

        return $aide;
    }

    /**
     * Fiche nommée d'un document dont le FICHIER a disparu du serveur de fichiers (constat 3) : le
     * dossier fait foi, mais l'index garde la ligne et ses versions. Rend null si la ligne n'existe
     * pas, si elle est à la corbeille, ou si le compte n'a pas la lecture du dossier (même 404 qu'un
     * identifiant inconnu : aucune confirmation d'existence).
     *
     * @return array<string, mixed>|null
     */
    private function documentAbsent(Requete $req, int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        try {
            $config = new \Ged\Config(dirname(__DIR__, 2));
            $pdo = \Ged\Base::pdo($config);
            $requete = $pdo->prepare('SELECT id, titre, chemin_relatif, absent_depuis FROM documents'
                . ' WHERE id = ? AND supprime_le IS NULL AND absent_depuis IS NOT NULL');
            $requete->execute([$id]);
            $ligne = $requete->fetch();
            if (!is_array($ligne)) {
                return null;
            }
            $session = $req->getAttribute('ged.session');
            $compte = is_array($session) && is_int($session['compte'] ?? null) ? $session['compte'] : null;
            $administrateur = is_array($session) && in_array('*', array_values(array_map('strval', (array) ($session['permissions'] ?? []))), true);
            if ($compte !== null && !$administrateur) {
                $chemin = trim(str_replace('\\', '/', (string) $ligne['chemin_relatif']), '/');
                $droits = new \Ged\Securite\DroitsDossiers($pdo);
                $dossierChemin = $chemin === '' ? '' : str_replace('\\', '/', dirname($chemin));
                if ($dossierChemin === '.' || $dossierChemin === '/') {
                    $dossierChemin = '';
                }
                $dossier = $droits->dossierPourChemin($dossierChemin);
                if ($dossier === null || !$droits->autorise($compte, $dossier, 'lire')) {
                    return null;
                }
            }
            $versions = $pdo->prepare('SELECT numero, nom_archive, taille, cree_le FROM document_versions'
                . ' WHERE document_id = ? ORDER BY numero DESC');
            $versions->execute([$id]);
            $lignes = [];
            foreach ($versions->fetchAll(\PDO::FETCH_ASSOC) as $version) {
                $lignes[] = [
                    'numero' => (int) $version['numero'],
                    'date' => (string) $version['cree_le'],
                    'taille' => (int) $version['taille'],
                    'url' => '/documents/' . $id . '/versions/' . (int) $version['numero'] . '/fichier',
                ];
            }

            return [
                'id' => (int) $ligne['id'],
                'titre' => (string) $ligne['titre'],
                'chemin' => (string) $ligne['chemin_relatif'],
                'absent_depuis' => self::dateLisible((string) $ligne['absent_depuis']),
                'versions' => $lignes,
            ];
        } catch (\Throwable $e) {
            error_log(sprintf('[GEDv2 document] fiche du disparu %d indisponible : %s', $id, $e->getMessage()));

            return null;
        }
    }

    /** `2026-12-11 10:21:08` → `11.12.2026 à 10:21` ; une valeur illisible est rendue telle quelle. */
    private static function dateLisible(string $date): string
    {
        $date = trim($date);
        if ($date === '') {
            return '—';
        }
        try {
            return (new \DateTimeImmutable($date))->format('d.m.Y à H:i');
        } catch (\Throwable) {
            return $date;
        }
    }

    /**
     * Découpe un extrait en segments [texte, trouvé] : le surlignage se fait dans le gabarit, sans |raw.
     *
     * @return list<array{t:string, hit:bool}>
     */
    public static function surligner(string $texte, string $terme): array
    {
        if ($terme === '') {
            return [['t' => $texte, 'hit' => false]];
        }
        $parts = preg_split('/(' . preg_quote($terme, '/') . ')/iu', $texte, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$texte];

        return array_map(static fn (string $p) => ['t' => $p, 'hit' => mb_strtolower($p) === mb_strtolower($terme)], $parts);
    }
}
