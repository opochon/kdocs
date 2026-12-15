<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Apercu\Miniature;
use Ged\Apercu\Source;
use Ged\Config;
use Ged\Socle\Registre;

/**
 * File des vignettes ABSENTES, alimentée par l'écran Documents et vidée hors requête
 * (`php tools/tache.php miniatures`).
 *
 * Une vignette n'est jamais fabriquée pendant un GET : le navigateur qui reçoit un 404 sur
 * `/documents/{id}/miniature` DEMANDE la fabrication (geste court, un identifiant), et le job court la
 * produit sur le poste, puis la route existante la sert au prochain affichage. La file vit dans le
 * registre du fonds (`.ged/miniatures.json`) : elle survit à un redémarrage et se reconstruit avec le
 * dossier, comme les vues et les champs.
 */
final class Miniatures
{
    private const REGISTRE = 'miniatures';

    private readonly Registre $registre;

    public function __construct(private readonly Config $config)
    {
        $this->registre = new Registre($config);
    }

    /** Demande la vignette d'un document ; idempotent, borne à 500 demandes en attente. */
    public function demander(int $id): void
    {
        if ($id < 1) {
            return;
        }
        $this->registre->modifier(self::REGISTRE, static function (array $etat) use ($id): array {
            $attente = isset($etat['attente']) && is_array($etat['attente']) ? array_values(array_map('intval', $etat['attente'])) : [];
            if (!in_array($id, $attente, true) && count($attente) < 500) {
                $attente[] = $id;
            }
            $etat['attente'] = $attente;

            return $etat;
        });
    }

    /** @return list<int> identifiants en attente, dans l'ordre de demande */
    public function attente(): array
    {
        $etat = $this->registre->lire(self::REGISTRE, ['attente' => []]);

        return isset($etat['attente']) && is_array($etat['attente'])
            ? array_values(array_filter(array_map('intval', $etat['attente']), static fn (int $id): bool => $id > 0))
            : [];
    }

    /**
     * Produit au plus `$limite` vignettes en attente (job court et reprenable). Une pièce disparue ou
     * un format sans outil de rendu n'est pas une panne du produit : la demande est retirée et la
     * raison est rendue, jamais un échec muet.
     *
     * @return array{demandees:int, faites:int, ignorees:int, restant:int, raisons:list<string>}
     */
    public function traiter(int $limite = 20): array
    {
        $limite = max(1, min(200, $limite));
        $source = Source::depuis($this->config);
        $dossier = Miniature::dossier($source);
        $generateur = new Miniature();
        $faites = 0;
        $ignorees = 0;
        $raisons = [];
        $traitees = [];

        foreach (array_slice($this->attente(), 0, $limite) as $id) {
            $traitees[] = $id;
            $piece = $source->parId($id);
            if ($piece === null || !$piece->existe()) {
                $ignorees++;
                $raisons[] = "document $id introuvable";
                continue;
            }
            $dossierPiece = $piece->racineSource !== null
                ? Miniature::dossierDepuisRacine($piece->racineSource)
                : $dossier;
            $raison = $generateur->generer($piece, Miniature::cheminVignette($piece, $dossierPiece));
            if ($raison === null) {
                $faites++;
            } else {
                $ignorees++;
                $raisons[] = "document $id : $raison";
            }
        }

        if ($traitees !== []) {
            $this->registre->modifier(self::REGISTRE, static function (array $etat) use ($traitees): array {
                $attente = isset($etat['attente']) && is_array($etat['attente']) ? array_map('intval', $etat['attente']) : [];
                $etat['attente'] = array_values(array_filter($attente, static fn (int $id): bool => !in_array($id, $traitees, true)));

                return $etat;
            });
        }

        return ['demandees' => count($traitees), 'faites' => $faites, 'ignorees' => $ignorees,
            'restant' => count($this->attente()), 'raisons' => $raisons];
    }
}
