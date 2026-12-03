<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Classement\Nuage\ClientNuage;
use Ged\Config;
use Ged\Contrats\Depot;
use Ged\Ingestion\MarqueurNiveaux;
use PDO;
use Throwable;

/**
 * Niveau 2 : expertise en nuage, sur demande et sur budget.
 *
 * Seuls les documents RESTÉS « à contrôler » après les niveaux 0 et 1 entrent dans la file. Un appel
 * par document au plus par tour, budget journalier en nombre d'appels, chaque appel journalisé
 * (document, fournisseur, durée, coût estimé). Le résultat est une PROPOSITION posée à côté du
 * document : le statut, le type et le rangement ne changent jamais automatiquement.
 *
 * Un document confidentiel ou rangé dans un dossier exclu n'est JAMAIS envoyé.
 */
final class Expertise
{
    public const MAX_ESSAIS = 3;

    private readonly MarqueurNiveaux $marqueur;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Depot $depot,
        private readonly ?ClientNuage $client,
    ) {
        $this->marqueur = MarqueurNiveaux::depuisConfig($config);
    }

    /** Le niveau 2 n'existe que si `IA_NUAGE=1` et qu'un fournisseur est configuré. */
    public function active(): bool
    {
        return filter_var($this->config->get('IA_NUAGE', '0'), FILTER_VALIDATE_BOOLEAN)
            && $this->client !== null && $this->client->disponible();
    }

    /** @param array<string, mixed> $meta */
    public function mettreEnFile(int $documentId, string $cheminRelatif, array $meta): bool
    {
        if (!$this->active() || $this->motifDeRefus($meta, $cheminRelatif) !== null) {
            return false;
        }
        $st = $this->pdo->prepare('INSERT IGNORE INTO classement_expertise (document_id, chemin_relatif) VALUES (?, ?)');
        $st->execute([$documentId, $cheminRelatif]);

        return $st->rowCount() === 1;
    }

    /**
     * Traite au plus `$limite` documents, dans la limite du budget journalier.
     *
     * @return array{appels:int, propositions:int, cout:float, restant:int, arrete:?string}
     */
    public function traiter(int $limite): array
    {
        $bilan = ['appels' => 0, 'propositions' => 0, 'cout' => 0.0, 'restant' => $this->restant(), 'arrete' => null];
        if (!$this->active()) {
            $bilan['arrete'] = 'expertise en nuage désactivée';

            return $bilan;
        }
        $client = $this->client;
        if ($client === null) {
            $bilan['arrete'] = 'expertise en nuage désactivée';

            return $bilan;
        }
        $budget = max(0, (int) $this->config->get('IA_NUAGE_BUDGET_JOUR', '0'));
        $appelsJour = $this->appelsAujourdhui();
        if ($budget === 0 || $appelsJour >= $budget) {
            $bilan['arrete'] = 'budget journalier atteint';
            $this->tracer($bilan);

            return $bilan;
        }

        for ($i = 0; $i < max(1, $limite); $i++) {
            if ($appelsJour >= $budget) {
                $bilan['arrete'] = 'budget journalier atteint';
                break;
            }
            $ligne = $this->reserver();
            if ($ligne === null) {
                break;
            }
            $documentId = (int) $ligne['document_id'];
            $chemin = (string) $ligne['chemin_relatif'];
            $fiche = $this->depot->fiche($documentId);
            $meta = $fiche !== null && is_array($fiche['meta'] ?? null) ? $fiche['meta'] : [];
            $refus = $this->motifDeRefus($meta, $chemin);
            if ($refus !== null) {
                $this->marquer($documentId, 'refuse', $refus);
                continue;
            }
            $texte = trim((string) ($meta['texte'] ?? ''));
            if ($texte === '') {
                $this->marquer($documentId, 'refuse', 'aucun texte à expertiser');
                continue;
            }

            $debut = microtime(true);
            $reponse = $client->classer($texte, Regles::typesConnus());
            $dureeMs = (int) round((microtime(true) - $debut) * 1000);
            $cout = $client->coutDernierAppel();
            $appelsJour++;
            $bilan['appels']++;
            $bilan['cout'] += $cout;
            if ($reponse === null) {
                $this->marquer($documentId, 'erreur', 'le fournisseur n’a pas rendu de proposition', $dureeMs, $cout);
                continue;
            }
            $proposition = [
                'fournisseur' => $client->nom(),
                'type' => $reponse->type,
                'emetteur' => $reponse->emetteur,
                'titre' => $reponse->titre,
                'date' => $reponse->date,
                'montant' => $reponse->montant,
                'confiance' => $reponse->confiance,
                'le' => gmdate(DATE_ATOM),
            ];
            try {
                // PROPOSITION seulement : ni statut, ni type, ni rangement ne changent ici.
                $this->depot->mettreAJour($documentId, ['proposition_nuage' => $proposition], 'expertise_nuage');
                $bilan['propositions']++;
                $this->marquer($documentId, 'fait', null, $dureeMs, $cout, $proposition);
            } catch (Throwable $e) {
                $this->marquer($documentId, 'erreur', 'écriture de la proposition : ' . $e->getMessage(), $dureeMs, $cout);
            }
        }

        $bilan['restant'] = $this->restant();
        $this->tracer($bilan);

        return $bilan;
    }

    /** Nombre de documents encore en file. */
    public function restant(): int
    {
        try {
            return (int) $this->pdo->query("SELECT COUNT(*) FROM classement_expertise WHERE etat = 'attente'")->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /** Appels déjà faits aujourd'hui (budget journalier). */
    public function appelsAujourdhui(): int
    {
        try {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM classement_expertise WHERE appele_le >= CURDATE()')->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    public function budgetJour(): int
    {
        return max(0, (int) $this->config->get('IA_NUAGE_BUDGET_JOUR', '0'));
    }

    /**
     * Un document confidentiel ou d'un dossier exclu ne sort jamais du fonds. Un document déjà
     * classé n'a plus besoin d'expertise.
     *
     * @param array<string, mixed> $meta
     */
    public function motifDeRefus(array $meta, string $cheminRelatif): ?string
    {
        if (($meta['confidentiel'] ?? false) === true) {
            return 'document confidentiel';
        }
        $etiquettes = is_array($meta['etiquettes'] ?? null) ? $meta['etiquettes'] : [];
        foreach ($etiquettes as $etiquette) {
            if (mb_strtolower(trim((string) $etiquette)) === 'confidentiel') {
                return 'document confidentiel';
            }
        }
        $chemin = mb_strtolower(str_replace('\\', '/', $cheminRelatif));
        foreach (explode(',', $this->config->get('IA_NUAGE_DOSSIERS_EXCLUS', '')) as $dossier) {
            $dossier = mb_strtolower(trim($dossier));
            if ($dossier !== '' && str_contains($chemin, $dossier)) {
                return 'dossier exclu de l’envoi en nuage';
            }
        }
        if (($meta['statut'] ?? '') !== 'a_controler') {
            return 'document déjà classé';
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function reserver(): ?array
    {
        $ids = $this->pdo->query("SELECT id FROM classement_expertise
            WHERE etat = 'attente' AND (reserve_jusqua IS NULL OR reserve_jusqua < NOW()) ORDER BY id LIMIT 5");
        $st = $this->pdo->prepare('UPDATE classement_expertise SET reserve_jusqua = NOW() + INTERVAL 15 MINUTE
            WHERE id = ? AND etat = \'attente\' AND (reserve_jusqua IS NULL OR reserve_jusqua < NOW())');
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $st->execute([$id]);
            if ($st->rowCount() === 1) {
                $l = $this->pdo->prepare('SELECT * FROM classement_expertise WHERE id = ?');
                $l->execute([$id]);

                return $l->fetch() ?: null;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $resultat */
    private function marquer(int $documentId, string $etat, ?string $erreur, int $dureeMs = 0, float $cout = 0.0,
        ?array $resultat = null): void
    {
        $this->pdo->prepare('UPDATE classement_expertise SET etat = ?, fournisseur = ?, duree_ms = ?, cout_estime = ?,
            resultat = ?, essais = essais + ?, derniere_erreur = ?, appele_le = NOW(), reserve_jusqua = NULL
            WHERE document_id = ?')
            ->execute([$etat, $this->client?->nom(), $dureeMs, $cout,
                $resultat === null ? null : json_encode($resultat, JSON_UNESCAPED_UNICODE),
                $etat === 'erreur' ? 1 : 0, $erreur === null ? null : mb_substr($erreur, 0, 1000), $documentId]);
    }

    /** @param array<string, mixed> $bilan */
    private function tracer(array $bilan): void
    {
        $this->marqueur->noter('nuage', $bilan['arrete'] === null ? 'ok' : 'attente', $bilan);
    }
}
