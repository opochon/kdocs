<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Gestes de l'écran Administration › Application pour la mise à jour :
 * vérification du catalogue (en processus), réglage du mode et de la fenêtre, et déclenchement
 * de la mise à jour ou du retour arrière par le lanceur privilégié installé par l'installateur
 * (`/usr/local/sbin/kged-maj`). Aucune commande arbitraire : le lanceur n'accepte que ses actions
 * fixes, et sudo n'autorise que ces lignes exactes.
 */
final class Module
{
    private const LANCEUR = '/usr/local/sbin/kged-maj';

    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        unset($vue);

        $app->post('/application/mise-a-jour/verifier', static function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $etat = (new MiseAJour($config))->verifier();
                $dispo = is_string($etat['version_disponible'] ?? null) ? $etat['version_disponible'] : '';
                $message = $dispo !== ''
                    ? 'Nouvelle version disponible : ' . $dispo
                    : 'K-GED est à jour.';

                return self::retour($rep, 'verifie', $message);
            } catch (Throwable $e) {
                error_log('[GEDv2 mise à jour] vérification : ' . $e->getMessage());

                return self::retour($rep, 'echec', $e->getMessage());
            }
        });

        $app->post('/application/mise-a-jour/appliquer', static function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                $etat = (new Reglages($config))->lireEtat();
                $cible = is_string($etat['version_disponible'] ?? null) ? $etat['version_disponible'] : '';
                if ($cible === '') {
                    throw new ErreurMiseAJour('aucune version disponible : lancez d’abord une vérification', 'appliquer');
                }
                self::journaliser($config, $req, 'mise_a_jour_lancer', ['version' => $cible]);
                $reglages = new Reglages($config);
                $reglages->ecrireEtat(array_merge($etat, ['en_cours' => true, 'etape' => 'mise à jour demandée', 'erreur' => null]));
                try {
                    self::lancer(self::LANCEUR, 'appliquer');
                } catch (Throwable $e) {
                    $reglages->ecrireEtat(array_merge($etat, ['en_cours' => false, 'etape' => null, 'erreur' => $e->getMessage()]));
                    throw $e;
                }

                return self::retour($rep, 'en_cours', 'Mise à jour vers ' . $cible . ' lancée.');
            } catch (Throwable $e) {
                error_log('[GEDv2 mise à jour] application : ' . $e->getMessage());

                return self::retour($rep, 'echec', $e->getMessage());
            }
        });

        $app->post('/application/mise-a-jour/revenir', static function (Requete $req, Reponse $rep) use ($config): Reponse {
            try {
                self::journaliser($config, $req, 'mise_a_jour_revenir', []);
                $reglages = new Reglages($config);
                $etat = $reglages->lireEtat();
                $reglages->ecrireEtat(array_merge($etat, ['en_cours' => true, 'etape' => 'retour arrière demandé']));
                try {
                    self::lancer(self::LANCEUR, 'revenir');
                } catch (Throwable $e) {
                    $reglages->ecrireEtat(array_merge($etat, ['en_cours' => false, 'etape' => null, 'erreur' => $e->getMessage()]));
                    throw $e;
                }

                return self::retour($rep, 'en_cours', 'Retour à la version précédente lancé.');
            } catch (Throwable $e) {
                error_log('[GEDv2 mise à jour] retour arrière : ' . $e->getMessage());

                return self::retour($rep, 'echec', $e->getMessage());
            }
        });

        $app->post('/application/mise-a-jour/reglages', static function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            try {
                $reglages = (new Reglages($config))->enregistrer([
                    'mode' => $corps['mode'] ?? self::MODE_AVERTIR,
                    'debut' => $corps['debut'] ?? '02:00',
                    'fin' => $corps['fin'] ?? '05:00',
                ]);
                self::journaliser($config, $req, 'mise_a_jour_reglages', [
                    'mode' => $reglages['mode'],
                    'debut' => $reglages['debut'],
                    'fin' => $reglages['fin'],
                ]);

                return self::retour($rep, 'reglages', 'Réglages de mise à jour enregistrés.');
            } catch (Throwable $e) {
                return self::retour($rep, 'echec', $e->getMessage());
            }
        });
    }

    private const MODE_AVERTIR = Reglages::MODE_AVERTIR;

    private static function lancer(string $lanceur, string $action): void
    {
        if (!is_file($lanceur) || !is_executable($lanceur)) {
            throw new ErreurMiseAJour(
                'lanceur de mise à jour absent : ' . $lanceur . ' (relancez l’installateur)',
                'module',
            );
        }
        if (!is_file('/usr/bin/sudo')) {
            throw new ErreurMiseAJour('sudo est requis pour la mise à jour lancée depuis l’administration', 'module');
        }
        $commande = ['/usr/bin/sudo', '-n', $lanceur, $action, '--detache'];
        $descripteurs = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $tuyaux = [];
        $processus = @proc_open($commande, $descripteurs, $tuyaux);
        if (!is_resource($processus)) {
            throw new ErreurMiseAJour('lancement du programme de mise à jour impossible', 'module');
        }
        foreach ($tuyaux as $flux) {
            if (is_resource($flux)) {
                fclose($flux);
            }
        }
        $code = proc_close($processus);
        if ($code !== 0) {
            throw new ErreurMiseAJour('le lanceur privilégié a refusé l’action (code ' . $code . ')', 'module');
        }
    }

    private static function retour(Reponse $rep, string $etat, string $message): Reponse
    {
        return $rep->withHeader('Location', '/application?' . http_build_query([
            'maj' => $etat,
            'message' => mb_substr($message, 0, 300),
        ], '', '&', PHP_QUERY_RFC3986))->withStatus(303);
    }

    /** @param array<string, scalar|null> $contexte */
    private static function journaliser(Config $config, Requete $req, string $action, array $contexte): void
    {
        try {
            $session = $req->getAttribute('ged.session');
            $auteur = is_array($session) ? trim((string) ($session['utilisateur'] ?? '')) : '';
            (new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
                ->ajouter($action, $auteur !== '' ? $auteur : 'inconnu', $contexte);
        } catch (Throwable $e) {
            error_log('[GEDv2 mise à jour] journal d’audit indisponible : ' . $e->getMessage());
        }
    }
}
