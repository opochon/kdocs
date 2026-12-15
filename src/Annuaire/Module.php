<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use Ged\Config;
use Ged\Securite\JournalAudit;
use Ged\Ui\Vue;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Slim\App;
use Throwable;

/**
 * Administration de l'annuaire (R7) : activer, désactiver, tester la connexion, régler la table de
 * correspondance des groupes. L'écran vit dans « Personnes et groupes » (onglet Annuaire) ; les routes
 * sont sous la permission `application:administrer` déclarée par `DroitsRoutes`.
 */
final class Module
{
    /** @param App<\Psr\Container\ContainerInterface> $app */
    public static function enregistrer(App $app, Config $config, Vue $vue): void
    {
        $page = static function (Requete $req, Reponse $rep) use ($config, $vue): Reponse {
            $bascule = \Ged\Ui\Maquette\Bascule::repondre($rep, $req, 'Personnes', $config);
            if ($bascule !== null) {
                return $bascule;
            }

            return $vue->rendre($rep, 'erreur.twig', [
                'code' => 503,
                'etape' => 'GET /administration/annuaire',
                'cause' => 'L’écran Personnes et groupes est indisponible : exécutez tools/installer.php.',
                'reference' => substr(hash('sha256', 'annuaire-ecran:' . microtime()), 0, 10),
            ], 503);
        };
        $app->get('/administration/annuaire', $page);

        $app->post('/administration/annuaire', static function (Requete $req, Reponse $rep) use ($config): Reponse {
            $corps = is_array($req->getParsedBody()) ? $req->getParsedBody() : [];
            $action = (string) ($corps['action'] ?? 'enregistrer');
            $annuaire = new Annuaire(new Configuration($config));
            $retour = ($corps['retour'] ?? '') === 'application' ? '/application' : '/administration/annuaire';
            $ancre = $retour === '/application' ? '#s-6' : '';
            try {
                if ($action === 'detecter') {
                    $configuration = new Configuration($config);
                    $compte = trim((string) ($corps['compte_service'] ?? ''));
                    $secret = trim((string) ($corps['secret'] ?? ''));
                    if ($secret === '') {
                        $secret = (string) ($configuration->secret() ?? '');
                    }
                    $verifier = self::booleen($corps['verifier_certificat'] ?? true);
                    $ecran = new Ecran($config);
                    $ecran->detecter(trim((string) ($corps['domaine'] ?? '')) ?: null,
                        $compte !== '' ? $compte : null, $secret !== '' ? $secret : null, $verifier);

                    return $rep->withHeader('Location', $retour . '?detecte=1' . $ancre)->withStatus(303);
                }
                if ($action === 'tester') {
                    $resultat = $annuaire->testerConnexion(self::reglagesSaisis($corps, false));
                    $droits = (new DroitsPartages($config))->controler(self::booleen($corps['droits_max'] ?? false));
                    $retour .= '?test_ok=' . ($resultat['ok'] ? '1' : '0')
                        . '&test_message=' . rawurlencode($resultat['message'])
                        . '&test_utilisateurs=' . rawurlencode(implode(', ', $resultat['utilisateurs']))
                        . '&test_groupes=' . rawurlencode(implode(', ', $resultat['groupes']))
                        . '&droits_ok=' . ($droits['ok'] ? '1' : '0')
                        . '&droits_message=' . rawurlencode($droits['message']);

                    return $rep->withHeader('Location', $retour . $ancre)->withStatus(303);
                }

                $configuration = new Configuration($config);
                $configuration->enregistrer(self::reglagesSaisis($corps, true));
                $actif = self::booleen($corps['actif'] ?? false);
                self::journaliser($config, self::auteur($req), [
                    'objet' => 'annuaire', 'actif' => $actif,
                    'domaine' => trim((string) ($corps['domaine'] ?? '')),
                    'serveur' => trim((string) ($corps['serveur'] ?? '')),
                    'correspondances' => count((array) ($corps['correspondance_ad'] ?? [])),
                ]);

                return $rep->withHeader('Location', $retour . '?enregistre=1' . $ancre)->withStatus(303);
            } catch (Throwable $e) {
                return $rep->withHeader('Location', $retour . '?erreur=' . rawurlencode($e->getMessage()) . $ancre)->withStatus(303);
            }
        });
    }

    /**
     * @param array<string, mixed> $corps
     * @return array<string, mixed>
     */
    private static function reglagesSaisis(array $corps, bool $avecCorrespondances): array
    {
        $controleurs = preg_split('/[\s,;]+/', trim((string) ($corps['controleurs'] ?? ''))) ?: [];
        $port = (int) ($corps['port'] ?? 0);
        $reglages = [
            'actif' => self::booleen($corps['actif'] ?? false),
            'domaine' => trim((string) ($corps['domaine'] ?? '')),
            'controleurs' => array_values(array_filter(array_map('trim', $controleurs))),
            'serveur' => trim((string) ($corps['serveur'] ?? '')),
            'port' => $port >= 1 && $port <= 65535 ? $port : 0,
            'base_dn' => trim((string) ($corps['base_dn'] ?? '')),
            'compte_service' => trim((string) ($corps['compte_service'] ?? '')),
            'secret' => (string) ($corps['secret'] ?? ''),
            'tls' => (string) ($corps['tls'] ?? 'ldaps') === 'starttls' ? 'starttls' : 'ldaps',
            'verifier_certificat' => self::booleen($corps['verifier_certificat'] ?? false),
            'droits_max' => self::booleen($corps['droits_max'] ?? false),
            'repli_jours' => trim((string) ($corps['repli_jours'] ?? '14')),
        ];
        if ($avecCorrespondances) {
            $paires = [];
            $ads = is_array($corps['correspondance_ad'] ?? null) ? $corps['correspondance_ad'] : [];
            $geds = is_array($corps['correspondance_ged'] ?? null) ? $corps['correspondance_ged'] : [];
            foreach ($ads as $index => $ad) {
                $paires[] = [
                    'ad' => trim((string) $ad),
                    'ged' => trim((string) ($geds[$index] ?? '')),
                ];
            }
            $reglages['correspondances'] = $paires;
        }

        return $reglages;
    }

    private static function booleen(mixed $valeur): bool
    {
        return in_array((string) $valeur, ['1', 'true', 'on', 'oui'], true);
    }

    private static function auteur(Requete $requete): string
    {
        $session = $requete->getAttribute('ged.session');

        return is_array($session) ? (string) ($session['utilisateur'] ?? 'inconnu') : 'inconnu';
    }

    /** @param array<string, scalar|null> $contexte */
    private static function journaliser(Config $config, string $auteur, array $contexte): void
    {
        try {
            (new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'))
                ->ajouter('reglage_annuaire', $auteur, $contexte);
        } catch (Throwable) {
            // Le réglage est enregistré ; un journal indisponible ne doit pas annuler l'opération.
        }
    }
}
