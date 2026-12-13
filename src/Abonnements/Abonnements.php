<?php

declare(strict_types=1);

namespace Ged\Abonnements;

use Ged\Config;
use Ged\Socle\Registre;
use RuntimeException;

/**
 * ABONNEMENTS WEBHOOK (parité SharePoint « webhooks de liste »), sans service ni table : le registre
 * vit dans le fonds (`.ged/abonnements.json`), comme les correspondances et la nomenclature.
 *
 * Un abonnement porte une URL, une liste d'événements (`document_depose`, `document_mis_a_jour`,
 * `document_supprime`), un secret HMAC rendu UNE SEULE FOIS à la création, et un propriétaire. La
 * révocation est datée : rien n'est supprimé (le journal de livraison reste lisible).
 *
 * L'URL est validée contre les SSRF les plus grossiers : http/https uniquement, pas d'identifiants
 * dans l'URL, pas d'hôte local/privé (loopback, 10/8, 172.16/12, 192.168/16, 169.254/16, IPv6 locale).
 * Un hôte explicitement autorisé peut être listé dans `ABONNEMENTS_HOTES_AUTORISES` (séparés par des
 * virgules) pour un récepteur de test sur le réseau local.
 */
final class Abonnements
{
    public const EVENEMENTS = ['document_depose', 'document_mis_a_jour', 'document_supprime'];

    private const REGISTRE = 'abonnements';

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param list<string> $evenements
     * @return array{id:int, url:string, libelle:string, evenements:list<string>, secret:string, actif:bool, cree_le:string}
     */
    public function creer(int $compte, string $url, array $evenements, string $libelle = ''): array
    {
        $url = $this->urlValide($url);
        $evenements = $this->evenementsValides($evenements);
        $secret = bin2hex(random_bytes(32));
        $id = 0;
        $cree = (string) gmdate('c');
        $this->registre()->modifier(self::REGISTRE, function (array $etat) use ($compte, $url, $evenements, $libelle, $secret, &$id, $cree): array {
            $liste = is_array($etat['abonnements'] ?? null) ? $etat['abonnements'] : [];
            $id = 1;
            foreach ($liste as $abonnement) {
                $id = max($id, (int) ($abonnement['id'] ?? 0) + 1);
            }
            $liste[] = [
                'id' => $id,
                'compte' => $compte,
                'libelle' => trim($libelle) !== '' ? trim($libelle) : 'Abonnement ' . $id,
                'url' => $url,
                'evenements' => $evenements,
                'secret' => $secret,
                'actif' => true,
                'cree_le' => $cree,
                'revoque_le' => null,
                'expire_le' => null,
            ];
            $etat['abonnements'] = $liste;

            return $etat;
        }, ['abonnements' => []]);

        return [
            'id' => $id, 'url' => $url, 'libelle' => $libelle !== '' ? $libelle : 'Abonnement ' . $id,
            'evenements' => $evenements, 'secret' => $secret, 'actif' => true, 'cree_le' => $cree,
        ];
    }

    /**
     * @return list<array<string, mixed>> abonnements du compte (tous pour un administrateur)
     */
    public function lister(int $compte, bool $administrateur = false, bool $inclureRevoques = false): array
    {
        $etat = $this->registre()->lire(self::REGISTRE, ['abonnements' => []]);
        $resultat = [];
        foreach ((array) ($etat['abonnements'] ?? []) as $abonnement) {
            if (!is_array($abonnement)) {
                continue;
            }
            if (!$administrateur && (int) ($abonnement['compte'] ?? 0) !== $compte) {
                continue;
            }
            if (!$inclureRevoques && ($abonnement['revoque_le'] ?? null) !== null) {
                continue;
            }
            $resultat[] = self::public($abonnement);
        }

        return $resultat;
    }

    /** @return array<string, mixed>|null */
    public function lire(int $id, int $compte, bool $administrateur = false): ?array
    {
        $abonnement = $this->trouver($id);
        if ($abonnement === null || ($abonnement['revoque_le'] ?? null) !== null
            || (!$administrateur && (int) ($abonnement['compte'] ?? 0) !== $compte)) {
            return null;
        }

        return self::public($abonnement);
    }

    /**
     * Remplace l'URL, le libellé et les événements. Le secret n'est jamais renvoyé ni modifié ici.
     *
     * @param list<string> $evenements
     * @return array<string, mixed>|null
     */
    public function remplacer(int $id, int $compte, string $url, array $evenements, string $libelle = '', bool $administrateur = false): ?array
    {
        $url = $this->urlValide($url);
        $evenements = $this->evenementsValides($evenements);
        $modifie = false;
        $this->registre()->modifier(self::REGISTRE, function (array $etat) use ($id, $compte, $administrateur, $url, $evenements, $libelle, &$modifie): array {
            $liste = is_array($etat['abonnements'] ?? null) ? $etat['abonnements'] : [];
            foreach ($liste as $index => $abonnement) {
                if (!is_array($abonnement) || (int) ($abonnement['id'] ?? 0) !== $id) {
                    continue;
                }
                if (!$administrateur && (int) ($abonnement['compte'] ?? 0) !== $compte) {
                    return $etat;
                }
                if (($abonnement['revoque_le'] ?? null) !== null) {
                    return $etat;
                }
                $liste[$index]['url'] = $url;
                $liste[$index]['evenements'] = $evenements;
                if (trim($libelle) !== '') {
                    $liste[$index]['libelle'] = trim($libelle);
                }
                $modifie = true;
                break;
            }
            $etat['abonnements'] = $liste;

            return $etat;
        }, ['abonnements' => []]);

        return $modifie ? $this->lire($id, $compte, $administrateur) : null;
    }

    /** Révocation datée : l'abonnement cesse d'être livré, la trace reste. */
    public function revoquer(int $id, int $compte, bool $administrateur = false): bool
    {
        $fait = false;
        $quand = (string) gmdate('c');
        $this->registre()->modifier(self::REGISTRE, function (array $etat) use ($id, $compte, $administrateur, $quand, &$fait): array {
            $liste = is_array($etat['abonnements'] ?? null) ? $etat['abonnements'] : [];
            foreach ($liste as $index => $abonnement) {
                if (!is_array($abonnement) || (int) ($abonnement['id'] ?? 0) !== $id) {
                    continue;
                }
                if (!$administrateur && (int) ($abonnement['compte'] ?? 0) !== $compte) {
                    return $etat;
                }
                if (($abonnement['revoque_le'] ?? null) === null) {
                    $liste[$index]['actif'] = false;
                    $liste[$index]['revoque_le'] = $quand;
                    $fait = true;
                }
                break;
            }
            $etat['abonnements'] = $liste;

            return $etat;
        }, ['abonnements' => []]);

        return $fait;
    }

    /** Secret HMAC d'un abonnement — usage INTERNE au livreur ; jamais exposé par l'API. */
    public function secret(int $id): ?string
    {
        $abonnement = $this->trouver($id);
        $secret = is_array($abonnement) ? (string) ($abonnement['secret'] ?? '') : '';

        return $secret === '' ? null : $secret;
    }

    /**
     * Abonnements ACTIFS qui écoutent cet événement (pour le diffuseur ; jamais exposé par l'API).
     *
     * @return list<array<string, mixed>>
     */
    public function actifs(string $evenement): array
    {
        $etat = $this->registre()->lire(self::REGISTRE, ['abonnements' => []]);
        $maintenant = time();
        $resultat = [];
        foreach ((array) ($etat['abonnements'] ?? []) as $abonnement) {
            if (!is_array($abonnement) || ($abonnement['actif'] ?? false) !== true || ($abonnement['revoque_le'] ?? null) !== null) {
                continue;
            }
            if (!in_array($evenement, (array) ($abonnement['evenements'] ?? []), true)) {
                continue;
            }
            $expire = $abonnement['expire_le'] ?? null;
            if (is_string($expire) && $expire !== '' && strtotime($expire) !== false && (int) strtotime($expire) < $maintenant) {
                continue;
            }
            $resultat[] = $abonnement;
        }

        return $resultat;
    }

    /** @return array<string, mixed>|null */
    private function trouver(int $id): ?array
    {
        $etat = $this->registre()->lire(self::REGISTRE, ['abonnements' => []]);
        foreach ((array) ($etat['abonnements'] ?? []) as $abonnement) {
            if (is_array($abonnement) && (int) ($abonnement['id'] ?? 0) === $id) {
                return $abonnement;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $abonnement
     * @return array<string, mixed>
     */
    private static function public(array $abonnement): array
    {
        unset($abonnement['secret']);

        return $abonnement;
    }

    private function urlValide(string $url): string
    {
        $url = trim($url);
        $parties = parse_url($url);
        if (!is_array($parties) || !in_array(strtolower((string) ($parties['scheme'] ?? '')), ['http', 'https'], true)) {
            throw new RuntimeException('abonnement : URL http/https attendue');
        }
        if (isset($parties['user']) || isset($parties['pass'])) {
            throw new RuntimeException('abonnement : identifiants interdits dans l’URL');
        }
        $hote = strtolower((string) ($parties['host'] ?? ''));
        if ($hote === '') {
            throw new RuntimeException('abonnement : hôte absent');
        }
        $autorises = array_values(array_filter(array_map('trim', explode(',', (string) $this->config->get('ABONNEMENTS_HOTES_AUTORISES', '')))));
        if (in_array($hote, $autorises, true)) {
            return $url;
        }
        $cibles = [$hote];
        $ip = filter_var($hote, FILTER_VALIDATE_IP);
        if ($ip !== false) {
            $cibles = [$ip];
        }
        foreach ($cibles as $cible) {
            if ($cible === 'localhost' || str_ends_with($cible, '.localhost') || str_ends_with($cible, '.local')) {
                throw new RuntimeException('abonnement : hôte local interdit');
            }
            if (filter_var($cible, FILTER_VALIDATE_IP) !== false
                && filter_var($cible, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                && !str_contains($cible, ':')) {
                throw new RuntimeException('abonnement : adresse privée ou réservée interdite');
            }
            if (str_contains($cible, ':') && (str_starts_with($cible, '::1') || str_starts_with($cible, 'fc') || str_starts_with($cible, 'fd') || str_starts_with($cible, 'fe80'))) {
                throw new RuntimeException('abonnement : adresse IPv6 locale interdite');
            }
        }

        return $url;
    }

    /**
     * @param list<string> $evenements
     * @return list<string>
     */
    private function evenementsValides(array $evenements): array
    {
        $propres = array_values(array_unique(array_filter(array_map('strval', $evenements), static fn (string $e): bool => $e !== '')));
        if ($propres === []) {
            throw new RuntimeException('abonnement : au moins un événement est requis (' . implode(', ', self::EVENEMENTS) . ')');
        }
        foreach ($propres as $evenement) {
            if (!in_array($evenement, self::EVENEMENTS, true)) {
                throw new RuntimeException('abonnement : événement inconnu « ' . $evenement . ' » (' . implode(', ', self::EVENEMENTS) . ')');
            }
        }

        return $propres;
    }

    private function registre(): Registre
    {
        return new Registre($this->config);
    }
}
