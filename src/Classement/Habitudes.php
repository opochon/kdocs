<?php

declare(strict_types=1);

namespace Ged\Classement;

use Ged\Socle\BaseYii;
use PDO;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Apprentissage léger porté de GEDv1 : pour un même émetteur, N choix HUMAINS identiques et consécutifs
 * font une habitude. Elle prime alors sur la règle ou l'IA, vaut preuve pour valider seul, et un choix
 * contraire la casse (il faut de nouveau N choix concordants).
 *
 * Seuls les choix humains enseignent : le tri automatique n'appelle jamais `retenirChoix`.
 */
final class Habitudes
{
    public const CHAMP_TYPE = 'type';
    public const CHAMP_ETIQUETTES = 'etiquettes';
    public const CHAMP_DOSSIER = 'dossier';
    /**
     * Le nom validé par un humain devient un CORRESPONDANT appris (le « correspondent » de
     * Paperless) : la clé enregistrée est le nom lui-même, et il est reconnu dans l'en-tête des
     * pièces suivantes, avant les règles et avant l'IA.
     */
    public const CHAMP_EMETTEUR = 'emetteur';

    private const SOURCE_HUMAIN = 'humain';

    private readonly ConnectionInterface $db;

    /** @var list<string>|null Annuaire des émetteurs validés, mis en cache pour la requête. */
    private ?array $annuaire = null;

    public function __construct(private readonly PDO $pdo, private readonly int $seuil = 3)
    {
        $this->db = BaseYii::connexionPourPdo($pdo);
    }

    /** Nombre de choix identiques et consécutifs qui font une habitude. */
    public function seuil(): int
    {
        return max(2, $this->seuil);
    }

    /**
     * Retient le choix HUMAIN posé sur un document. Un même document ne pèse qu'une fois : s'il est
     * re-classé, son dernier choix remplace l'ancien et redevient le plus récent (revirement).
     */
    public function retenirChoix(string $emetteur, string $champ, string $valeur, string $documentRef): void
    {
        $cle = Regles::normaliser($emetteur);
        if ($cle === '') {
            return; // sans émetteur, pas d'habitude possible
        }
        $ref = trim($documentRef);
        if ($ref === '') {
            $ref = 'sans-reference';
        }

        $this->db->createCommand(
            'INSERT INTO classement_choix (emetteur_cle, champ, valeur, document_ref, source, cree_le, maj_le)
             VALUES (?, ?, ?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE emetteur_cle = VALUES(emetteur_cle), valeur = VALUES(valeur),
                                     cree_le = NOW(), maj_le = NOW()',
            [1 => $cle, $champ, mb_substr($valeur, 0, 512), mb_substr($ref, 0, 255), self::SOURCE_HUMAIN]
        )->execute();
        // Une validation humaine peut avoir ajouté un émetteur à l'annuaire.
        $this->annuaire = null;
        // … et elle change les données d'entraînement : le job de fond réentraînera le modèle.
        $this->demanderApprentissage();
    }

    /**
     * Pose la demande de réentraînement, consommée une fois par lot par le job de fond. La table du
     * modèle est un INDEX reconstructible : on ne supprime jamais la ligne, on la vide.
     */
    private function demanderApprentissage(): void
    {
        try {
            $this->db->createCommand(
                'INSERT INTO classement_modele (cle, valeur) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), maj_le = NOW()',
                [1 => Apprentissage::CLE_DEMANDE, 2 => gmdate(DATE_ATOM)]
            )->execute();
        } catch (Throwable $e) {
            error_log('apprentissage : demande de reconstruction non enregistrée — ' . $e->getMessage());
        }
    }

    /**
     * L'annuaire des émetteurs déjà validés par un humain, sous forme de clés normalisées. C'est la
     * mémoire qui permet de rapprocher « Banque Fictive » de « Banque Fictive des Montagnes Modele »
     * sans rappeler l'IA ni réécrire une règle par émetteur.
     *
     * @return list<string>
     */
    public function emetteursConnus(): array
    {
        if ($this->annuaire !== null) {
            return $this->annuaire;
        }
        try {
            $cles = $this->db->createCommand(
                "SELECT DISTINCT emetteur_cle FROM classement_choix WHERE source = 'humain' ORDER BY emetteur_cle"
            )->queryColumn();
        } catch (Throwable) {
            return $this->annuaire = [];
        }
        $propres = [];
        foreach ($cles as $cle) {
            $cle = trim((string) $cle);
            if ($cle !== '') {
                $propres[] = $cle;
            }
        }

        return $this->annuaire = array_values(array_unique($propres));
    }

    /**
     * Habitude d'un émetteur pour un champ : la valeur si les N derniers choix humains concordent,
     * sinon null. L'ordre des choix est celui du journal (cree_le, id).
     *
     * @return array{valeur:string, choix:int, confiance:float}|null
     */
    public function habitude(string $emetteur, string $champ = self::CHAMP_TYPE): ?array
    {
        $cle = Regles::normaliser($emetteur);
        if ($cle === '') {
            return null;
        }
        try {
            $valeurs = $this->db->createCommand(
                'SELECT valeur FROM classement_choix
                  WHERE emetteur_cle = ? AND champ = ? AND source = ?
                  ORDER BY cree_le DESC, id DESC LIMIT 20',
                [1 => $cle, $champ, self::SOURCE_HUMAIN]
            )->queryColumn();
        } catch (Throwable) {
            // Table absente ou base indisponible : on classe sans apprentissage, jamais d'erreur bloquante.
            return null;
        }
        if ($valeurs === []) {
            return null;
        }

        $premiere = (string) $valeurs[0];
        $serie = 0;
        foreach ($valeurs as $valeur) {
            if ((string) $valeur !== $premiere) {
                break;
            }
            $serie++;
        }
        if ($serie < $this->seuil()) {
            return null;
        }
        // Une habitude n'est fiable que si ce type DOMINE l'historique de l'émetteur. Une banque
        // envoie des relevés ET des décomptes, un marchand des factures ET des confirmations : trois
        // choix identiques noyés dans un historique mixte ne doivent pas écraser le texte.
        $total = count($valeurs);
        if ($total > $serie && $serie / $total < 0.9) {
            return null;
        }

        return [
            'valeur' => $premiere,
            'choix' => $serie,
            // 3 choix => 0.90, 4 => 0.93… plafonné à 0.99
            'confiance' => min(0.99, 0.81 + 0.03 * $serie),
        ];
    }

    /**
     * Un émetteur déjà choisi par un humain est crédible par définition. On ne court-circuite pas le
     * filtre OCR pour les propositions automatiques : cette recherche ne retourne qu'une ligne dont la
     * forme exacte a déjà été enregistrée par l'écran de validation.
     */
    public function emetteurApprisDansTexte(string $texte): ?string
    {
        try {
            $lignes = $this->db->createCommand(
                "SELECT emetteur_cle, champ, valeur FROM classement_choix WHERE source = 'humain'"
            )->queryAll();
        } catch (Throwable) {
            return null;
        }
        $cles = [];
        $canoniques = [];
        foreach ($lignes as $ligne) {
            $cle = trim((string) ($ligne['emetteur_cle'] ?? ''));
            if ($cle === '') {
                continue;
            }
            $canonique = Regles::cleCorrespondant($cle);
            if ($canonique !== '') {
                $cles[] = $canonique;
            }
            // Le nom VALIDÉ par l'humain fait foi : toutes les pièces du même correspondant sont
            // rangées sous la même forme, jamais sous la variante lue ce jour-là.
            if (($ligne['champ'] ?? '') === self::CHAMP_EMETTEUR && trim((string) ($ligne['valeur'] ?? '')) !== '') {
                $canoniques[$canonique] = trim((string) $ligne['valeur']);
            }
        }
        foreach (preg_split('/\R/', mb_substr($texte, 0, 2000)) ?: [] as $ligne) {
            $nom = trim((string) preg_replace('/[`*#_>|]+/', ' ', $ligne));
            $cle = Regles::cleCorrespondant($nom);
            if ($cle !== '' && in_array($cle, $cles, true)) {
                return $canoniques[$cle] ?? $nom;
            }
        }

        return null;
    }

    /** @param list<string> $destinataires Bloc postal lu, jamais une décision de classement. */
    public function retenirDestinataires(array $destinataires, string $documentRef): void
    {
        $ref = trim($documentRef);
        if ($ref === '') {
            return;
        }
        try {
            foreach ($destinataires as $destinataire) {
                $cle = Regles::normaliser($destinataire);
                if ($cle !== '') {
                    $this->db->createCommand(
                        'INSERT INTO classement_choix (emetteur_cle, champ, valeur, document_ref, source, cree_le, maj_le)
                         VALUES (?, ?, ?, ?, ?, NOW(), NOW())
                         ON DUPLICATE KEY UPDATE emetteur_cle = VALUES(emetteur_cle), cree_le = NOW(), maj_le = NOW()',
                        [1 => $cle, 'destinataire', 'destinataire', mb_substr($ref, 0, 255), 'registre']
                    )->execute();
                }
            }
        } catch (Throwable) {
            // Registre absent ou indisponible : le refus du bloc postal de la pièce reste actif.
        }
    }

    /** @return list<string> Destinataires vus sur au moins deux pièces distinctes. */
    public function destinatairesConnus(): array
    {
        try {
            $lignes = $this->db->createCommand(
                "SELECT emetteur_cle FROM classement_choix
                 WHERE champ = 'destinataire' AND source = 'registre'
                 GROUP BY emetteur_cle HAVING COUNT(DISTINCT document_ref) >= 2"
            )->queryColumn();

            return array_values(array_map('strval', $lignes));
        } catch (Throwable) {
            return [];
        }
    }
}
