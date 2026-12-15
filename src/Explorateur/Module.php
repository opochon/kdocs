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
            // Lot v5-brancher-documents : /documents rend le gabarit de la maquette
            // Main dès qu'un fournisseur existe. /explorateur garde l'ancien écran intact
            // (URL historique) : aucune fonction n'est retirée, les parcours existants restent
            // joignables pendant la bascule écran par écran.
            // Le bilan d'une modification en masse (`?masse=<id>`) est rendu PAR le gabarit de la maquette
            // (bloc `masse-bilan`), plus par l'ancien écran supprimé : la route reste donc la même.
            $bilanMasse = (int) ($parametres['masse'] ?? 0) > 0;
            $bascule = null;
            if ($req->getUri()->getPath() === '/documents') {
                // La planche de référence des pièces (composant Piece) est servie par la même
                // route, sous `?ecran=pieces` : aucune route publique supplémentaire, le droit
                // `documents:lire` reste le seul garde-fou.
                $ecran = (string) ($parametres['ecran'] ?? '') === 'pieces' ? 'Pieces' : 'Main';
                // Le point de bascule commun rend le gabarit de la maquette. Lot v5-visionneuse-reelle :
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
            }
            if ($bascule !== null) {
                return $bascule;
            }
            if ($req->getUri()->getPath() !== '/documents') {
                $q = $req->getUri()->getQuery();

                return $rep->withHeader('Location', '/documents' . ($q !== '' ? '?' . $q : ''))->withStatus(302);
            }

            return $vue->rendre($rep, 'erreur.twig', [
                'code' => 503,
                'etape' => 'GET /documents',
                'cause' => 'la bibliothèque est indisponible',
                'reference' => substr(hash('sha256', 'documents:' . microtime()), 0, 10),
            ], 503);
        };
        // Deux adresses pour LA MÊME bibliothèque : `/documents` (nom métier) et `/explorateur`
        // (URL historique, conservée). Aucune route n'est renommée ni supprimée.
        $app->get('/documents', $page);
        $app->get('/explorateur', $page);

        $app->get('/explorateur/arbre', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/arbre', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $dossier = (string) ($req->getQueryParams()['dossier'] ?? '');
                $donnees = (new Arbre($config, $compte, $administrateur, self::sourceDemandee($req)))->enfants($dossier);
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

                return (new Arbre($config, $compte, $administrateur, self::sourceDemandee($req)))->complet();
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

                return (new Arbre($config, $compte, $administrateur, self::sourceDemandee($req)))
                    ->categories($req->getQueryParams()['dossier'] ?? '');
            });
        });

        $app->get('/explorateur/liste', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/liste', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);

                return (new Liste($config, $compte, $administrateur, self::sourceDemandee($req)))
                    ->donnees($req->getQueryParams());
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

                return (new Dossiers($config, $compte, $administrateur, self::sourceDans($req, $corps) ?? 1))
                    ->creer($corps['dossier'] ?? '', $corps['nom'] ?? '');
            });
        });

        // Menu contextuel unique : le serveur rend les entrées ET la raison des entrées désactivées.
        $app->get('/explorateur/menu', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/menu', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $session = $req->getAttribute('ged.session');
                $permissions = is_array($session)
                    ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

                return (new MenuContextuel($config, $compte, $administrateur, $permissions, self::auteur($req)))
                    ->construire($req->getQueryParams());
            });
        });

        // Propriétés d'un document ou d'un dossier (volet du menu contextuel).
        $app->get('/explorateur/proprietes', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'GET /explorateur/proprietes', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $parametres = $req->getQueryParams();
                $document = (int) ($parametres['document'] ?? 0);
                if ($document > 0) {
                    $corbeille = (string) ($parametres['corbeille'] ?? '') === '1';
                    if ($corbeille && !$administrateur && !self::aPermission($req, 'application:administrer')) {
                        throw new ErreurExplorateur(403, 'propriétés', 'les propriétés d’un document en corbeille exigent « application:administrer »');
                    }

                    return (new Proprietes($config, $compte, $administrateur, (int) ($parametres['source'] ?? 1)))
                        ->document($document, $corbeille);
                }
                if (!array_key_exists('dossier', $parametres)) {
                    throw new ErreurExplorateur(400, 'propriétés', 'document ou dossier non désigné');
                }

                return (new Proprietes($config, $compte, $administrateur, (int) ($parametres['source'] ?? 1)))
                    ->dossier($parametres['dossier']);
            });
        });

        $app->post('/explorateur/copier', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/copier', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);
                $source = self::sourceDans($req, $corps) ?? 1;
                $sourceCible = self::sourceCible($corps);
                $mutations = new Mutations($config, $compte, $administrateur, $source);
                if (isset($corps['dossier']) && !isset($corps['ids']) && !isset($corps['id'])) {
                    if (!is_string($corps['dossier'])) {
                        throw new ErreurExplorateur(400, 'copie', 'dossier à copier invalide');
                    }
                    $chemin = $mutations->copierDossier($corps['dossier'], $corps['cible'] ?? '', self::auteur($req));

                    return ['dossier' => $chemin, 'copies' => [['dossier' => $chemin]]];
                }

                return ['copies' => $mutations->copier(self::ids($corps), $corps['cible'] ?? '', self::auteur($req), $sourceCible)];
            });
        });

        $app->post('/explorateur/cloner', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/cloner', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);

                return ['clones' => (new Mutations($config, $compte, $administrateur, self::sourceDans($req, $corps) ?? 1))
                    ->cloner(self::ids($corps), self::auteur($req))];
            });
        });

        $app->post('/explorateur/deplacer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/deplacer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);
                $source = self::sourceDans($req, $corps) ?? 1;
                $mutations = new Mutations($config, $compte, $administrateur, $source);
                if (isset($corps['dossier']) && !isset($corps['ids']) && !isset($corps['id'])) {
                    if (!is_string($corps['dossier'])) {
                        throw new ErreurExplorateur(400, 'déplacement', 'dossier à déplacer invalide');
                    }
                    $chemin = $mutations->deplacerDossier($corps['dossier'], $corps['cible'] ?? '', self::auteur($req));

                    return ['dossiers' => 1, 'chemin' => $chemin];
                }

                return ['deplaces' => $mutations->deplacer(self::ids($corps), $corps['cible'] ?? '', self::sourceCible($corps))];
            });
        });

        $app->post('/explorateur/supprimer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/supprimer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);

                $mutations = new Mutations($config, $compte, $administrateur, self::sourceDans($req, $corps) ?? 1);
                if (isset($corps['dossier']) && !isset($corps['ids']) && !isset($corps['id'])) {
                    if (!is_string($corps['dossier'])) {
                        throw new ErreurExplorateur(400, 'suppression', 'dossier à supprimer invalide');
                    }

                    return ['supprimes' => $mutations->supprimerDossier($corps['dossier'], self::auteur($req))];
                }

                return ['supprimes' => $mutations->supprimer(self::ids($corps), self::auteur($req))];
            });
        });

        $app->post('/explorateur/renommer', function (Requete $req, Reponse $rep) use ($config): Reponse {
            return self::executer($rep, $req, 'POST /explorateur/renommer', static function () use ($req, $config): array {
                [$compte, $administrateur] = self::lecteur($req);
                $corps = self::corps($req);
                $mutations = new Mutations($config, $compte, $administrateur, self::sourceDans($req, $corps) ?? 1);
                if ((string) ($corps['type'] ?? '') === 'dossier'
                    || (isset($corps['dossier']) && !isset($corps['id']))) {
                    if (!is_string($corps['dossier'] ?? null)) {
                        throw new ErreurExplorateur(400, 'renommage', 'dossier à renommer invalide');
                    }
                    $chemin = $mutations->renommerDossier($corps['dossier'], $corps['nom'] ?? '', self::auteur($req));

                    return ['dossier' => $chemin, 'libelle' => ucfirst(str_replace('_', ' ', (string) basename($chemin)))];
                }
                $id = (int) ($corps['id'] ?? 0);
                if ($id < 1) {
                    throw new ErreurExplorateur(400, 'renommage', 'document non désigné');
                }
                $titre = $mutations->renommer($id, (string) ($corps['nom'] ?? ''), self::auteur($req));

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
        } catch (\Ged\Sources\ErreurSource $e) {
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

    /** Source explicitement demandée en query string (`?source=2`), ou null (toutes accessibles). */
    private static function sourceDemandee(Requete $req): ?int
    {
        $brut = $req->getQueryParams()['source'] ?? null;
        if (!is_scalar($brut) || preg_match('/^[0-9]+$/', trim((string) $brut)) !== 1) {
            return null;
        }
        $sourceId = (int) $brut;

        return $sourceId > 0 ? $sourceId : null;
    }

    /** @param array<string, mixed> $corps */
    private static function sourceDans(Requete $req, array $corps): ?int
    {
        $brut = $corps['source'] ?? self::sourceDemandee($req);
        if (!is_scalar($brut) || preg_match('/^[0-9]+$/', trim((string) $brut)) !== 1) {
            return null;
        }
        $sourceId = (int) $brut;

        return $sourceId > 0 ? $sourceId : null;
    }

    /** @param array<string, mixed> $corps */
    private static function sourceCible(array $corps): ?int
    {
        $brut = $corps['source_cible'] ?? null;
        if (!is_scalar($brut) || preg_match('/^[0-9]+$/', trim((string) $brut)) !== 1) {
            return null;
        }
        $sourceId = (int) $brut;

        return $sourceId > 0 ? $sourceId : null;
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
    /** Le compte peut-il gérer les droits d'un dossier ? (permission portée par la garde centrale) */
    private static function peutGererDroits(Requete $req): bool
    {
        $session = $req->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return in_array('*', $permissions, true) || in_array('dossiers:gerer', $permissions, true);
    }

    /** La session porte-t-elle une permission précise (ou le joker administrateur) ? */
    private static function aPermission(Requete $req, string $permission): bool
    {
        $session = $req->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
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
