<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Config;
use Ged\Socle\EcranMetadonnees;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Fournisseur de l'écran MÉTADONNÉES : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Metadonnees.js`),
 * calculées depuis la nomenclature réelle (`Ged\Socle\EcranMetadonnees` :
 * types, compteurs de documents, champs typés et liste de valeurs).
 *
 * Les textes figés de la maquette (noms de types, nombre de documents, nature et
 * format des champs, indices de reconnaissance) deviennent des valeurs. Les
 * gestes (`pick`, menus) restent au JS de l'écran.
 */
final class FournisseurMetadonnees implements Fournisseur
{
    /** @var list<string> */
    private const COULEURS = ['#0f6cbd', '#038387', '#8764b8', '#ca5010', '#498205', '#c4314b'];

    /** @var array<string, string> */
    private const NATURES = [
        'texte' => 'Texte', 'nombre' => 'Nombre', 'montant' => 'Montant', 'date' => 'Date',
        'liste' => 'Liste', 'booleen' => 'Booléen', 'url' => 'URL', 'lien' => 'Lien',
    ];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $donnees = (new EcranMetadonnees(new Config($racine)))
            ->donnees($requete->getQueryParams(), '');

        $types = [];
        foreach ($donnees['types'] as $index => $type) {
            $actif = isset($donnees['typeChoisi']['id']) && (int) $donnees['typeChoisi']['id'] === (int) $type['id'];
            $types[] = [
                'nom' => (string) $type['nom'],
                'n' => (int) $type['documents'],
                'coul' => self::COULEURS[$index % count(self::COULEURS)],
                // Le choix d'un type est une URL réelle : le JS de l'écran la suit sans second calcul.
                'pick' => '/metadonnees?type=' . (int) $type['id'],
                'style' => self::styleType($actif),
            ];
        }

        $choisi = $donnees['typeChoisi'];
        $cur = [
            'nom' => $choisi === null ? '' : (string) $choisi['nom'],
            'n' => $choisi === null ? 0 : (int) $choisi['documents'],
            'rangement' => $choisi === null ? '—' : (string) $choisi['rangement'],
            'indices' => $choisi === null ? '—' : self::indices((array) ($choisi['indices'] ?? [])),
            'workflow' => $choisi === null ? '—' : (string) ($choisi['workflow'] ?? '—'),
        ];

        $champs = [];
        foreach ($donnees['champsDuType'] as $champ) {
            $champs[] = [
                'nom' => (string) $champ['nom'],
                'nature' => self::NATURES[(string) $champ['nature']] ?? (string) $champ['nature'],
                'format' => self::format($champ),
                'obl' => (bool) ($champ['obligatoire'] ?? false) ? 'Oui' : 'Non',
            ];
        }

        return [
            'types' => $types,
            'cur' => $cur,
            'champs' => $champs,
            // Canal technique (hors contrat visuel) : l'onglet demandé et les règles de classement
            // réellement listées, pour que « Règles de classement » ait SON contenu dans le cadre.
            '_meta' => [
                'onglet' => (string) ($donnees['onglet'] ?? 'types'),
                'regles_classement' => is_array($donnees['reglesClassement'] ?? null)
                    ? array_values(array_filter($donnees['reglesClassement'], 'is_array')) : [],
                'correspondances' => is_array($donnees['correspondances'] ?? null)
                    ? array_values(array_filter($donnees['correspondances'], 'is_array')) : [],
                'test_regle' => (string) ($donnees['testRegle'] ?? ''),
                'test_pieces' => (int) ($donnees['testPieces'] ?? 0),
                'regle_modifiee' => (string) ($donnees['regleModifiee'] ?? ''),
                // Émetteurs : registre canonique avec ses alias, doublons probables proposés à
                // l'administrateur, et message de confirmation après une fusion.
                'emetteurs' => is_array($donnees['emetteurs'] ?? null)
                    ? array_values(array_filter($donnees['emetteurs'], 'is_array')) : [],
                'doublons_emetteurs' => is_array($donnees['doublonsEmetteurs'] ?? null)
                    ? array_values(array_filter($donnees['doublonsEmetteurs'], 'is_array')) : [],
                'fusion_emetteur' => (string) ($donnees['fusionEmetteur'] ?? ''),
                // Étiquettes RÉELLES (actives et en veille) et leur parenté : l'onglet « Étiquettes »
                // garde son administration dans le cadre unique (création, couleur, parent, veille).
                'etiquettes' => is_array($donnees['etiquettes'] ?? null)
                    ? array_values(array_filter($donnees['etiquettes'], 'is_array')) : [],
                'parents_etiquette' => is_array($donnees['parentsEtiquettePossibles'] ?? null)
                    ? array_values(array_filter($donnees['parentsEtiquettePossibles'], 'is_array')) : [],
                'couleur_etiquette' => (string) ($donnees['couleurEtiquetteDefaut'] ?? '#8aa1b1'),
                // Listes de valeurs nommees (famille M-Files no 1) : l'onglet « Listes » les
                // administre dans le cadre unique ; les valeurs RETIREES restent lisibles (trace).
                'listes' => is_array($donnees['listes'] ?? null)
                    ? array_values(array_filter($donnees['listes'], 'is_array')) : [],
                'listes_pour_champ' => is_array($donnees['listesPourChamp'] ?? null)
                    ? array_values(array_filter($donnees['listesPourChamp'], 'is_array')) : [],
                // Carte dynamique de la classe choisie : proprietes attendues, obligation, valeurs.
                'carte_apercu' => is_array($donnees['carteApercu'] ?? null) ? $donnees['carteApercu'] : null,
                'type_choisi' => $choisi === null ? 0 : (int) ($choisi['id'] ?? 0),
                'type_cle' => $choisi === null ? '' : \Ged\Socle\Fichiers::slug((string) ($choisi['nom'] ?? '')),
                'types_champ' => array_map(static fn (array $t): array => [
                    'id' => (int) ($t['id'] ?? 0), 'nom' => (string) ($t['nom'] ?? ''),
                ], array_values(array_filter($donnees['types'] ?? [], 'is_array'))),
            ],
        ];
    }

    private static function styleType(bool $actif): string
    {
        return 'kg-nav-item' . ($actif ? ' kg-nav-item--actif' : '');
    }

    /** @param list<string> $indices */
    private static function indices(array $indices): string
    {
        // Regrouper les variantes pour l’affichage sans modifier les motifs de reconnaissance.
        $propres = [];
        foreach ($indices as $indice) {
            $texte = trim((string) $indice);
            if ($texte === '') {
                continue;
            }
            $minuscules = mb_strtolower($texte);
            $decompose = \Normalizer::normalize($minuscules, \Normalizer::FORM_D) ?: $minuscules;
            $cle = preg_replace('/\p{Mn}+/u', '', $decompose) ?? $minuscules;
            if (!isset($propres[$cle]) || $cle !== $decompose) {
                $propres[$cle] = $texte;
            }
        }
        if ($propres === []) {
            return '—';
        }

        return '« ' . implode(' », « ', array_slice($propres, 0, 4)) . ' »';
    }

    /** @param array<string, mixed> $champ */
    private static function format(array $champ): string
    {
        $liste = trim((string) ($champ['liste'] ?? ''));
        if ($liste !== '') {
            return 'Liste « ' . $liste . ' »';
        }
        $options = array_values(array_filter(array_map('strval', (array) ($champ['options'] ?? [])), static fn (string $o): bool => $o !== ''));
        if ($options !== []) {
            return implode(' / ', $options);
        }

        return match ((string) $champ['nature']) {
            'date' => 'JJ.MM.AAAA',
            'montant' => 'CHF, 2 décimales',
            'nombre' => 'nombre',
            'booleen' => 'Oui / Non',
            'url' => 'adresse web',
            'lien' => 'document lié',
            default => 'libre',
        };
    }
}
