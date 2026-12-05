<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Closure;
use Ged\Config;
use Ged\Contrats\SourceDistante;
use PDO;
use Throwable;

/**
 * Indexation incrémentale SANS COPIE.
 *
 * Une page de delta est traitée en entier puis le jeton est écrit : une coupure laisse le jeton
 * précédent et la prochaine tranche reprend sans doublon (clé unique `(source_id, element_id)`).
 * Le contenu est lu en flux, haché, extrait, puis le fichier temporaire est supprimé ; seul le texte
 * (borné) et une vignette (bornée) restent. Les éléments non lisibles ne sont jamais indexés, les
 * supprimés sont marqués absents (jamais supprimés).
 */
final class Indexeur
{
    private readonly ExtracteurTexte $extracteur;
    private readonly CacheVignettes $cache;

    /** @var (Closure(string, ElementDistant): (array<string,mixed>|null))|null */
    private readonly ?Closure $classer;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Sources $sources,
        private readonly SourceDistante $source,
        private readonly int $sourceId,
        ?ExtracteurTexte $extracteur = null,
        ?CacheVignettes $cache = null,
        ?Closure $classer = null,
    ) {
        $this->extracteur = $extracteur ?? new ExtracteurTexte($config);
        $this->cache = $cache ?? new CacheVignettes($config, $pdo);
        $this->classer = $classer ?? $this->classerParDefaut();
    }

    /** Ouvre une tâche reprenable (visible dans Application › Tâches). */
    public function demarrer(): int
    {
        return $this->sources->ouvrirTache($this->sourceId, $this->sources->jetonDelta($this->sourceId));
    }

    /**
     * Avance d'au plus `$pagesMax` pages. Rend un bilan chiffré, jamais un silence.
     *
     * @return array{etat:string, traite:int, pages:int, jeton:?string, complet:bool, reprises:int,
     *               duree_ms:float, memoire_octets:int}
     */
    public function avancer(int $tacheId, int $pagesMax = 1): array
    {
        $debut = microtime(true);
        $tache = $this->sources->tache($tacheId);
        if ($tache === null || (int) $tache['source_id'] !== $this->sourceId) {
            throw new ErreurSource('tâche de synchronisation inconnue pour cette source', 404, null, 'Sources distantes');
        }
        $verrou = $this->verrou();
        if ($verrou === null) {
            throw new ErreurSource('une synchronisation est déjà en cours pour cette source', 409, null, 'Sources distantes');
        }
        $traite = 0;
        $pages = 0;
        $reprises = 0;
        $jeton = $this->sources->jetonDelta($this->sourceId);
        $complet = false;
        try {
            while ($pages < max(1, $pagesMax)) {
                $page = $this->source->delta($jeton);
                if ($page->repriseComplete) {
                    ++$reprises;
                    $this->sources->journaliser($this->sourceId, 'reprise_complete', null,
                        'jeton refusé par le fournisseur : reprise d’une synchronisation complète');
                    $this->sources->effacerJetonDelta($this->sourceId);
                    $jeton = null;
                    if ($reprises > 1) {
                        throw new ErreurSource('le fournisseur refuse deux fois le jeton de synchronisation', 410, null,
                            $this->source->libelle());
                    }
                    continue;
                }
                foreach ($page->supprimes as $elementId) {
                    $this->marquerAbsent($elementId);
                }
                $deltaPage = 0;
                foreach ($page->elements as $element) {
                    if (!$element->lisible) {
                        // On n'indexe JAMAIS un élément que le compte connecté ne peut pas lire.
                        $this->sources->journaliser($this->sourceId, 'element_refuse', $element->id,
                            'élément non lisible ignoré : ' . ($element->raisonRefus ?? 'droits du drive insuffisants'));
                        continue;
                    }
                    $this->indexerElement($element);
                    ++$traite;
                    ++$deltaPage;
                }
                ++$pages;
                $jeton = $page->jeton;
                // Le jeton n'est posé qu'APRÈS traitement complet de la page : reprise sans doublon.
                $this->sources->enregistrerJetonDelta($this->sourceId, $jeton, $page->complet);
                $this->sources->avancerTache($tacheId, $deltaPage, 1, $jeton);
                if ($page->complet) {
                    $complet = true;
                    break;
                }
                if ($page->elements === [] && $page->supprimes === [] && $page->jeton === null) {
                    break;
                }
            }
            $this->sources->rafraichirCompteurs($this->sourceId);
            $this->sources->fermerTache($tacheId, $complet ? 'termine' : 'en_cours');
            if ($complet) {
                $this->sources->journaliser($this->sourceId, 'synchronisation', null,
                    sprintf('%d élément(s) traité(s), %d page(s), jeton à jour', $traite, $pages));
            }

            return [
                'etat' => $complet ? 'termine' : 'en_cours',
                'traite' => $traite, 'pages' => $pages, 'jeton' => $jeton, 'complet' => $complet,
                'reprises' => $reprises, 'duree_ms' => round((microtime(true) - $debut) * 1000, 2),
                'memoire_octets' => memory_get_peak_usage(true),
            ];
        } catch (Throwable $erreur) {
            $message = $erreur instanceof ErreurSource ? $erreur->getMessage() : $erreur->getMessage();
            $this->sources->marquerErreur($this->sourceId, $message);
            $this->sources->fermerTache($tacheId, 'erreur', $message);
            $this->sources->journaliser($this->sourceId, 'erreur', null, $message);
            // La tâche a déjà reçu les deltas page par page ; aucun cumul quadratique ici.
            throw $erreur;
        } finally {
            $this->relacherVerrou($verrou);
        }
    }

    /** @return array<string, mixed> */
    private function indexerElement(ElementDistant $element): array
    {
        $empreinte = $element->empreinte;
        $texte = '';
        $octetsTexte = 0;
        $vignette = null;
        $vignetteOctets = 0;
        $raison = $element->raisonRefus;
        $classe = null;

        if (!$element->estDossier() && $element->telechargeable
            && $this->config->get('SOURCES_CONTENU', '1') === '1') {
            $limite = max(1, (int) $this->config->get('SOURCES_CONTENU_MAX_MO', '100')) * 1024 * 1024;
            if ($element->taille > 0 && $element->taille > $limite) {
                $raison = sprintf('contenu non lu : %d octets dépassent la borne de %d octets', $element->taille, $limite);
            } else {
                try {
                    $flux = $this->source->contenu($element->id);
                    $extrait = $this->extracteur->extraire($flux, $element->mime);
                    $empreinte = $extrait['empreinte'];
                    $texte = $extrait['texte'];
                    $octetsTexte = $extrait['octets'];
                    if ($extrait['tronque']) {
                        $raison = 'texte tronqué à la borne configurée';
                    }
                    if ($this->config->get('SOURCES_VIGNETTES', '1') === '1') {
                        $vignette = $this->cache->poser($this->sourceId, $element->id, $element->nom, $element->mime);
                        $vignetteOctets = $vignette['octets'];
                    }
                } catch (Throwable $erreur) {
                    // Un contenu illisible n'empêche pas d'indexer les métadonnées : la cause est nommée.
                    $raison = 'contenu indisponible : ' . mb_substr($erreur->getMessage(), 0, 200);
                    $this->sources->journaliser($this->sourceId, 'contenu_erreur', $element->id, $raison);
                    $this->sources->marquerErreur($this->sourceId, $raison);
                }
            }
        }

        if ($texte !== '' && $this->classer !== null) {
            try {
                $classe = ($this->classer)($texte, $element);
            } catch (Throwable $erreur) {
                $this->sources->journaliser($this->sourceId, 'classement_erreur', $element->id,
                    'classement indisponible : ' . $erreur->getMessage());
            }
        }

        $this->upsertElement($element, $empreinte, $texte, $octetsTexte,
            $vignette !== null ? (string) $vignette['chemin'] : null,
            $vignetteOctets, $raison, is_array($classe) ? $classe : null);
        $this->upsertTexte($element, $texte, is_array($classe) ? $classe : null);

        return ['element' => $element->id, 'texte_octets' => $octetsTexte, 'vignette_octets' => $vignetteOctets];
    }

    /** @param array<string, mixed>|null $classe */
    private function upsertElement(
        ElementDistant $element,
        string $empreinte,
        string $texte,
        int $octetsTexte,
        ?string $vignette,
        int $vignetteOctets,
        ?string $raison,
        ?array $classe,
    ): void {
        $modifie = $element->modifieLe;
        $modifieSql = null;
        if (is_string($modifie) && $modifie !== '') {
            $temps = strtotime($modifie);
            $modifieSql = $temps !== false ? date('Y-m-d H:i:s', $temps) : null;
        }
        $sql = 'INSERT INTO sources_elements (source_id, element_id, parent_id, nom, chemin, mime, taille, empreinte,'
            . ' modifie_le, lien, est_dossier, lisible, telechargeable, raison_refus, texte_octets, vignette_chemin,'
            . ' vignette_octets, classe_type, classe_emetteur, classe_confiance, classe_source, classe_raison, statut, absent_le)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)'
            . ' ON DUPLICATE KEY UPDATE parent_id = VALUES(parent_id), nom = VALUES(nom), chemin = VALUES(chemin),'
            . ' mime = VALUES(mime), taille = VALUES(taille), empreinte = IF(VALUES(empreinte) <> \'\', VALUES(empreinte), empreinte),'
            . ' modifie_le = VALUES(modifie_le), lien = VALUES(lien), est_dossier = VALUES(est_dossier),'
            . ' lisible = VALUES(lisible), telechargeable = VALUES(telechargeable), raison_refus = VALUES(raison_refus),'
            . ' texte_octets = VALUES(texte_octets), vignette_chemin = VALUES(vignette_chemin),'
            . ' vignette_octets = VALUES(vignette_octets), classe_type = COALESCE(VALUES(classe_type), classe_type),'
            . ' classe_emetteur = COALESCE(VALUES(classe_emetteur), classe_emetteur),'
            . ' classe_confiance = COALESCE(VALUES(classe_confiance), classe_confiance),'
            . ' classe_source = COALESCE(VALUES(classe_source), classe_source),'
            . ' classe_raison = COALESCE(VALUES(classe_raison), classe_raison), absent_le = NULL, maj_le = NOW()';
        $this->pdo->prepare($sql)->execute([
            $this->sourceId, mb_substr($element->id, 0, 255),
            $element->parentId !== null ? mb_substr($element->parentId, 0, 255) : null,
            mb_substr($element->nom, 0, 500), mb_substr($element->chemin, 0, 1024),
            mb_substr($element->mime, 0, 190), max(0, $element->taille), $empreinte,
            $modifieSql, mb_substr($element->lien, 0, 1024), $element->dossier ? 1 : 0,
            $element->lisible ? 1 : 0, $element->telechargeable ? 1 : 0,
            $raison !== null ? mb_substr($raison, 0, 255) : null,
            $octetsTexte, $vignette !== null ? mb_substr($vignette, 0, 1024) : null, $vignetteOctets,
            $this->valeurClasse($classe, 'type', 64), $this->valeurClasse($classe, 'emetteur', 255),
            $this->valeurClasse($classe, 'confiance', 0), $this->valeurClasse($classe, 'source', 32),
            $this->valeurClasse($classe, 'raison', 500), 'indexe',
        ]);
    }

    /** @param array<string, mixed>|null $classe */
    private function upsertTexte(ElementDistant $element, string $texte, ?array $classe): void
    {
        if ($this->config->get('SOURCES_TEXTE', '1') !== '1') {
            return;
        }
        // Index dérivé : REPLACE remplace la ligne de texte, il ne touche aucune donnée utilisateur.
        $this->pdo->prepare('REPLACE INTO sources_textes (source_id, element_id, nom, chemin, classe_emetteur, contenu, absent_le)'
            . ' VALUES (?, ?, ?, ?, ?, ?, NULL)')->execute([
                $this->sourceId, mb_substr($element->id, 0, 255), mb_substr($element->nom, 0, 500),
                mb_substr($element->chemin, 0, 1024), $this->valeurClasse($classe, 'emetteur', 255),
                $texte !== '' ? $texte : mb_substr($element->nom, 0, 2000),
            ]);
    }

    private function marquerAbsent(string $elementId): void
    {
        $this->pdo->prepare('UPDATE sources_elements SET absent_le = NOW(), statut = \'absent\', lisible = 0'
            . ' WHERE source_id = ? AND element_id = ?')->execute([$this->sourceId, mb_substr($elementId, 0, 255)]);
        $this->pdo->prepare('UPDATE sources_textes SET absent_le = NOW() WHERE source_id = ? AND element_id = ?')
            ->execute([$this->sourceId, mb_substr($elementId, 0, 255)]);
    }

    /** @param array<string, mixed>|null $classe */
    private function valeurClasse(?array $classe, string $cle, int $max): mixed
    {
        if ($classe === null || !array_key_exists($cle, $classe) || $classe[$cle] === null || $classe[$cle] === '') {
            return null;
        }
        $valeur = $classe[$cle];

        return is_string($valeur) ? mb_substr($valeur, 0, max(1, $max)) : $valeur;
    }

    private function classerParDefaut(): ?Closure
    {
        if ($this->config->get('SOURCES_CLASSEMENT_AUTO', '1') !== '1') {
            return null;
        }
        if (!class_exists(\Ged\Classement\ClasseurGed::class)) {
            return null;
        }
        try {
            $classeur = new \Ged\Classement\ClasseurGed($this->config, $this->pdo);

            return static fn (string $texte, ElementDistant $element): array => $classeur->proposer($texte, [], $element->nom);
        } catch (Throwable $erreur) {
            // Un classeur indisponible ne bloque jamais l'indexation : la cause est tracée.
            error_log('sources distantes : classeur indisponible — ' . $erreur->getMessage());

            return null;
        }
    }

    /** @return resource|null */
    private function verrou()
    {
        $dossier = $this->config->chemin('SOURCES_VERROU_DOSSIER', 'var/sources');
        if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            return null;
        }
        $flux = @fopen($dossier . '/source-' . $this->sourceId . '.lock', 'c');
        if ($flux === false) {
            return null;
        }
        if (!flock($flux, LOCK_EX | LOCK_NB)) {
            fclose($flux);

            return null;
        }

        return $flux;
    }

    /** @param resource|null $verrou */
    private function relacherVerrou($verrou): void
    {
        if (is_resource($verrou)) {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
    }
}
