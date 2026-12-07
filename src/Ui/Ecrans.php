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
        // Point de bascule commun. Le sondage JSON `?etat=1` et la visionneuse d'édition (`?edition`)
        // ne sont pas des écrans : ils gardent leur route historique, sans passer par le gabarit.
        $parametresBascule = $req->getQueryParams();
        if (!isset($parametresBascule['etat']) && !isset($parametresBascule['edition'])
            && ($bascule = Maquette\Bascule::repondre($rep, $req, 'ATraiter', dirname(__DIR__, 2))) !== null) {
            return $bascule;
        }
        // Branchement réel : bilan du fonds + file des documents `a_controler` + proposition du Classeur.
        // Le gabarit reste le contrat visuel (mêmes classes, mêmes data-testid, même disposition) ; le
        // jeton CSRF du formulaire vient de la session courante.
        if (class_exists(ATraiter::class)) {
            $csrf = self::jetonCsrf($req);
            $session = $req->getAttribute('ged.session');
            $compte = is_array($session) && is_int($session['compte'] ?? null) ? $session['compte'] : null;
            $administrateur = is_array($session) && in_array('*', (array) ($session['permissions'] ?? []), true);
            $ecran = ATraiter::depuisRacine(dirname(__DIR__, 2), $compte, $administrateur);
            $parametres = $req->getQueryParams();

            // Sondage léger de l'écran (`?etat=1`) : des compteurs JSON, la page n'est jamais rechargée.
            if (isset($parametres['etat'])) {
                $corps = json_encode($ecran->etat(), JSON_UNESCAPED_UNICODE);
                $rep->getBody()->write($corps === false ? '{}' : $corps);

                return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')
                    ->withHeader('Cache-Control', 'no-store');
            }
            $donnees = $ecran->donnees($parametres, $csrf);
            // Visionneuse d'édition (`?edition`) : la barre de la pièce courante reçoit le menu
            // « Éditer » (rotation, scission, fusion, retrait, annulation) avec le même CSRF et
            // les pièces du lot. La route historique reste servie, la bascule est ignorée.
            if (isset($parametres['edition']) && (int) ($donnees['courant']['id'] ?? 0) > 0) {
                $donnees['edition'] = [
                    'id' => (int) $donnees['courant']['id'],
                    'csrf' => $csrf,
                    'fusion' => is_array($donnees['fusion'] ?? null) ? $donnees['fusion'] : [],
                ];
            }

            return $this->vue->rendre($rep, 'ecrans/a-traiter.twig', $donnees + $this->commun('a-traiter'));
        }

        $file = Maquette::aTraiter();
        $choisi = (int) ($req->getQueryParams()['doc'] ?? $file[0]['id']);
        $courant = $file[0];
        foreach ($file as $p) {
            if ($p['id'] === $choisi) {
                $courant = $p;
            }
        }

        return $this->vue->rendre($rep, 'ecrans/a-traiter.twig', $this->commun('a-traiter') + ['file' => $file, 'courant' => $courant]);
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
        // Le point de bascule commun rend le gabarit transposé. `?vue=classique` garde l'ancien
        // écran complet (filtres à formulaire, tri, enregistrement de vue) ; les marqueurs de
        // compatibilité conservent les data-testid des parcours existants.
        $parametres = $req->getQueryParams();
        $classique = (string) ($parametres['vue'] ?? '') === 'classique';
        $bascule = Maquette\Bascule::repondre(
            $rep,
            $req,
            'Recherche',
            dirname(__DIR__, 2),
            static function (Maquette\Fournisseur $fournisseur) use ($req, $parametres, $classique): array|false {
                if ($classique) {
                    return false;
                }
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
        // Le secteur Recherche branche ses vrais résultats (source : le fonds) ; le gabarit et son
        // système visuel restent le contrat. Point de branchement minimal, sans toucher au Kernel.
        if (class_exists(\Ged\Recherche\Ecran::class)) {
            $session = $req->getAttribute('ged.session');
            $compte = is_array($session) && is_int($session['compte'] ?? null) ? $session['compte'] : null;
            $administrateur = is_array($session) && in_array('*', (array) ($session['permissions'] ?? []), true);
            $donnees = \Ged\Recherche\Ecran::depuisRacine(null, $compte, $administrateur)->donnees($req->getQueryParams(), self::jetonCsrf($req));
            // V2-10c / V2-10d / V2-10e : on ne montre pas un extrait OCR illisible. Un extrait qui
            // mélange bruit et texte est rogné (tête ET queue) au passage propre ; la fenêtre retenue
            // contient le premier terme trouvé ; un extrait court majoritairement bruité est écarté.
            // Le titre, le type, l'émetteur et la date restent affichés.
            foreach ($donnees['resultats'] as &$resultat) {
                $resultat['extraits'] = ExtraitsLisibles::retenir((array) ($resultat['extraits'] ?? []));
            }
            unset($resultat);

            // Chemin du dossier dans chaque résultat : les listes SharePoint montrent OÙ vit le
            // document, pas seulement son titre. Une seule requête bornée aux identifiants affichés ;
            // une base indisponible laisse le champ vide (l'écran reste lisible, jamais un 500).
            $chemins = self::cheminsResultats($donnees['resultats']);
            foreach ($donnees['resultats'] as &$resultat) {
                $chemin = $chemins[(int) ($resultat['id'] ?? 0)] ?? '';
                $resultat['chemin'] = $chemin;
                $resultat['dossier'] = str_contains($chemin, '/') ? dirname($chemin) : '';
            }
            unset($resultat);

            // Composition SharePoint : le tri choisi dans la barre de filtres, et le nombre
            // d'occurrences du terme lues dans les segments réellement rendus (jamais un chiffre
            // codé en dur). Le tri ne change pas le périmètre ni le total.
            $tri = self::triRecherche($req->getQueryParams());
            $donnees['resultats'] = self::preparerResultats($donnees['resultats'], $tri);
            $donnees['tri'] = $tri;

            return $this->vue->rendre($rep, 'ecrans/recherche.twig',
                $this->commun('recherche') + $donnees);
        }

        // Repli de démonstration (aucune donnée réelle) : même forme de données pour le même gabarit.
        $q = trim((string) ($req->getQueryParams()['q'] ?? ''));
        $terme = $q !== '' ? $q : 'maintenance';
        $resultats = array_map(static fn (array $r): array => [
            'id' => $r['id'], 'titre' => $r['titre'], 'type' => $r['type'], 'emetteur' => null,
            'date' => $r['date'], 'montant' => null,
            'segments' => self::surligner($r['extrait'], $terme),
            'titre_segments' => [['t' => $r['titre'], 'hit' => false]],
            'extraits' => [self::surligner($r['extrait'], $terme)],
            'pertinence' => 0.0,
        ], Maquette::resultats($q));
        $tri = self::triRecherche($req->getQueryParams());
        $resultats = self::preparerResultats($resultats, $tri);

        return $this->vue->rendre($rep, 'ecrans/recherche.twig', $this->commun('recherche') + [
            'q' => $q, 'resultats' => $resultats, 'total' => count($resultats), 'duree' => '0,08', 'mode' => 'demo',
            'erreur' => null, 'filtres_actifs' => false, 'types_filtre' => [],
            'filtres' => ['type' => null, 'emetteur' => null, 'date_debut' => null, 'date_fin' => null,
                'montant_min' => null, 'montant_max' => null,
                'dossier' => null, 'etiquette' => null, 'statut' => null], 'csrf' => self::jetonCsrf($req),
            'tri' => $tri,
        ]);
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

        // Lot v5-brancher-fiche : bascule sur le gabarit transposé dès que le fournisseur existe.
        // `$donnees` sert aux marqueurs de compatibilité (actions réelles de la fiche conservées
        // dans le DOM pour les parcours existants) ; le gabarit généré n'est jamais retouché.
        //
        // Passe 2 : `?vue=classique` rend l'ancien écran complet. Les retours de formulaire (PRG)
        // y reviennent aussi : c'est le seul endroit où les messages nommés et les gestes avancés
        // (versions, notes, liens, partage, relations, scellement) restent tous atteignables.
        $parametres = $req->getQueryParams();
        $classique = (string) ($parametres['vue'] ?? '') === 'classique';
        foreach ([
            'partage_succes', 'partage_courriel', 'partage_courriel_erreur', 'partage_externe',
            'version_succes', 'version_erreur', 'archivage_succes', 'archivage_erreur',
            'secours_succes', 'secours_erreur', 'fiche_succes', 'extraction', 'extraction_annulee',
            'reintegration', 'conflit', 'conflit_aucun', 'relation_succes', 'relation_erreur',
            'note_succes', 'lien_succes', 'favori_succes',
        ] as $retour) {
            if (array_key_exists($retour, $parametres)) {
                $classique = true;
                break;
            }
        }
        // Le point de bascule commun rend la fiche transposée ; `?vue=classique` et les retours de
        // formulaire (PRG) gardent l'ancien écran. Les marqueurs de compatibilité sont calculés par
        // l'habillage : le fournisseur expose ses métadonnées réelles que le script pose sur le gabarit.
        $bascule = Maquette\Bascule::repondre(
            $rep,
            $req,
            'Fiche',
            dirname(__DIR__, 2),
            static function (Maquette\Fournisseur $fournisseur) use ($req, $id, $donnees, $classique): array|false {
                if ($classique) {
                    return false;
                }
                $valeurs = $fournisseur->valeurs($req);
                $fiche = $fournisseur instanceof Maquette\FournisseurFiche ? $fournisseur : null;
                // Lot v5-visionneuse-reelle : aperçu réel du document (fichier servi par
                // Ged\Apercu, url, catégorie, pages) et titre/type réels pour son repli.
                // Hors contrat de clés : la zone de visionneuse le reçoit par la bascule.
                $meta = $fiche !== null ? $fiche->meta : [];
                $apercu = [
                    'url' => (string) ($meta['apercu_url'] ?? ''),
                    'categorie' => (string) ($meta['apercu_categorie'] ?? ''),
                    'pages' => (int) ($meta['apercu_pages'] ?? ($meta['pages'] ?? 0)),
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

                return [
                    'valeurs' => $valeurs,
                    // Le gabarit Fiche porte déjà `data-testid="ecran-document"` : un marqueur
                    // de bascule en plus produirait deux repères identiques (strict mode des
                    // parcours). On garde celui du gabarit, le seul visible.
                    'avant' => self::compatibiliteFiche($id, $donnees, $req, $fiche),
                    // État RÉEL de la copie PDF/A, rendu par le serveur dans le panneau de droite
                    // (lot v5-e2e-documents) : la fiche transposée l'avait perdu à la bascule.
                    'apres' => self::pdfaFiche($id, $donnees),
                    'apercu' => $apercu,
                ];
            },
        );
        if ($bascule !== null) {
            return $bascule;
        }

        return $this->vue->rendre($rep, 'ecrans/document.twig', $donnees);
    }

    public function workflows(Requete $req, Reponse $rep): Reponse
    {
        // Point de bascule commun (lot v5-socle-bascule) : dès qu'un fournisseur « Workflows » existe,
        // /workflows rend le gabarit transposé (tâches, circuits, suivi réels). L'ancien écran — éditeur,
        // catalogue, administration, installation de gabarits et journal — reste servi par `?classique=1` :
        // l'habillage refuse alors la bascule.
        $parametres = $req->getQueryParams();
        $classique = (string) ($parametres['classique'] ?? '') === '1';
        $bascule = Maquette\Bascule::repondre(
            $rep,
            $req,
            'Workflows',
            dirname(__DIR__, 2),
            static fn (Maquette\Fournisseur $fournisseur): array|false => $classique ? false : [],
        );
        if ($bascule !== null) {
            return $bascule;
        }
        // Le secteur Workflows branche ses vraies règles et ses circuits ; le gabarit reste le contrat visuel.
        // Branchement minimal, comme pour /recherche : aucune donnée réelle, repli de maquette conservé.
        $session = $req->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
        // « Réinstaller le gabarit » est un acte d'administration (recette rc2).
        $administrateur = in_array('*', $permissions, true) || in_array('application:administrer', $permissions, true);
        if (class_exists(\Ged\Workflows\Ecran::class)) {
            $donnees = \Ged\Workflows\Ecran::depuisRacine()->donnees($req->getQueryParams());
            $donnees['csrf'] = self::jetonCsrf($req);
            $donnees['administrateur'] = $administrateur;

            return $this->vue->rendre($rep, 'ecrans/workflows.twig', $this->commun('workflows') + $donnees);
        }

        return $this->vue->rendre($rep, 'ecrans/workflows.twig', $this->commun('workflows') + [
            'installe' => false, 'regles' => [], 'circuits' => [], 'gabarits' => [],
            'documents' => [], 'journal' => [], 'declencheurs' => [], 'a_porter' => [], 'csrf' => '',
            'administrateur' => $administrateur,
        ]);
    }

    public function application(Requete $req, Reponse $rep): Reponse
    {
        // Lot v5-brancher-reste : `?classique=1` garde l'écran complet (sections de
        // configuration, reconstruction, PDF/A) ; la bascule est le défaut.
        if ((string) ($req->getQueryParams()['classique'] ?? '') !== '1'
            && ($bascule = Maquette\Bascule::repondre($rep, $req, 'Application', dirname(__DIR__, 2))) !== null) {
            return $bascule;
        }
        // L'écran ne montre que la configuration et l'état RÉELS (jamais une valeur de maquette) : les
        // données viennent du provider dédié, le gabarit reste le contrat visuel.
        $donnees = Application::depuisRacine(dirname(__DIR__, 2))->donnees();
        // Lot v5-sauvegarde : l'issue d'un geste (sauvegarde, restauration) revient à l'écran par
        // un paramètre nommé, jamais par une page d'erreur muette.
        $parametres = $req->getQueryParams();
        $donnees['sauvegarde_flash'] = isset($parametres['sauvegarde']) ? [
            'etat' => (string) $parametres['sauvegarde'],
            'message' => (string) ($parametres['message'] ?? ''),
        ] : null;

        return $this->vue->rendre($rep, 'ecrans/application.twig', $this->commun('application') + $donnees + [
            'csrf' => self::jetonCsrf($req),
        ]);
    }

    /**
     * Chemin relatif actuel de chaque résultat, borné aux identifiants affichés (au plus une page).
     * Chaque identifiant est lu par sa clé primaire avec le MÊME ordre préparé : aucune valeur n'est
     * concaténée dans le SQL (garde `AccesBaseUnique`), et le parcours reste proportionnel à la page,
     * pas au fonds.
     * Le dossier fait foi : le chemin vient de l'index reconstructible du Socle, jamais d'une
     * déduction depuis le titre. Une base indisponible rend un tableau vide (aucun écran muet).
     *
     * @param list<array<string, mixed>> $resultats
     * @return array<int, string> identifiant du document => chemin relatif
     */
    private static function cheminsResultats(array $resultats): array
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
            $pdo = \Ged\Base::pdo(new \Ged\Config(dirname(__DIR__, 2)));
            $requete = $pdo->prepare('SELECT id, chemin_relatif FROM documents WHERE id = ?');
            $chemins = [];
            foreach ($ids as $id) {
                $requete->execute([$id]);
                $ligne = $requete->fetch(\PDO::FETCH_ASSOC);
                if (is_array($ligne)) {
                    $chemins[(int) $ligne['id']] = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
                }
                $requete->closeCursor();
            }

            return $chemins;
        } catch (\Throwable $erreur) {
            // L'écran reste lisible sans le chemin : la panne est TRACÉE, jamais silencieuse.
            error_log('[GEDv2 recherche] chemins des résultats indisponibles : ' . $erreur->getMessage());

            return [];
        }
    }

    /**
     * Tri d'affichage de la liste : `pertinence` (ordre du moteur), `date` ou `titre`. Une valeur
     * inconnue retombe sur la pertinence, sans erreur.
     *
     * @param array<string, mixed> $parametres
     */
    private static function triRecherche(array $parametres): string
    {
        $tri = (string) ($parametres['tri'] ?? 'pertinence');

        return in_array($tri, ['pertinence', 'date', 'titre'], true) ? $tri : 'pertinence';
    }

    /**
     * Ajoute à chaque résultat le nombre d'occurrences du terme réellement surligné et applique le tri
     * demandé. L'occurrence est lue dans les segments rendus : aucun compteur inventé.
     *
     * @param list<array<string, mixed>> $resultats
     * @return list<array<string, mixed>>
     */
    private static function preparerResultats(array $resultats, string $tri): array
    {
        foreach ($resultats as &$resultat) {
            $occurrences = 0;
            foreach ([$resultat['titre_segments'] ?? [], ...($resultat['extraits'] ?? [])] as $segments) {
                foreach ((array) $segments as $segment) {
                    if (is_array($segment) && ($segment['hit'] ?? false) === true) {
                        ++$occurrences;
                    }
                }
            }
            $resultat['occurrences'] = $occurrences;
        }
        unset($resultat);

        if ($tri === 'date') {
            usort($resultats, static fn (array $a, array $b): int => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));
        } elseif ($tri === 'titre') {
            usort($resultats, static fn (array $a, array $b): int => strcasecmp((string) ($a['titre'] ?? ''), (string) ($b['titre'] ?? '')));
        }

        return $resultats;
    }

    /**
     * Libellé et lien du geste d'ouverture d'une fiche, selon le TYPE du fichier
     * (lot v5-zero-factice) : un format éditable ouvre dans Word/Excel/PowerPoint
     * par `kdocs://`, tout autre format ouvre l'aperçu. Source unique du libellé
     * pour le marqueur `data-maquette-fiche` et pour le rendu serveur.
     *
     * @param array<string, mixed> $donnees
     * @return array{poste: bool, agent: bool, libelle: string, lien: string, installer: string, message: string}
     */
    private static function ouvertureFiche(int $id, array $donnees): array
    {
        $poste = ($donnees['peut_ouvrir_poste'] ?? false) === true;
        // `agent` dit si un appareil K-Docs est appairé ; sans lui, le bouton n'est pas un lien mort :
        // le script affiche l'offre d'installation au clic (l'écran Appareils reliés).
        $agent = ($donnees['agent_appaire'] ?? false) === true;

        return [
            'poste' => $poste,
            'agent' => $agent,
            'libelle' => $poste
                ? (string) ($donnees['libelle_ouverture'] ?? 'Ouvrir sur le poste')
                : 'Ouvrir',
            'lien' => $poste
                ? (string) ($donnees['lien_ouverture'] ?? '')
                : '/documents/' . $id . '/apercu',
            'installer' => '/reglages/appareils#appareils-appairage',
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
                . '<div style="color:#616161">Le rattrapage la produira depuis l’écran Application.</div>';
        } else {
            $html .= '<div><strong data-testid="pdfa-statut-sans-objet">Copie d’archivage PDF/A sans objet</strong></div>'
                . '<div style="color:#616161">Seuls les PDF et les images ont une copie d’archivage.</div>';
        }

        return $html . '</section>';
    }

    /**
     * Marqueurs de compatibilité de la fiche transposée (lot v5-brancher-fiche) : ils gardent
     * dans le DOM, sans les afficher, les points d'entrée réels des parcours existants (verrou,
     * édition sur le poste, versions, copies de secours). Aucune action n'est retirée ; le
     * gabarit généré de la maquette n'est jamais retouché.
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
        // Copies de secours : le volet Versions les montre à tout lecteur ; seul un compte qui
        // peut modifier reçoit le geste de récupération (le serveur le contrôle de toute façon).
        $metaFiche['secours'] = array_values(array_filter(
            is_array($doc['secours'] ?? null) ? $doc['secours'] : [],
            static fn (mixed $copie): bool => is_array($copie),
        ));
        $metaFiche['peut_modifier'] = ($donnees['peut_modifier'] ?? false) === true;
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
            . '<form hidden method="post" action="/documents/' . $id . '/titre" data-testid="titre-objet-form">'
            . '<input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<input name="titre" value="' . $e($titre) . '" data-testid="titre-objet-champ"></form>'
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
            $html .= '<a hidden href="' . $e($donnees['lien_ouverture'] ?? '') . '" data-testid="action-ouvrir-poste">'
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

        return $html;
    }

    /**
     * Marqueurs de compatibilité de l'écran Recherche transposé (lot v5-brancher-fiche) :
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
        ];
        // Le rail transposé porte déjà `data-testid="menu"` : aucun doublon caché.
        $aide = '<span hidden data-maquette-recherche="'
            . htmlspecialchars((string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
            . '"></span>';
        if ($liens !== []) {
            $aide .= '<span hidden data-maquette-liens="'
                . htmlspecialchars((string) json_encode($liens, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
                . '"></span>';
        }
        if ($q === '' && ($meta['semblable'] ?? null) === null) {
            return $aide . '<p hidden data-testid="recherche-aide">Astuce : un mot du titre ou du texte suffit — par exemple facture, contrat maintenance ou 2026.</p>';
        }
        if ((array) ($valeurs['res'] ?? []) === [] && $q !== '') {
            return $aide . '<p hidden data-testid="recherche-vide">Aucun document ne correspond à « '
                . htmlspecialchars($q, ENT_QUOTES, 'UTF-8') . ' ».</p>';
        }

        return $aide;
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
