<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Config;
use Ged\SourcesDistantes\Ecran as EcranSources;
use Ged\Ui\Ecrans;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran SOURCES DISTANTES : `/sources-distantes` et
 * `/administration/sources-distantes` rendent le gabarit composé
 * `templates/maquette/pages/SourcesDistantes.twig` (pas de capture de maquette
 * dédiée : la composition reprend le cadre et le modèle de la maquette
 * Application, comme le lot v5-sources-distantes).
 *
 * Les données viennent de `Ged\SourcesDistantes\Ecran` : sources lisibles par
 * le compte, éléments indexés, recherche bornée, journal et cache. La lecture
 * seule est le mode par défaut ; les écritures restent des POST CSRF des routes
 * existantes. Les jetons OAuth ne sont NI affichés NI journalisés : la garde
 * `sansSecret()` retire toute clé sensible avant le rendu.
 */
final class FournisseurSourcesDistantes implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
        $compte = is_int($session['compte'] ?? null) ? (int) $session['compte'] : null;
        $administrateur = in_array('*', $permissions, true);
        $parametres = $requete->getQueryParams();
        $domaines = $requete->getParsedBody();
        $parametres = array_merge($parametres, is_array($domaines) ? $domaines : []);
        $csrf = Ecrans::jetonCsrf($requete);

        $donnees = [];
        $erreur = null;
        try {
            $pdo = \Ged\Base::pdo($config);
            $donnees = (new EcranSources($config, $pdo))->donnees(
                $parametres,
                $csrf,
                $compte,
                $administrateur,
            );
        } catch (Throwable $e) {
            $erreur = 'sources distantes indisponibles : ' . $e->getMessage();
        }

        $donnees['ok'] = (string) ($parametres['ok'] ?? '');
        $donnees['message'] = (string) ($parametres['message'] ?? '');
        $donnees['erreur_ecran'] = (string) ($parametres['erreur'] ?? '');
        $donnees['peut_administrer'] = $administrateur;
        $donnees['erreur'] ??= $erreur;
        // Le contrat ne déclare pas cet écran (pas de source maquette) : les inclusions
        // communes sont posées par le fournisseur, comme pour l'alias MatricePermissions.
        $contexte = new Contexte($racine, $requete);
        // Lot v5-chirurgie-1 : le rail doit marquer Sources distantes, pas Application.
        $donnees['_inc'] = [$contexte->entete(), $contexte->rail('sources-distantes')];
        $donnees['_meta'] = [
            // Le titre du document reste un libellé métier lisible (sans la clé du gabarit).
            'titre_ecran' => 'Sources distantes',
            'lecture_seule' => true,
            'csrf' => $csrf,
            'connecter_url' => '/sources-distantes/connecter',
            'oauth_url' => '/sources-distantes/connexion/',
            'recherche_url' => '/sources-distantes',
            'etat_url' => '/sources-distantes/etat',
            'cache_vider_url' => '/sources-distantes/cache/vider',
            'synchroniser_url' => '/sources-distantes/{id}/synchroniser',
            'tranche_url' => '/sources-distantes/{id}/tranche',
            'rapatrier_url' => '/sources-distantes/{id}/rapatrier',
            'envoyer_url' => '/sources-distantes/{id}/envoyer',
            'classique_url' => '/sources-distantes',
        ];

        return self::sansSecret($donnees);
    }

    /**
     * Aucun jeton, secret ou en-tête d'autorisation ne doit atteindre le HTML ni
     * le JSON de l'écran. La garde est récursive et nomme ce qu'elle retire.
     *
     * @param array<string, mixed> $valeurs
     * @return array<string, mixed>
     */
    private static function sansSecret(array $valeurs): array
    {
        foreach ($valeurs as $cle => $valeur) {
            if (preg_match('/(jeton|token|secret|authorization|bearer|mot_de_passe|password)/i', (string) $cle) === 1) {
                unset($valeurs[$cle]);
                continue;
            }
            if (is_array($valeur)) {
                $valeurs[$cle] = self::sansSecret($valeur);
            }
        }

        return $valeurs;
    }
}
