<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Ui\Rail;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Valeurs COMMUNES à tous les écrans transposés : en-tête (initiales du lecteur)
 * et rail (compteurs réels « À traiter » et « Workflows », élément actif,
 * entrées d'administration filtrées par les permissions de la session).
 *
 * Aucune valeur de maquette ne subsiste : un compteur affiché est celui du
 * fonds réel, une entrée de menu pointe sa vraie route. Une requête absente
 * (rendu de test, mesure) rend des listes vides : le gabarit reste rendable.
 */
final class Contexte
{
    /** @var array<string, string> Tracés SVG de la maquette, par clé d'icône du rail. */
    private const ICONES = [
        'maison' => 'M3 8l6-5 6 5v7H3zM7 15v-4h4v4',
        'boite' => 'M2 10l2-6h10l2 6v5H2zM2 10h4l1 2h4l1-2h4',
        'docs' => 'M3 2h5v14H3zM10 2h5v14h-5z',
        'loupe' => 'M8 3a5 5 0 110 10A5 5 0 018 3zM12 12l4 4',
        'partage' => 'M5 9a2 2 0 110 .1M13 4a2 2 0 110 .1M13 14a2 2 0 110 .1M7 8l4-3M7 10l4 3',
        'etoile' => 'M9 2l2 5h5l-4 3 2 5-5-3-5 3 2-5-4-3h5z',
        'flux' => 'M3 4h4v4H3zM11 10h4v4h-4zM7 6h4v6',
        'corbeille' => 'M3 5h12M7 5V3h4v2M5 5l1 11h6l1-11',
        'liste' => 'M3 4h12M3 9h12M3 14h12',
        'gens' => 'M6 8a2.5 2.5 0 100-5 2.5 2.5 0 000 5zM1.5 15c0-2.5 2-4 4.5-4s4.5 1.5 4.5 4M12 8a2 2 0 100-4M13 11c2 .3 3.5 1.6 3.5 4',
        'depot' => 'M9 2v9M5 7l4 4 4-4M2 12v4h14v-4',
        'journal' => 'M4 2h10v14H4zM7 6h4M7 9h4M7 12h2',
        'archive' => 'M2 3h14v4H2zM3 7v9h12V7M7 10h4',
        'app' => 'M9 6a3 3 0 110 6 3 3 0 010-6zM9 1v3M9 14v3M1 9h3M14 9h3',
        'horloge' => 'M9 2a7 7 0 110 14A7 7 0 019 2zM9 5v4l3 2',
        'moi' => 'M9 8a3 3 0 100-6 3 3 0 000 6zM3 16c0-3 2.5-5 6-5s6 2 6 5',
    ];

    /** @var array<string, string> Clé du rail applicatif → icône de la maquette. */
    private const ICONE_RAIL = [
        'maison' => 'maison', 'inbox' => 'boite', 'biblio' => 'docs', 'loupe' => 'loupe',
        'partage' => 'partage', 'favori' => 'etoile', 'flux' => 'flux', 'corbeille' => 'corbeille',
        'vue' => 'liste', 'depot' => 'depot', 'journal' => 'journal', 'horloge' => 'horloge',
        'archives' => 'archive', 'application' => 'app', 'reglages' => 'moi', 'gens' => 'gens',
    ];

    /** @var array<string, string> Valeurs `actif` de la maquette → identifiant du rail. */
    private const ACTIF = [
        'accueil' => 'tableau-de-bord', 'atraiter' => 'a-traiter', 'documents' => 'explorateur',
        'recherche' => 'recherche', 'partages' => 'partages', 'monespace' => 'favoris',
        'workflows' => 'workflows', 'corbeille' => 'corbeille', 'metadonnees' => 'metadonnees',
        'personnes' => 'comptes', 'depot' => 'depot-fileserver', 'journaux' => 'journaux',
        'instantanes' => 'instantanes', 'archives' => 'archives', 'application' => 'application',
        'reglages' => 'reglages',
    ];

    /**
     * Données du rail calculées UNE fois par rendu (l'en-tête y lit aussi les vues du compte).
     *
     * @var array<string, mixed>|null
     */
    private ?array $railCache = null;

    public function __construct(private readonly string $racine, private readonly ?Requete $requete = null)
    {
    }

    /**
     * Valeurs de l'en-tête commun. Lot v5-e2e-admin : le menu du compte (avatar) reste
     * celui de l'ancien en-tête — « Mes réglages » et les vues enregistrées du fonds y
     * sont accessibles depuis TOUS les écrans, y compris les gabarits transposés.
     *
     * @return array{initiales:string, utilisateur:string, vues:list<array<string,mixed>>}
     */
    public function entete(): array
    {
        $session = $this->requete?->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $utilisateur = (string) ($session['utilisateur'] ?? '');
        $vues = [];
        foreach ((array) ($this->donneesRail()['vues'] ?? []) as $vue) {
            if (is_array($vue)) {
                $vues[] = $vue;
            }
        }

        return ['initiales' => self::initiales($utilisateur), 'utilisateur' => $utilisateur, 'vues' => $vues];
    }

    /**
     * Rail réel du compte, calculé une seule fois : l'en-tête (vues) et le rail
     * (compteurs, entrées) lisent le MÊME état, sans double lecture de la base.
     *
     * @return array<string,mixed>
     */
    private function donneesRail(): array
    {
        if ($this->railCache !== null) {
            return $this->railCache;
        }
        if ($this->requete === null) {
            return $this->railCache = ['principales' => [], 'sections' => [], 'vues' => []];
        }
        $session = $this->requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $compte = is_int($session['compte'] ?? null) ? (int) $session['compte'] : null;
        $permissions = array_values(array_map('strval', (array) ($session['permissions'] ?? [])));
        $administrateur = in_array('*', $permissions, true);

        return $this->railCache = Rail::depuisRacine($this->racine, $compte, $administrateur, $permissions)->donnees();
    }

    /**
     * @return array{titre:string, haut:list<array<string,mixed>>, admin:list<array<string,mixed>>, bas:list<array<string,mixed>>}
     */
    public function rail(string $actif): array
    {
        if ($this->requete === null) {
            return ['titre' => 'Administration', 'haut' => [], 'admin' => [], 'bas' => []];
        }
        $rail = $this->donneesRail();
        $actifRail = self::ACTIF[$actif] ?? $actif;

        $haut = [];
        foreach ($rail['principales'] as $entree) {
            $haut[] = $this->entree(
                (string) $entree['id'],
                (string) $entree['libelle'],
                (string) $entree['icone'],
                $entree['compte'] === null ? '' : (string) $entree['compte'],
                (string) $entree['url'],
                $actifRail,
            );
        }
        $admin = [];
        foreach ($rail['sections'] as $section) {
            if ($section['titre'] !== 'Administration') {
                continue;
            }
            foreach ($section['entrees'] as $entree) {
                $admin[] = $this->entree(
                    (string) $entree['id'],
                    (string) $entree['libelle'],
                    (string) $entree['icone'],
                    '',
                    (string) $entree['url'],
                    $actifRail,
                );
            }
        }
        $bas = [$this->entree('reglages', 'Mes réglages', 'moi', '', '/reglages', $actifRail)];

        // `titre` est une valeur RÉELLE du cadre : sans elle, le garde-fou « zéro donnée de
        // maquette » retirait le mot « Administration » sur les écrans dont le contexte ne le
        // portait pas ailleurs. Le gabarit lit son libellé littéral ; cette clé le protège.
        return ['titre' => 'Administration', 'haut' => $haut, 'admin' => $admin, 'bas' => $bas];
    }

    /** @return array<string, mixed> */
    private function entree(string $id, string $libelle, string $icone, string $badge, string $href, string $actif): array
    {
        // L'état actif est porté par `aria-current` et la feuille du composant Rail,
        // jamais par un style en ligne : le cadre reste identique d'un écran à
        // l'autre quand la comparaison neutralise `aria-current` (R10).
        $style = 'display:flex;align-items:center;gap:10px;height:36px;padding:0 16px;text-decoration:none;color:#242424;';

        return [
            'label' => $libelle,
            'ico' => self::ICONES[self::ICONE_RAIL[$icone] ?? 'liste'],
            'badge' => $badge,
            'href' => $href,
            'testid' => 'menu-' . $id,
            'actif' => $id === $actif,
            'style' => $style,
            'badgeStyle' => $badge !== ''
                ? 'margin-left:auto;font-size:12px;background:#0f6cbd;color:#fff;border-radius:10px;padding:0 7px;font-weight:400'
                : 'display:none',
        ];
    }

    /** Initiales du lecteur : « olivier.p@… » → OP, « testeur@… » → TE, anonyme → « ? ». */
    public static function initiales(string $utilisateur): string
    {
        $local = trim(explode('@', $utilisateur)[0]);
        if ($local === '') {
            return '?';
        }
        $parties = preg_split('/[._\-\s]+/', $local) ?: [];
        $parties = array_values(array_filter($parties, static fn (string $p): bool => $p !== ''));
        if (count($parties) >= 2) {
            return mb_strtoupper(mb_substr($parties[0], 0, 1) . mb_substr($parties[count($parties) - 1], 0, 1));
        }

        return mb_strtoupper(mb_substr($local, 0, 2));
    }
}
