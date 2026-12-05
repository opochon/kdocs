<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Config;
use Ged\Ui\Ecrans;
use Ged\Workflows\Ecran as EcranWorkflows;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran CONCEPTEUR : la maquette ne déclare aucune clé
 * (`renderVals()` rend `{}`). Le fournisseur n'invente donc pas de données de
 * contrat ; il expose dans `_meta` le circuit RÉEL (nom, gabarit, état, étapes
 * et liens) que `concepteur-maquette.js` pose sur les éléments visibles.
 *
 * Le vrai éditeur (formulaires, graphe, enregistrement CSRF) reste servi par
 * `?classique=1` : la bascule ne retire aucune fonction.
 */
final class FournisseurConcepteur implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $query = $requete->getQueryParams();
        $id = (int) ($query['circuit'] ?? 0);
        $erreur = null;
        $donnees = [];
        if ($id > 0) {
            try {
                $donnees = (array) (EcranWorkflows::depuisRacine($racine)->editeur($id, $query) ?? []);
            } catch (Throwable $e) {
                $erreur = 'circuit illisible : ' . $e->getMessage();
            }
        }
        $circuit = (array) ($donnees['circuit'] ?? []);
        $graphe = (array) ($donnees['graphe'] ?? []);
        $noeuds = [];
        foreach ((array) ($graphe['noeuds'] ?? []) as $noeud) {
            if (!is_array($noeud)) {
                continue;
            }
            $noeuds[] = [
                'id' => (string) ($noeud['id'] ?? ''),
                'genre' => (string) ($noeud['genre'] ?? ''),
                'type' => (string) ($noeud['type'] ?? ''),
                'nom' => (string) ($noeud['nom'] ?? $noeud['config']['nom'] ?? $noeud['config']['libelle'] ?? ''),
            ];
        }

        return [
            '_meta' => [
                'erreur' => $erreur !== null ? $erreur : ($id <= 0 ? 'circuit non demandé' : ($donnees === [] ? 'ce circuit n’existe pas' : null)),
                'circuit' => [
                    'id' => (int) ($circuit['id'] ?? $id),
                    'nom' => (string) ($circuit['nom'] ?? ''),
                    'gabarit' => (string) ($circuit['gabarit'] ?? ''),
                    'actif' => (bool) ($circuit['actif'] ?? false),
                    'regles' => (int) ($circuit['regles'] ?? 0),
                ],
                'noeuds' => $noeuds,
                'liens' => count((array) ($graphe['liens'] ?? [])),
                'documents' => count((array) ($donnees['documents'] ?? [])),
                'editeur_url' => $id > 0 ? '/workflows/circuits/' . $id . '/editeur?classique=1' : '/workflows?classique=1',
                'workflows_url' => '/workflows',
                'essai_url' => '/workflows/essai',
                'csrf' => Ecrans::jetonCsrf($requete),
            ],
        ];
    }
}
