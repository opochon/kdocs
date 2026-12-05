<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use PDO;
use Throwable;

/**
 * Dépôt des sources connectées et de leur journal. Les jetons OAuth sont chiffrés par `Secrets` ;
 * les messages d'erreur sont bornés et nettoyés avant écriture. Aucune ligne n'est supprimée.
 */
final class Sources
{
    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Secrets $secrets,
    ) {
    }

    public static function depuisConfig(Config $config, ?PDO $pdo = null, ?Secrets $secrets = null): self
    {
        $pdo ??= \Ged\Base::pdo($config);
        $secrets ??= Secrets::depuisConfig($config);

        return new self($config, $pdo, $secrets);
    }

    /** @return list<array<string, mixed>> */
    public function lister(): array
    {
        $lignes = $this->pdo->query('SELECT id, type, libelle, compte, drive_id, racine_id, etat, derniere_erreur,'
            . ' elements, cache_octets, delta_le, maj_le FROM sources_distantes ORDER BY libelle, id')
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($lignes as &$ligne) {
            $ligne['quota_cache_octets'] = $this->quotaCacheOctets();
            $ligne['derniere_tache'] = $this->derniereTache((int) $ligne['id']);
        }
        unset($ligne);

        return $lignes;
    }

    /** @return array<string, mixed>|null */
    public function lire(int $id): ?array
    {
        $requete = $this->pdo->prepare('SELECT * FROM sources_distantes WHERE id = ?');
        $requete->execute([$id]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $ligne : null;
    }

    /** @return array<string, mixed>|null */
    public function lireParType(string $type, string $driveId = '', string $compte = ''): ?array
    {
        $requete = $this->pdo->prepare('SELECT * FROM sources_distantes WHERE type = ? AND drive_id = ? AND compte = ? LIMIT 1');
        $requete->execute([$type, $driveId, $compte]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $ligne : null;
    }

    public function creer(string $type, string $libelle, string $driveId, string $racineId, string $compte, ?JetonOAuth $jeton = null): int
    {
        $this->pdo->prepare('INSERT INTO sources_distantes (type, libelle, compte, drive_id, racine_id, etat)'
            . ' VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$type, mb_substr($libelle, 0, 190), mb_substr($compte, 0, 190),
                mb_substr($driveId, 0, 190), mb_substr($racineId, 0, 190), $jeton !== null ? 'connecte' : 'non_connecte']);
        $id = (int) $this->pdo->lastInsertId();
        if ($jeton !== null) {
            $this->enregistrerJeton($id, $jeton);
        }
        $this->journaliser($id, 'connexion', null, 'source distante connectée', $compte);

        return $id;
    }

    public function enregistrerJeton(int $id, JetonOAuth $jeton): void
    {
        $chiffre = $this->secrets->chiffrer((string) json_encode($jeton->enTableau(), JSON_UNESCAPED_SLASHES));
        $this->pdo->prepare("UPDATE sources_distantes SET secret_chiffre = ?, etat = 'connecte', derniere_erreur = NULL WHERE id = ?")
            ->execute([$chiffre, $id]);
    }

    public function jeton(int $id): ?JetonOAuth
    {
        $ligne = $this->lire($id);
        $chiffre = (string) ($ligne['secret_chiffre'] ?? '');
        if ($chiffre === '') {
            return null;
        }
        try {
            $donnees = json_decode($this->secrets->dechiffrer($chiffre), true);

            return is_array($donnees) ? JetonOAuth::depuisTableau($donnees) : null;
        } catch (Throwable $erreur) {
            // Le secret est illisible (clé changée) : la source doit être reconnectée, et la cause
            // est NOMMÉE sans jamais recopier le secret.
            $this->marquerErreur($id, 'jetons illisibles : reconnectez la source (' . $erreur->getMessage() . ')');

            return null;
        }
    }

    public function jetonDelta(int $id): ?string
    {
        $ligne = $this->lire($id);
        $jeton = $ligne['jeton_delta'] ?? null;

        return is_string($jeton) && $jeton !== '' ? $jeton : null;
    }

    /**
     * Le jeton n'est écrit qu'APRÈS traitement complet de la page : une coupure laisse le jeton
     * précédent et la reprise ne perd rien. `complet` met aussi à jour la date du dernier delta.
     */
    public function enregistrerJetonDelta(int $id, ?string $jeton, bool $complet): void
    {
        if ($jeton === null || $jeton === '') {
            return;
        }
        if ($complet) {
            $this->pdo->prepare('UPDATE sources_distantes SET jeton_delta = ?, delta_le = NOW(),'
                . " etat = 'connecte', derniere_erreur = NULL WHERE id = ?")->execute([$jeton, $id]);
        } else {
            $this->pdo->prepare('UPDATE sources_distantes SET jeton_delta = ? WHERE id = ?')->execute([$jeton, $id]);
        }
    }

    /** Efface le jeton de reprise (fournisseur qui le refuse) : la prochaine tranche repart à zéro. */
    public function effacerJetonDelta(int $id): void
    {
        $this->pdo->prepare('UPDATE sources_distantes SET jeton_delta = NULL WHERE id = ?')->execute([$id]);
    }

    public function marquerErreur(int $id, string $message): void
    {
        $this->pdo->prepare("UPDATE sources_distantes SET etat = 'erreur', derniere_erreur = ? WHERE id = ?")
            ->execute([mb_substr(self::nettoyer($message), 0, 500), $id]);
    }

    public function marquerEtat(int $id, string $etat): void
    {
        $this->pdo->prepare('UPDATE sources_distantes SET etat = ? WHERE id = ?')->execute([$etat, $id]);
    }

    public function rafraichirCompteurs(int $id): void
    {
        $requete = $this->pdo->prepare('SELECT COUNT(*) FROM sources_elements WHERE source_id = ? AND absent_le IS NULL');
        $requete->execute([$id]);
        $elements = (int) $requete->fetchColumn();
        $cache = (int) $this->pdo->query('SELECT COALESCE(SUM(octets), 0) FROM sources_cache')->fetchColumn();
        $this->pdo->prepare('UPDATE sources_distantes SET elements = ?, cache_octets = ? WHERE id = ?')
            ->execute([$elements, $cache, $id]);
    }

    public function quotaCacheOctets(): int
    {
        $go = (float) $this->config->get('SOURCES_CACHE_GO', '2');
        if ($go <= 0) {
            $go = 2.0;
        }

        return (int) round($go * 1024 * 1024 * 1024);
    }

    public function journaliser(?int $sourceId, string $action, ?string $elementId, string $detail, string $compte = ''): void
    {
        $this->pdo->prepare('INSERT INTO sources_journal (source_id, action, element_id, detail, compte) VALUES (?, ?, ?, ?, ?)')
            ->execute([$sourceId, mb_substr($action, 0, 40), $elementId !== null ? mb_substr($elementId, 0, 255) : null,
                mb_substr(self::nettoyer($detail), 0, 1000), mb_substr($compte, 0, 190)]);
    }

    /** @return list<array<string, mixed>> */
    public function journal(int $limite = 50, ?int $sourceId = null): array
    {
        $limite = max(1, min(500, $limite));
        if ($sourceId !== null) {
            $requete = $this->pdo->prepare(sprintf('SELECT * FROM sources_journal WHERE source_id = ? ORDER BY id DESC LIMIT %d', $limite));
            $requete->execute([$sourceId]);

            return $requete->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        return $this->pdo->query(sprintf('SELECT * FROM sources_journal ORDER BY id DESC LIMIT %d', $limite))
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string, mixed>|null */
    public function derniereTache(int $sourceId): ?array
    {
        $requete = $this->pdo->prepare('SELECT * FROM sources_taches WHERE source_id = ? ORDER BY id DESC LIMIT 1');
        $requete->execute([$sourceId]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $ligne : null;
    }

    /** @return list<array<string, mixed>> */
    public function taches(int $limite = 20): array
    {
        $limite = max(1, min(100, $limite));

        return $this->pdo->query(sprintf('SELECT t.*, s.libelle source_libelle, s.type source_type'
            . ' FROM sources_taches t LEFT JOIN sources_distantes s ON s.id = t.source_id'
            . ' ORDER BY t.id DESC LIMIT %d', $limite))->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function ouvrirTache(int $sourceId, ?string $jetonAvant): int
    {
        $this->pdo->prepare("INSERT INTO sources_taches (source_id, etat, jeton_avant) VALUES (?, 'en_cours', ?)")
            ->execute([$sourceId, $jetonAvant]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("UPDATE sources_distantes SET etat = 'synchronisation' WHERE id = ?")->execute([$sourceId]);

        return $id;
    }

    public function avancerTache(int $tacheId, int $traite, int $pages, ?string $jetonApres): void
    {
        $this->pdo->prepare('UPDATE sources_taches SET traite = traite + ?, pages = pages + ?, jeton_apres = ? WHERE id = ?')
            ->execute([$traite, $pages, $jetonApres, $tacheId]);
    }

    public function fermerTache(int $tacheId, string $etat, ?string $erreur = null): void
    {
        $this->pdo->prepare('UPDATE sources_taches SET etat = ?, erreur = ?, fin_le = NOW() WHERE id = ?')
            ->execute([$etat, $erreur !== null ? mb_substr(self::nettoyer($erreur), 0, 500) : null, $tacheId]);
    }

    /** @return array<string, mixed>|null */
    public function tache(int $tacheId): ?array
    {
        $requete = $this->pdo->prepare('SELECT * FROM sources_taches WHERE id = ?');
        $requete->execute([$tacheId]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $ligne : null;
    }

    /** @return array<string, mixed>|null */
    public function element(int $id): ?array
    {
        $requete = $this->pdo->prepare('SELECT e.*, s.type source_type, s.libelle source_libelle, s.compte source_compte'
            . ' FROM sources_elements e JOIN sources_distantes s ON s.id = e.source_id WHERE e.id = ?');
        $requete->execute([$id]);
        $ligne = $requete->fetch(PDO::FETCH_ASSOC);

        return is_array($ligne) ? $ligne : null;
    }

    /** @return list<array<string, mixed>> */
    public function elements(int $sourceId, int $limite = 100, ?string $q = null): array
    {
        $limite = max(1, min(500, $limite));
        if ($q !== null && trim($q) !== '') {
            $sql = sprintf('SELECT * FROM sources_elements WHERE source_id = ? AND absent_le IS NULL'
                . ' AND (nom LIKE ? OR chemin LIKE ?) ORDER BY modifie_le DESC, id DESC LIMIT %d', $limite);
            $requete = $this->pdo->prepare($sql);
            $motif = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim($q)) . '%';
            $requete->execute([$sourceId, $motif, $motif]);

            return $requete->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $sql = sprintf('SELECT * FROM sources_elements WHERE source_id = ? AND absent_le IS NULL'
            . ' ORDER BY modifie_le DESC, id DESC LIMIT %d', $limite);
        $requete = $this->pdo->prepare($sql);
        $requete->execute([$sourceId]);

        return $requete->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Nettoie ce qui part en journal/erreur : jamais une URL signée ni un jeton. */
    private static function nettoyer(string $texte): string
    {
        $texte = preg_replace('#https?://[^\s"\'<>]+#i', '[url]', $texte) ?? $texte;
        $texte = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]+/i', 'Bearer [masqué]', $texte) ?? $texte;
        $texte = preg_replace('/\b(access_token|refresh_token|token|secret|code_verifier)\b\s*[=:]\s*[^\s,;&}]+/i',
            '$1=[masqué]', $texte) ?? $texte;

        return trim($texte);
    }
}
