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
        $defaut = rtrim(str_replace('\\', '/', (string) getenv('LOCALAPPDATA')), '/') . '/K-Docs/Travail';
        $configure = trim((string) $this->config->get('COFFRE_TRAVAIL', ''));

        return rtrim(str_replace('\\', '/', $configure !== '' ? $configure : $defaut), '/');
    }

    /**
     * @return array{dokan:bool, monte:bool, cible:string, depuis:string, message:string, travail:string}
     */
    public function etat(): array
    {
        $etat = (new Registre($this->config))->lire(self::REGISTRE, []);
        $cible = trim((string) ($etat['cible'] ?? ''));
        $dokan = ($this->sondeDokan)();
        $monte = $cible !== '';
        $message = match (true) {
            !$dokan && $cible !== '' => 'Dokany a disparu du poste : la lettre ' . $cible . ' n’est plus servie par la GED.',
            !$dokan => 'Dokany n’est pas installé : le mode monté est indisponible, l’édition par kdocs:// reste entière.',
            $monte => 'Monté sur ' . $cible . '. Le cache et le volume sont chiffrés ; les documents ouverts restent en clair jusqu’à la purge.',
            default => 'Dokany est installé : le coffre peut être monté sur une lettre ou un dossier.',
        };

        return [
            'dokan' => $dokan,
            'monte' => $monte && $dokan,
            'cible' => $cible,
            'depuis' => (string) ($etat['depuis'] ?? ''),
            'message' => $message,
            'travail' => $this->travail(),
        ];
    }

    /**
     * Enregistre la cible demandée. Refus NOMMÉ si Dokan manque ou si la cible n'est ni une lettre
     * (`X:`) ni un dossier absolu (jamais un chemin relatif : il ne désignerait rien).
     *
     * @return array{dokan:bool, monte:bool, cible:string, depuis:string, message:string, travail:string}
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
        (new Registre($this->config))->modifier(self::REGISTRE, static fn (array $etat): array => [
            'cible' => $cible,
            'depuis' => date(DATE_ATOM),
        ]);

        return $this->etat();
    }

    /**
     * Démontage : oublie la cible (le pilote, lui, est arrêté par le service Dokan).
     *
     * @return array{dokan:bool, monte:bool, cible:string, depuis:string, message:string, travail:string}
     */
    public function demonter(): array
    {
        (new Registre($this->config))->modifier(self::REGISTRE, static fn (): array => []);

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
}
