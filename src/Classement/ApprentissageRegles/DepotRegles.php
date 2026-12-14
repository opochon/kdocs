<?php

declare(strict_types=1);

namespace Ged\Classement\ApprentissageRegles;

use Ged\Config;
use Ged\Socle\Registre;

/**
 * Registre des règles apprises, dans le fonds (`.ged/apprentissage.json`) : le dossier fait foi,
 * comme pour les correspondances et la nomenclature. Une règle n'est JAMAIS supprimée : elle passe
 * de « proposée » à « validée » ou « refusée », et une nouvelle analyse ne fait que rafraîchir les
 * compteurs des règles existantes (ou ajouter les nouvelles règles observées).
 */
final class DepotRegles
{
    private const REGISTRE = 'apprentissage';

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @return array{regles:list<array<string, mixed>>, derniere_analyse:array<string, mixed>,
     *               groupements:list<array<string, mixed>>}
     */
    public function lire(): array
    {
        try {
            $brut = (new Registre($this->config))->lire(self::REGISTRE);
        } catch (\Throwable $e) {
            error_log('apprentissage : registre illisible — ' . $e->getMessage());
            $brut = [];
        }
        $regles = [];
        foreach ((array) ($brut['regles'] ?? []) as $regle) {
            if (!is_array($regle)) {
                continue;
            }
            $propre = RegleApprise::normaliser($regle, trim((string) ($regle['id'] ?? '')) ?: null);
            if ($propre !== null) {
                $regles[] = $propre;
            }
        }
        $derniere = is_array($brut['derniere_analyse'] ?? null) ? $brut['derniere_analyse'] : [];
        $groupements = [];
        foreach ((array) ($brut['groupements'] ?? []) as $groupe) {
            if (is_array($groupe)) {
                $groupements[] = $groupe;
            }
        }

        return ['regles' => $regles, 'derniere_analyse' => $derniere, 'groupements' => $groupements];
    }

    /** @return list<array<string, mixed>> */
    public function regles(): array
    {
        return $this->lire()['regles'];
    }

    /** @return array<string, mixed>|null */
    public function trouver(string $id): ?array
    {
        foreach ($this->regles() as $regle) {
            if ((string) $regle['id'] === $id) {
                return $regle;
            }
        }

        return null;
    }

    /**
     * Fusionne le résultat d'une analyse dans le registre. Les décisions humaines (validée, refusée,
     * modifiée) et les règles déjà présentes mais plus observées sont conservées telles quelles.
     *
     * @param list<array<string, mixed>> $candidats
     * @param array<string, mixed> $meta {dossier, le, pieces, pieces_ignorees, tronque, ia}
     * @param list<array<string, mixed>> $groupements
     * @return list<array<string, mixed>> toutes les règles après fusion
     */
    public function enregistrerAnalyse(array $candidats, array $meta, array $groupements): array
    {
        $maintenant = gmdate(DATE_ATOM);
        $dossierAnalyse = trim(str_replace('\\', '/', (string) ($meta['dossier'] ?? '')), '/');
        (new Registre($this->config))->modifier(
            self::REGISTRE,
            static function (array $etat) use ($candidats, $meta, $groupements, $maintenant, $dossierAnalyse): array {
                $regles = [];
                $indexOrigine = [];
                $ids = [];
                foreach ((array) ($etat['regles'] ?? []) as $existante) {
                    if (!is_array($existante)) {
                        continue;
                    }
                    $propre = RegleApprise::normaliser($existante, trim((string) ($existante['id'] ?? '')) ?: null);
                    if ($propre === null) {
                        continue;
                    }
                    $regles[] = $propre;
                    $indexOrigine[$propre['signature_origine']] = count($regles) - 1;
                    $ids[$propre['id']] = true;
                }

                foreach ($candidats as $candidat) {
                    $candidat['dossier_analyse'] = $dossierAnalyse;
                    $candidat['maj_le'] = $maintenant;
                    $propre = RegleApprise::normaliser($candidat);
                    if ($propre === null) {
                        continue;
                    }
                    $signature = $propre['signature_origine'];
                    if (isset($indexOrigine[$signature])) {
                        $position = $indexOrigine[$signature];
                        $existante = $regles[$position];
                        $miseAJour = $existante;
                        $miseAJour['confirmations'] = $propre['confirmations'];
                        $miseAJour['contre_exemples'] = $propre['contre_exemples'];
                        $miseAJour['contre_exemples_nombre'] = $propre['contre_exemples_nombre'];
                        $miseAJour['exemples_confirmations'] = $propre['exemples_confirmations'];
                        $miseAJour['fiabilite'] = $propre['fiabilite'];
                        $miseAJour['source'] = $propre['source'];
                        $miseAJour['dossier_analyse'] = $dossierAnalyse;
                        $miseAJour['maj_le'] = $maintenant;
                        if ($propre['groupe'] !== '') {
                            $miseAJour['groupe'] = $propre['groupe'];
                        }
                        if (!$existante['modifiee']) {
                            $miseAJour['conditions'] = $propre['conditions'];
                            $miseAJour['actions'] = $propre['actions'];
                            if ($existante['etat'] === 'proposee') {
                                $miseAJour['nom'] = $propre['nom'];
                            }
                        }
                        $regles[$position] = $miseAJour;
                        continue;
                    }
                    if (isset($ids[$propre['id']])) {
                        $propre['id'] = substr(hash('sha256', $signature . '|' . $propre['id']), 0, 16);
                    }
                    $propre['cree_le'] = trim($propre['cree_le']) !== '' ? $propre['cree_le'] : $maintenant;
                    $ids[$propre['id']] = true;
                    $indexOrigine[$signature] = count($regles);
                    $regles[] = $propre;
                }

                return [
                    'regles' => $regles,
                    'derniere_analyse' => $meta + ['le' => $maintenant],
                    'groupements' => $groupements,
                ];
            },
            ['regles' => [], 'derniere_analyse' => [], 'groupements' => []],
        );
        // Le registre vient d'être écrit : une relecture rend exactement l'état publié.
        return $this->regles();
    }

    /**
     * Remplace une règle par son identifiant (ou l'ajoute si absente). Aucune règle n'est supprimée.
     *
     * @param array<string, mixed> $regle
     * @return array<string, mixed>
     */
    public function enregistrer(array $regle): array
    {
        $propre = RegleApprise::normaliser($regle, trim((string) ($regle['id'] ?? '')) ?: null);
        if ($propre === null) {
            throw new \RuntimeException('règle apprise refusée : conditions ou actions invalides');
        }
        $propre['maj_le'] = gmdate(DATE_ATOM);
        $retour = $propre;
        (new Registre($this->config))->modifier(
            self::REGISTRE,
            static function (array $etat) use ($propre, &$retour): array {
                $regles = [];
                $trouvee = false;
                foreach ((array) ($etat['regles'] ?? []) as $existante) {
                    if (!is_array($existante)) {
                        continue;
                    }
                    $id = trim((string) ($existante['id'] ?? ''));
                    if ($id === $propre['id']) {
                        $regles[] = $propre;
                        $trouvee = true;
                        continue;
                    }
                    $normalisee = RegleApprise::normaliser($existante, $id !== '' ? $id : null);
                    if ($normalisee !== null) {
                        $regles[] = $normalisee;
                    }
                }
                if (!$trouvee) {
                    $regles[] = $propre;
                }
                $retour = $propre;

                return [
                    'regles' => $regles,
                    'derniere_analyse' => is_array($etat['derniere_analyse'] ?? null) ? $etat['derniere_analyse'] : [],
                    'groupements' => is_array($etat['groupements'] ?? null) ? array_values($etat['groupements']) : [],
                ];
            },
            ['regles' => [], 'derniere_analyse' => [], 'groupements' => []],
        );

        return $retour;
    }
}
