<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Ui\Corbeille;
use Ged\Ui\Ecrans;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Fournisseur de l'écran CORBEILLE : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/Corbeille.js`),
 * calculées depuis le fonds réel (`Ged\Ui\Corbeille`, lecture seule) et la
 * session courante (jeton CSRF de restauration / purge).
 *
 * Les textes figés de la maquette deviennent des valeurs : le nombre de
 * sélectionnés, le poids total, l'état de chaque pièce et le volet de détail.
 * Aucune suppression : la corbeille restaure ; seul un administrateur purge,
 * explicitement, et une pièce sous conservation légale est refusée.
 */
final class FournisseurCorbeille implements Fournisseur
{
    private const ICONE_DOCUMENT = 'M4 1.5h8l4 4v13H4z';

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $donnees = Corbeille::depuisRacine($this->racine)->donnees();
        $items = [];
        foreach ($donnees['documents'] as $document) {
            $id = (int) $document['id'];
            $emplacement = self::emplacement((string) $document['chemin']);
            $etat = (string) $document['etat'];
            $gel = (bool) $document['gel_juridique'];
            $champs = [
                ['libelle' => 'Emplacement d’origine', 'valeur' => $emplacement, 'mono' => true],
                ['libelle' => 'Supprimé le', 'valeur' => (string) $document['supprime_le']],
                ['libelle' => 'Supprimé par', 'valeur' => (string) ($document['supprime_par'] !== '' ? $document['supprime_par'] : '—')],
                ['libelle' => 'Taille', 'valeur' => (string) $document['taille_lisible']],
                ['libelle' => 'État', 'valeur' => $etat],
            ];
            $detail = [
                'titre' => (string) $document['titre'],
                'sous_titre' => 'Document à la corbeille',
                'champs' => $champs,
            ];
            $items[] = [
                'id' => $id,
                'n' => (string) $document['titre'],
                'o' => $emplacement,
                'le' => substr((string) $document['supprime_le'], 0, 10),
                'par' => (string) ($document['supprime_par'] !== '' ? $document['supprime_par'] : '—'),
                'purge' => $etat,
                'sel' => false,
                'gel' => $gel,
                'ico' => self::ICONE_DOCUMENT,
                'fond' => '#fff',
                'trait' => '#8a8886',
                'pc' => $gel ? '#835b00' : '#616161',
                'restaurer_url' => '/corbeille/' . $id . '/restaurer',
                'purger_url' => '/corbeille/' . $id . '/purger',
                'detailJson' => (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'style' => '',
            ];
        }

        $parametres = $requete->getQueryParams();
        $total = count($items);
        $taille = (string) $donnees['total_taille'];

        return [
            'items' => $items,
            'total' => $total,
            'taille' => $taille,
            'selection_nombre' => 0,
            'selection_texte' => '0 sélectionné sur ' . $total . ' · ' . $taille,
            'restaurer_desactive' => true,
            'message' => (string) ($parametres['purge'] ?? '') !== '',
            'indisponible' => !(bool) $donnees['disponible'],
            'vide' => $items === [],
            'csrf' => Ecrans::jetonCsrf($requete),
        ];
    }

    /** Emplacement d'origine lisible : « 2026/Facture/x.pdf » → « 2026 › Facture ». */
    private static function emplacement(string $chemin): string
    {
        $parties = array_values(array_filter(explode('/', str_replace('\\', '/', $chemin)), static fn (string $p): bool => $p !== ''));
        if (count($parties) <= 1) {
            return '—';
        }
        array_pop($parties);

        return implode(' › ', $parties);
    }
}
