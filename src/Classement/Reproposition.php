<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use PDO;
use Throwable;

/**
 * Applique les règles explicites aux pièces ENCORE « à traiter », sans les ranger :
 * le fichier ne bouge pas, le statut ne change pas, seule la proposition est réécrite dans le
 * `.meta.json` et recopiée dans l'index (le dossier fait foi).
 *
 * Une pièce DÉJÀ classée n'est jamais retouchée ici : le reclassement d'un fonds existant reste
 * un essai à blanc, comme l'exige la mission. Le test à blanc (`tester()`) compte les pièces qui
 * correspondraient sans rien écrire.
 */
final class Reproposition
{
    private readonly Correspondances $correspondances;
    private readonly DepotFichiers $depot;

    public function __construct(private readonly Config $config, private readonly ?PDO $pdo)
    {
        $this->correspondances = new Correspondances($config);
        $this->depot = new DepotFichiers($config);
    }

    /**
     * Ré-propose les pièces `a_controler` qui correspondent aux règles actives.
     *
     * @return int nombre de pièces effectivement réécrites
     */
    public function appliquerAuxAControler(string $auteur, ?int $saufId = null): int
    {
        if ($this->pdo === null) {
            return 0;
        }
        try {
            $requete = $this->pdo->prepare("SELECT id, chemin_relatif, meta FROM documents
                WHERE statut = 'a_controler' AND supprime_le IS NULL AND absent_depuis IS NULL
                ORDER BY id ASC LIMIT 5000");
            $requete->execute();
            $lignes = $requete->fetchAll();
        } catch (Throwable $e) {
            error_log('ré-proposition : index illisible — ' . $e->getMessage());

            return 0;
        }

        $touchees = 0;
        foreach ($lignes as $ligne) {
            $id = (int) ($ligne['id'] ?? 0);
            if ($saufId !== null && $id === $saufId) {
                continue;
            }
            $relatif = str_replace('\\', '/', (string) ($ligne['chemin_relatif'] ?? ''));
            if ($relatif === '' || str_contains($relatif, '..')) {
                continue;
            }
            try {
                $absolu = $this->depot->cheminAbsolu($relatif);
                if (!is_file($absolu)) {
                    continue;
                }
                $meta = Fichiers::lireMeta($absolu) ?? $this->metaIndex($ligne['meta'] ?? null);
                $texte = self::texte($meta['texte'] ?? null);
                if ($texte === '') {
                    continue;
                }
                $avant = $meta;
                $meta = $this->appliquer($meta, $texte);
                if ($meta == $avant) {
                    continue;
                }
                Fichiers::ecrireMeta($absolu, Fichiers::json($meta, true));
                // L'index recopie le dossier, sans déplacer la pièce ni changer son statut.
                $this->depot->rapporterMeta($relatif, $meta);
                $touchees++;
            } catch (Throwable $e) {
                // Une pièce illisible ne doit pas interrompre les autres ; la cause est nommée.
                error_log(sprintf('ré-proposition : pièce %d non réécrite — %s', $id, $e->getMessage()));
            }
        }

        return $touchees;
    }

    /**
     * Applique les règles actives à UNE proposition en mémoire et rend le `.meta.json` corrigé.
     * Aucune écriture : l'appelant décide (ré-essai ou application aux pièces à traiter).
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function appliquer(array $meta, string $texte): array
    {
        $emetteur = trim((string) ($meta['emetteur'] ?? ''));
        $typeCourant = trim((string) ($meta['type'] ?? ''));
        $typeRule = $this->correspondances->pourChamp($texte, 'type', $emetteur, $typeCourant);
        if ($typeRule !== null) {
            $typeCourant = (string) $typeRule['valeur'];
        }
        // Le type retenu (règle de type éventuelle, sinon celui du dossier) conditionne les règles
        // apprises « type + émetteur ». Le marqueur `{année}` est résolu avec la date de la pièce.
        $dossierRule = $this->correspondances->pourChamp($texte, 'dossier', $emetteur, $typeCourant);
        $etiquettesRegles = $this->correspondances->pourChampToutes($texte, 'etiquettes', $emetteur, $typeCourant);
        if ($typeRule === null && $dossierRule === null && $etiquettesRegles === []) {
            return $meta;
        }

        $reasons = [];
        $ids = [];
        $suggestions = is_array($meta['classement']['suggestions'] ?? null)
            ? $meta['classement']['suggestions'] : [];
        if ($typeRule !== null) {
            $meta['type'] = (string) $typeRule['valeur'];
            $reasons[] = Correspondances::raison($typeRule);
            $ids[] = (string) $typeRule['id'];
            $suggestions = self::remplacerSuggestion($suggestions, 'type', (string) $typeRule['valeur'],
                Correspondances::raison($typeRule), (string) $typeRule['id']);
        }
        if ($dossierRule !== null) {
            $meta['dossier'] = Correspondances::resoudreDossier(
                (string) $dossierRule['valeur'], isset($meta['date']) ? (string) $meta['date'] : null,
            );
            $reasons[] = Correspondances::raison($dossierRule);
            $ids[] = (string) $dossierRule['id'];
            $suggestions = self::remplacerSuggestion($suggestions, 'dossier', (string) $meta['dossier'],
                Correspondances::raison($dossierRule), (string) $dossierRule['id']);
        }
        if ($etiquettesRegles !== []) {
            $etiquettes = self::etiquettes($meta['etiquettes'] ?? null);
            $raisonEtiquettes = [];
            foreach ($etiquettesRegles as $regle) {
                $valeur = trim((string) $regle['valeur']);
                if ($valeur === '') {
                    continue;
                }
                $ids[] = (string) $regle['id'];
                if (($regle['action'] ?? Correspondances::AJOUTER) === Correspondances::RETIRER) {
                    $etiquettes = array_values(array_filter($etiquettes,
                        static fn (string $e): bool => mb_strtolower($e, 'UTF-8') !== mb_strtolower($valeur, 'UTF-8')));
                } elseif (!in_array($valeur, $etiquettes, true)) {
                    $etiquettes[] = $valeur;
                }
                $raisonEtiquettes[] = Correspondances::raison($regle);
                $reasons[] = Correspondances::raison($regle);
            }
            $meta['etiquettes'] = $etiquettes;
            $suggestions = self::remplacerSuggestion($suggestions, 'etiquettes', implode(', ', $etiquettes),
                implode(' ; ', array_values(array_unique($raisonEtiquettes))));
        }

        $classement = is_array($meta['classement'] ?? null) ? $meta['classement'] : [];
        $classement['source'] = 'correspondance';
        $classement['confiance'] = 0.99;
        $classement['preuve'] = implode(' ; ', array_values(array_unique($reasons)));
        $classement['suggestions'] = self::normaliserSuggestions($suggestions);
        $regles = is_array($classement['regles'] ?? null) ? array_values(array_map('strval', $classement['regles'])) : [];
        foreach (array_unique($ids) as $id) {
            if (!in_array($id, $regles, true)) {
                $regles[] = $id;
            }
        }
        $classement['regles'] = $regles;
        $classement['regle_id'] = $ids !== [] ? end($ids) : ($classement['regle_id'] ?? '');
        $meta['classement'] = $classement;

        return $meta;
    }

    /**
     * ESSAI À BLANC d'une règle : compte les pièces du fonds qu'elle toucherait, sans écrire.
     *
     * @param array<string, mixed> $regle
     * @return array{pieces:int, exemples:list<string>}
     */
    public function tester(array $regle): array
    {
        if ($this->pdo === null) {
            return ['pieces' => 0, 'exemples' => []];
        }
        try {
            $lignes = $this->pdo->query("SELECT id, chemin_relatif, titre, meta FROM documents
                WHERE supprime_le IS NULL AND absent_depuis IS NULL ORDER BY id ASC LIMIT 5000")->fetchAll();
        } catch (Throwable $e) {
            error_log('essai de règle : index illisible — ' . $e->getMessage());

            return ['pieces' => 0, 'exemples' => []];
        }
        $pieces = 0;
        $exemples = [];
        foreach ($lignes as $ligne) {
            $meta = $this->metaIndex($ligne['meta'] ?? null);
            $texte = self::texte($meta['texte'] ?? null);
            if ($texte === '') {
                continue;
            }
            $emetteur = trim((string) ($meta['emetteur'] ?? ''));
            $typeDocument = trim((string) ($meta['type'] ?? ''));
            if (!ReglesCorrection::correspond($regle, $texte, $emetteur, $typeDocument)) {
                continue;
            }
            $pieces++;
            if (count($exemples) < 5) {
                $exemples[] = (string) ($ligne['titre'] ?? $ligne['chemin_relatif'] ?? ('pièce ' . $ligne['id']));
            }
        }

        return ['pieces' => $pieces, 'exemples' => $exemples];
    }

    /** @return array<string, mixed> */
    private function metaIndex(mixed $meta): array
    {
        if (is_string($meta)) {
            $decode = json_decode($meta, true);

            return is_array($decode) ? $decode : [];
        }

        return is_array($meta) ? $meta : [];
    }

    /**
     * @param list<array<string, mixed>> $suggestions
     * @return list<array<string, mixed>>
     */
    private static function remplacerSuggestion(
        array $suggestions,
        string $champ,
        string $valeur,
        string $raison,
        string $regleId = '',
    ): array {
        $trouve = false;
        foreach ($suggestions as $index => $suggestion) {
            if (($suggestion['champ'] ?? '') === $champ) {
                $suggestions[$index] = $suggestion + ['champ' => $champ];
                $suggestions[$index]['valeur'] = $valeur;
                $suggestions[$index]['source'] = 'regle';
                $suggestions[$index]['raison'] = $raison;
                if ($regleId !== '') {
                    $suggestions[$index]['regle_id'] = $regleId;
                }
                $trouve = true;
                break;
            }
        }
        if (!$trouve) {
            $suggestions[] = ['champ' => $champ, 'valeur' => $valeur, 'source' => 'regle', 'raison' => $raison]
                + ($regleId !== '' ? ['regle_id' => $regleId] : []);
        }

        return $suggestions;
    }

    /**
     * @param list<array<string, mixed>> $suggestions
     * @return list<array<string, mixed>>
     */
    private static function normaliserSuggestions(array $suggestions): array
    {
        $propres = [];
        foreach ($suggestions as $suggestion) {
            if (isset($suggestion['champ'])) {
                $propres[] = $suggestion;
            }
        }

        return $propres;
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

    private static function texte(mixed $texte): string
    {
        if (is_array($texte)) {
            return implode("\n", array_map('strval', $texte));
        }

        return is_string($texte) ? trim($texte) : '';
    }
}
