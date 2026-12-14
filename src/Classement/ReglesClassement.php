<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;
use Ged\Ui\Horodatage;
use PDO;
use Throwable;

/**
 * Lecture d'administration des règles de classement explicites : condition, résultat, auteur,
 * date, état et nombre de pièces touchées. Le test à blanc délègue à `Reproposition` : il compte
 * les pièces concernées sans en modifier une seule.
 *
 * Une règle n'est jamais supprimée : `desactiver()` pose une date et un auteur, `reactiver()`
 * efface cette date. Le fichier du fonds reste la source de vérité.
 */
final class ReglesClassement
{
    private readonly Correspondances $correspondances;

    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo,
        ?Correspondances $correspondances = null,
    ) {
        $this->correspondances = $correspondances ?? new Correspondances($config);
    }

    /**
     * @return list<array{id:string, condition:string, resultat:string, champ:string, algorithme:string, action:string,
     *               emetteur:string, motif:string, valeur:string, statut:string, proposee:bool,
     *               auteur:string, cree_le:string, cree_le_affiche:string, desactive_le:?string,
     *               desactive_le_affiche:string, actif:bool, pieces_touchees:int}>
     */
    public function lister(): array
    {
        $lignes = [];
        foreach (array_reverse($this->correspondances->regles()) as $regle) {
            $statut = (string) ($regle['statut'] ?? '');
            $lignes[] = [
                'id' => (string) $regle['id'],
                'condition' => self::condition($regle),
                'resultat' => self::resultat($regle),
                'champ' => (string) $regle['champ'],
                'algorithme' => (string) $regle['algorithme'],
                'action' => (string) $regle['action'],
                'emetteur' => (string) $regle['emetteur'],
                'motif' => (string) $regle['motif'],
                'valeur' => (string) $regle['valeur'],
                'statut' => $statut,
                'proposee' => $statut === 'proposee',
                'auteur' => (string) $regle['auteur'],
                'cree_le' => (string) $regle['cree_le'],
                // Stockage UTC, affichage Europe/Zurich : une seule conversion pour tous les écrans.
                'cree_le_affiche' => Horodatage::afficherCourt((string) $regle['cree_le']),
                'desactive_le' => $regle['desactive_le'],
                'desactive_le_affiche' => $regle['desactive_le'] !== null
                    ? Horodatage::afficherCourt((string) $regle['desactive_le']) : '',
                'actif' => (bool) $regle['actif'],
                'pieces_touchees' => $this->compterTouchees((string) $regle['id']),
            ];
        }

        return $lignes;
    }

    /**
     * ESSAI À BLANC sur le fonds : combien de pièces cette règle toucherait, et lesquelles.
     *
     * @return array{pieces:int, exemples:list<string>}
     */
    public function tester(string $id): array
    {
        $regle = $this->correspondances->trouver($id);
        if ($regle === null) {
            throw new \RuntimeException("règle $id introuvable");
        }

        return (new Reproposition($this->config, $this->pdo))->tester($regle);
    }

    public function desactiver(string $id, string $auteur): bool
    {
        return $this->correspondances->desactiver($id, $auteur);
    }

    public function reactiver(string $id): bool
    {
        return $this->correspondances->reactiver($id);
    }

    /** Valide une règle proposée par l'apprentissage : elle devient active. */
    public function valider(string $id, string $auteur): bool
    {
        return $this->correspondances->modifier($id, [
            'statut' => 'validee',
            'desactive_le' => null,
            'desactive_par' => '',
        ], $auteur);
    }

    /** Refuse une règle proposée par l'apprentissage : elle reste tracée et inactive. */
    public function refuser(string $id, string $auteur): bool
    {
        return $this->correspondances->modifier($id, [
            'statut' => 'refusee',
            'desactive_le' => gmdate(DATE_ATOM),
            'desactive_par' => trim($auteur) !== '' ? trim($auteur) : 'systeme',
        ], $auteur);
    }

    /** @param array<string, mixed> $changements */
    public function modifier(string $id, array $changements, string $auteur): bool
    {
        return $this->correspondances->modifier($id, $changements, $auteur);
    }

    /**
     * Nombre de pièces déjà touchées par cette règle, lu dans l'index reconstructible. Le classeur
     * et la ré-proposition écrivent `classement.regles[]`, ce qui rend le compte exact sans parcourir
     * les fichiers.
     */
    public function compterTouchees(string $id): int
    {
        if ($this->pdo === null) {
            return 0;
        }
        try {
            $requete = $this->pdo->prepare("SELECT COUNT(*) FROM documents
                WHERE supprime_le IS NULL
                  AND JSON_CONTAINS(COALESCE(JSON_EXTRACT(meta, '$.classement.regles'), JSON_ARRAY()), JSON_QUOTE(?))");
            $requete->execute([$id]);

            return (int) $requete->fetchColumn();
        } catch (Throwable $e) {
            error_log('règles de classement : compteur de pièces illisible — ' . $e->getMessage());

            return 0;
        }
    }

    /** @param array<string, mixed> $regle */
    public static function condition(array $regle): string
    {
        $conditionType = trim((string) ($regle['condition_type'] ?? ''));
        $emetteur = trim((string) ($regle['emetteur'] ?? ''));
        $motif = trim((string) ($regle['motif'] ?? ''));
        $parties = [];
        if ($conditionType !== '') {
            $parties[] = 'type = ' . $conditionType;
        }
        if ($emetteur !== '') {
            $parties[] = 'émetteur = ' . $emetteur;
        }
        if ($motif !== '') {
            $parties[] = 'texte contient « ' . $motif . ' »';
        }

        return $parties !== [] ? implode(' ET ', $parties) : 'toute pièce';
    }

    /** @param array<string, mixed> $regle */
    public static function resultat(array $regle): string
    {
        $champ = (string) ($regle['champ'] ?? '');
        $valeur = (string) ($regle['valeur'] ?? '');
        if ($champ === 'etiquettes') {
            $action = ($regle['action'] ?? Correspondances::AJOUTER) === Correspondances::RETIRER
                ? 'retirer' : 'ajouter';

            return 'étiquette « ' . $valeur . ' » (' . $action . ')';
        }

        return $champ . ' = ' . $valeur;
    }
}
