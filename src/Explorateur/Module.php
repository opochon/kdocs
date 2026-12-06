<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Config;
use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;

/**
 * Points d'entrée de la bibliothèque Documents. Toutes les routes déclarent leur permission dans le
 * registre de DroitsRoutes ; le périmètre ACL/visibilité est posé par les services (`Liste`, `Arbre`,
 * `Fiche`, `Mutations`, `Dossiers`) DANS chaque requête. Aucune route n'est publique.
 *
 * Lecture : /explorateur, /arbre, /categories, /liste, /dossiers, /document/{id}, /document/{id}/versions.
 * Écriture (CSRF et permission `documents:modifier` vérifiés par la garde centrale) : /dossier,
 * /deplacer, /renommer, /supprimer. Les mutations ne suppriment JAMAIS : la corbeille conserve tout.
 *
 * Ce module est appelé par `Apercu\Module::enregistrer()` : le Kernel n'est pas modifié (contrat commun).
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $page = function (Requete $req, Reponse $rep) use ($vue, $config): Reponse {
            $parametres = $req->getQueryParams();
            // Lot v5-brancher-documents : /documents rend le gabarit TRANSPOSÉ de la maquette
            // Main dès qu'un fournisseur existe. /explorateur garde l'ancien écran intact
            // (URL historique) : aucune fonction n'est retirée, les parcours existants restent
            // joignables pendant la bascule écran par écran.
            // Le bilan d'une modification en masse (`?masse=<id>`) est un ÉCRAN DE RÉSULTAT
            // transitoire (traités / refusés, causes nommées) que le gabarit transposé ne porte
            // pas : la route garde donc l'ancien écran pour ce retour.
            $bilanMasse = (int) ($parametres['masse'] ?? 0) > 0;
            if ($req->getUri()->getPath() === '/documents' && !$bilanMasse) {
                // La planche de référence des pièces (composant Piece) est servie par la même
                // route, sous `?ecran=pieces` : aucune route publique supplémentaire, le droit
                // `documents:lire` reste le seul garde-fou.
                $ecran = (string) ($parametres['ecran'] ?? '') === 'pieces' ? 'Pieces' : 'Main';
                // Le point de bascule commun rend le gabarit transposé. Lot v5-visionneuse-reelle :
                // pour l'écran Main, le fournisseur expose l'aperçu RÉEL du document sélectionné
                // (hors contrat de clés) et la bascule le passe à la zone de visionneuse.
                $bascule = \Ged\Ui\Maquette\Bascule::repondre(
                    $rep,
                    $req,
                    $ecran,
                    $config,
                    static function (\Ged\Ui\Maquette\Fournisseur $fournisseur) use ($req): array {
                        $valeurs = $fournisseur->valeurs($req);
                        $meta = $fournisseur instanceof \Ged\Ui\Maquette\FournisseurMain
                            ? $fournisseur->meta : [];
                        $apercu = $fournisseur instanceof \Ged\Ui\Maquette\FournisseurMain
                            ? $fournisseur->apercu
                            : [];
                        // Données hors contrat émises dans deux marqueurs séparés : le contrat
                        // `renderVals()` reste exact, le script de l'écran les relit ici.
                        $extra = $fournisseur instanceof \Ged\Ui\Maquette\FournisseurMain
                            ? $fournisseur->extra
                            : [];
                        $marqueurExtra = $extra === [] ? '' : '<script type="application/json" id="ged-maquette-extra">'
                            . (string) json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                                | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
                            . '</script>';
                        $marqueurMeta = $meta === [] ? '' : '<script type="application/json" id="ged-main-meta">'
                            . (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                                | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
                            . '</script>';

                        return ['valeurs' => $valeurs, 'apercu' => $apercu, 'avant' => $marqueurExtra . $marqueurMeta];
                    },
                );
                if ($bascule !== null) {
                    return $bascule;
                }
            }
            $dossier = isset($parametres['dossier']) ? (string) $parametres['dossier'] : '';

            // Les vues enregistrées du fonds (les mêmes que la bibliothèque historique) sont servies
            // à l'écran : menu « Vues » de la barre de commandes et volet du rail. Un registre
            // illisible ne casse pas la bibliothèque : le menu dit seulement qu'il n'y a rien.
            $vues = [];
            $vueActive = null;
            try {
                $registre = new \Ged\Socle\Vues($config);
                foreach ($registre->lister() as $enregistree) {
                    $vues[] = [
                        'id' => (int) $enregistree['id'],
                        'nom' => (string) $enregistree['nom'],
                        'slug' => \Ged\Socle\Fichiers::slug((string) $enregistree['nom']),
                    ];
                }
                $demandee = trim((string) ($parametres['vue'] ?? ''));
                if ($demandee !== '') {
                    $vueActive = ctype_digit($demandee) ? $registre->lire((int) $demandee) : $registre->parSlug($demandee);
                }
            } catch (\Throwable $e) {
                error_log('[GEDv2 documents] vues indisponibles : ' . $e->getMessage());
            }

            $mode = is_array($vueActive['reglages'] ?? null) ? (string) ($vueActive['reglages']['mode'] ?? '') : '';
            $affichage = in_array($mode, ['small_cards', 'large_cards'], true) ? 'vignettes' : 'liste';
            // Un lien peut ouvrir directement la vue Vignettes (`?affichage=vignettes`) : la vue
            // enregistrée garde la priorité quand elle en porte un.
            if ((string) ($parametres['affichage'] ?? '') === 'vignettes') {
                $affichage = 'vignettes';
            }
            $filtresVue = is_array($vueActive['filtres'] ?? null) ? $vueActive['filtres'] : [];
            $champVue = is_array($filtresVue['champ'] ?? null) ? $filtresVue['champ'] : [];
            $dossierInitial = isset($parametres['dossier']) ? (string) $parametres['dossier'] : '';

            // Bilan d'une modification en masse (`?masse=<id>`) : l'écran unique Bibliothèque affiche ce
            // que le service a traité et refusé. Une tâche inconnue ne casse jamais la liste.
            $masse = null;
            $idMasse = (int) ($parametres['masse'] ?? 0);
            if ($idMasse > 0) {
                try {
                    $masse = (new \Ged\Socle\ModificationMasse($config))->etat($idMasse);
                } catch (\Throwable $e) {
                    error_log('[GEDv2 documents] bilan de masse indisponible : ' . $e->getMessage());
                }
            }

            return $vue->rendre($rep, 'explorateur.twig', [
                'titre' => 'Documents',
                // Données du PREMIER écran, rendues avec la page : le navigateur n'a plus à demander
                // l'arbre et la liste après le chargement (deux allers-retours serveur en moins, lot
                // v3-perf). En cas de panne, `null` : le client retombe sur les routes JSON existantes.
                'initial_json' => self::donneesInitiales($req, $config, $dossier),
                // Jeton de double soumission : la page le porte une fois, le client le renouvelle par
                // `GET /explorateur/jeton` après chaque mutation (le jeton est à usage unique).
                'csrf' => Ecrans::jetonCsrf($req),
                'dossier_initial' => $dossierInitial,
                'vues' => $vues,
                'vue_id' => is_array($vueActive) ? (int) ($vueActive['id'] ?? 0) : 0,
                // Filtres aplatis : le gabarit ne traverse jamais une valeur absente (Twig strict).
                'vue_filtres' => [
                    'type' => (string) ($filtresVue['type'] ?? ''),
                    'emetteur' => (string) ($filtresVue['emetteur'] ?? ''),
                    'de' => (string) ($filtresVue['de'] ?? ''),
                    'a' => (string) ($filtresVue['a'] ?? ''),
                    'etiquette' => implode(', ', array_map('strval', (array) ($filtresVue['etiquettes'] ?? []))),
                    'champ_cle' => (string) ($champVue['cle'] ?? ''),
                    'champ_op' => (string) ($champVue['op'] ?? ''),
                    'champ_valeur' => (string) ($champVue['valeur'] ?? ''),
                ],
                'affichage_initial' => $affichage,
                'doc_initial' => (int) ($parametres['doc'] ?? 0),
                // Types proposés par l'action « Changer le type » de la barre groupée.
                'types' => \Ged\Ui\Maquette::TYPES,
                'masse' => $masse,
                'dossier_droits' => self::lienDroitsDossier($config, $req, $dossierInitial),
                // Entrée du rail COMMUN (layout.twig) à surligner : la bibliothèque métier s'appelle
                // « Documents » dans le rail. `/explorateur` reste l'URL historique, sans second lien.
                'ecran' => 'explorateur',
            ]);
        };
        // Deux adresses pour LA MÊME bibliothèque : `/documents` (nom métier) et `/explorateur`
        // (URL historique, conservée). Aucune route n'est renommée ni supprimée.
        $app->get('/documents', $page);
        $app->get('/explorateur', $page);

        $app->get('/explorateur/arbre', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/arbre', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $dossier = (string) ($req->getQueryParams()['dossier'] ?? '');
                $donnees = (new Arbre($config, $compte, $administrateur))->enfants($dossier);
                // Le lien « droits du dossier » voyage avec l'arbre DÉJÀ demandé : la navigation
                // client n'ajoute pas une requête (le serveur reste mono-processus, et les vignettes
                // d'un dossier de 100 pièces ne doivent pas faire la queue derrière elle).
                $donnees['droits'] = self::lienDroitsDossier($config, $req, $dossier);

                return $donnees;
            });
        });

        // Arbre ENTIER en UNE réponse : l'écran ne fait plus une requête par dépliage. Le service met en
        // cache par fonds et par périmètre, et invalide dès que l'index change (dépôt/veille).
        $app->get('/explorateur/arbre-complet', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/arbre-complet', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Arbre($config, $compte, $administrateur))->complet();
            });
        });

        // Accès du dossier courant ou du document sélectionné (onglet « Accès » du volet).
        $app->get('/explorateur/acces', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/acces', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $params = $req->getQueryParams();

                return (new Acces($config, $compte, $administrateur, self::peutGererDroits($req)))
                    ->donnees(isset($params['dossier']) ? (string) $params['dossier'] : null,
                        (int) ($params['document'] ?? 0) ?: null);
            });
        });
        $app->get('/explorateur/document/{id:[0-9]+}/acces', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/document/{id}/acces', static function () use ($args, $req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Acces($config, $compte, $administrateur, self::peutGererDroits($req)))
                    ->donnees(null, (int) ($args['id'] ?? 0));
            });
        });
        $app->post('/explorateur/acces', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/acces', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);
                $corps['auteur'] = self::auteur($req);

                return (new Acces($config, $compte, $administrateur, self::peutGererDroits($req)))->changer($corps);
            });
        });

        $app->get('/explorateur/categories', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/categories', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Arbre($config, $compte, $administrateur))->categories($req->getQueryParams()['dossier'] ?? '');
            });
        });

        $app->get('/explorateur/liste', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/liste', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Liste($config, $compte, $administrateur))->donnees($req->getQueryParams());
            });
        });

        // Liste plate des dossiers : sélecteur de destination du déplacement, dossiers vides compris.
        $app->get('/explorateur/dossiers', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/dossiers', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return ['dossiers' => (new Dossiers($config, $compte, $administrateur))->tous()];
            });
        });

        // Jeton CSRF courant de la session : le client le renouvelle après chaque mutation (usage unique).
        $app->get('/explorateur/jeton', function (Requete $req, Reponse $rep): Reponse {
            return self::json($rep, ['csrf' => Ecrans::jetonCsrf($req)]);
        });

        // Droits du dossier ACTIF : le lien de l'écran suit la navigation client (l'arbre ne recharge
        // pas la page). Le serveur résout l'identifiant ACL par le chemin et ne rend rien pour un compte
        // qui ne peut pas gérer les droits — le client ne fabrique jamais cette URL lui-même.
        $app->get('/explorateur/dossier-droits', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/dossier-droits', static function () use ($req, $config): array {
                $dossier = (string) ($req->getQueryParams()['dossier'] ?? '');

                return ['droits' => self::lienDroitsDossier($config, $req, $dossier)];
            });
        });

        // Vignette absente : l'écran DEMANDE sa fabrication. La route ne rend pas le PNG (ce serait une
        // requête longue) : elle pose la demande dans la file du fonds, vidée par le job court
        // `php tools/tache.php miniatures`. La route de lecture `/documents/{id}/miniature` sert
        // ensuite l'artefact, inchangée.
        $app->post('/explorateur/miniatures', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = self::corps($req);
            $bruts = $corps['ids'] ?? $corps['id'] ?? [];
            $bruts = is_array($bruts) ? $bruts : [$bruts];
            $ids = array_values(array_unique(array_filter(array_map('intval', $bruts), static fn (int $id): bool => $id > 0)));
            if ($ids === []) {
                return self::erreur($rep, 400, 'POST /explorateur/miniatures', 'document non désigné');
            }
            try {
                $file = new Miniatures($config);
                foreach (array_slice($ids, 0, 200) as $id) {
                    $file->demander($id);
                }
            } catch (\Throwable $e) {
                return self::erreur($rep, 503, 'POST /explorateur/miniatures', 'file de vignettes indisponible : ' . $e->getMessage());
            }

            return self::json($rep, ['demandes' => array_slice($ids, 0, 200)], 202);
        });

        $app->get('/explorateur/document/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/document/{id}', static function () use ($args, $req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Fiche($config, $compte, $administrateur))->donnees((int) ($args['id'] ?? 0));
            });
        });

        // Historique des versions d'un document (menu « … » de la ligne) : lecture seule, liens de
        // téléchargement servis par la route existante `/documents/{id}/versions/{n}/fichier`.
        $app->get('/explorateur/document/{id:[0-9]+}/versions', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/document/{id}/versions', static function () use ($args, $req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return self::versions($config, $compte, $administrateur, (int) ($args['id'] ?? 0));
            });
        });

        $app->post('/explorateur/dossier', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/dossier', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);

                return (new Dossiers($config, $compte, $administrateur))->creer($corps['dossier'] ?? '', $corps['nom'] ?? '');
            });
        });

        $app->post('/explorateur/deplacer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/deplacer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);

                return ['deplaces' => (new Mutations($config, $compte, $administrateur))
                    ->deplacer(self::ids($corps), $corps['cible'] ?? '')];
            });
        });

        $app->post('/explorateur/supprimer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/supprimer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);

                return ['supprimes' => (new Mutations($config, $compte, $administrateur))
                    ->supprimer(self::ids($corps), self::auteur($req))];
            });
        });

        $app->post('/explorateur/renommer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/renommer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);
                $id = (int) ($corps['id'] ?? 0);
                if ($id < 1) {
                    throw new ErreurExplorateur(400, 'renommage', 'document non désigné');
                }
                $titre = (new Mutations($config, $compte, $administrateur))
                    ->renommer($id, (string) ($corps['nom'] ?? ''), self::auteur($req));

                return ['id' => $id, 'titre' => $titre];
            });
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function versions(Config $config, ?int $compte, bool $administrateur, int $id): array
    {
        $pdo = \Ged\Base::pdo($config);
        $portee = new Portee($pdo, $compte, $administrateur, $config);
        [$clauses, $params] = $portee->clauses('d');
        $params['id_document'] = $id;
        $sql = 'SELECT d.id, d.titre, d.nom, d.meta FROM documents d WHERE d.id = :id_document AND ' . implode(' AND ', $clauses);
        Portee::verifier($sql);
        $requete = $pdo->prepare($sql);
        $requete->execute($params);
        $document = $requete->fetch();
        if (!is_array($document)) {
            throw new ErreurExplorateur(404, 'historique des versions', 'document introuvable');
        }

        $meta = json_decode((string) ($document['meta'] ?? '{}'), true);
        $auteur = is_array($meta) && isset($meta['modifie_par']) && is_string($meta['modifie_par'])
            ? trim($meta['modifie_par']) : '';

        $versions = $pdo->prepare('SELECT numero, nom_archive, empreinte, taille, cree_le FROM document_versions'
            . ' WHERE document_id = ? ORDER BY numero DESC');
        $versions->execute([$id]);
        $lignes = [];
        foreach ($versions->fetchAll() as $ligne) {
            $numero = (int) $ligne['numero'];
            $lignes[] = [
                'numero' => $numero,
                'nom' => (string) $ligne['nom_archive'],
                'empreinte' => (string) $ligne['empreinte'],
                'taille' => (int) $ligne['taille'],
                'date' => (string) $ligne['cree_le'],
                'auteur' => $auteur,
                'url' => '/documents/' . $id . '/versions/' . $numero . '/fichier',
            ];
        }

        return [
            'document_id' => $id,
            'titre' => (string) ($document['titre'] ?? ''),
            'nom' => (string) ($document['nom'] ?? ''),
            'versions' => $lignes,
        ];
    }

    /**
     * @param callable():array<string, mixed> $action
     */
    private static function executer(Reponse $rep, Requete $req, string $etape, callable $action): Reponse
    {
        try {
            return self::json($rep, $action());
        } catch (ErreurExplorateur $e) {
            return self::erreur($rep, $e->statut, $e->etape, $e->cause);
        } catch (\PDOException $e) {
            $reference = self::reference($etape);
            error_log(sprintf('[GEDv2 explorateur %s] %s %s : %s', $reference, $req->getMethod(),
                $req->getUri()->getPath(), $e->getMessage()));

            return self::erreur($rep, 503, $etape,
                'index documentaire indisponible : exécutez tools/installer.php', $reference);
        } catch (\Throwable $e) {
            $reference = self::reference($etape);
            error_log(sprintf('[GEDv2 explorateur %s] %s %s : %s (%s:%d)', $reference, $req->getMethod(),
                $req->getUri()->getPath(), $e->getMessage(), $e->getFile(), $e->getLine()));

            return self::erreur($rep, 500, $etape, 'erreur interne', $reference);
        }
    }

    /** @return array<string, mixed> */
    private static function corps(Requete $req): array
    {
        $corps = $req->getParsedBody();

        return is_array($corps) ? $corps : [];
    }

    /**
     * @param array<string, mixed> $corps
     * @return list<int>
     */
    private static function ids(array $corps): array
    {
        $bruts = $corps['ids'] ?? $corps['id'] ?? [];
        if (!is_array($bruts)) {
            $bruts = [$bruts];
        }

        return array_values(array_filter(array_map('intval', $bruts), static fn (int $id): bool => $id > 0));
    }

    /**
     * JSON sûr (balises hexadécimales) du premier écran Documents : arbre du dossier et première page
     * de la liste, avec le MÊME contrat que les routes `/explorateur/arbre` et `/explorateur/liste`.
     * Une panne rend `null` : le client rapelle les routes, comme avant (aucune donnée inventée).
     */
    private static function donneesInitiales(Requete $req, Config $config, string $dossier): string
    {
        try {
            [$compte, $administrateur] = self::lecteur($req);
            // Arbre COMPLET (même contrat que `/explorateur/arbre-complet` depuis v4-documents-fluent) :
            // les enfants sont déjà dans la réponse, le premier dépliage ne redemande rien.
            $arbre = (new Arbre($config, $compte, $administrateur))->complet();
            $liste = (new Liste($config, $compte, $administrateur))->donnees([
                'dossier' => $dossier, 'page' => 1, 'limite' => 100, 'tri' => 'date_desc', 'direct' => 1,
            ]);
            $json = json_encode(
                ['arbre' => $arbre, 'liste' => $liste],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE,
            );

            return is_string($json) ? $json : 'null';
        } catch (\Throwable $e) {
            // L'écran reste servi, le client retombe sur les routes JSON ; la cause est tracée.
            error_log('[GEDv2 documents] données initiales indisponibles : ' . $e->getMessage());

            return 'null';
        }
    }

    /** Le compte peut-il gérer les droits d'un dossier ? (permission portée par la garde centrale) */
    private static function peutGererDroits(Requete $req): bool
    {
        $session = $req->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return in_array('*', $permissions, true) || in_array('dossiers:gerer', $permissions, true);
    }

    /** @return array{0:?int, 1:bool} compte réel (null = oracle) et rôle administrateur */
    private static function lecteur(Requete $req): array
    {
        $session = $req->getAttribute('ged.session');
        $compte = is_array($session) && is_int($session['compte'] ?? null) && $session['compte'] > 0
            ? $session['compte'] : null;
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return [$compte, in_array('*', $permissions, true)];
    }

    /**
     * Lien « droits du dossier » du dossier actif (même geste que la bibliothèque historique) : montré
     * seulement au rôle qui peut gérer les droits et quand le dossier existe côté ACL. L'identifiant
     * est résolu par le chemin côté serveur, jamais par une valeur du navigateur.
     *
     * @return array{dossier:int, url:string}|null
     */
    private static function lienDroitsDossier(Config $config, Requete $req, string $dossier): ?array
    {
        $dossier = trim(str_replace('\\', '/', $dossier), '/');
        if ($dossier === '' || str_contains($dossier, '..')) {
            return null;
        }
        $session = $req->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
        if (!in_array('*', $permissions, true) && !in_array('dossiers:gerer', $permissions, true)) {
            return null;
        }
        try {
            $id = (new \Ged\Securite\DroitsDossiers(\Ged\Base::pdo($config)))->dossierPourChemin($dossier);
        } catch (\Throwable $e) {
            error_log('[GEDv2 documents] droits du dossier indisponibles : ' . $e->getMessage());

            return null;
        }

        return $id === null ? null : ['dossier' => $id, 'url' => '/dossiers/' . $id . '/droits'];
    }

    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');

        return is_array($session) && (string) ($session['utilisateur'] ?? '') !== ''
            ? (string) $session['utilisateur'] : 'inconnu';
    }

    /** @param array<string, mixed> $donnees */
    private static function json(Reponse $rep, array $donnees, int $statut = 200): Reponse
    {
        $corps = json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rep->getBody()->write($corps === false ? '{}' : $corps);

        return $rep->withStatus($statut)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    private static function erreur(Reponse $rep, int $statut, string $etape, string $cause, ?string $reference = null): Reponse
    {
        return self::json($rep, [
            'etape' => $etape,
            'cause' => $cause,
            'reference' => $reference ?? self::reference($etape),
        ], $statut);
    }

    private static function reference(string $etape): string
    {
        return substr(hash('sha256', 'explorateur:' . $etape . microtime()), 0, 10);
    }
}
