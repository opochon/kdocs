<?php

declare(strict_types=1);

namespace Ged\Jonctions;

use Ged\Socle\BaseYii;
use PDO;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Jetons de l'API d'entrée. Un jeton se crée soit pour une application (portée `depot`), soit pour un
 * appareil appairé : dans ce cas il est LIÉ À UN COMPTE (`compte_id` / `compte_identifiant`) et c'est
 * l'identité sous laquelle la GED applique ses droits. La révocation est une trace, jamais une
 * suppression. Seule l'empreinte sha256 est en base : le jeton en clair n'est rendu qu'une fois.
 *
 * Depuis V2-08d, la table unique `jonctions_jetons` porte aussi les profils et les appairages en attente
 * (voir `Schema`) : toute lecture de jeton borne donc sur les natures `application` et `appareil`.
 */
final class Jetons
{
    public const PORTEE_DEPOT = 'depot';

    /** Portée de LECTURE de l'API REST des documents (lot ged-api-documents). */
    public const PORTEE_LECTURE = 'documents_lecture';
    /** Portée d'ÉCRITURE de l'API REST des documents : couvre aussi la lecture. */
    public const PORTEE_ECRITURE = 'documents_ecriture';

    private readonly ConnectionInterface $db;

    public function __construct(private readonly PDO $pdo)
    {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    /** Crée un jeton d'application et retourne sa valeur en clair, une seule fois. @throws \InvalidArgumentException */
    public function creer(string $application, string $portee = self::PORTEE_DEPOT): string
    {
        $application = trim($application);
        if ($application === '' || mb_strlen($application) > 100) {
            throw new \InvalidArgumentException('application requise (1 à 100 caractères)');
        }
        $portee = $this->validerPortee($portee);

        $jeton = bin2hex(random_bytes(32));
        $this->db->createCommand('INSERT INTO jonctions_jetons (nature, application, empreinte, portee) VALUES (?, ?, ?, ?)',
            [1 => Schema::NATURE_APPLICATION, $application, hash('sha256', $jeton), $portee])->execute();

        return $jeton;
    }

    /**
     * Crée un jeton d'application LIÉ À UN COMPTE, pour l'API REST des documents : les droits de dossier
     * s'appliquent à ce compte, et un jeton sans compte est inutilisable (refus 403 nommé).
     * La valeur en clair n'est rendue qu'une fois ; seule l'empreinte sha256 est en base.
     *
     * @throws \InvalidArgumentException
     */
    public function creerPourCompte(string $application, string $portee, ?int $compteId, string $compteIdentifiant): string
    {
        $application = trim($application);
        if ($application === '' || mb_strlen($application) > 100) {
            throw new \InvalidArgumentException('application requise (1 à 100 caractères)');
        }
        $portee = $this->validerPortee($portee);
        $compteIdentifiant = trim($compteIdentifiant);
        if ($compteIdentifiant === '' || mb_strlen($compteIdentifiant) > 255) {
            throw new \InvalidArgumentException('compte requis pour un jeton d’API documents');
        }

        $jeton = bin2hex(random_bytes(32));
        $this->db->createCommand('INSERT INTO jonctions_jetons (nature, application, empreinte, portee, compte_id, compte_identifiant)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
            [1 => Schema::NATURE_APPLICATION, $application, hash('sha256', $jeton), $portee, $compteId, $compteIdentifiant])->execute();

        return $jeton;
    }

    /** @throws \InvalidArgumentException */
    private function validerPortee(string $portee): string
    {
        $portee = trim($portee);
        if ($portee !== '*' && preg_match('/^[a-z][a-z0-9_-]{0,19}$/', $portee) !== 1) {
            throw new \InvalidArgumentException("portée invalide : $portee");
        }

        return $portee;
    }

    /**
     * Crée un jeton d'appairage LIÉ au compte. Portée `depot`, haché en base, révocable.
     *
     * @throws \InvalidArgumentException
     */
    public function creerAppairage(string $application, string $appareil, ?int $compteId, string $compteIdentifiant): string
    {
        $application = trim($application);
        if ($application === '' || mb_strlen($application) > 100) {
            throw new \InvalidArgumentException('application requise (1 à 100 caractères)');
        }
        $compteIdentifiant = trim($compteIdentifiant);
        if ($compteIdentifiant === '' || mb_strlen($compteIdentifiant) > 255) {
            throw new \InvalidArgumentException('compte d’appairage requis');
        }
        $appareil = mb_substr(trim($appareil), 0, 255);

        $jeton = bin2hex(random_bytes(32));
        $this->db->createCommand('INSERT INTO jonctions_jetons (nature, application, empreinte, portee, compte_id, compte_identifiant, appareil)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
            [1 => Schema::NATURE_APPAREIL, $application, hash('sha256', $jeton), self::PORTEE_DEPOT, $compteId, $compteIdentifiant, $appareil])->execute();

        return $jeton;
    }

    /** Révoque un jeton actif. Retourne true si la révocation vient d'être posée. Idempotent. */
    public function revoquer(int $id): bool
    {
        return $this->db->createCommand('UPDATE jonctions_jetons SET revoque_le = COALESCE(revoque_le, NOW()) WHERE id = ? AND revoque_le IS NULL', [1 => $id])->execute() === 1;
    }

    /**
     * Retrouve un jeton par son empreinte, révoqué ou non, avec son compte : sert à nommer précisément
     * le refus et à résoudre les droits.
     *
     * @return array{id:int, application:string, portee:string, revoque:bool, compte_id:?int,
     *               compte_identifiant:?string, appareil:?string}|null
     */
    public function resoudre(string $jeton): ?array
    {
        if ($jeton === '') {
            return null;
        }
        $ligne = $this->db->createCommand('SELECT id, application, portee, revoque_le, compte_id, compte_identifiant, appareil'
            . ' FROM jonctions_jetons WHERE empreinte = ? AND nature IN (?, ?) LIMIT 1',
            [1 => hash('sha256', $jeton), Schema::NATURE_APPLICATION, Schema::NATURE_APPAREIL])->queryOne();
        if ($ligne === null) {
            return null;
        }

        return [
            'id' => (int) $ligne['id'],
            'application' => (string) $ligne['application'],
            'portee' => (string) $ligne['portee'],
            'revoque' => $ligne['revoque_le'] !== null,
            'compte_id' => $ligne['compte_id'] === null ? null : (int) $ligne['compte_id'],
            'compte_identifiant' => $ligne['compte_identifiant'] === null ? null : (string) $ligne['compte_identifiant'],
            'appareil' => $ligne['appareil'] === null ? null : (string) $ligne['appareil'],
        ];
    }

    /**
     * Vérifie qu'un jeton est actif et couvre la portée demandée ; marque alors sa dernière utilisation.
     *
     * @return array{id:int, application:string, portee:string}|null
     */
    public function verifier(string $jeton, string $portee = self::PORTEE_DEPOT): ?array
    {
        $ligne = $this->resoudre($jeton);
        if ($ligne === null || $ligne['revoque'] || ($ligne['portee'] !== $portee && $ligne['portee'] !== '*')) {
            return null;
        }
        $this->marquerUtilisation($ligne['id']);

        return ['id' => $ligne['id'], 'application' => $ligne['application'], 'portee' => $ligne['portee']];
    }

    /** Note le dernier appel réussi d'un jeton (trace d'usage, jamais une donnée sensible). */
    public function marquerUtilisation(int $id): void
    {
        $this->db->createCommand('UPDATE jonctions_jetons SET derniere_utilisation = NOW() WHERE id = ?', [1 => $id])->execute();
    }

    /** @return list<array{id:int, application:string, portee:string, cree_le:string, revoque_le:?string}> */
    public function lister(): array
    {
        $lignes = $this->db->createCommand('SELECT id, application, portee, cree_le, revoque_le FROM jonctions_jetons'
            . ' WHERE nature IN (?, ?) ORDER BY id', [1 => Schema::NATURE_APPLICATION, Schema::NATURE_APPAREIL])->queryAll();

        return array_map(static fn (array $l): array => [
            'id' => (int) $l['id'],
            'application' => (string) $l['application'],
            'portee' => (string) $l['portee'],
            'cree_le' => (string) $l['cree_le'],
            'revoque_le' => $l['revoque_le'] === null ? null : (string) $l['revoque_le'],
        ], $lignes);
    }

    /**
     * Appareils appairés d'un compte (écran Application › Appareils reliés et `GET /api/v1/appairage/moi`).
     * Le compte synthétique de test n'a pas d'identifiant en base : on retombe alors sur l'identifiant.
     *
     * @return list<array{id:int, application:string, appareil:string, compte_identifiant:string,
     *               cree_le:string, derniere_utilisation:?string, revoque_le:?string, actif:bool}>
     */
    public function listerAppareils(?int $compteId, string $compteIdentifiant): array
    {
        if ($compteId !== null) {
            $lignes = $this->db->createCommand('SELECT id, application, appareil, compte_identifiant, cree_le, derniere_utilisation, revoque_le'
                . ' FROM jonctions_jetons WHERE nature = ? AND compte_id = ? ORDER BY revoque_le IS NOT NULL, id DESC',
                [1 => Schema::NATURE_APPAREIL, $compteId])->queryAll();
        } else {
            $lignes = $this->db->createCommand('SELECT id, application, appareil, compte_identifiant, cree_le, derniere_utilisation, revoque_le'
                . ' FROM jonctions_jetons WHERE nature = ? AND compte_identifiant = ? ORDER BY revoque_le IS NOT NULL, id DESC',
                [1 => Schema::NATURE_APPAREIL, trim($compteIdentifiant)])->queryAll();
        }

        return array_map(static fn (array $l): array => [
            'id' => (int) $l['id'],
            'application' => (string) $l['application'],
            'appareil' => (string) $l['appareil'],
            'compte_identifiant' => (string) $l['compte_identifiant'],
            'cree_le' => (string) $l['cree_le'],
            'derniere_utilisation' => $l['derniere_utilisation'] === null ? null : (string) $l['derniere_utilisation'],
            'revoque_le' => $l['revoque_le'] === null ? null : (string) $l['revoque_le'],
            'actif' => $l['revoque_le'] === null,
        ], $lignes);
    }

    /** Révoque un appareil seulement s'il appartient au compte donné. Idempotent. */
    public function revoquerAppareil(int $id, ?int $compteId, string $compteIdentifiant): bool
    {
        $ligne = $this->db->createCommand('SELECT compte_id, compte_identifiant FROM jonctions_jetons WHERE id = ? AND nature = ? LIMIT 1',
            [1 => $id, Schema::NATURE_APPAREIL])->queryOne();
        if ($ligne === null) {
            return false;
        }
        $appartient = $compteId !== null
            ? (int) $ligne['compte_id'] === $compteId
            : $ligne['compte_id'] === null && (string) $ligne['compte_identifiant'] === trim($compteIdentifiant);
        if (!$appartient) {
            return false;
        }

        return $this->revoquer($id);
    }
}
