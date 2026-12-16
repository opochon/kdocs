<?php

declare(strict_types=1);

namespace Ged\Installation;

use Ged\Base;
use Ged\Config;
use Ged\DepotFileserver\Ordonnanceur;
use Ged\DepotFileserver\Planification as PlanificationVeille;
use Ged\DepotFileserver\Reconciliation;
use Ged\DepotFileserver\Veille;
use Ged\Instantanes\DepotInstantanes;
use Ged\Sauvegarde\Archive;
use Ged\Sauvegarde\Destination;
use Ged\Sauvegarde\Manifeste;
use Ged\Sauvegarde\Planification as PlanificationSauvegarde;
use Ged\Sauvegarde\Sauvegarde;
use Ged\Sources\ErreurSource;
use Ged\Sources\Indexation;
use Ged\Sources\Sources;
use PDO;
use Throwable;

/**
 * POSE D'UNE INSTALLATION NEUVE : le chaînon qui manquait entre les services déjà codés et
 * l'installateur. Sans geste manuel, il enchaîne :
 *
 *   1. l'indexation SUR PLACE de chaque source (empreintes, métadonnées, texte, boucles courtes et
 *      reprenables, progression visible, RIEN n'est écrit dans la source) ;
 *   2. la veille des modifications hors GED (manifeste + dépôt séparé + réconciliation d'index) ;
 *   3. le premier instantané applicatif ;
 *   4. le test de connexion de la destination de sauvegarde, la première sauvegarde vérifiée et la
 *      relecture de son manifeste (téléchargement depuis SFTP si la destination est distante) ;
 *   5. la pose idempotente des planifications (veille, instantané, sauvegarde).
 *
 * Chaque étape est nommée dans le bilan ; une panne n'efface rien et n'empêche pas les autres
 * étapes de se terminer quand c'est possible.
 */
final class Pose
{
    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
        private readonly ?Ordonnanceur $ordonnanceur = null,
    ) {
    }

    public static function depuisConfig(Config $config, ?PDO $pdo = null, ?Ordonnanceur $ordonnanceur = null): self
    {
        return new self($config, $pdo, $ordonnanceur);
    }

    /**
     * @param null|\Closure(string):void $progression
     * @param null|list<int> $sourceIds restreint la pose à ces sources ; null = toutes les sources déclarées
     * @return array{ok:bool, sources:list<array<string, mixed>>, instantane:array<string, mixed>,
     *   sauvegarde:array<string, mixed>, verification:array<string, mixed>, planification:array<string, mixed>,
     *   erreurs:list<string>}
     */
    public function poser(int $dureeMaxS = 0, int $budgetS = 15, ?\Closure $progression = null, bool $avecSauvegarde = true, ?array $sourceIds = null): array
    {
        $pdo = $this->pdo ?? Base::pdo($this->config);
        $erreurs = [];
        (new Sources($this->config, $pdo))->assurerDefaut();
        $sources = (new Sources($this->config, $pdo))->tous();
        if ($sourceIds !== null) {
            $autorisees = array_fill_keys(array_map('intval', $sourceIds), true);
            $sources = array_values(array_filter(
                $sources,
                static fn (array $source): bool => isset($autorisees[(int) $source['id']]),
            ));
        }

        $bilanSources = [];
        foreach ($sources as $source) {
            $id = (int) $source['id'];
            $nom = (string) $source['nom'];
            $bilan = ['id' => $id, 'nom' => $nom, 'indexation' => null, 'veille' => null, 'erreur' => null];
            try {
                if (!$source['disponible']) {
                    throw new ErreurSource(503, 'pose', 'source indisponible : le montage est absent');
                }
                $bilan['indexation'] = (new Indexation($this->config, $pdo))
                    ->boucler($id, $budgetS, $dureeMaxS, 500, $progression);
                $bilan['veille'] = $this->veillerSource($source, $pdo, $progression);
            } catch (Throwable $e) {
                $bilan['erreur'] = $e->getMessage();
                $erreurs[] = $nom . ' : ' . $e->getMessage();
            }
            $bilanSources[] = $bilan;
        }

        // Premier instantané applicatif.
        $instantane = ['ok' => false, 'message' => ''];
        try {
            $entree = (new DepotInstantanes($this->config))->creer('installation');
            $instantane = ['ok' => true, 'id' => (string) ($entree['id'] ?? ''), 'type' => (string) ($entree['type'] ?? ''),
                'fichiers' => (int) ($entree['fichiers'] ?? 0), 'date' => (string) ($entree['date'] ?? '')];
        } catch (Throwable $e) {
            $instantane = ['ok' => false, 'message' => $e->getMessage()];
            $erreurs[] = 'instantané : ' . $e->getMessage();
        }

        // Destination et première sauvegarde vérifiée.
        $sauvegarde = ['ok' => false, 'message' => ''];
        $verification = ['ok' => false, 'message' => ''];
        if ($avecSauvegarde) {
            try {
                $destination = new Destination($this->config);
                $test = $destination->tester();
                if (!$test['ok']) {
                    $sauvegarde = ['ok' => false, 'message' => $test['message']];
                    $erreurs[] = 'destination de sauvegarde : ' . $test['message'];
                } else {
                    $entree = (new Sauvegarde($this->config))->lancer('installation');
                    $sauvegarde = ['ok' => true, 'fichier' => (string) ($entree['fichier'] ?? ''),
                        'destination' => $destination->libelle(), 'sha256' => (string) ($entree['archive_sha256'] ?? '')];
                    $verification = $this->verifierArchive((string) $entree['fichier']);
                    if (!$verification['ok']) {
                        $erreurs[] = 'vérification de la sauvegarde : ' . (string) $verification['message'];
                    }
                }
            } catch (Throwable $e) {
                $sauvegarde = ['ok' => false, 'message' => $e->getMessage()];
                $erreurs[] = 'sauvegarde : ' . $e->getMessage();
            }
        }

        // Planifications idempotentes (veille + instantané + sauvegarde).
        $planification = ['veille' => null, 'sauvegarde' => null];
        try {
            $planification['veille'] = PlanificationVeille::depuisConfig($this->config, $this->ordonnanceur)->poser();
        } catch (Throwable $e) {
            $planification['veille'] = ['ok' => false, 'message' => $e->getMessage()];
        }
        try {
            $planification['sauvegarde'] = PlanificationSauvegarde::pour($this->config, $this->ordonnanceur)->poser();
        } catch (Throwable $e) {
            $planification['sauvegarde'] = ['ok' => false, 'message' => $e->getMessage()];
        }

        return [
            'ok' => $erreurs === [],
            'sources' => $bilanSources,
            'instantane' => $instantane,
            'sauvegarde' => $sauvegarde,
            'verification' => $verification,
            'planification' => $planification,
            'erreurs' => $erreurs,
        ];
    }

    /**
     * Veille de la source + réconciliation de l'index. Pour une source autre que la source par
     * défaut, tout l'état (manifeste, journal, dépôt séparé) vit HORS du partage.
     *
     * @param array<string, mixed> $source
     * @param null|\Closure(string):void $progression
     * @return array<string, mixed>
     */
    private function veillerSource(array $source, PDO $pdo, ?\Closure $progression): array
    {
        $id = (int) $source['id'];
        $external = $id > 1;
        $veille = Veille::depuisConfig(
            $this->config,
            $id,
            $external ? Veille::etatSource($this->config, $id) : null,
            $external ? false : null,
            $source,
        );
        $manifeste = $veille->assurerManifeste();
        $releve = $veille->passer($progression !== null
            ? static function (int $vus, int $total) use ($progression, $source): void {
                if ($total > 0 && ($vus === $total || $vus % 100 === 0)) {
                    $progression(sprintf('%s : veille %d/%d fichiers', (string) $source['nom'], $vus, $total));
                }
            }
            : null);
        $reconciliation = Reconciliation::depuisConfig($this->config, $id)->appliquer();

        return ['manifeste' => $manifeste, 'releve' => $releve, 'reconciliation' => $reconciliation];
    }

    /**
     * Relit l'archive depuis la destination (téléchargement réel si SFTP), l'extrait et rejoue le
     * manifeste SHA-256. Rend l'empreinte de l'archive et le nombre de fichiers vérifiés.
     *
     * @return array{ok:bool, message:string, archive:string, sha256:string, fichiers:int, documents:int}
     */
    private function verifierArchive(string $nom): array
    {
        $archive = Destination::resoudreArchive($this->config, $nom);
        $sha256 = (string) hash_file('sha256', $archive);
        $travail = rtrim(sys_get_temp_dir(), '/\\') . '/kged-verif-pose-' . bin2hex(random_bytes(5));
        try {
            Archive::extraire($archive, $travail);
            $verification = Manifeste::verifier($travail);
            if (!$verification['ok']) {
                return ['ok' => false, 'message' => implode(' ; ', array_slice($verification['ecarts'], 0, 8)),
                    'archive' => $nom, 'sha256' => $sha256, 'fichiers' => 0, 'documents' => 0];
            }
            $manifeste = $verification['manifeste'];

            return ['ok' => true, 'message' => 'manifeste vérifié', 'archive' => $nom, 'sha256' => $sha256,
                'fichiers' => (int) $verification['fichiers'], 'documents' => (int) ($manifeste['documents'] ?? 0)];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'archive' => $nom, 'sha256' => $sha256,
                'fichiers' => 0, 'documents' => 0];
        } finally {
            self::supprimerTemporaire($travail);
        }
    }

    private static function supprimerTemporaire(string $dossier): void
    {
        if ($dossier === '' || !is_dir($dossier)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $element) {
            /** @var \SplFileInfo $element */
            if ($element->isLink() || $element->isFile()) {
                @unlink($element->getPathname());
            } elseif ($element->isDir()) {
                @rmdir($element->getPathname());
            }
        }
        @rmdir($dossier);
    }
}
