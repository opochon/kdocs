<?php

declare(strict_types=1);

namespace Ged\Archivage;

use Ged\Base;
use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\DepotFichiers;
use Ged\Ui\Ecrans;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/** Routes de l'archivage : mutations courtes, liste du fonds et vérification reprise. */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->get('/archives', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $parametres = $req->getQueryParams();
            $onglet = (string) ($parametres['onglet'] ?? 'documents');
            // Lot v5-destruction : l'onglet Destruction est réservé à l'administration. Il garde le
            // cadre transposé (même en-tête, même rail) et remplace seulement le corps de l'écran.
            if ($onglet === 'destruction') {
                if (!self::administrateur($req)) {
                    return $vue->rendre($rep, 'erreur.twig', ['code' => 403, 'etape' => 'GET /archives?onglet=destruction',
                        'cause' => 'la destruction des archives est réservée aux administrateurs', 'reference' => ''], 403);
                }

                return self::repondreDestruction($req, $rep, $config, $vue, $parametres);
            }
            // `?classique=1` conserve la liste et le volet de l'écran complet ; le RÉSULTAT de la
            // vérification d'intégrité (0 écart / écarts nommés) est lui aussi un écran transitoire
            // que le gabarit de maquette ne porte pas. La bascule reste le défaut.
            $classique = (string) ($parametres['classique'] ?? '') === '1';
            $retourVerification = isset($parametres['verification']) || isset($parametres['erreur']);
            if (!$classique && !$retourVerification
                && ($bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'Archives', $config)) !== null) {
                return $bascule;
            }
            try {
                $donnees = (new EcranArchives($config))->donnees($parametres);
                $donnees = self::filtrerParDroits($donnees, $req, $config);
                $idTache = (string) ($parametres['verification'] ?? '');
                if ($idTache !== '') {
                    $tache = (new TacheVerification($config->chemin('STORAGE_ROOT', 'storage/documents')))->reprendre($idTache);
                    $donnees['verification'] = $tache;
                }
            } catch (Throwable $e) {
                $donnees = ['documents' => [], 'a_echeance' => [], 'types' => [],
                    'filtres' => ['type' => '', 'echeance' => 'toutes'],
                    'a_detruire' => [], 'pvs' => [], 'durees' => [],
                    'erreur' => 'Archives : ' . $e->getMessage()];
            }
            $donnees += ['verification' => null, 'erreur' => null, 'csrf' => Ecrans::jetonCsrf($req), 'ecran' => 'archives',
                'a_detruire' => [], 'pvs' => [], 'durees' => []];
            // Messages du PRG de destruction : jamais une donnée du navigateur affichée sans contrôle.
            $donnees['destruction_message'] = self::messageDestruction($parametres);
            $donnees['destruction_erreur'] = self::erreurDestruction($parametres);
            $donnees['destruction_pv'] = (string) ($parametres['pv'] ?? '');
            $donnees['destruction_autorisee'] = self::administrateur($req);

            return $vue->rendre($rep, 'ecrans/archives.twig', $donnees);
        });

        $app->post('/documents/{id:[0-9]+}/sceller', function (Requete $req, Reponse $rep, array $args) use ($config): Reponse {
            $id = (int) ($args['id'] ?? 0);
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
            try {
                $fiche = (new DepotFichiers($config))->fiche($id);
                if ($fiche === null || (string) ($fiche['statut'] ?? '') !== 'valide') {
                    throw new \RuntimeException('seuls les documents validés peuvent être scellés');
                }
                Scelleur::depuisConfig($config)->sceller($id, $auteur);

                return $rep->withHeader('Location', '/documents/' . $id . '?archivage_succes=1')->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', '/documents/' . $id . '?archivage_erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        $app->post('/archives/verifier', function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $taches = new TacheVerification($config->chemin('STORAGE_ROOT', 'storage/documents'));
                $tache = $taches->demarrer();
                $tache = $taches->reprendre((string) $tache['id']);

                return $rep->withHeader('Location', self::avecVueClassique(
                    $req,
                    '/archives?verification=' . rawurlencode((string) $tache['id']),
                ))->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', self::avecVueClassique(
                    $req,
                    '/archives?erreur=' . rawurlencode($e->getMessage()),
                ))->withStatus(303);
            }
        });

        // Lot v5-destruction — l'acte n'existe QUE sur confirmation explicite d'un administrateur.
        // La permission de route est déjà `application:administrer` ; le service revérifie en plus la
        // confirmation, le motif et le gel juridique. Aucun DELETE SQL : ligne marquée + journal.
        $app->post('/archives/destruction', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $retour = '/archives?onglet=destruction';
            try {
                if (!self::administrateur($req)) {
                    throw new \RuntimeException('destruction réservée aux administrateurs');
                }
                $ids = array_values(array_map('intval', (array) ($corps['ids'] ?? [])));
                $motif = (string) ($corps['motif'] ?? '');
                $confirmation = (string) ($corps['confirmation'] ?? '') === '1';
                $resultat = Destruction::depuisConfig($config)->detruire($ids, $motif, self::auteur($req), $confirmation);
                $pv = is_array($resultat['pv']) ? (string) ($resultat['pv']['id'] ?? '') : '';
                $location = $retour . '&detruits=' . count($resultat['detruits']) . '&exclus=' . count($resultat['exclus']);
                if ($pv !== '') {
                    $location .= '&pv=' . rawurlencode($pv);
                }

                return $rep->withHeader('Location', $location)->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', $retour . '&destruction_erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        // Durées de conservation par type (nomenclature des métadonnées + table du fonds).
        $app->post('/archives/durees', function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $retour = '/archives?onglet=destruction';
            try {
                if (!self::administrateur($req)) {
                    throw new \RuntimeException('les règles de conservation sont réservées aux administrateurs');
                }
                $durees = [];
                foreach ((array) ($corps['durees'] ?? []) as $type => $annees) {
                    if (is_string($type) && trim($type) !== '' && is_numeric($annees)) {
                        $durees[$type] = (int) $annees;
                    }
                }
                Destruction::depuisConfig($config)->enregistrerDurees($durees, self::auteur($req));

                return $rep->withHeader('Location', $retour . '&durees=1')->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', $retour . '&destruction_erreur=' . rawurlencode($e->getMessage()))->withStatus(303);
            }
        });

        // Téléchargement du procès-verbal PDF : trace probante, jamais modifiable depuis l'écran.
        $app->get('/archives/destructions/{id:[A-Za-z0-9_-]+}/pv.pdf', function (Requete $req, Reponse $rep, array $args) use ($config, $vue): Reponse {
            try {
                if (!self::administrateur($req)) {
                    throw new \RuntimeException('procès-verbal réservé aux administrateurs');
                }
                $service = Destruction::depuisConfig($config);
                $id = (string) ($args['id'] ?? '');
                if ($service->pv($id) === null) {
                    throw new \RuntimeException("procès-verbal $id introuvable");
                }
                $fichier = $service->cheminPdf($id);
                if (!is_file($fichier)) {
                    throw new \RuntimeException("PDF du procès-verbal $id introuvable");
                }
                $rep->getBody()->write((string) file_get_contents($fichier));

                return $rep->withHeader('Content-Type', 'application/pdf')
                    ->withHeader('Content-Disposition', 'attachment; filename="' . $id . '.pdf"')
                    ->withHeader('Cache-Control', 'no-store');
            } catch (Throwable $e) {
                return $vue->rendre($rep, 'erreur.twig', ['code' => 404, 'etape' => 'GET /archives/destructions/{id:[A-Za-z0-9_-]+}/pv.pdf',
                    'cause' => $e->getMessage(), 'reference' => ''], 404);
            }
        });
    }

    /** L'acte de destruction est un geste d'administration, jamais celui d'un lecteur. */
    private static function administrateur(Requete $req): bool
    {
        $session = $req->getAttribute('ged.session');
        $permissions = is_array($session) ? array_values(array_map('strval', (array) ($session['permissions'] ?? []))) : [];

        return in_array('*', $permissions, true) || in_array('application:administrer', $permissions, true);
    }

    /**
     * Onglet Destruction dans le CADRE transposé des Archives : le fournisseur fournit les valeurs
     * réelles, `Ecran` remplace le corps par le partiel Bootstrap (même en-tête, même rail). Le
     * message du PRG et le lien du procès-verbal sont ajoutés ici, jamais lus bruts.
     *
     * @param array<string, mixed> $parametres
     */
    private static function repondreDestruction(Requete $req, Reponse $rep, Config $config, Vue $vue, array $parametres): Reponse
    {
        try {
            $fournisseur = new \Ged\Ui\Maquette\FournisseurArchives($config->racine());
            $valeurs = $fournisseur->valeurs($req);
            $infos = is_array($valeurs['_meta']['destruction_donnees'] ?? null) ? $valeurs['_meta']['destruction_donnees'] : [];
            $infos['csrf'] = Ecrans::jetonCsrf($req);
            $infos['message'] = self::messageDestruction($parametres);
            $infos['erreur'] = self::erreurDestruction($parametres) ?? ($infos['erreur'] ?? null);
            $infos['pv'] = (string) ($parametres['pv'] ?? '');
            $valeurs['_meta']['onglet'] = 'destruction';
            $valeurs['_meta']['destruction_donnees'] = $infos;

            return \Ged\Ui\Maquette\Ecran::depuisRacine($config->racine())
                ->repondre($rep, 'Archives', $valeurs, $req);
        } catch (Throwable $e) {
            return $vue->rendre($rep, 'erreur.twig', ['code' => 500, 'etape' => 'GET /archives?onglet=destruction',
                'cause' => $e->getMessage(), 'reference' => ''], 500);
        }
    }

    private static function auteur(Requete $req): string
    {
        $session = $req->getAttribute('ged.session');

        return is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
    }

    /** @param array<string, mixed> $parametres */
    private static function messageDestruction(array $parametres): ?string
    {
        if ((string) ($parametres['durees'] ?? '') === '1') {
            return 'Durées de conservation enregistrées.';
        }
        if (!isset($parametres['detruits'])) {
            return null;
        }
        $detruits = (int) $parametres['detruits'];
        $exclus = (int) ($parametres['exclus'] ?? 0);
        if ($detruits === 0) {
            return $exclus > 0
                ? 'Aucune pièce détruite : ' . $exclus . ' pièce(s) exclue(s) (gel juridique, échéance non atteinte ou sélection vide).'
                : 'Aucune pièce détruite.';
        }

        return $detruits . ' pièce(s) détruite(s)'
            . ($exclus > 0 ? ', ' . $exclus . ' exclue(s) (gel ou échéance)' : '')
            . '. Le procès-verbal est disponible ci-dessous.';
    }

    /** @param array<string, mixed> $parametres */
    private static function erreurDestruction(array $parametres): ?string
    {
        $erreur = trim((string) ($parametres['destruction_erreur'] ?? ''));

        return $erreur === '' ? null : $erreur;
    }

    /** PRG : conserve la vue classique demandée (Referer) sur l'écran des archives. */
    private static function avecVueClassique(Requete $req, string $location): string
    {
        if (str_contains(strtolower($req->getHeaderLine('Referer')), 'classique=1')) {
            return $location . (str_contains($location, '?') ? '&' : '?') . 'classique=1';
        }

        return $location;
    }

    /**
     * @param array<string,mixed> $donnees
     * @return array<string,mixed>
     */
    public static function filtrerParDroits(array $donnees, Requete $req, Config $config): array
    {
        $session = $req->getAttribute('ged.session');
        if (!is_array($session) || !is_int($session['compte'] ?? null) || in_array('*', $session['permissions'] ?? [], true)) {
            return $donnees;
        }
        try {
            $droits = new DroitsDossiers(Base::pdo($config));
            $compte = $session['compte'];
            $autorise = static function (array $document) use ($droits, $compte): bool {
                $dossier = $droits->dossierPourDocument((int) $document['document_id']);

                return $dossier !== null && $droits->autorise($compte, $dossier, 'lire');
            };
            $donnees['documents'] = array_values(array_filter($donnees['documents'], $autorise));
            $donnees['a_echeance'] = array_values(array_filter($donnees['a_echeance'], $autorise));
            if (isset($donnees['a_detruire']) && is_array($donnees['a_detruire'])) {
                $donnees['a_detruire'] = array_values(array_filter($donnees['a_detruire'], $autorise));
            }
        } catch (Throwable) {
            $donnees['documents'] = [];
            $donnees['a_echeance'] = [];
            $donnees['a_detruire'] = [];
        }

        return $donnees;
    }
}
