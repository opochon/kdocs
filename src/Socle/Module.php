<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Base;
use Ged\Config;
use Ged\Socle\Formulaires\ChampCreation;
use Ged\Socle\Formulaires\ChampsDocument;
use Ged\Socle\Formulaires\EtiquetteCouleur;
use Ged\Socle\Formulaires\EtiquetteCreation;
use Ged\Socle\Formulaires\EtiquetteEtat;
use Ged\Socle\Formulaires\EtiquetteParent;
use Ged\Socle\Formulaires\ListeNom;
use Ged\Socle\Formulaires\ListeValeur;
use Ged\Socle\Formulaires\ReferenceExistante;
use Ged\Socle\Formulaires\TypeNom;
use Ged\Socle\Formulaires\VueNom;
use Ged\Socle\Formulaires\VueReglages;
use Ged\Ui\Page;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;
use Slim\App;

/**
 * Routes du secteur Socle pour le lot V2-04 : la bibliothèque branchée sur les vraies données (fonds,
 * vues, champs personnalisés) et l'écran métadonnées de l'administrateur (nomenclature, champs).
 * Chaque route déclare sa permission dans `Ged\Securite\DroitsRoutes`.
 *
 * `GET /bibliotheque` est enregistré ICI, avant l'écran maître d'Interface : Slim sert la première
 * route enregistée, la bibliothèque réelle prend donc la place de la maquette sans toucher au Kernel.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        // Le schéma est exclusivement posé par tools/installer.php, les outils CLI et les amorces
        // de test. Le Kernel est créé à chaque requête : aucune migration ne doit donc vivre ici.

        // Une seule bibliothèque (lot « une seule bibliothèque ») : `GET /bibliotheque` est la route du
        // Kernel, dont le gestionnaire `Ecrans::bibliotheque()` redirige vers Documents en conservant
        // les paramètres utiles. FastRoute refuse deux routes identiques, on ne l'enregistre donc PAS ici.

        // Enregistrer la vue courante : les filtres du formulaire deviennent une vue nommée.
        $app->post('/bibliotheque/vue', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $formulaire = VueNom::depuis($corps);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::nommer($vue, $rep, 'POST /bibliotheque/vue', $resultatValidation->message());
            }
            try {
                $id = (new Vues($config))->enregistrer($formulaire->nom, $corps, self::auteur($req));

                return $rep->withHeader('Location', "/documents?vue=$id")->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /bibliotheque/vue', $e->getMessage());
            }
        });

        // Modification en masse (lot ged-parite-masse) : la sélection vient de l'écran (cases cochées ou
        // « tout le résultat filtré »). Chaque document passe ensuite par le service d'édition UNITAIRE ;
        // l'ACL est vérifiée par document et le travail s'exécute par paquets courts et reprenables. Le
        // premier paquet part sans attendre un second clic ; le reste avance à la demande, par tranche.
        $app->post('/bibliotheque/masse', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $session = $req->getAttribute('ged.session');
            $compte = is_array($session) && is_int($session['compte'] ?? null) ? $session['compte'] : null;
            $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];
            $administrateur = in_array('*', $permissions, true);
            $action = (string) ($corps['action'] ?? '');
            $valeur = match ($action) {
                'type' => $corps['masse_type'] ?? null,
                'emetteur' => $corps['masse_emetteur'] ?? null,
                'dossier' => $corps['masse_dossier'] ?? null,
                'etiquettes_ajouter', 'etiquettes_retirer' => $corps['masse_etiquettes'] ?? null,
                default => null,
            };
            try {
                $ecran = new EcranBibliotheque($config, $compte, $administrateur, $permissions);
                $ids = (string) ($corps['tout_resultat'] ?? '') === '1'
                    ? $ecran->idsFiltres($corps)
                    : (array) ($corps['documents'] ?? []);
                $service = new ModificationMasse($config, $compte, $administrateur);
                $job = $service->lancer($ids, ['action' => $action, 'valeur' => $valeur], self::auteur($req));
                $etat = $service->avancer((int) $job['id'], ModificationMasse::LOT_DEFAUT);

                return $rep->withHeader('Location', '/documents?masse=' . (int) $etat['id'])->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /bibliotheque/masse', $e->getMessage());
            }
        });

        // Tranche suivante d'une modification en masse : l'état vit dans le fonds, la tâche reste donc
        // reprenable même servie par un autre processus. Aucune tranche ne dépasse « LOT_MAX ».
        $app->post('/bibliotheque/masse/{id:[0-9]+}/tranche', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                $etat = (new ModificationMasse($config))->avancer((int) $args['id'], ModificationMasse::LOT_DEFAUT);

                return $rep->withHeader('Location', '/documents?masse=' . (int) $etat['id'])->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /bibliotheque/masse/{id}/tranche', $e->getMessage());
            }
        });

        // Les vues de Recherche vivent dans le même `.ged/vues.json` et se voient ensuite dans le rail Bibliothèque.
        $app->post('/recherche/vue', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $formulaire = VueNom::depuis($corps);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::nommer($vue, $rep, 'POST /recherche/vue', $resultatValidation->message());
            }
            try {
                $id = (new Vues($config))->enregistrerRecherche($formulaire->nom, $corps, self::auteur($req));
                return $rep->withHeader('Location', "/documents?vue=$id")->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /recherche/vue', $e->getMessage());
            }
        });

        // Poser les valeurs des champs personnalisés d'un document : écriture dans le `.meta.json`
        // (le dossier fait foi), report immédiat dans l'index. Jamais un déplacement de fichier.
        $app->post('/documents/champ', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $id = (int) ($corps['doc'] ?? 0);
            $fonds = new Fonds($config);
            $doc = $fonds->parId($id, Base::pdo($config));
            if ($doc === null) {
                return self::nommer($vue, $rep, 'POST /documents/champ', "document $id introuvable dans le fonds");
            }
            $retour = '/documents?doc=' . $id . '&details=1&tab=proprietes';

            $champs = new Champs($config);
            $definitions = [];
            foreach ($champs->pourType((string) ($doc['type'] ?? '')) as $definition) {
                $definitions[(string) $definition['cle']] = $definition;
            }
            $formulaire = ChampsDocument::depuis(
                $corps,
                $definitions,
                static fn (int $candidat): bool => $fonds->parId($candidat, Base::pdo($config)) !== null,
            );
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::nommer($vue, $rep, 'POST /documents/champ', $resultatValidation->message());
            }
            try {
                // La valeur vide efface le champ : le formulaire envoie TOUTES les clés du type.
                foreach ($formulaire->champ as $cle => $valeur) {
                    $champs->poserValeur((string) $doc['chemin'], $cle, $valeur);
                }

                return $rep->withHeader('Location', $retour)->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /documents/champ', $e->getMessage());
            }
        });

        // Écran métadonnées de l'administrateur : la nomenclature des types et les champs par type.
        $app->get('/metadonnees', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            if (($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'Metadonnees', $config)) !== null) {
                return $bascule;
            }

            return $vue->rendre($rep, 'erreur.twig', ['code' => 503, 'etape' => 'GET /metadonnees',
                'cause' => 'les métadonnées sont indisponibles', 'reference' => ''], 503);
        });

        // Modifier la nomenclature : ajouter un type, le renommer, l'activer ou le désactiver.
        $app->post('/metadonnees/type', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $nomenclature = new Nomenclature($config);
            $action = (string) ($corps['action'] ?? '');
            $typeExiste = static fn (int $id): bool => in_array(
                $id,
                array_map(static fn (array $type): int => (int) $type['id'], $nomenclature->lister(false)),
                true,
            );
            $nom = trim((string) ($corps['nom'] ?? ''));
            $id = (int) ($corps['id'] ?? 0);
            if (in_array($action, ['ajouter', 'renommer'], true)) {
                $formulaire = TypeNom::depuis($corps, $action === 'renommer' ? $typeExiste : null);
                $resultat = (new Validation())->valider($formulaire);
                if (!$resultat->estValide()) {
                    return self::nommer($vue, $rep, 'POST /metadonnees/type', $resultat->message());
                }
                $nom = $formulaire->nom;
                $id = $formulaire->id;
            } elseif (in_array($action, ['activer', 'desactiver'], true)) {
                $formulaire = ReferenceExistante::depuis($corps, $typeExiste, 'Le champ type n’existe pas.');
                $resultat = (new Validation())->valider($formulaire);
                if (!$resultat->estValide()) {
                    return self::nommer($vue, $rep, 'POST /metadonnees/type', $resultat->message());
                }
                $id = $formulaire->id;
            }
            try {
                match ($action) {
                    'graine' => $nomenclature->assurer(),
                    'ajouter' => $nomenclature->ajouter($nom),
                    'renommer' => $nomenclature->renommer($id, $nom),
                    'activer' => $nomenclature->definirActif($id, true),
                    'desactiver' => $nomenclature->definirActif($id, false),
                    default => throw new RuntimeException('action inconnue (graine, ajouter, renommer, activer, desactiver)'),
                };

                // L'écran maquette revient sur lui-même (type choisi) ; le formulaire de
                // l'ancien écran, qui ne pose pas `origine`, garde sa redirection d'origine.
                $retour = (string) ($corps['origine'] ?? '') === 'maquette'
                    ? '/metadonnees?onglet=types' . ($id > 0 ? '&type=' . $id : '')
                    : '/metadonnees?classique=1&onglet=types';

                return $rep->withHeader('Location', $retour)->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /metadonnees/type', $e->getMessage());
            }
        });

        // Créer un champ personnalisé typé sur un type de la nomenclature, ou le mettre en veille
        // (jamais le supprimer : ses valeurs restent dans les `.meta.json`). Famille M-Files nº 1 :
        // une propriété peut être obligatoire et, de nature liste, référencer une liste nommée.
        $app->post('/metadonnees/champ', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $options = array_values(array_filter(array_map('trim', explode("\n", (string) ($corps['options'] ?? ''))),
                static fn (string $o) => $o !== ''));
            $champs = new Champs($config);
            $action = (string) ($corps['action'] ?? 'ajouter');
            $type = (int) ($corps['type'] ?? 0);
            $nom = trim((string) ($corps['nom'] ?? ''));
            $nature = trim((string) ($corps['nature'] ?? ''));
            $liste = trim((string) ($corps['liste'] ?? ''));
            $id = (int) ($corps['id'] ?? 0);
            if ($action === 'ajouter') {
                $nomenclature = new Nomenclature($config);
                $listes = new Listes($config);
                $typeExiste = static fn (int $candidat): bool => in_array(
                    $candidat,
                    array_map(static fn (array $type): int => (int) $type['id'], $nomenclature->lister(false)),
                    true,
                );
                // Le formulaire envoie la CLÉ de la liste (c'est elle que `Champs::ajouter()` stocke
                // dans la définition) : valider sur le nom refusait toute liste nommée existante.
                $listeExiste = static fn (string $candidat): bool => in_array(
                    $candidat,
                    array_column($listes->lister(false), 'cle'),
                    true,
                );
                $formulaire = ChampCreation::depuis($corps, $typeExiste, $listeExiste);
                $resultat = (new Validation())->valider($formulaire);
                if (!$resultat->estValide()) {
                    return self::nommer($vue, $rep, 'POST /metadonnees/champ', $resultat->message());
                }
                $type = $formulaire->type;
                $nom = $formulaire->nom;
                $nature = $formulaire->nature;
                $liste = $formulaire->liste;
            } elseif (in_array($action, ['desactiver', 'reactiver'], true)) {
                $formulaire = ReferenceExistante::depuis(
                    ['id' => $corps['id'] ?? 0],
                    static fn (int $candidat): bool => $champs->parId($candidat) !== null,
                    'Le champ champ n’existe pas.',
                );
                $resultat = (new Validation())->valider($formulaire);
                if (!$resultat->estValide()) {
                    return self::nommer($vue, $rep, 'POST /metadonnees/champ', $resultat->message());
                }
                $id = $formulaire->id;
            }
            // Le formulaire de champ vit dans l'ancien écran : on y revient après l'écriture.
            $retour = '/metadonnees?classique=1&type=' . $type;
            try {
                match ($action) {
                    'ajouter' => $champs->ajouter($type, $nom, $nature, $options,
                        (string) ($corps['obligatoire'] ?? '') === '1', $liste === '' ? null : $liste),
                    'desactiver' => $champs->definirActif($id, false),
                    'reactiver' => $champs->definirActif($id, true),
                    default => throw new RuntimeException('action inconnue (ajouter, desactiver, reactiver)'),
                };

                return $rep->withHeader('Location', $retour)->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /metadonnees/champ', $e->getMessage());
            }
        });

        // Fusion d'émetteurs en double : l'administrateur choisit le canonique et les alias ; toutes
        // les pièces des alias passent au canonique, l'alias est mémorisé et la fusion est journalisée.
        $app->post('/metadonnees/emetteur', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $action = (string) ($corps['action'] ?? 'fusionner');
            if ($action !== 'fusionner') {
                return self::nommer($vue, $rep, 'POST /metadonnees/emetteur', 'action inconnue (fusionner)');
            }
            $canonique = trim((string) ($corps['canonique'] ?? ''));
            $bruts = is_array($corps['membres'] ?? null) ? $corps['membres'] : [];
            $membres = [];
            foreach ($bruts as $brut) {
                if (is_scalar($brut)) {
                    $membre = trim((string) $brut);
                    if ($membre !== '' && !in_array($membre, $membres, true)) {
                        $membres[] = $membre;
                    }
                }
            }
            $aliases = array_values(array_filter($membres, static fn (string $m): bool => $m !== $canonique));
            if ($canonique === '' || $aliases === []) {
                return self::nommer($vue, $rep, 'POST /metadonnees/emetteur',
                    'fusion : choisissez un émetteur canonique et au moins un alias');
            }
            try {
                $resultat = (new Emetteurs($config))->fusionner($canonique, $aliases, self::auteur($req));
                $message = sprintf('Émetteur « %s » : %d pièce(s) fusionnée(s), %d alias mémorisé(s)',
                    $resultat['canonique'], $resultat['pieces'], count($resultat['aliases']));

                return $rep->withHeader('Location', '/metadonnees?onglet=emetteurs&fusion=' . rawurlencode($message))
                    ->withStatus(303);
            } catch (\Throwable $e) {
                return self::nommer($vue, $rep, 'POST /metadonnees/emetteur', $e->getMessage());
            }
        });

        // Listes de valeurs nommées (famille M-Files nº 1) : créer, renommer, activer/désactiver une
        // liste. Une liste n'est jamais supprimée : des propriétés et des documents la référencent.
        $app->post('/metadonnees/liste', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $listes = new Listes($config);
            $formulaire = ListeNom::depuis($corps, static fn (int $id): bool => $listes->trouver($id) !== null);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::nommer($vue, $rep, 'POST /metadonnees/liste', $resultatValidation->message());
            }
            try {
                match ($formulaire->action) {
                    'ajouter' => $listes->ajouter($formulaire->nom),
                    'renommer' => $listes->renommer($formulaire->id, $formulaire->nom),
                    'activer' => $listes->definirActif($formulaire->id, true),
                    'desactiver' => $listes->definirActif($formulaire->id, false),
                    default => throw new RuntimeException('action inconnue (ajouter, renommer, activer, desactiver)'),
                };

                return $rep->withHeader('Location', '/metadonnees?onglet=listes')->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /metadonnees/liste', $e->getMessage());
            }
        });

        // Valeurs d'une liste nommée : ajouter, renommer, RETIRER (jamais effacer : le retrait est daté
        // et attribué, la valeur reste traçable) ou réactiver.
        $app->post('/metadonnees/liste/valeur', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $listes = new Listes($config);
            $formulaire = ListeValeur::depuis(
                $corps,
                static fn (int $id): bool => $listes->trouver($id) !== null,
                static fn (int $liste, int $valeur): bool => $listes->valeur($liste, $valeur) !== null,
            );
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::nommer($vue, $rep, 'POST /metadonnees/liste/valeur', $resultatValidation->message());
            }
            try {
                match ($formulaire->action) {
                    'ajouter' => $listes->ajouterValeur($formulaire->liste, $formulaire->libelle),
                    'renommer' => $listes->renommerValeur($formulaire->liste, $formulaire->valeur, $formulaire->libelle),
                    'retirer' => $listes->retirerValeur($formulaire->liste, $formulaire->valeur, self::auteur($req)),
                    'reactiver' => $listes->reactiverValeur($formulaire->liste, $formulaire->valeur),
                    default => throw new RuntimeException('action inconnue (ajouter, renommer, retirer, reactiver)'),
                };

                return $rep->withHeader('Location', '/metadonnees?onglet=listes')->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /metadonnees/liste/valeur', $e->getMessage());
            }
        });

        // Définition portable des classes et des listes (famille M-Files nº 1) : exporter dans le fonds
        // (`.ged/definition.json`, versionnable) ou l'importer (idempotent, jamais destructif).
        $app->post('/metadonnees/definition', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $definition = new \Ged\ClassesMetadata\Definition($config);
            $fichier = rtrim(str_replace('\\', '/', $config->chemin('STORAGE_ROOT', 'storage/documents')), '/') . '/' . Registre::DOSSIER . '/definition.json';
            try {
                match ((string) ($corps['action'] ?? '')) {
                    'exporter' => $definition->exporterVersFichier($fichier),
                    'importer' => $definition->importerFichier($fichier),
                    default => throw new RuntimeException('action inconnue (exporter, importer)'),
                };

                return $rep->withHeader('Location', '/metadonnees?onglet=types')->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /metadonnees/definition', $e->getMessage());
            }
        });

        // Règles de classement (lot v5-traiter-import) : les corrections de portée « émetteur » sont
        // visibles ici, modifiables et retirables. Une règle retirée disparaît du registre ; aucune
        // règle n'est jamais réécrite en silence.
        $app->post('/metadonnees/correspondance', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                $service = new \Ged\Classement\Correspondances($config);
                $regles = $service->regles();
                $action = (string) ($corps['action'] ?? 'ajouter');
                if ($action === 'supprimer') {
                    $index = (int) ($corps['index'] ?? -1);
                    if (!array_key_exists($index, $regles)) {
                        throw new RuntimeException("règle $index introuvable");
                    }
                    array_splice($regles, $index, 1);
                } elseif ($action === 'ajouter') {
                    $regles[] = [
                        'champ' => (string) ($corps['champ'] ?? ''),
                        'algorithme' => (string) ($corps['algorithme'] ?? \Ged\Classement\Correspondance::LITTERAL),
                        'motif' => (string) ($corps['motif'] ?? ''),
                        'valeur' => (string) ($corps['valeur'] ?? ''),
                        'insensible' => true,
                    ];
                } else {
                    throw new RuntimeException('action inconnue (ajouter, supprimer)');
                }
                $service->enregistrer($regles);

                // On revient sur l'onglet des règles : c'est là que la règle vient d'être écrite
                // (les quatre autres onglets de v2 renvoient de même vers le leur).
                return $rep->withHeader('Location', '/metadonnees?onglet=correspondances')->withStatus(303);
            } catch (\Throwable $e) {
                return self::nommer($vue, $rep, 'POST /metadonnees/correspondance', $e->getMessage());
            }
        });

        // Étiquettes de classement (modèle Paperless Tag) : ajouter, recolorer, renommer, poser la boîte
        // de réception. Une étiquette n'est jamais supprimée (le dossier fait foi).
        $app->post('/metadonnees/etiquette', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $etiquettes = new Etiquettes($config);
            $action = (string) ($corps['action'] ?? 'ajouter');
            $id = (int) ($corps['id'] ?? 0);
            $nom = trim((string) ($corps['nom'] ?? ''));
            $couleur = trim((string) ($corps['couleur'] ?? ''));
            $parent = (int) ($corps['parent'] ?? 0);
            $valeur = trim((string) ($corps['valeur'] ?? '1'));
            $etiquetteExiste = static fn (int $candidat): bool => $etiquettes->lire($candidat) !== null;
            if (in_array($action, ['ajouter', 'renommer'], true)) {
                $formulaire = EtiquetteCreation::depuis($corps, $action === 'renommer' ? $etiquetteExiste : null);
                $resultat = (new Validation())->valider($formulaire);
                if (!$resultat->estValide()) {
                    return self::nommer($vue, $rep, 'POST /metadonnees/etiquette', $resultat->message());
                }
                $id = $formulaire->id;
                $nom = $formulaire->nom;
                $couleur = $formulaire->couleur;
                $parent = $formulaire->parent;
            } elseif ($action === 'couleur') {
                $formulaire = EtiquetteCouleur::depuis($corps, $etiquetteExiste);
                $resultat = (new Validation())->valider($formulaire);
                if (!$resultat->estValide()) {
                    return self::nommer($vue, $rep, 'POST /metadonnees/etiquette', $resultat->message());
                }
                $id = $formulaire->id;
                $couleur = $formulaire->couleur;
            } elseif ($action === 'parent') {
                $formulaire = EtiquetteParent::depuis($corps, $etiquetteExiste);
                $resultat = (new Validation())->valider($formulaire);
                if (!$resultat->estValide()) {
                    return self::nommer($vue, $rep, 'POST /metadonnees/etiquette', $resultat->message());
                }
                $id = $formulaire->id;
                $parent = (int) $formulaire->parent;
            } elseif (in_array($action, ['boite', 'actif'], true)) {
                $formulaire = EtiquetteEtat::depuis($corps, $etiquetteExiste);
                $resultat = (new Validation())->valider($formulaire);
                if (!$resultat->estValide()) {
                    return self::nommer($vue, $rep, 'POST /metadonnees/etiquette', $resultat->message());
                }
                $id = $formulaire->id;
                $valeur = $formulaire->valeur;
            }
            try {
                match ($action) {
                    'ajouter' => $etiquettes->ajouter($nom, $couleur === '' ? Etiquettes::COULEUR_DEFAUT : $couleur,
                        (string) ($corps['boite_reception'] ?? '') === '1', $parent > 0 ? $parent : null),
                    'couleur' => $etiquettes->definirCouleur($id, $couleur),
                    'renommer' => $etiquettes->renommer($id, $nom),
                    'boite' => $etiquettes->definirBoiteReception($id, $valeur === '1'),
                    'parent' => $etiquettes->definirParent($id, $parent > 0 ? $parent : null),
                    'actif' => $etiquettes->definirActif($id, $valeur === '1'),
                    default => throw new RuntimeException('action inconnue (ajouter, couleur, renommer, boite, parent, actif)'),
                };

                return $rep->withHeader('Location', '/metadonnees?onglet=etiquettes')->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /metadonnees/etiquette', $e->getMessage());
            }
        });

        // Règles de classement explicites (lot v5-suggestion-regles) : modifier, désactiver
        // (daté, jamais supprimé), réactiver, tester sur le fonds en essai à blanc.
        $app->post('/metadonnees/regle-classement', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $auteur = self::auteur($req);
            $id = trim((string) ($corps['id'] ?? ''));
            $action = trim((string) ($corps['action'] ?? ''));
            if ($id === '') {
                return self::nommer($vue, $rep, 'POST /metadonnees/regle-classement', 'identifiant de règle requis');
            }
            try {
                $regles = new \Ged\Classement\ReglesClassement($config, Base::pdo($config));
                if ($action === 'tester') {
                    $essai = $regles->tester($id);

                    return $rep->withHeader('Location', '/metadonnees?onglet=regles-classement&teste=' . rawurlencode($id)
                        . '&touchees=' . $essai['pieces'])->withStatus(303);
                }
                $fait = match ($action) {
                    'desactiver' => $regles->desactiver($id, $auteur),
                    'reactiver' => $regles->reactiver($id),
                    'valider' => $regles->valider($id, $auteur),
                    'refuser' => $regles->refuser($id, $auteur),
                    'modifier' => $regles->modifier($id, [
                        'emetteur' => trim((string) ($corps['emetteur'] ?? '')),
                        'motif' => trim((string) ($corps['motif'] ?? '')),
                        'valeur' => trim((string) ($corps['valeur'] ?? '')),
                        'action' => trim((string) ($corps['action_etiquette'] ?? '')) ?: 'ajouter',
                    ] + (isset($corps['algorithme']) && trim((string) $corps['algorithme']) !== ''
                        ? ['algorithme' => trim((string) $corps['algorithme'])] : [])
                      + (isset($corps['champ']) && trim((string) $corps['champ']) !== ''
                        ? ['champ' => trim((string) $corps['champ'])] : []), $auteur),
                    default => throw new RuntimeException('action inconnue (modifier, desactiver, reactiver, valider, refuser, tester)'),
                };
                if (!$fait) {
                    throw new RuntimeException("règle $id introuvable ou inchangée");
                }

                if (str_contains($req->getHeaderLine('Accept'), 'application/json')) {
                    $session = $req->getAttribute('ged.session');
                    $csrf = is_array($session) ? (string) ($session['csrf'] ?? '') : '';
                    $rep->getBody()->write((string) json_encode([
                        'ok' => true,
                        'csrf' => $csrf,
                        'id' => $id,
                        'action' => $action,
                    ], JSON_UNESCAPED_UNICODE));

                    return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus(200);
                }

                $retour = trim((string) ($corps['retour'] ?? ''));
                if ($retour !== '' && str_starts_with($retour, '/workflows/circuits/')) {
                    return $rep->withHeader('Location', $retour)->withStatus(303);
                }

                return $rep->withHeader('Location', '/metadonnees?onglet=regles-classement&modifiee=' . rawurlencode($id))->withStatus(303);
            } catch (RuntimeException $e) {
                if (str_contains($req->getHeaderLine('Accept'), 'application/json')) {
                    $rep->getBody()->write((string) json_encode(['ok' => false, 'cause' => $e->getMessage()], JSON_UNESCAPED_UNICODE));

                    return $rep->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus(422);
                }

                return self::nommer($vue, $rep, 'POST /metadonnees/regle-classement', $e->getMessage());
            }
        });

        // Suivi des traitements (modèle PaperlessTask) : l'administrateur voit toute la file ;
        // un compte ordinaire voit uniquement SES étapes de workflow (jamais les files d'exploitation).
        $app->get('/taches', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $session = $req->getAttribute('ged.session');
            $session = is_array($session) ? $session : [];
            $utilisateur = trim((string) ($session['utilisateur'] ?? ''));
            $compte = is_int($session['compte'] ?? null) ? $session['compte'] : null;
            $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
            $administrateur = in_array('*', $permissions, true) || in_array('application:administrer', $permissions, true);
            $donnees = (new EcranTaches($config, $utilisateur, $compte, $administrateur, $permissions))
                ->donnees(self::csrf($req));
            $titre = $administrateur ? 'Suivi des traitements' : 'Mes tâches';

            return Page::repondre($rep, $req, $vue, $titre, 'pages/taches.twig', $donnees,
                $administrateur ? 'application' : 'workflows', 'ecran-taches');
        });
        $app->post('/taches/{id:[0-9]+}/accuser', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                (new Taches($config))->accuser((int) $args['id']);

                return $rep->withHeader('Location', '/taches')->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /taches/{id}/accuser', $e->getMessage());
            }
        });

        // Vues enregistrées (modèle SavedView) : créer, nommer, choisir champs, mode, tri, tableau de bord.
        $app->get('/vues', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            return Page::repondre($rep, $req, $vue, 'Vues enregistrées', 'pages/vues.twig',
                (new EcranVues($config))->donnees(self::csrf($req)), 'application', 'ecran-vues');
        });
        $app->post('/vues', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $formulaire = VueNom::depuis($corps);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::nommer($vue, $rep, 'POST /vues', $resultatValidation->message());
            }
            try {
                (new Vues($config))->enregistrer($formulaire->nom, $corps, self::auteur($req));

                return $rep->withHeader('Location', '/vues')->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /vues', $e->getMessage());
            }
        });
        $app->post('/vues/{id:[0-9]+}', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $formulaire = VueReglages::depuis($corps);
            $resultatValidation = (new Validation())->valider($formulaire);
            if (!$resultatValidation->estValide()) {
                return self::nommer($vue, $rep, 'POST /vues/{id}', $resultatValidation->message());
            }
            try {
                (new Vues($config))->modifierReglages((int) $args['id'], $corps, self::auteur($req));

                return $rep->withHeader('Location', '/vues')->withStatus(303);
            } catch (RuntimeException $e) {
                return self::nommer($vue, $rep, 'POST /vues/{id}', $e->getMessage());
            }
        });
    }

    /** Le jeton CSRF de la double soumission : le cookie posé par la garde, joint au formulaire. */
    private static function csrf(Requete $req): string
    {
        return (string) ($req->getCookieParams()['gedv2_csrf'] ?? '');
    }

    /** L'auteur connecté, pour les vues enregistrées (attribut posé par la garde centrale). */
    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');

        return is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'console';
    }

    /**
     * Un refus nommé : l'écran d'erreur porte l'étape et la cause. Une erreur de saisie ne sera
     * jamais un silence ni un écran blanc.
     */
    private static function nommer(Vue $vue, Reponse $rep, string $etape, string $cause): Reponse
    {
        return $vue->rendre($rep, 'erreur.twig', ['code' => 422, 'etape' => $etape, 'cause' => $cause,
            'reference' => ''], 422);
    }
}
