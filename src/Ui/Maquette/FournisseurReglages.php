<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Base;
use Ged\Config;
use Ged\Securite\Totp;
use Ged\Ui\Ecrans;
use Ged\Ui\Reglages as ReglagesReels;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;
use Throwable;

/**
 * Fournisseur de l'écran RÉGLAGES : la maquette ne déclare aucune clé
 * (`renderVals()` rend `{}`). Le fournisseur ne fabrique donc pas de valeurs de
 * contrat ; il expose dans `_meta` les préférences RÉELLES du compte et les
 * routes des gestes, que `reglages-maquette.js` pose sur les éléments visibles.
 *
 * Aucune valeur de la maquette (nom, adresse, initiales, dates de délégation)
 * n'est conservée : un champ vide dit « non renseigné ».
 */
final class FournisseurReglages implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $utilisateur = trim((string) ($session['utilisateur'] ?? ''));
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
        $section = (string) ($requete->getQueryParams()['section'] ?? '');
        $erreur = null;
        $donnees = [];
        try {
            $donnees = ReglagesReels::depuisRacine($racine)->donnees($utilisateur, $section, $permissions, $requete->getQueryParams());
        } catch (Throwable $e) {
            $erreur = 'Réglages indisponibles : ' . $e->getMessage();
        }

        $reglages = (array) ($donnees['reglages'] ?? []);
        $nom = trim((string) ($reglages['nom_affiche'] ?? ''));
        if ($nom === '' && $utilisateur !== '') {
            $local = explode('@', $utilisateur)[0];
            $nom = implode(' ', array_map(
                static fn (string $p): string => mb_convert_case($p, MB_CASE_TITLE, 'UTF-8'),
                preg_split('/[._\-]+/', $local) ?: [$local],
            ));
        }

        // État TOTP RÉEL du compte : « activée » ne s'affiche que si la table de
        // double authentification le dit. Une table absente vaut « désactivée ».
        $totpActif = false;
        try {
            $pdo = Base::pdo(new Config($racine));
            $sessionCourante = $requete->getAttribute('ged.session');
            $compte = is_array($sessionCourante) ? ($sessionCourante['compte'] ?? null) : null;
            if (!is_int($compte) || $compte < 1) {
                $requeteCompte = $pdo->prepare('SELECT id FROM comptes WHERE identifiant = ?');
                $requeteCompte->execute([$utilisateur]);
                $compte = (int) ($requeteCompte->fetchColumn() ?: 0);
            }
            if ($compte > 0) {
                $etat = (new Totp($pdo))->etat($compte);
                $totpActif = (bool) ($etat['actif'] ?? false);
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 maquette Reglages] état TOTP indisponible : ' . $e->getMessage());
        }

        return [
            '_meta' => [
                'erreur' => $erreur,
                'totp_actif' => $totpActif,
                'utilisateur' => $utilisateur,
                'nom' => $nom,
                'initiales' => Contexte::initiales($utilisateur),
                'reglages' => $reglages,
                'sections' => (array) ($donnees['sections'] ?? ReglagesReels::SECTIONS),
                'section' => (string) ($donnees['section'] ?? 'reglages-generaux'),
                'langues' => (array) ($donnees['langues'] ?? ReglagesReels::LANGUES),
                'themes' => (array) ($donnees['themes'] ?? ReglagesReels::THEMES),
                'densites' => (array) ($donnees['densites'] ?? ReglagesReels::DENSITES),
                'pages_accueil' => (array) ($donnees['pages_accueil'] ?? ReglagesReels::PAGES_ACCUEIL),
                'affichages' => (array) ($donnees['affichages'] ?? []),
                'modes' => (array) ($donnees['modes'] ?? []),
                'delegues' => (array) ($donnees['delegues'] ?? []),
                'permissions' => $permissions,
                'vues' => (array) ($donnees['vues'] ?? []),
                'message' => (string) ($donnees['message'] ?? ''),
                'csrf' => Ecrans::jetonCsrf($requete),
                'enregistrer_url' => '/reglages',
                'annuler_url' => '/reglages',
                'deconnecter_url' => '/deconnexion',
                'classique_url' => '/reglages',
            ],
        ];
    }

    /**
     * Données de formulaire du service existant (lot v5-brancher-admin2), pour
     * le lecteur connecté et son jeton CSRF. Consommées par le POST `/reglages`
     * et l'oracle ; aucun champ de la maquette n'y entre.
     *
     * @return array<string, mixed>
     */
    public function formulaires(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        if (!is_array($session) || trim((string) ($session['utilisateur'] ?? '')) === '') {
            throw new RuntimeException('Réglages : session utilisateur absente');
        }

        $section = (string) ($requete->getQueryParams()['section'] ?? '');
        $donnees = ReglagesReels::depuisRacine($this->racine)->donnees(
            (string) $session['utilisateur'],
            $section,
            array_values(array_map('strval', (array) ($session['permissions'] ?? []))),
            $requete->getQueryParams(),
        );
        $donnees['csrf'] = Ecrans::jetonCsrf($requete);

        return $donnees;
    }
}
