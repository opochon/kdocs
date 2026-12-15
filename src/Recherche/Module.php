<?php

declare(strict_types=1);

namespace Ged\Recherche;

use Ged\Base;
use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Ui\Vue;
use PDO;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;
use Slim\App;
use Throwable;

/**
 * Gestes personnels de l'écran Recherche : enregistrer la recherche courante (nom + requête +
 * filtres) et retirer une recherche enregistrée de la liste. Le retrait ARCHIVE la ligne (statut
 * `archivee`, date et auteur) : aucune donnée n'est supprimée physiquement.
 *
 * Toutes les écritures sont des POST sous session et jeton CSRF (contrôlés par la garde centrale) ;
 * chaque requête SQL est paramétrée et bornée à l'utilisateur de la session.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $app->post('/recherche/enregistrer', function (Requete $requete, Reponse $reponse) use ($config, $vue): Reponse {
            $utilisateur = self::utilisateur($requete);
            if ($utilisateur === '') {
                return self::refuser($vue, $reponse, 'POST /recherche/enregistrer', 'session absente', 403);
            }
            $corps = is_array($requete->getParsedBody()) ? $requete->getParsedBody() : [];
            $retour = self::retour($corps['retour'] ?? null);
            try {
                $service = new RecherchesUtilisateur(self::pdo($config));
                $id = $service->enregistrer(
                    $utilisateur,
                    (string) ($corps['nom'] ?? ''),
                    (string) ($corps['q'] ?? ''),
                    self::filtres($corps),
                );
            } catch (RuntimeException $e) {
                return self::refuser($vue, $reponse, 'POST /recherche/enregistrer', $e->getMessage());
            } catch (Throwable $e) {
                return self::refuser($vue, $reponse, 'POST /recherche/enregistrer',
                    'la recherche enregistrée n’a pas pu être conservée');
            }

            return $reponse->withHeader('Location', self::avecParametre($retour, 'recherche_enregistree', (string) $id))
                ->withStatus(303);
        });

        $app->post('/recherche/enregistrees/{id:[0-9]+}/archiver', function (Requete $requete, Reponse $reponse, array $args) use ($config, $vue): Reponse {
            $utilisateur = self::utilisateur($requete);
            $id = (int) ($args['id'] ?? 0);
            if ($utilisateur === '') {
                return self::refuser($vue, $reponse, 'POST /recherche/enregistrees/' . $id . '/archiver', 'session absente', 403);
            }
            $corps = is_array($requete->getParsedBody()) ? $requete->getParsedBody() : [];
            $retour = self::retour($corps['retour'] ?? null);
            try {
                $archivee = (new RecherchesUtilisateur(self::pdo($config)))->archiver($id, $utilisateur);
            } catch (Throwable $e) {
                return self::refuser($vue, $reponse, 'POST /recherche/enregistrees/' . $id . '/archiver',
                    'la recherche enregistrée n’a pas pu être retirée de la liste');
            }
            if (!$archivee) {
                // Inconnue, déjà archivée ou appartenant à un autre compte : même refus, sans révéler
                // l'existence d'une recherche d'autrui.
                return self::refuser($vue, $reponse, 'POST /recherche/enregistrees/' . $id . '/archiver',
                    'cette recherche enregistrée n’est pas dans votre liste', 404);
            }
            try {
                (new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
                    ->ajouter('recherche_enregistree_archivee', $utilisateur, [
                        'cible' => 'recherche:' . $id,
                        'statut' => 'archivee',
                    ]);
            } catch (Throwable $e) {
                // La trace en base (statut, date, auteur) existe déjà : le journal d'audit indisponible
                // est signalé sans annuler l'archivage.
                error_log('[GEDv2 recherche] trace d’archivage indisponible : ' . $e->getMessage());
            }

            return $reponse->withHeader('Location', self::avecParametre($retour, 'recherche_archivee', '1'))
                ->withStatus(303);
        });
    }

    private static function pdo(Config $config): PDO
    {
        return Base::pdo($config);
    }

    private static function utilisateur(Requete $requete): string
    {
        $session = $requete->getAttribute('ged.session');

        return is_array($session) ? trim((string) ($session['utilisateur'] ?? '')) : '';
    }

    /**
     * @param array<string, mixed> $corps
     * @return array<string, string>
     */
    private static function filtres(array $corps): array
    {
        $filtres = [];
        foreach (RecherchesUtilisateur::FILTRES_CLES as $cle) {
            if (array_key_exists($cle, $corps) && is_scalar($corps[$cle])) {
                $filtres[$cle] = (string) $corps[$cle];
            }
        }

        return RecherchesUtilisateur::normaliserFiltres($filtres);
    }

    /** Retour local uniquement : l'écran Recherche, jamais une autre origine ni une autre page. */
    private static function retour(mixed $brut): string
    {
        $retour = trim((string) $brut);
        if ($retour === '' || str_starts_with($retour, '//') || preg_match('/[\r\n]/', $retour) === 1) {
            return '/recherche';
        }
        $parties = parse_url($retour);
        if (!is_array($parties) || ($parties['path'] ?? '') !== '/recherche') {
            return '/recherche';
        }
        $chemin = '/recherche';
        $query = isset($parties['query']) && is_string($parties['query']) ? $parties['query'] : '';

        return $chemin . ($query === '' ? '' : '?' . $query);
    }

    private static function avecParametre(string $url, string $nom, string $valeur): string
    {
        $parties = parse_url($url);
        $chemin = is_array($parties) && is_string($parties['path'] ?? null) ? $parties['path'] : '/recherche';
        $parametres = [];
        if (is_array($parties) && is_string($parties['query'] ?? null)) {
            parse_str($parties['query'], $parametres);
        }
        unset($parametres['recherche_enregistree'], $parametres['recherche_archivee']);
        $parametres[$nom] = $valeur;

        return $chemin . '?' . http_build_query($parametres);
    }

    private static function refuser(Vue $vue, Reponse $reponse, string $etape, string $cause, int $code = 422): Reponse
    {
        return $vue->rendre($reponse, 'erreur.twig', [
            'code' => $code,
            'etape' => $etape,
            'cause' => $cause,
            'reference' => substr(hash('sha256', $etape . $cause . microtime()), 0, 10),
        ], $code);
    }
}
