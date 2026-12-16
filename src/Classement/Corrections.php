<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;

/**
 * Transforme une CORRECTION HUMAINE en règles de classement explicites.
 *
 * Une correction ne reste pas dans la mémoire implicite de l'habitude : elle crée tout de suite
 * une règle lisible, modifiable et désactivable, de la forme :
 *   condition : émetteur = <émetteur de la pièce> + le texte contient « <mot discriminant> »
 *   résultat  : <type / dossier / étiquette ajoutée ou retirée>
 *
 * La règle est enregistrée par `Correspondances` (le fichier `.ged/correspondances.json` fait foi),
 * avec auteur et date. Les habitudes et l'apprentissage continuent d'être alimentés par la
 * validation humaine : cette classe ne les remplace pas, elle rend la décision EXPLICITE.
 */
final class Corrections
{
    private readonly Correspondances $correspondances;

    public function __construct(
        Config $config,
        ?Correspondances $correspondances = null,
    ) {
        $this->correspondances = $correspondances ?? new Correspondances($config);
    }

    /**
     * Enregistre les règles issues du diff entre la suggestion et la correction humaine.
     *
     * @param array<string, mixed> $avant type, dossier, etiquettes proposés
     * @param array<string, mixed> $apres type, dossier, etiquettes corrigés
     * @return list<array<string, mixed>>
     */
    public function retenir(
        string $texte,
        string $emetteur,
        array $avant,
        array $apres,
        ?string $motif,
        string $auteur,
        ?string $emetteurAvant = null,
    ): array {
        $emetteur = trim($emetteur);
        if ($emetteur === '') {
            throw new \RuntimeException('règle refusée : la pièce n’a pas d’émetteur à conditionner');
        }
        $regles = [];
        $emetteurAvant = trim((string) ($emetteurAvant ?? ''));
        $emetteurCorrige = $emetteurAvant !== '' && $emetteurAvant !== $emetteur;

        $typeAvant = trim((string) ($avant['type'] ?? ''));
        $typeApres = trim((string) ($apres['type'] ?? ''));
        if ($typeApres !== '' && $typeApres !== $typeAvant) {
            $regles[] = $this->creer('type', $typeApres, $emetteur, $texte, $motif, $auteur);
            if ($emetteurCorrige) {
                $regles[] = $this->creer('type', $typeApres, $emetteur, $texte, null, $auteur, Correspondances::AJOUTER, false);
            }
        }

        $dossierAvant = trim((string) ($avant['dossier'] ?? ''));
        $dossierApres = trim((string) ($apres['dossier'] ?? ''));
        if ($dossierApres !== '' && $dossierApres !== $dossierAvant) {
            $regles[] = $this->creer('dossier', $dossierApres, $emetteur, $texte, $motif, $auteur);
            if ($emetteurCorrige) {
                $regles[] = $this->creer('dossier', $dossierApres, $emetteur, $texte, null, $auteur, Correspondances::AJOUTER, false);
            }
        }

        $etiquettesAvant = self::etiquettes($avant['etiquettes'] ?? []);
        $etiquettesApres = self::etiquettes($apres['etiquettes'] ?? []);
        foreach (array_values(array_diff($etiquettesApres, $etiquettesAvant)) as $ajoutee) {
            $regles[] = $this->creer('etiquettes', $ajoutee, $emetteur, $texte, $motif,
                $auteur, Correspondances::AJOUTER);
        }
        foreach (array_values(array_diff($etiquettesAvant, $etiquettesApres)) as $retiree) {
            $regles[] = $this->creer('etiquettes', $retiree, $emetteur, $texte, $motif,
                $auteur, Correspondances::RETIRER);
        }

        return $regles;
    }

    /**
     * @return array<string, mixed>
     */
    private function creer(
        string $champ,
        string $valeur,
        string $emetteur,
        string $texte,
        ?string $motif,
        string $auteur,
        string $action = Correspondances::AJOUTER,
        bool $avecMotif = true,
    ): array {
        $motif = trim((string) $motif);
        if ($avecMotif && $motif === '') {
            $motif = ReglesCorrection::motifSuggere($texte, $emetteur, $valeur);
            // Le motif rendu peut être un numéro de dossier : on le garde tel quel, il est lu dans
            // la pièce. À défaut, la règle reste conditionnée par le seul émetteur.
            $motif = trim($motif);
        }
        if (!$avecMotif) {
            $motif = '';
        }

        return $this->correspondances->ajouter([
            'champ' => $champ,
            'algorithme' => Correspondance::LITTERAL,
            'motif' => $motif,
            'valeur' => $valeur,
            'insensible' => true,
            'emetteur' => $emetteur,
            'action' => $action,
            'auteur' => $auteur,
            'cree_le' => gmdate(DATE_ATOM),
        ], $auteur);
    }

    /** @return list<string> */
    private static function etiquettes(mixed $valeur): array
    {
        $liste = is_array($valeur) ? $valeur : (is_string($valeur) ? explode(',', $valeur) : []);
        $propres = [];
        foreach ($liste as $etiquette) {
            $etiquette = trim((string) $etiquette);
            if ($etiquette !== '' && !in_array($etiquette, $propres, true)) {
                $propres[] = $etiquette;
            }
        }

        return $propres;
    }
}
