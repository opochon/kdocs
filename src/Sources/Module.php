<?php

declare(strict_types=1);

namespace Ged\Sources;

use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Ui\Page;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Routes de gestion des dossiers sources, servies dans Application › Stockage.
 *
 * L'écran Application affiche la liste et les formulaires ; ce module ne fait qu'enregistrer une
 * source (création ou mise à jour) sous `application:administrer` et journalise le geste. Aucune
 * suppression de source n'est exposée : une source retirée garderait ses documents indexés orphelins.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        // Écran de SANTÉ PAR SOURCE : indexée, dernier instantané, dernière sauvegarde et destination,
        // prochaine exécution, alerte. Lecture seule, réservé à l'administration comme l'écran Application.
        $app->get('/sources/sante', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            try {
                $donnees = (new Sante($config))->donnees();
            } catch (Throwable $e) {
                $donnees = ['sources' => [], 'receptions' => [], 'alertes' => ['santé des sources indisponible : ' . $e->getMessage()],
                    'sauvegarde' => [], 'planification' => [], 'instantane' => null, 'le' => ''];
            }

            return Page::repondre($rep, $req, $vue, 'Santé des sources', 'pages/sante-sources.twig', $donnees,
                'application', 'ecran-sante-sources');
        });

        $app->post('/application/sources', function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $session = $req->getAttribute('ged.session');
            $acteur = is_array($session) && (string) ($session['utilisateur'] ?? '') !== ''
                ? (string) $session['utilisateur'] : 'inconnu';
            $corps = $req->getParsedBody();
            $corps = is_array($corps) ? $corps : [];
            $etape = 'POST /application/sources';
            try {
                $sources = new Sources($config);
                // Le schéma est posé par les outils CLI (migration M261215000200SourcesDossiers) ;
                // une requête HTTP n'installe jamais de table, elle assure seulement la source par défaut.
                $sources->assurerDefaut();
                $id = isset($corps['id']) && is_numeric($corps['id']) && (int) $corps['id'] > 0
                    ? (int) $corps['id'] : null;
                $enregistre = $sources->enregistrer($corps, $id);
                $source = $sources->parId($enregistre);
                $cheminSource = $source === null ? null : $source['chemin'];
                $montageType = $sources->typeMontage($cheminSource);
                $distant = $sources->estDistante($cheminSource);
                $choixExplicite = array_key_exists('lecture_seule', $corps) ? 'oui' : 'non';
                try {
                    $journal = new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
                    $journal->ajouter($id === null ? 'creation_source' : 'modification_source', $acteur, [
                        'cible' => 'source:' . $enregistre,
                        'nom' => (string) ($source['nom'] ?? ''),
                        'lecture_seule' => ($source['lecture_seule'] ?? false) ? 'oui' : 'non',
                        'montage_type' => $montageType ?? ($distant ? 'inconnu' : 'local'),
                        'choix_explicite' => $choixExplicite,
                    ]);
                    // Toute écriture sur une source distante est un choix explicite : elle est tracée
                    // par une action dédiée, lisible dans le journal d'audit.
                    if ($source !== null && !$source['lecture_seule'] && $distant) {
                        $journal->ajouter('source_ecriture_explicite', $acteur, [
                            'cible' => 'source:' . $enregistre,
                            'nom' => (string) $source['nom'],
                            'chemin' => (string) ($cheminSource ?? ''),
                            'montage_type' => $montageType ?? 'inconnu',
                            'mode' => 'rw',
                            'choix_explicite' => 'oui',
                        ]);
                    }
                } catch (Throwable $e) {
                    error_log('[GEDv2 sources] journalisation de la source impossible : ' . $e->getMessage());
                }

                return $rep->withHeader('Location', '/application?sources='
                    . ($id === null ? 'creee' : 'modifiee') . '#s-3')->withStatus(303);
            } catch (ErreurSource $e) {
                return $vue->rendre($rep, 'erreur.twig', [
                    'code' => $e->statut,
                    'etape' => $etape,
                    'cause' => $e->cause,
                    'reference' => substr(hash('sha256', 'source:' . $e->cause . microtime()), 0, 10),
                ], $e->statut);
            } catch (Throwable $e) {
                error_log('[GEDv2 sources] ' . $etape . ' : ' . $e->getMessage());

                return $vue->rendre($rep, 'erreur.twig', [
                    'code' => 500,
                    'etape' => $etape,
                    'cause' => 'enregistrement de la source impossible : ' . $e->getMessage(),
                    'reference' => substr(hash('sha256', 'source-erreur:' . microtime()), 0, 10),
                ], 500);
            }
        });
    }
}
