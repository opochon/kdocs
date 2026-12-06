<?php

declare(strict_types=1);

namespace Ged\Edition;

use Ged\Config;

/**
 * Mémoire courte du code d'appairage affiché UNE fois après sa création.
 *
 * Le code d'échange n'est conservé en base que haché (règle de `Jonctions\Appairage`) : pour que
 * l'utilisateur puisse le recopier dans la commande d'installation, le clair reste quelques minutes
 * dans un fichier local lié à SA session — jamais dans l'URL, jamais dans un journal, jamais en base.
 * Il est consommé (effacé) au premier affichage ou après `DUREE_S` secondes.
 */
final class CodeAppairage
{
    public const DUREE_S = 900;

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array{code:string, verification:string, expire_le:string, adresse:string} $donnees
     */
    public function poser(string $session, array $donnees): void
    {
        if (trim($session) === '') {
            return;
        }
        $dossier = $this->dossier();
        if (!is_dir($dossier) && !mkdir($dossier, 0700, true) && !is_dir($dossier)) {
            throw new \RuntimeException('appairage : espace temporaire indisponible');
        }
        $donnees['consomme_avant'] = time() + self::DUREE_S;
        $chemin = $this->chemin($session);
        file_put_contents($chemin, (string) json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        @chmod($chemin, 0600);
    }

    /**
     * @return array{code:string, verification:string, expire_le:string, adresse:string}|null
     */
    public function consommer(string $session): ?array
    {
        if (trim($session) === '') {
            return null;
        }
        $chemin = $this->chemin($session);
        if (!is_file($chemin)) {
            return null;
        }
        $contenu = (string) file_get_contents($chemin);
        // Usage unique : le fichier disparaît même si la lecture échoue.
        @unlink($chemin);
        $donnees = json_decode($contenu, true);
        if (!is_array($donnees) || (int) ($donnees['consomme_avant'] ?? 0) < time()) {
            return null;
        }
        if (!isset($donnees['code'], $donnees['verification'], $donnees['expire_le'], $donnees['adresse'])) {
            return null;
        }

        return [
            'code' => (string) $donnees['code'],
            'verification' => (string) $donnees['verification'],
            'expire_le' => (string) $donnees['expire_le'],
            'adresse' => (string) $donnees['adresse'],
        ];
    }

    private function dossier(): string
    {
        return $this->config->chemin('EDITION_CACHE', 'var/edition');
    }

    private function chemin(string $session): string
    {
        return $this->dossier() . '/appairage-' . hash('sha256', $session) . '.json';
    }
}
