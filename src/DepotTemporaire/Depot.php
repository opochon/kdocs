<?php

declare(strict_types=1);

namespace Ged\DepotTemporaire;

use Ged\Config;
use RuntimeException;

/**
 * DÉPÔT TEMPORAIRE (dépassement M-Files, `POST /files`) : le fichier arrive AVANT l'objet document.
 *
 * Un poste, un formulaire, un connecteur déposent un fichier et reçoivent un **identifiant** avec son
 * empreinte et son expiration ; la création du document **consomme** cet identifiant une seule fois.
 * Aucune donnée n'est inventée : l'identifiant, la taille et le SHA-256 sont ceux du fichier reçu.
 *
 * Les dépôts vivent hors du fonds (`var/tmp/depots-temporaires/<id>/`) : ils n'apparaissent jamais
 * dans l'Explorateur, ne sont pas indexés, et un dépôt non consommé **expire** puis est purgé.
 */
final class Depot
{
    /** Durée de vie d'un dépôt non consommé. */
    public const VALIDITE_HEURES = 24;

    /** Taille maximale acceptée par le dépôt temporaire (garde-fou mémoire et disque). */
    public const TAILLE_MAX = 104_857_600;   // 100 Mo

    public function __construct(private readonly Config $config)
    {
    }

    public function racine(): string
    {
        $configure = trim((string) $this->config->get('DEPOT_TEMPORAIRE_ROOT', ''));

        return rtrim(str_replace('\\', '/', $configure !== ''
            ? $configure
            : $this->config->racine() . '/var/tmp/depots-temporaires'), '/');
    }

    /**
     * Range un fichier sous un identifiant neuf. Rend l'identifiant, le nom, la taille, l'empreinte et
     * l'expiration — jamais un statut inventé.
     *
     * @return array{id:string, nom:string, taille:int, empreinte:string, expire_le:string}
     */
    public function stocker(string $cheminSource, string $nom, string $auteur = ''): array
    {
        if (!is_file($cheminSource)) {
            throw new RuntimeException('dépôt temporaire : fichier source introuvable');
        }
        $taille = (int) filesize($cheminSource);
        if ($taille < 1) {
            throw new RuntimeException('dépôt temporaire : fichier vide refusé');
        }
        if ($taille > self::TAILLE_MAX) {
            throw new RuntimeException('dépôt temporaire : fichier trop volumineux (maximum '
                . self::TAILLE_MAX . ' octets)');
        }
        $nom = self::nomPropre($nom);
        if ($nom === '') {
            throw new RuntimeException('dépôt temporaire : nom de fichier requis');
        }

        $id = bin2hex(random_bytes(16));
        $dossier = $this->racine() . '/' . $id;
        if (!mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new RuntimeException('dépôt temporaire : dossier d’accueil impossible');
        }
        $cible = $dossier . '/fichier';
        if (!copy($cheminSource, $cible)) {
            throw new RuntimeException('dépôt temporaire : copie impossible');
        }
        $empreinte = (string) hash_file('sha256', $cible);
        $expire = date(DATE_ATOM, time() + self::VALIDITE_HEURES * 3600);
        $jeton = [
            'id' => $id,
            'nom' => $nom,
            'taille' => $taille,
            'empreinte' => $empreinte,
            'depose_le' => date(DATE_ATOM),
            'expire_le' => $expire,
            'auteur' => $auteur,
        ];
        file_put_contents($dossier . '/jeton.json', json_encode($jeton, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);

        return ['id' => $id, 'nom' => $nom, 'taille' => $taille, 'empreinte' => $empreinte, 'expire_le' => $expire];
    }

    /**
     * Métadonnées d'un dépôt, tant qu'il existe et n'a pas expiré.
     *
     * @return array<string, mixed>|null
     */
    public function lire(string $id): ?array
    {
        $id = self::identifiantValide($id);
        if ($id === null) {
            return null;
        }
        $dossier = $this->racine() . '/' . $id;
        $jeton = $dossier . '/jeton.json';
        if (!is_file($jeton) || !is_file($dossier . '/fichier')) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($jeton), true);
        if (!is_array($meta)) {
            return null;
        }
        if ($this->expire($meta)) {
            $this->supprimer($id);

            return null;
        }
        $meta['chemin'] = $dossier . '/fichier';

        return $meta;
    }

    /**
     * PREND un dépôt sans le détruire : le dossier est **réservé** (renommé `.pris`), donc un second
     * appel ne peut pas le prendre. L'appelant ouvre le fichier, puis `retirer()` nettoie.
     *
     * @return array<string, mixed>|null
     */
    public function prendre(string $id): ?array
    {
        $id = self::identifiantValide($id);
        if ($id === null) {
            return null;
        }
        $dossier = $this->racine() . '/' . $id;
        $jeton = $dossier . '/jeton.json';
        if (!is_file($jeton) || !is_file($dossier . '/fichier')) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($jeton), true);
        if (!is_array($meta)) {
            return null;
        }
        if ($this->expire($meta)) {
            $this->supprimer($id);

            return null;
        }
        $reserve = $dossier . '.pris';
        if (!@rename($dossier, $reserve)) {
            return null;   // déjà pris par un autre appel
        }
        $meta['chemin'] = $reserve . '/fichier';
        $meta['dossier'] = $reserve;

        return $meta;
    }

    /** Retire un dépôt réservé (ou non) : le fichier, son jeton, le dossier. */
    public function retirer(string $id): void
    {
        $id = self::identifiantValide($id);
        if ($id === null) {
            return;
        }
        $this->supprimer($id);
        $this->supprimer($id . '.pris');
    }

    /**
     * Consomme un dépôt : le prend puis le retire immédiatement. Un identifiant ne sert QU'UNE fois.
     *
     * @return array<string, mixed>|null
     */
    public function consommer(string $id): ?array
    {
        $meta = $this->prendre($id);
        if ($meta === null) {
            return null;
        }
        $this->retirer($id);

        return $meta;
    }

    /** Purge les dépôts expirés ; rend le nombre de dossiers retirés. */
    public function purgerExpires(): int
    {
        $racine = $this->racine();
        if (!is_dir($racine)) {
            return 0;
        }
        $retires = 0;
        foreach (glob($racine . '/*/jeton.json') ?: [] as $jeton) {
            $meta = json_decode((string) file_get_contents($jeton), true);
            if (is_array($meta) && $this->expire($meta)) {
                $this->supprimer(basename(dirname($jeton)));
                ++$retires;
            }
        }

        return $retires;
    }

    /** @param array<string, mixed> $meta */
    private function expire(array $meta): bool
    {
        $expire = strtotime((string) ($meta['expire_le'] ?? ''));

        return $expire !== false && $expire <= time();
    }

    private function supprimer(string $id): void
    {
        if ($id === '' || preg_match('/^[a-f0-9]{32}(\.pris)?$/', $id) !== 1) {
            return;
        }
        $dossier = $this->racine() . '/' . $id;
        if (is_file($dossier . '/fichier')) {
            @unlink($dossier . '/fichier');
        }
        if (is_file($dossier . '/jeton.json')) {
            @unlink($dossier . '/jeton.json');
        }
        @rmdir($dossier);
    }

    /** Identifiant attendu : 32 caractères hexadécimaux. Rien d'autre n'entre dans un chemin. */
    private static function identifiantValide(string $id): ?string
    {
        $id = strtolower(trim($id));

        return preg_match('/^[a-f0-9]{32}$/', $id) === 1 ? $id : null;
    }

    /** Nom de fichier sûr : pas de chemin, pas de caractère de contrôle, longueur bornée. */
    private static function nomPropre(string $nom): string
    {
        $nom = basename(str_replace('\\', '/', trim($nom)));
        $nom = (string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $nom);
        $nom = ltrim($nom, '.');

        return mb_substr($nom, 0, 180);
    }
}
