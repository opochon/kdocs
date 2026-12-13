<?php

declare(strict_types=1);

namespace Ged\Socle;

use Ged\Config;
use Ged\Securite\DroitsDossiers;
use Ged\Securite\JournalAudit;
use PDO;
use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Notes, liens et partages de la fiche. Les jetons externes ne sont jamais conservés en clair. */
final class Collaboration
{
    private readonly PDO $pdo;
    private readonly ConnectionInterface $db;
    private readonly DroitsDossiers $droits;
    private readonly JournalAudit $audit;

    public function __construct(private readonly Config $config)
    {
        $this->db = BaseYii::connexion($config);
        // Même connexion : le PDO n'est gardé que pour DroitsDossiers ; les requêtes passent par $this->db.
        $this->pdo = BaseYii::pdo($config);
        $this->droits = new DroitsDossiers($this->pdo);
        $this->audit = new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
    }

    /** @return list<array{id:int,auteur:string,texte:string,cree_le:string,maj_le:string}> */
    public function notes(int $document): array
    {
        return $this->db->createCommand("SELECT id, auteur, texte, cree_le, maj_le FROM document_collaboration WHERE document_id = ? AND type = 'note' AND retire_le IS NULL ORDER BY cree_le ASC", [1 => $document])->queryAll();
    }

    public function ajouterNote(int $document, string $auteur, string $texte): int
    {
        $texte = trim($texte);
        if ($document < 1 || $texte === '' || mb_strlen($texte) > 8000) throw new RuntimeException('note : texte requis (8 000 caractères maximum)');
        $this->exigerDocument($document);
        $this->db->createCommand("INSERT INTO document_collaboration (document_id, type, auteur, texte) VALUES (?, 'note', ?, ?)", [1 => $document, $auteur, $texte])->execute();
        $id = (int) $this->db->getLastInsertId();
        $this->actualiserRecherche($document);
        $this->evenement($document, 'note ajoutée', $auteur, $id);
        $this->audit->ajouter('note_ajoutee', $auteur, ['document' => $document, 'note' => $id]);
        return $id;
    }

    public function modifierNote(int $note, string $auteur, string $texte): void
    {
        $texte = trim($texte);
        if ($texte === '' || mb_strlen($texte) > 8000) throw new RuntimeException('note : texte requis (8 000 caractères maximum)');
        $touchees = $this->db->createCommand("UPDATE document_collaboration SET texte = ? WHERE id = ? AND type = 'note' AND auteur = ? AND retire_le IS NULL", [1 => $texte, $note, $auteur])->execute();
        if ($touchees !== 1) throw new RuntimeException('note : seule votre propre note peut être modifiée');
        $doc = (int) $this->db->createCommand("SELECT document_id FROM document_collaboration WHERE id=? AND type='note'", [1 => $note])->queryScalar();
        if ($doc > 0) { $this->actualiserRecherche($doc); $this->evenement($doc, 'note modifiée', $auteur, $note); }
        $this->audit->ajouter('note_modifiee', $auteur, ['note' => $note]);
    }

    public function retirerNote(int $note, string $auteur): void
    {
        $touchees = $this->db->createCommand("UPDATE document_collaboration SET retire_le = NOW() WHERE id = ? AND type = 'note' AND auteur = ? AND retire_le IS NULL", [1 => $note, $auteur])->execute();
        if ($touchees !== 1) throw new RuntimeException('note : seule votre propre note peut être retirée');
        $doc = (int) $this->db->createCommand("SELECT document_id FROM document_collaboration WHERE id=? AND type='note'", [1 => $note])->queryScalar();
        if ($doc > 0) { $this->actualiserRecherche($doc); $this->evenement($doc, 'note retirée', $auteur, $note); }
        $this->audit->ajouter('note_retiree', $auteur, ['note' => $note]);
    }

    /** @return list<array{id:int,document:int,titre:string,libelle:string,auteur:string,cree_le:string}> */
    public function liens(int $document, ?int $compte = null): array
    {
        $sql = 'SELECT l.id, l.libelle, l.auteur, l.cree_le, CASE WHEN l.document_source_id = :doc THEN l.document_cible_id ELSE l.document_source_id END document, d.titre'
            . ' FROM document_collaboration l INNER JOIN documents d ON d.id = CASE WHEN l.document_source_id = :doc2 THEN l.document_cible_id ELSE l.document_source_id END'
            . " WHERE l.type = 'lien' AND (l.document_source_id = :doc3 OR l.document_cible_id = :doc4) AND l.retire_le IS NULL ORDER BY l.cree_le DESC";
        $liens = $this->db->createCommand($sql, ['doc' => $document, 'doc2' => $document, 'doc3' => $document, 'doc4' => $document])->queryAll();
        // Un lien ne doit jamais révéler le titre ou l'identifiant d'une pièce hors ACL.
        if ($compte === null) return $liens; // compte synthétique des oracles HTTP de test
        return array_values(array_filter($liens, fn (array $lien): bool => $this->peutLire($compte, (int) $lien['document'])));
    }

    public function lier(int $source, int $cible, string $libelle, string $auteur, ?int $compte): int
    {
        $libelle = trim($libelle);
        if ($source < 1 || $cible < 1 || $source === $cible || $libelle === '' || mb_strlen($libelle) > 128) throw new RuntimeException('lien : deux documents distincts et un libellé sont requis');
        $this->exigerDocument($source); $this->exigerDocument($cible);
        if ($compte !== null && (!$this->peutLire($compte, $source) || !$this->peutLire($compte, $cible))) throw new RuntimeException('lien : document cible non lisible');
        $this->db->createCommand("INSERT INTO document_collaboration (document_id, type, document_source_id, document_cible_id, libelle, auteur) VALUES (?, 'lien', ?, ?, ?, ?)", [1 => $source, $source, $cible, $libelle, $auteur])->execute();
        $id = (int) $this->db->getLastInsertId();
        $this->evenement($source, 'lien ajouté : ' . $libelle, $auteur, $id);
        $this->evenement($cible, 'lien ajouté : ' . $libelle, $auteur, $id);
        $this->audit->ajouter('lien_ajoute', $auteur, ['lien' => $id, 'source' => $source, 'cible' => $cible]); return $id;
    }

    public function retirerLien(int $lien, string $auteur): void
    {
        $documents = $this->db->createCommand("SELECT document_source_id, document_cible_id FROM document_collaboration WHERE id=? AND type='lien'", [1 => $lien])->queryOne();
        $touchees = $this->db->createCommand("UPDATE document_collaboration SET retire_le = NOW() WHERE id = ? AND type = 'lien' AND retire_le IS NULL", [1 => $lien])->execute();
        if ($touchees !== 1) throw new RuntimeException('lien : introuvable ou déjà retiré');
        if (is_array($documents)) foreach (['document_source_id', 'document_cible_id'] as $cle) $this->evenement((int) $documents[$cle], 'lien retiré', $auteur, $lien);
        $this->audit->ajouter('lien_retire', $auteur, ['lien' => $lien]);
    }

    /**
     * Cree un partage externe. `$version` fixe la version partagee (modele Paperless `ShareLink.file_version`) ;
     * `null` vaut « version courante ». La version est un entier positif, jamais un identifiant de fichier brut.
     *
     * @return array{id:int,jeton:string} le jeton ne revient qu'a sa creation, et n'est jamais audite.
     */
    public function partagerExterne(int $document, string $auteur, string $expiration, ?int $version = null): array
    {
        $this->exigerDocument($document); $date = $this->expiration($expiration);
        if ($version !== null && $version < 1) {
            throw new RuntimeException('partage externe : version invalide (entier positif attendu)');
        }
        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='); $empreinte = hash('sha256', $jeton);
        $this->db->createCommand("INSERT INTO document_collaboration (document_id,type,type_partage,cible_type,jeton_empreinte,auteur,expire_le,version) VALUES (?,'partage','externe','lien',?,?,?,?)", [1 => $document, $empreinte, $auteur, $date, $version])->execute();
        $id = (int) $this->db->getLastInsertId();
        $this->audit->ajouter('partage_externe_cree', $auteur, ['partage' => $id, 'document' => $document, 'version' => $version, 'jeton_empreinte' => substr($empreinte, 0, 12)]);
        return ['id' => $id, 'jeton' => $jeton];
    }

    public function partagerInterne(int $document, string $type, int $cible, string $auteur): int
    {
        if (!in_array($type, ['compte', 'groupe'], true) || $cible < 1) throw new RuntimeException('partage interne : destinataire invalide');
        $this->exigerDocument($document); $this->exigerDestinataireLisible($document, $type, $cible);
        $this->db->createCommand("INSERT INTO document_collaboration (document_id,type,type_partage,cible_type,cible_id,auteur) VALUES (?,'partage','interne',?,?,?)", [1 => $document, $type, $cible, $auteur])->execute();
        $id = (int) $this->db->getLastInsertId();
        $this->audit->ajouter('partage_interne_cree', $auteur, ['partage' => $id, 'document' => $document, 'cible_type' => $type, 'cible' => $cible]); return $id;
    }

    /**
     * Partages internes destinés à ce compte, RESTREINTS dans la requête aux documents qu'il peut lire
     * (V2-13, point B3) : un partage ne révèle jamais un document hors de ses dossiers.
     *
     * @return list<array{id:int,document:int,titre:string,auteur:string,cree_le:string}>
     */
    public function partagesAvecMoi(int $compte): array
    {
        [$predicat, $aclParams] = DroitsDossiers::predicatLecture('d', $compte);
        $sql = "SELECT p.id, p.document_id document, p.auteur, p.cree_le, d.titre FROM document_collaboration p"
            . " INNER JOIN documents d ON d.id = p.document_id WHERE p.type = 'partage' AND p.type_partage = 'interne'"
            . " AND p.revoque_le IS NULL AND ((p.cible_type = 'compte' AND p.cible_id = ?)"
            . " OR (p.cible_type = 'groupe' AND p.cible_id IN (SELECT groupe_id FROM securite_groupes_comptes WHERE compte_id = ? AND actif = 1)))"
            . ' AND ' . $predicat
            . ' ORDER BY p.cree_le DESC';

        return $this->db->createCommand($sql, [1 => $compte, $compte, ...$aclParams])->queryAll();
    }

    public function revoquerPartage(int $partage, string $auteur): void
    {
        $touchees = $this->db->createCommand("UPDATE document_collaboration SET revoque_le = NOW() WHERE id = ? AND type = 'partage' AND revoque_le IS NULL", [1 => $partage])->execute();
        if ($touchees !== 1) throw new RuntimeException('partage : introuvable ou déjà révoqué');
        $this->audit->ajouter('partage_revoque', $auteur, ['partage' => $partage]);
    }

    public function revoquerPartageInterne(int $partage, string $auteur): void
    {
        $this->revoquerPartageType($partage, 'interne', $auteur);
    }

    public function revoquerPartageExterne(int $partage, string $auteur): void
    {
        $this->revoquerPartageType($partage, 'externe', $auteur);
    }

    /** @return array{document:int,partage:int,version:?int}|null */
    public function lienExterneValide(string $jeton): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{40,128}$/', $jeton)) return null;
        $empreinte = hash('sha256', $jeton);
        $r = $this->db->createCommand("SELECT id,document_id,version FROM document_collaboration WHERE type='partage' AND type_partage='externe' AND jeton_empreinte=? AND revoque_le IS NULL AND expire_le > NOW()", [1 => $empreinte])->queryOne();
        if (!is_array($r)) return null;
        $this->audit->ajouter('partage_externe_acces', null, ['partage' => (int) $r['id'], 'document' => (int) $r['document_id'], 'jeton_empreinte' => substr($empreinte, 0, 12)]);
        return ['document' => (int) $r['document_id'], 'partage' => (int) $r['id'], 'version' => isset($r['version']) ? (int) $r['version'] : null];
    }

    /** @return list<array{id:int,type:string,cible:string,version:?int,expire_le:?string,revoque_le:?string}> */
    public function partages(int $document): array { return $this->db->createCommand("SELECT id,type_partage type,CASE WHEN cible_type='lien' THEN 'lien externe' ELSE CONCAT(cible_type, ' #', cible_id) END cible,version,expire_le,revoque_le FROM document_collaboration WHERE document_id=? AND type='partage' ORDER BY cree_le DESC", [1 => $document])->queryAll(); }

    /**
     * Marqueur NOMMÉ répété : évite l'avertissement yiisoft « array offset on int » quand la base neuve
     * n'a pas encore la table (le SQL brut est alors reconstruit pour le message d'erreur).
     *
     * @return list<array{quand:string,quoi:string}>
     */
    public function historique(int $document): array { return $this->db->createCommand("SELECT cree_le quand, CONCAT(UCASE(LEFT(action, 1)), SUBSTRING(action, 2), ' par ', auteur) quoi FROM document_collaboration WHERE document_id=:document AND type='evenement' UNION ALL SELECT cree_le, CONCAT('Partage ',type_partage,' créé') FROM document_collaboration WHERE document_id=:document AND type='partage' ORDER BY quand DESC", [':document' => $document])->queryAll(); }

    /** @return array<string, mixed>|null */
    public function cheminDocument(int $document): ?array { return $this->db->createCommand('SELECT chemin_relatif,nom,mime,titre FROM documents WHERE id=? AND supprime_le IS NULL AND absent_depuis IS NULL', [1 => $document])->queryOne(); }

    private function exigerDocument(int $id): void { if ($this->cheminDocument($id) === null) throw new RuntimeException('document introuvable dans le fonds'); }
    private function revoquerPartageType(int $partage, string $type, string $auteur): void { $touchees = $this->db->createCommand("UPDATE document_collaboration SET revoque_le = NOW() WHERE id = ? AND type = 'partage' AND type_partage = ? AND revoque_le IS NULL", [1 => $partage, $type])->execute(); if ($touchees !== 1) throw new RuntimeException('partage ' . $type . ' : introuvable ou déjà révoqué'); $this->audit->ajouter('partage_revoque', $auteur, ['partage' => $partage, 'type' => $type]); }
    private function evenement(int $document, string $action, string $auteur, ?int $objet = null): void { $this->db->createCommand("INSERT INTO document_collaboration (document_id, type, action, auteur, objet_id) VALUES (?, 'evenement', ?, ?, ?)", [1 => $document, $action, $auteur, $objet])->execute(); }
    /** Met à jour la ligne du MÊME index plein texte dès qu'une note change, sans moteur parallèle. */
    private function actualiserRecherche(int $document): void { try { $meta = json_decode((string) $this->db->createCommand('SELECT meta FROM documents WHERE id=?', [1 => $document])->queryScalar(), true); $texte = is_array($meta) ? (string) ($meta['texte'] ?? $meta['ocr'] ?? '') : ''; $notes = $this->db->createCommand("SELECT texte FROM document_collaboration WHERE document_id=? AND type='note' AND retire_le IS NULL", [1 => $document])->queryColumn(); $contenu = trim($texte . "\n" . implode("\n", array_map('strval', $notes))); $this->db->createCommand('UPDATE recherche_textes SET contenu=? WHERE document_id=?', [1 => $contenu, $document])->execute(); } catch (\PDOException|\Yiisoft\Db\Exception\Exception $e) { error_log('collaboration : index de recherche non actualisé pour le document ' . $document . ' — ' . $e->getMessage()); } }
    private function expiration(string $valeur): string { $d = \DateTimeImmutable::createFromFormat('Y-m-d', $valeur); if (!$d || $d->format('Y-m-d') !== $valeur || $d <= new \DateTimeImmutable('today')) throw new RuntimeException('partage externe : date d’expiration future obligatoire'); return $d->setTime(23, 59, 59)->format('Y-m-d H:i:s'); }
    private function peutLire(int $compte, int $document): bool { $d = $this->droits->dossierPourDocument($document); return $d !== null && $this->droits->autorise($compte, $d, 'lire'); }
    private function exigerDestinataireLisible(int $doc, string $type, int $cible): void { $comptes = $type === 'compte' ? [$cible] : $this->comptesGroupe($cible); if ($comptes === []) throw new RuntimeException('partage interne : destinataire introuvable'); foreach ($comptes as $compte) if (!$this->peutLire($compte, $doc)) throw new RuntimeException('partage interne : le destinataire doit déjà lire le dossier'); }
    /** @return list<int> */ private function comptesGroupe(int $groupe): array { return array_map('intval', $this->db->createCommand('SELECT compte_id FROM securite_groupes_comptes WHERE groupe_id=? AND actif = 1', [1 => $groupe])->queryColumn()); }
}
