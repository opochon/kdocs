<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

use Ged\Config;

/**
 * Chaîne de lecture des niveaux 0 et 1.
 *
 * Niveau 0 (toujours disponible) : texte natif du PDF, puis Tesseract s'il est installé, puis le
 * greffon CMD v4 s'il répond. Niveau 1 (différé) : moteur de vision compatible OpenAI, utilisé page
 * par page pour remplacer le texte d'un scan sans jamais bloquer l'ingestion.
 *
 * `lire()` applique la cascade décidée pour les scans (fondamental F8) : texte natif → Tesseract →
 * contrôle mesurable de qualité (`QualiteTexte`) → LightOnOCR-2 (`OCR_VISION_*`) seulement si la
 * page est insuffisante. Chaque étage est chronométré et le nombre de pages passées en vision est
 * rendu pour la mesure et le `.meta.json`.
 *
 * @phpstan-type QualitePage array{suffisante:bool, raison:?string, caracteres:int, ratio_mots:float,
 *   ratio_lignes_uniques:float, lignes:int}
 * @phpstan-type Candidat array{texte:string, moteur:string, qualite:QualitePage}
 * @phpstan-type Etape array{pages:int, duree_s:float, duree_moyenne_page_s:float, pages_utilisees:int}
 */
final class Chaine
{
    private readonly QualiteTexte $qualite;

    public function __construct(
        private readonly MoteurOcr $natif,
        private readonly ?MoteurOcr $tesseract = null,
        private readonly ?MoteurOcr $cmd4 = null,
        private readonly ?VisionCompatibleOpenAi $vision = null,
        ?QualiteTexte $qualite = null,
    ) {
        $this->qualite = $qualite ?? new QualiteTexte();
    }

    public static function depuisConfig(Config $config, ?Transport $transportVision = null): self
    {
        return new self(
            new TexteNatifPdf(),
            new Tesseract($config),
            new Cmd4($config),
            new VisionCompatibleOpenAi($config, $transportVision),
            QualiteTexte::depuisConfig($config),
        );
    }

    /**
     * Lecture immédiate d'un fichier (niveau 0) : le premier moteur qui rend du texte gagne.
     *
     * @return array{texte:string, moteur:string, pages:int}
     */
    public function niveau0(string $fichier): array
    {
        foreach ([$this->natif, $this->tesseract, $this->cmd4] as $moteur) {
            if ($moteur === null || !$moteur->disponible()) {
                continue;
            }
            $pages = $moteur->lireFichier($fichier);
            if ($pages === null) {
                continue;
            }
            $texte = trim(implode("\n", array_map('strval', $pages)));
            if ($texte !== '') {
                return ['texte' => $texte, 'moteur' => $moteur->nom(), 'pages' => count($pages)];
            }
        }

        // Aucun moteur : le document reste ingéré, simplement sans texte. Jamais une erreur.
        return ['texte' => '', 'moteur' => 'aucun', 'pages' => 0];
    }

    /**
     * Cascade complète page par page : texte natif → Tesseract → qualité insuffisante → vision.
     *
     * Le texte d'un étage insuffisant n'est jamais jeté : sans moteur de vision disponible, le
     * meilleur texte local est conservé et la page reste dans `pages_insuffisantes` pour la file
     * différée (reprise quand le service revient).
     *
     * @return array{texte:string, moteur:string, pages:int, pages_vision:int,
     *   pages_insuffisantes:list<int>, etages:array<string, Etape>,
     *   qualite:list<array{page:int, suffisante:bool, raison:?string, caracteres:int, ratio_mots:float,
     *     ratio_lignes_uniques:float, lignes:int, moteur:string}>}
     */
    public function lire(string $fichier): array
    {
        $total = $this->nombrePages($fichier);
        $textes = [];
        $moteurs = [];
        $pagesInsuffisantes = [];
        $qualites = [];
        $etages = [];
        $pagesVision = 0;
        $vision = $this->vision;

        for ($page = 1; $page <= $total; $page++) {
            /** @var list<Candidat> $candidats */
            $candidats = [];
            /** @var Candidat|null $choisi */
            $choisi = null;
            $visionUtilisee = false;

            foreach ([$this->natif, $this->tesseract] as $moteur) {
                if ($moteur === null || !$moteur->disponible()) {
                    continue;
                }
                $nom = $moteur->nom();
                $debut = hrtime(true);
                $lu = $moteur->lirePage($fichier, $page);
                self::noterEtape($etages, $nom, (hrtime(true) - $debut) / 1_000_000_000);
                if ($lu === null || trim($lu) === '') {
                    continue;
                }
                $qualite = $this->qualite->evaluer($lu);
                $candidat = ['texte' => $lu, 'moteur' => $nom, 'qualite' => $qualite];
                $candidats[] = $candidat;
                if ($qualite['suffisante']) {
                    $choisi = $candidat;
                    break;
                }
            }

            if ($choisi === null && $vision !== null && $vision->configure() && $vision->disponible()) {
                $nom = $vision->nom();
                $debut = hrtime(true);
                $lu = $vision->lirePage($fichier, $page);
                self::noterEtape($etages, $nom, (hrtime(true) - $debut) / 1_000_000_000);
                $pagesVision++;
                if ($lu !== null && trim($lu) !== '') {
                    $qualite = $this->qualite->evaluer($lu);
                    $candidatVision = ['texte' => $lu, 'moteur' => $nom, 'qualite' => $qualite];
                    $candidats[] = $candidatVision;
                    $visionUtilisee = true;
                    $choisi = $qualite['suffisante'] ? $candidatVision : self::meilleur($candidats);
                }
            }

            if ($choisi === null) {
                $choisi = self::meilleur($candidats);
            }

            if ($choisi === null) {
                $moteurs[$page] = 'aucun';
                $qualites[] = ['page' => $page, 'suffisante' => false, 'raison' => 'aucun texte lu',
                    'caracteres' => 0, 'ratio_mots' => 0.0, 'ratio_lignes_uniques' => 0.0, 'lignes' => 0,
                    'moteur' => 'aucun'];
                if (!$visionUtilisee) {
                    $pagesInsuffisantes[] = $page;
                }
                continue;
            }

            $textes[] = trim($choisi['texte']);
            $moteurs[$page] = $choisi['moteur'];
            if (!isset($etages[$choisi['moteur']])) {
                $etages[$choisi['moteur']] = ['pages' => 0, 'duree_s' => 0.0, 'duree_moyenne_page_s' => 0.0,
                    'pages_utilisees' => 0];
            }
            $etages[$choisi['moteur']]['pages_utilisees']++;
            $q = $choisi['qualite'];
            $qualites[] = [
                'page' => $page,
                'suffisante' => $q['suffisante'],
                'raison' => $q['raison'],
                'caracteres' => $q['caracteres'],
                'ratio_mots' => $q['ratio_mots'],
                'ratio_lignes_uniques' => $q['ratio_lignes_uniques'],
                'lignes' => $q['lignes'],
                'moteur' => $choisi['moteur'],
            ];
            if (!$q['suffisante'] && !$visionUtilisee) {
                $pagesInsuffisantes[] = $page;
            }
        }

        foreach ($etages as $nom => $etape) {
            $etages[$nom] = [
                'pages' => $etape['pages'],
                'duree_s' => round($etape['duree_s'], 4),
                'duree_moyenne_page_s' => $etape['pages'] > 0 ? round($etape['duree_s'] / $etape['pages'], 4) : 0.0,
                'pages_utilisees' => $etape['pages_utilisees'],
            ];
        }

        $texte = trim(implode("\n", $textes));
        $uniques = array_values(array_unique(array_filter(
            $moteurs,
            static fn (string $moteur): bool => $moteur !== 'aucun',
        )));
        $moteurGlobal = $texte === ''
            ? 'aucun'
            : (count($uniques) === 1 ? $uniques[0] : implode(' + ', $uniques));

        return [
            'texte' => $texte,
            'moteur' => $moteurGlobal,
            'pages' => $texte === '' ? 0 : $total,
            'pages_vision' => $pagesVision,
            'pages_insuffisantes' => $pagesInsuffisantes,
            'etages' => $etages,
            'qualite' => $qualites,
        ];
    }

    public function vision(): ?VisionCompatibleOpenAi
    {
        return $this->vision;
    }

    public function visionConfiguree(): bool
    {
        return $this->vision !== null && $this->vision->configure();
    }

    public function modeleVision(): string
    {
        return $this->vision?->modele() ?? '';
    }

    public function qualite(): QualiteTexte
    {
        return $this->qualite;
    }

    /** @return list<MoteurOcr> */
    public function moteurs(): array
    {
        return array_values(array_filter([$this->natif, $this->tesseract, $this->cmd4],
            static fn (?MoteurOcr $m): bool => $m !== null));
    }

    private function nombrePages(string $fichier): int
    {
        foreach ([$this->natif, $this->tesseract] as $moteur) {
            if ($moteur === null) {
                continue;
            }
            $pages = $moteur->pages($fichier);
            if ($pages !== null && $pages > 0) {
                return $pages;
            }
        }
        $pages = RenduPage::pages($fichier);

        return $pages !== null && $pages > 0 ? $pages : 1;
    }

    /**
     * @param array<string, Etape> $etages
     */
    private static function noterEtape(array &$etages, string $nom, float $dureeS): void
    {
        if (!isset($etages[$nom])) {
            $etages[$nom] = ['pages' => 0, 'duree_s' => 0.0, 'duree_moyenne_page_s' => 0.0,
                'pages_utilisees' => 0];
        }
        $etages[$nom]['pages']++;
        $etages[$nom]['duree_s'] += $dureeS;
    }

    /**
     * Meilleur texte parmi les candidats insuffisants : le plus de mots reconnus, puis de lignes
     * uniques, puis de caractères. Aucun texte n'est inventé.
     *
     * @param list<Candidat> $candidats
     * @return Candidat|null
     */
    private static function meilleur(array $candidats): ?array
    {
        $meilleur = null;
        $scoreMax = -1.0;
        foreach ($candidats as $candidat) {
            $q = $candidat['qualite'];
            $score = ($q['suffisante'] ? 1_000_000.0 : 0.0)
                + $q['ratio_mots'] * 1000.0
                + $q['ratio_lignes_uniques'] * 100.0
                + min($q['caracteres'], 100000) / 100000.0;
            if ($score > $scoreMax) {
                $scoreMax = $score;
                $meilleur = $candidat;
            }
        }

        return $meilleur;
    }
}
