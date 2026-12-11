<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Socle\DepotFichiers;
use Throwable;

/**
 * Rattrapage du texte des documents bureautiques déjà rangés sans texte (constat du 04.12 : deux .docx
 * déposés restaient en « erreur : texte absent », donc invisibles au classement comme à la recherche).
 *
 * La commande est IDEMPOTENTE et BORNÉE : elle ne relit que les pièces vivantes dont le `.meta.json`
 * n'a ni `texte` ni `texte_lecture`, écrit le texte par le dépôt (`mettreAJour`, donc version, index et
 * journal suivent), puis s'arrête. Rien n'est supprimé ; un document scellé est refusé par la garde et
 * seulement compté. Les pièces réellement vides reçoivent `texte_lecture` avec 0 caractère, pour ne
 * pas être relues à chaque passage.
 */
final class RattrapageTexte
{
    /**
     * Version du lecteur bureautique. Une trace `texte_lecture` SANS ce marqueur vient d'un ancien
     * lecteur : elle est rejouée UNE fois, puis marquée. Sans cela, les .docx lus « illisibles »
     * avant l'arrivée du lecteur OOXML restaient invisibles pour toujours.
     */
    public const LECTEUR = 'bureautique-1';

    private readonly Depot $depot;

    public function __construct(Config $config, ?Depot $depot = null)
    {
        $this->depot = $depot ?? new DepotFichiers($config);
    }

    /**
     * @param bool $simuler ne rien écrire, seulement compter ce qui serait relu
     *
     * @return array{documents:int, examines:int, relus:int, sans_texte:int, scelles:int,
     *               introuvables:int, erreurs:int, restant:int, simulation:bool, raisons:list<string>}
     */
    public function executer(int $limite = 50, bool $simuler = false): array
    {
        $limite = max(1, min(500, $limite));
        $candidats = $this->candidats();
        $bilan = ['documents' => count($candidats), 'examines' => 0, 'relus' => 0, 'sans_texte' => 0,
            'scelles' => 0, 'introuvables' => 0, 'erreurs' => 0, 'restant' => 0,
            'simulation' => $simuler, 'raisons' => []];
        $lecteur = new TexteBureautique();

        foreach (array_slice($candidats, 0, $limite) as $candidat) {
            $bilan['examines']++;
            $id = (int) $candidat['id'];
            try {
                $absolu = $this->depot->cheminAbsolu($candidat['chemin']);
            } catch (Throwable $e) {
                $bilan['erreurs']++;
                $bilan['raisons'][] = sprintf('document %d : chemin refusé (%s)', $id, $e->getMessage());
                continue;
            }
            if (!is_file($absolu)) {
                $bilan['introuvables']++;
                continue;
            }

            $texte = $lecteur->extraire($absolu);
            $lecture = [
                'moteur' => $texte === null ? 'aucun'
                    : (in_array($candidat['extension'], ['odt', 'ods', 'odp'], true) ? 'odf' : 'ooxml'),
                'caracteres' => mb_strlen((string) $texte),
                'le' => gmdate(DATE_ATOM),
                'lecteur' => self::LECTEUR,
            ];
            if ($texte === null) {
                $lecture['raison'] = 'format bureautique non lisible : ' . $candidat['extension'];
            }
            if ($simuler) {
                if (trim((string) $texte) !== '') {
                    $bilan['relus']++;
                } else {
                    $bilan['sans_texte']++;
                }
                continue;
            }

            try {
                $this->depot->mettreAJour($id, ['texte' => (string) $texte, 'texte_lecture' => $lecture],
                    'lecture-bureautique');
            } catch (\Ged\Archivage\ErreurScellement $e) {
                // Un document scellé n'est jamais modifié : la garde d'archivage refuse, on le compte.
                $bilan['scelles']++;
                $bilan['raisons'][] = sprintf('document %d : scellé, texte non réécrit', $id);
                continue;
            } catch (Throwable $e) {
                $bilan['erreurs']++;
                $bilan['raisons'][] = sprintf('document %d : écriture impossible (%s)', $id, $e->getMessage());
                continue;
            }

            if (trim((string) $texte) !== '') {
                $bilan['relus']++;
            } else {
                $bilan['sans_texte']++;
            }
        }
        $bilan['restant'] = max(0, count($candidats) - $bilan['examines']);

        return $bilan;
    }

    /**
     * Pièces bureautiques vivantes sans texte ET jamais relues. L'index est un miroir du dossier :
     * le `.meta.json` fait foi pour le contenu, l'index seulement pour aller vite.
     *
     * @return list<array{id:int, chemin:string, extension:string}>
     */
    private function candidats(): array
    {
        $candidats = [];
        foreach ($this->depot->lister() as $ligne) {
            if (($ligne['supprime_le'] ?? null) !== null || ($ligne['absent_depuis'] ?? null) !== null) {
                continue;
            }
            $chemin = (string) ($ligne['chemin_relatif'] ?? '');
            $extension = strtolower(pathinfo($chemin, PATHINFO_EXTENSION));
            if (!in_array($extension, TexteBureautique::EXTENSIONS, true)) {
                continue;
            }
            $meta = is_array($ligne['meta'] ?? null)
                ? $ligne['meta']
                : (json_decode((string) ($ligne['meta'] ?? '{}'), true) ?: []);
            if (trim((string) ($meta['texte'] ?? '')) !== '') {
                continue;   // déjà lisible : rien à rattraper
            }
            if (($meta['texte_lecture']['lecteur'] ?? '') === self::LECTEUR) {
                continue;   // tentative déjà faite avec le lecteur courant (vide ou illisible)
            }
            $candidats[] = ['id' => (int) ($ligne['id'] ?? 0), 'chemin' => $chemin, 'extension' => $extension];
        }

        return $candidats;
    }
}
