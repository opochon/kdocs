<?php

declare(strict_types=1);

namespace Ged\Annuaire;

use PDO;
use RuntimeException;

/**
 * Vérificateur local de secours quand l'annuaire est injoignable.
 *
 * Règles :
 *  - l'empreinte est un argon2id du mot de passe, réécrite à CHAQUE connexion AD réussie ;
 *  - la durée de validité est configurable (`repli_jours`, 14 jours par défaut) ;
 *  - les derniers groupes AD connus sont conservés en JSON, sans jamais supprimer d'appartenance ;
 *  - un compte local GED n'utilise jamais ce chemin, et un compte miroir désactivé ou sans
 *    vérificateur valide est refusé ;
 *  - aucune méthode ne rend l'empreinte ni ne journalise le mot de passe.
 */
final class RepliHorsLigne
{
    public const JOURS_DEFAUT = 14;
    public const JOURS_MAX = 90;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Configuration $configuration,
    ) {
    }

    /**
     * Mémorise le vérificateur après une connexion AD réussie.
     *
     * @param list<string> $groupesAd derniers groupes connus (identifiants AD)
     */
    public function enregistrer(int $compte, string $motDePasse, array $groupesAd, ?int $maintenant = null): void
    {
        if ($compte < 1 || $motDePasse === '') {
            return;
        }
        if (!in_array('argon2id', password_algos(), true)) {
            throw new RuntimeException('annuaire : argon2id est requis pour le vérificateur de secours');
        }
        $empreinte = password_hash($motDePasse, PASSWORD_ARGON2ID);
        $groupes = array_values(array_filter(array_map(
            static fn (mixed $valeur): string => trim((string) $valeur),
            $groupesAd,
        ), static fn (string $valeur): bool => $valeur !== ''));
        $this->pdo->prepare(
            'UPDATE comptes SET repli_empreinte = ?, repli_maj_le = ?, repli_groupes = ? WHERE id = ?'
        )->execute([
            $empreinte,
            $maintenant ?? time(),
            json_encode($groupes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $compte,
        ]);
    }

    /**
     * Vérifie un identifiant AD hors ligne.
     *
     * @return array{id:int,identifiant:string,groupes:list<string>}|null
     *         null si le compte n'est pas un miroir AD actif, si le vérificateur manque ou a expiré,
     *         ou si le mot de passe ne correspond pas.
     */
    public function verifier(string $identifiant, string $motDePasse, ?int $maintenant = null): ?array
    {
        $identifiant = mb_strtolower(trim($identifiant));
        if ($identifiant === '' || $motDePasse === '') {
            return null;
        }
        $compte = $this->pdo->prepare(
            'SELECT id, identifiant, source, actif, repli_empreinte, repli_maj_le, repli_groupes'
            . ' FROM comptes WHERE LOWER(identifiant) = ? LIMIT 1'
        );
        $compte->execute([$identifiant]);
        $ligne = $compte->fetch(PDO::FETCH_ASSOC);
        if (!is_array($ligne)) {
            return null;
        }
        if ((string) ($ligne['source'] ?? 'local') !== 'annuaire' || (int) ($ligne['actif'] ?? 1) !== 1) {
            return null;
        }
        $empreinte = (string) ($ligne['repli_empreinte'] ?? '');
        $maj = $ligne['repli_maj_le'] ?? null;
        if ($empreinte === '' || $maj === null || $maj === '') {
            return null;
        }
        $informations = password_get_info($empreinte);
        if ($informations['algoName'] !== 'argon2id') {
            return null;
        }
        $maintenant ??= time();
        $validite = $this->validiteSecondes();
        if ($maintenant - (int) $maj > $validite) {
            return null;
        }
        if (!password_verify($motDePasse, $empreinte)) {
            return null;
        }

        return [
            'id' => (int) $ligne['id'],
            'identifiant' => (string) $ligne['identifiant'],
            'groupes' => self::groupes((string) ($ligne['repli_groupes'] ?? '')),
        ];
    }

    /** Durée de validité en secondes, bornée à [1, 90] jours. */
    public function validiteSecondes(): int
    {
        $jours = (int) $this->configuration->lire()['repli_jours'];
        if ($jours < 1) {
            $jours = self::JOURS_DEFAUT;
        }

        return min(self::JOURS_MAX, $jours) * 86400;
    }

    /** @return list<string> */
    private static function groupes(string $json): array
    {
        if ($json === '') {
            return [];
        }
        try {
            $decode = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($decode)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $valeur): string => is_scalar($valeur) ? trim((string) $valeur) : '',
            $decode,
        ), static fn (string $valeur): bool => $valeur !== ''));
    }
}
