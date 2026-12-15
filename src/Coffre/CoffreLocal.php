<?php

declare(strict_types=1);

namespace Ged\Coffre;

use Ged\Config;
use Ged\Socle\Registre;
use RuntimeException;

/**
 * Coffre local (HE-059) : le MODE MONTÉ, secondaire, de `docs/connecteurs/decision-coffre-local.md`.
 *
 * Ce service ne monte rien lui-même : c'est un pilote (Dokany, LGPL) qui monte un volume, hors
 * requête web. Ici on tient l'ÉTAT RÉEL et les décisions :
 * - Dokan est-il réellement installé sur ce poste (sonde, jamais une supposition) ;
 * - quelle cible a été demandée (une lettre `X:` ou un dossier absolu) et depuis quand ;
 * - où vivent les documents de travail, en clair, avec leur date et leur taille.
 *
 * Une demande de montage sans Dokan est REFUSÉE avec sa cause : l'écran ne promet jamais une lettre
 * qui n'apparaîtra pas. L'état vit dans le registre du fonds (`.ged/coffre.json`), comme les vues.
 */
final class CoffreLocal
{
    private const REGISTRE = 'coffre';
    public const PURGE_HEURES_DEFAUT = 24;
    public const PURGE_HEURES_MIN = 1;
    public const PURGE_HEURES_MAX = 720;

    /** @var callable():bool */
    private $sondeDokan;

    public function __construct(private readonly Config $config, ?callable $sondeDokan = null)
    {
        $this->sondeDokan = $sondeDokan ?? fn (): bool => self::dokanInstalle();
    }

    /** Dokany réellement présent : le service `Dokan1` ou `dokanctl.exe` dans Program Files. */
    public static function dokanInstalle(): bool
    {
        // Dokany est un pilote WINDOWS : hors Windows, `sc` n'existe pas et la redirection `2>NUL`
        // créerait un vrai fichier « NUL » dans le dossier courant (constaté en lançant la suite).
        // Le résultat utilisateur est le même (Dokany absent), sans effet de bord.
        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }
        foreach (['Dokan1', 'Dokan2'] as $service) {
            $sortie = @shell_exec('sc query ' . $service . ' 2>NUL');
            if (is_string($sortie) && preg_match('/SERVICE_NAME|RUNNING|STOPPED/i', $sortie) === 1) {
                return true;
            }
        }
        foreach (glob('C:\\Program Files\\Dokan\\Dokan Library-*\\dokanctl.exe') ?: [] as $outil) {
            if (is_file($outil)) {
                return true;
            }
        }

        return false;
    }

    /** Dossier des documents de travail, EN CLAIR (décision : le document ouvert reste lisible). */
    public function travail(): string
    {
        $configure = trim((string) $this->config->get('COFFRE_TRAVAIL', ''));
        if ($configure !== '') {
            return rtrim(str_replace('\\', '/', $configure), '/');
        }
        $local = trim((string) getenv('LOCALAPPDATA'));
        if ($local !== '' || PHP_OS_FAMILY === 'Windows') {
            return rtrim(str_replace('\\', '/', $local), '/') . '/K-Docs/Travail';
        }

        // Hors Windows, le chemin Windows par défaut n’a aucun sens (et « /K-Docs/Travail » non
        // plus) : le dossier de travail se configure dans le fonds (`COFFRE_TRAVAIL`).
        return rtrim(str_replace('\\', '/', $this->config->chemin('COFFRE_TRAVAIL', 'var/coffre/travail')), '/');
    }

    /**
     * @return array{dokan:bool, monte:bool, configure:bool, cible:string, depuis:string, message:string,
     *               travail:string, purge_heures:int, purge_libelle:string}
     */
    public function etat(): array
    {
        $etat = (new Registre($this->config))->lire(self::REGISTRE, []);
        $cible = trim((string) ($etat['cible'] ?? ''));
        $dokan = ($this->sondeDokan)();
        $configure = $cible !== '';
        $monte = $configure && $dokan;
        $purgeHeures = self::entier($etat['purge_heures'] ?? null, self::PURGE_HEURES_MIN, self::PURGE_HEURES_MAX, self::PURGE_HEURES_DEFAUT);
        $message = match (true) {
            !$dokan && $cible !== '' => 'Dokany a disparu du poste : la lettre ' . $cible . ' n’est plus servie par la GED.',
            !$dokan => 'Dokany n’est pas installé : le mode monté est indisponible, l’édition par kdocs:// reste entière.',
            $monte => 'Monté sur ' . $cible . '. Le cache et le volume sont chiffrés ; les documents ouverts restent en clair jusqu’à la purge.',
            default => 'Dokany est installé : le coffre peut être monté sur une lettre ou un dossier.',
        };

        return [
            'dokan' => $dokan,
            'monte' => $monte,
            'configure' => $configure,
            'cible' => $cible,
            'depuis' => (string) ($etat['depuis'] ?? ''),
            'message' => $message,
            'travail' => $this->travail(),
            'purge_heures' => $purgeHeures,
            'purge_libelle' => self::duree($purgeHeures),
        ];
    }

    /**
     * Enregistre la durée de purge des documents de travail (heures). Le serveur la publie pour
     * l'agent ; la suppression effective du dossier de travail reste faite sur le poste, après
     * fermeture de l'application et confirmation de la version.
     *
     * @return array{dokan:bool, monte:bool, configure:bool, cible:string, depuis:string, message:string,
     *               travail:string, purge_heures:int, purge_libelle:string}
     */
    public function enregistrerPurge(int $heures): array
    {
        if ($heures < self::PURGE_HEURES_MIN || $heures > self::PURGE_HEURES_MAX) {
            throw new RuntimeException('durée de purge invalide : nombre d’heures entre ' . self::PURGE_HEURES_MIN
                . ' et ' . self::PURGE_HEURES_MAX);
        }
        (new Registre($this->config))->modifier(self::REGISTRE, static fn (array $etat): array => array_merge($etat, [
            'purge_heures' => $heures,
        ]));

        return $this->etat();
    }

    private static function duree(int $heures): string
    {
        if ($heures % 24 === 0) {
            $jours = intdiv($heures, 24);

            return $heures . ' h (' . $jours . ' jour' . ($jours > 1 ? 's' : '') . ')';
        }

        return $heures . ' h';
    }

    /**
     * Enregistre la cible demandée. Refus NOMMÉ si Dokan manque ou si la cible n'est ni une lettre
     * (`X:`) ni un dossier absolu (jamais un chemin relatif : il ne désignerait rien).
     *
     * @return array{dokan:bool, monte:bool, configure:bool, cible:string, depuis:string, message:string,
     *               travail:string, purge_heures:int, purge_libelle:string}
     */
    public function monter(string $cible): array
    {
        $cible = trim($cible);
        if (preg_match('/^[A-Za-z]:$/', $cible) !== 1 && !str_starts_with(str_replace('\\', '/', $cible), '/')) {
            throw new RuntimeException('cible de montage invalide : indiquez une lettre (X:) ou un dossier absolu');
        }
        if (!($this->sondeDokan)()) {
            throw new RuntimeException('Dokany n’est pas installé : installez-le avant de monter le coffre');
        }
        (new Registre($this->config))->modifier(self::REGISTRE, static fn (array $etat): array => array_merge($etat, [
            'cible' => $cible,
            'depuis' => date(DATE_ATOM),
        ]));

        return $this->etat();
    }

    /**
     * Démontage : oublie la cible (le pilote, lui, est arrêté par le service Dokan). La durée de
     * purge réglée est conservée : c'est un réglage, pas un état de montage.
     *
     * @return array{dokan:bool, monte:bool, configure:bool, cible:string, depuis:string, message:string,
     *               travail:string, purge_heures:int, purge_libelle:string}
     */
    public function demonter(): array
    {
        (new Registre($this->config))->modifier(self::REGISTRE, static fn (array $etat): array => [
            'purge_heures' => $etat['purge_heures'] ?? self::PURGE_HEURES_DEFAUT,
        ]);

        return $this->etat();
    }

    /**
     * Documents de travail présents sur le poste, du plus récent au plus ancien.
     *
     * @return list<array{nom:string, taille:int, taille_lisible:string, quand:string}>
     */
    public function documentsDeTravail(int $limite = 50): array
    {
        $racine = $this->travail();
        if (!is_dir($racine)) {
            return [];
        }
        $trouves = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($racine, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($it as $fichier) {
            if (!$fichier instanceof \SplFileInfo || !$fichier->isFile()) {
                continue;
            }
            $taille = (int) $fichier->getSize();
            $trouves[] = [
                'nom' => substr(str_replace('\\', '/', $fichier->getPathname()), strlen($racine) + 1),
                'taille' => $taille,
                'taille_lisible' => self::taille($taille),
                'quand' => date('Y-m-d H:i', (int) $fichier->getMTime()),
            ];
        }
        usort($trouves, static fn (array $a, array $b): int => strcmp($b['quand'], $a['quand']));

        return array_slice($trouves, 0, max(1, $limite));
    }

    private static function taille(int $octets): string
    {
        if ($octets >= 1_048_576) {
            return number_format($octets / 1_048_576, 1, ',', ' ') . ' Mo';
        }
        if ($octets >= 1024) {
            return number_format($octets / 1024, 0, ',', ' ') . ' Ko';
        }

        return $octets . ' o';
    }

    private static function entier(mixed $valeur, int $min, int $max, int $defaut): int
    {
        $entier = filter_var($valeur, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $entier === false ? $defaut : (int) $entier;
    }
}
