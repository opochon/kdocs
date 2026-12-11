<?php

declare(strict_types=1);

namespace Ged\Jonctions;

use Ged\Base;
use Ged\Config;
use PDO;
use Psr\Http\Message\ResponseInterface as Reponse;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Demandes de CLASSIFICATION (parité SharePoint Syntex, lot ged-sharepoint-multi-agents).
 *
 * Un agent (ou un connecteur) demande au fonds de classer une pièce ou un dossier ; GEDv2 répond avec
 * SA proposition réelle (type, émetteur, date, dossier, confiance, manques), calculée par la source
 * unique `Ged\Classement\PropositionDocument` — aucun appel à un service Microsoft, aucune valeur
 * inventée. C'est une LECTURE : le jeton `documents_lecture` suffit, rien n'est écrit.
 *
 *   POST /api/v1/classification/fichier   { "document": 12 } ou { "chemin": "2026/Contrat/x.pdf" }
 *   POST /api/v1/classification/dossier   { "dossier": "2026/Contrat", "limite": 100 }
 *
 * Les droits du compte du jeton s'appliquent (une pièce ou un dossier hors de ses dossiers n'est
 * jamais révélé). Toute erreur est un JSON `{"erreur":{"etape","cause","reference"}}`.
 */
final class ClassificationApi
{
    /** Borne le travail d'une demande de dossier (une réponse bornée, jamais un scan sans fin). */
    public const LIMITE_MAX = 200;

    private readonly PDO $pdo;

    public function __construct(private readonly Config $config, private readonly ApiJeton $apiJeton)
    {
        $this->pdo = Base::pdo($config);
    }

    public function fichier(Requete $requete, Reponse $reponse): Reponse
    {
        $etape = 'POST /api/v1/classification/fichier';
        try {
            $session = $this->apiJeton->authentifier($requete, $etape, false);
            $corps = self::corps($requete);
            $id = (int) ($corps['document'] ?? $corps['id'] ?? 0);
            $chemin = trim(str_replace('\\', '/', (string) ($corps['chemin'] ?? '')), '/');
            if ($id < 1 && $chemin !== '') {
                $id = $this->idParChemin($chemin);
                if ($id < 1) {
                    throw new ErreurApi(404, "document introuvable pour le chemin « $chemin »", $etape);
                }
            }
            if ($id < 1) {
                throw new ErreurApi(400, 'document ou chemin requis', $etape);
            }

            $fiche = $this->apiJeton->catalogue($session)->fiche($id, $etape);
            $proposition = is_array($fiche['proposition'] ?? null) ? $fiche['proposition'] : [];

            return $this->json($reponse, 200, [
                'document' => $id,
                'titre' => (string) ($fiche['titre'] ?? ''),
                'dossier' => (string) ($fiche['dossier'] ?? ''),
                'classable' => self::classable($proposition),
                'manques' => array_values(array_map('strval', (array) ($proposition['manques'] ?? []))),
                'proposition' => $proposition,
            ]);
        } catch (ErreurApi $e) {
            return $this->erreur($reponse, $e);
        } catch (Throwable $e) {
            return $this->echec($reponse, $etape, $e, 'la classification de la pièce n’a pas pu être calculée');
        }
    }

    public function dossier(Requete $requete, Reponse $reponse): Reponse
    {
        $etape = 'POST /api/v1/classification/dossier';
        try {
            $session = $this->apiJeton->authentifier($requete, $etape, false);
            $corps = self::corps($requete);
            $dossier = trim(str_replace('\\', '/', (string) ($corps['dossier'] ?? '')), '/');
            if ($dossier === '' || str_contains($dossier, '..')) {
                throw new ErreurApi(400, 'dossier requis (chemin relatif, sans « .. »)', $etape);
            }
            $limite = (int) ($corps['limite'] ?? 100);
            $limite = max(1, min(self::LIMITE_MAX, $limite));

            $catalogue = $this->apiJeton->catalogue($session);
            $liste = $catalogue->lister(['dossier' => $dossier, 'taille' => $limite, 'page' => 1], $etape);

            $types = [];
            $emetteurs = [];
            $sansType = 0;
            $sansEmetteur = 0;
            $sansDate = 0;
            $analyses = [];
            foreach ((array) ($liste['documents'] ?? []) as $ligne) {
                if (!is_array($ligne)) {
                    continue;
                }
                $fiche = $catalogue->fiche((int) ($ligne['id'] ?? 0), $etape);
                $proposition = is_array($fiche['proposition'] ?? null) ? $fiche['proposition'] : [];
                $type = (string) ($proposition['type'] ?? '');
                $emetteur = (string) ($proposition['emetteur'] ?? '');
                $date = (string) ($proposition['date'] ?? '');
                $type !== '' ? $types[$type] = ($types[$type] ?? 0) + 1 : ++$sansType;
                $emetteur !== '' ? $emetteurs[$emetteur] = ($emetteurs[$emetteur] ?? 0) + 1 : ++$sansEmetteur;
                if ($date === '') {
                    ++$sansDate;
                }
                $analyses[] = [
                    'document' => (int) ($ligne['id'] ?? 0),
                    'titre' => (string) ($fiche['titre'] ?? ''),
                    'type' => $type === '' ? null : $type,
                    'emetteur' => $emetteur === '' ? null : $emetteur,
                    'date' => $date === '' ? null : $date,
                    'confiance' => $proposition['confiance'] ?? null,
                    'classable' => self::classable($proposition),
                    'manques' => array_values(array_map('strval', (array) ($proposition['manques'] ?? []))),
                ];
            }

            arsort($types);
            arsort($emetteurs);

            return $this->json($reponse, 200, [
                'dossier' => $dossier,
                'total' => (int) ($liste['total'] ?? 0),
                'analyses' => count($analyses),
                'tronque' => (int) ($liste['total'] ?? 0) > count($analyses),
                'type_dominant' => $types === [] ? null : (string) array_key_first($types),
                'emetteur_dominant' => $emetteurs === [] ? null : (string) array_key_first($emetteurs),
                'types' => self::compte($types),
                'emetteurs' => self::compte($emetteurs),
                'sans_type' => $sansType,
                'sans_emetteur' => $sansEmetteur,
                'sans_date' => $sansDate,
                'documents' => $analyses,
            ]);
        } catch (ErreurApi $e) {
            return $this->erreur($reponse, $e);
        } catch (Throwable $e) {
            return $this->echec($reponse, $etape, $e, 'la classification du dossier n’a pas pu être calculée');
        }
    }

    /** @param array<string, mixed> $proposition */
    private static function classable(array $proposition): bool
    {
        return (string) ($proposition['type'] ?? '') !== ''
            && (string) ($proposition['emetteur'] ?? '') !== ''
            && (string) ($proposition['date'] ?? '') !== '';
    }

    /** @param array<string, int> $compte @return list<array{nom:string, total:int}> */
    private static function compte(array $compte): array
    {
        $lignes = [];
        foreach ($compte as $nom => $total) {
            $lignes[] = ['nom' => (string) $nom, 'total' => (int) $total];
        }

        return $lignes;
    }

    private function idParChemin(string $chemin): int
    {
        $requete = $this->pdo->prepare('SELECT id FROM documents WHERE chemin_relatif = ? LIMIT 1');
        $requete->execute([$chemin]);

        return (int) ($requete->fetchColumn() ?: 0);
    }

    /** Corps JSON ou formulaire : l'appelant n'a pas à connaître le mode de transport. */
    private static function corps(Requete $requete): array
    {
        $corps = $requete->getParsedBody();
        if (is_array($corps) && $corps !== []) {
            return $corps;
        }
        $brut = (string) $requete->getBody();
        $decode = json_decode($brut, true);

        return is_array($decode) ? $decode : [];
    }

    private function echec(Reponse $reponse, string $etape, Throwable $e, string $cause): Reponse
    {
        error_log(sprintf('[GEDv2 classification-api] %s : %s (%s:%d)', $etape, $e->getMessage(), $e->getFile(), $e->getLine()));

        return $this->erreur($reponse, new ErreurApi(500, $cause, $etape, $e));
    }

    /** @param mixed $donnees */
    private function json(Reponse $reponse, int $code, mixed $donnees): Reponse
    {
        $reponse->getBody()->write((string) json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $reponse->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus($code);
    }

    private function erreur(Reponse $reponse, ErreurApi $erreur): Reponse
    {
        $reference = substr(hash('sha256', $erreur->etape . $erreur->cause . microtime()), 0, 10);

        return $this->json($reponse, $erreur->statut, [
            'erreur' => ['etape' => $erreur->etape, 'cause' => $erreur->cause, 'reference' => $reference],
        ]);
    }
}
