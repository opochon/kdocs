<?php

declare(strict_types=1);

namespace Ged\Fiche;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Ged\Base;
use Ged\Config;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use PDO;
use RuntimeException;
use Throwable;

/**
 * EXTRACTION / RÉINTÉGRATION d'un document Word et CONFLIT DE VERSIONS (lot v5-documents).
 *
 * Le scénario que le service doit rendre impossible à perdre :
 *   1. j'extrais le document (base v3) — l'état est écrit dans le `.meta.json`, le verrou aussi ;
 *   2. un autre compte dépose une v4 pendant ce temps ;
 *   3. je réintègre ma copie : elle part dans `.versions/` comme COPIE CONSERVÉE, la v4 reste courante,
 *      et un conflit s'ouvre avec les deux versions, leurs auteurs, heures, commentaires et changements ;
 *   4. l'utilisateur tranche : déposer ma copie (v5), garder la v4 et archiver la mienne, fusionner dans
 *      Word, ou demander à l'auteur.
 *
 * Rien n'est jamais écrasé : le contenu courant n'est remplacé que par `decider('deposer')`, qui passe
 * par `DepotFichiers::remplacerContenu()` (le Socle archive avant d'installer). Les copies candidates
 * vivent dans `.versions/<fichier>/conflit-<jeton>…` et leurs métadonnées dans
 * `.versions/<fichier>/.conflits/` : le dossier fait foi, la base n'est qu'un index.
 */
final class Extraction
{
    private readonly DepotFichiers $depot;
    private readonly PDO $pdo;

    public function __construct(private readonly Config $config)
    {
        $this->depot = new DepotFichiers($config);
        $this->pdo = Base::pdo($config);
    }

    /**
     * État d'extraction d'un document. `active` est faux pour une extraction expirée ou absente : un
     * document n'est jamais figé indéfiniment par un poste éteint.
     *
     * @return array{active:bool, par:string, depuis:string, expire_le:string, jusqu_a:string, version_base:int, commentaire:string, conflit:string}
     */
    public function etat(int $document): array
    {
        [$meta] = $this->lire($document);
        $extraction = is_array($meta['extraction'] ?? null) ? $meta['extraction'] : [];
        $par = trim((string) ($extraction['par'] ?? ''));
        $expire = (string) ($extraction['expire_le'] ?? '');
        $active = $par !== '' && $this->actif($expire);

        return [
            'active' => $active,
            'par' => $active ? $par : '',
            'depuis' => $active ? (string) ($extraction['depuis'] ?? '') : '',
            'expire_le' => $active ? $expire : '',
            'jusqu_a' => $active ? $this->heure($expire) : '',
            'version_base' => $active ? (int) ($extraction['version_base'] ?? 0) : 0,
            'commentaire' => $active ? (string) ($extraction['commentaire'] ?? '') : '',
            'conflit' => $active ? (string) ($extraction['conflit'] ?? '') : '',
        ];
    }

    /**
     * Réserve le document pour `$auteur` et note la version de départ.
     *
     * @return array{active:bool, par:string, depuis:string, expire_le:string, jusqu_a:string, version_base:int, commentaire:string, conflit:string}
     *
     * @throws RuntimeException document inconnu / à la corbeille / déjà extrait par un autre compte
     */
    public function extraire(int $document, string $auteur, int $minutes = 480, string $commentaire = ''): array
    {
        $auteur = trim($auteur);
        if ($auteur === '') {
            throw new RuntimeException('extraction : l’auteur est requis');
        }
        [$meta, $relatif, $absolu] = $this->lire($document);
        $etat = $this->etat($document);
        if ($etat['active'] && $etat['par'] !== $auteur) {
            throw new RuntimeException(sprintf(
                'extraction : document déjà extrait par %s jusqu’à %s ; attendez sa réintégration ou son expiration',
                $etat['par'],
                $etat['jusqu_a']
            ));
        }
        if (class_exists(\Ged\Archivage\Garde::class)) {
            \Ged\Archivage\Garde::interdireMutation($absolu, 'extraire (check-out)', $document);
        }

        $maintenant = new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich'));
        $minutes = max(1, min(1440, $minutes));
        $versionBase = $this->versionCourante($document);
        if ($versionBase < 1) {
            throw new RuntimeException("extraction : aucune version de départ pour le document $document");
        }
        $extraction = [
            'par' => $auteur,
            'depuis' => $maintenant->format(DateTimeInterface::ATOM),
            'expire_le' => $maintenant->modify('+' . $minutes . ' minutes')->format(DateTimeInterface::ATOM),
            'version_base' => $versionBase,
            'commentaire' => mb_substr(trim($commentaire), 0, 500),
            'conflit' => '',
        ];
        $meta['extraction'] = $extraction;
        // Même verrou que la fiche historique : un compte qui connaît l'ancien geste voit le même état.
        $meta['verrou'] = [
            'par' => $auteur,
            'depuis' => $extraction['depuis'],
            'expire_le' => $extraction['expire_le'],
        ];
        $this->ecrireMeta($relatif, $absolu, $meta);
        $this->tracer($document, 'extraction', $auteur, sprintf(
            'Document extrait (v%d) jusqu’à %s', $versionBase, $this->heure((string) $extraction['expire_le'])
        ));

        return $this->etat($document);
    }

    /** Libère l'extraction sans réintégrer (Annuler l'extraction) ; la copie locale reste chez l'utilisateur. */
    public function annuler(int $document, string $auteur): void
    {
        [$meta, $relatif, $absolu] = $this->lire($document);
        $etat = $this->etat($document);
        if ($etat['active'] && $etat['par'] !== $auteur) {
            throw new RuntimeException(sprintf('extraction : seul %s peut annuler son extraction', $etat['par']));
        }
        unset($meta['extraction'], $meta['verrou']);
        $this->ecrireMeta($relatif, $absolu, $meta);
        $this->tracer($document, 'extraction_annulee', $auteur, 'Extraction annulée (aucune version déposée)');
    }

    /**
     * Réintègre une copie modifiée.
     *
     * - version courante == version de départ : nouvelle version normale, pas de conflit ;
     * - version courante > version de départ : la copie est CONSERVÉE (fichier + métadonnées), la version
     *   courante n'est pas touchée, et un conflit est ouvert pour que l'utilisateur tranche.
     *
     * @return array{conflit:bool, version?:int, conflit_id?:string, copie?:string, version_base?:int, version_courante?:int}
     *
     * @throws RuntimeException aucune extraction, auteur différent, fichier invalide, format changé
     */
    public function reintegrer(int $document, string $fichier, string $auteur, string $commentaire = ''): array
    {
        if (!is_file($fichier)) {
            throw new RuntimeException('réintégration : le fichier reçu est introuvable');
        }
        [$meta, $relatif, $absolu] = $this->lire($document);
        $etat = $this->etat($document);
        if (!$etat['active']) {
            throw new RuntimeException('réintégration : aucune extraction en cours pour ce document');
        }
        if ($etat['par'] !== trim($auteur)) {
            throw new RuntimeException(sprintf(
                'réintégration : le document est extrait par %s ; seul ce compte peut le réintégrer',
                $etat['par']
            ));
        }
        $mimeCourant = Fichiers::mime($absolu);
        if (Fichiers::mime($fichier) !== $mimeCourant) {
            throw new RuntimeException("réintégration : le type du fichier doit rester $mimeCourant");
        }

        $versionBase = (int) $etat['version_base'];
        $versionCourante = $this->versionCourante($document);
        if ($versionCourante <= $versionBase) {
            $numero = $this->depot->remplacerContenu($document, $fichier, $auteur);
            $this->ecrireVersionMeta($document, $numero, $auteur, $commentaire !== '' ? $commentaire : 'Réintégration de votre copie', $versionBase, false);
            unset($meta['extraction'], $meta['verrou']);
            $this->ecrireMeta($relatif, $absolu, $meta);
            $this->tracer($document, 'reintegration', $auteur, sprintf('Copie réintégrée sans conflit (v%d)', $numero));

            return ['conflit' => false, 'version' => $numero, 'version_base' => $versionBase, 'version_courante' => $numero];
        }

        // CONFLIT : le contenu courant change sous nos pieds. On ne le remplace pas ; on conserve ma copie.
        $token = bin2hex(random_bytes(8));
        $dossierConflits = $this->dossierConflits($absolu);
        if (!is_dir($dossierConflits) && !mkdir($dossierConflits, 0775, true) && !is_dir($dossierConflits)) {
            throw new RuntimeException('conflit : impossible de créer le dossier des copies conservées');
        }
        $extension = strtolower(pathinfo($absolu, PATHINFO_EXTENSION));
        $empreinte = Fichiers::empreinte($fichier);
        $nomCopie = sprintf('conflit-%s_%s%s', $token, substr($empreinte, 0, 8), $extension !== '' ? ".$extension" : '');
        $copie = $dossierConflits . '/' . $nomCopie;
        if (!copy($fichier, $copie)) {
            throw new RuntimeException('conflit : copie de votre fichier impossible');
        }
        $maintenant = $this->maintenant();
        $versionAutre = $this->version($document, $versionCourante);
        $record = [
            'id' => $token,
            'document_id' => $document,
            'titre' => (string) ($this->depot->fiche($document)['meta']['titre'] ?? ''),
            'cree_le' => $maintenant,
            'etat' => 'ouvert',
            'decision' => '',
            'version_base' => $versionBase,
            'version_autre' => $versionCourante,
            'auteur_autre' => (string) ($versionAutre['auteur'] ?? ''),
            'commentaire_autre' => (string) ($versionAutre['commentaire'] ?? ''),
            'quand_autre' => (string) ($versionAutre['quand'] ?? ''),
            'auteur' => trim($auteur),
            'commentaire' => mb_substr(trim($commentaire), 0, 500),
            'quand' => $maintenant,
            // L'heure d'EXTRAIRE, distincte de celle de la réintégration : l'écran Conflit doit dire
            // « vous avez extrait à 09:40 » même si la réintégration a lieu à 11:20.
            'extraction_depuis' => $etat['depuis'],
            'copie' => $nomCopie,
            'empreinte' => $empreinte,
            'decision_le' => '',
        ];
        $this->ecrireConflit($absolu, $record);

        $meta['extraction']['conflit'] = $token;
        $this->ecrireMeta($relatif, $absolu, $meta);
        $this->tracer($document, 'conflit_detecte', $auteur, sprintf(
            'Conflit de versions : votre copie est conservée ; v%d déposée par %s',
            $versionCourante,
            (string) ($versionAutre['auteur'] ?? 'un autre compte')
        ));

        return [
            'conflit' => true, 'conflit_id' => $token, 'copie' => $copie,
            'version_base' => $versionBase, 'version_courante' => $versionCourante,
        ];
    }

    /**
     * Le conflit complet, prêt pour l'écran : deux versions (la courante de l'autre, la mienne) et la
     * version de départ, avec auteurs, heures, commentaires et changements par rapport au départ.
     *
     * @return array<string, mixed>|null
     */
    public function conflit(int $document, string $jeton): ?array
    {
        [$meta, $relatif, $absolu] = $this->lire($document);
        $record = $this->lireConflit($absolu, $jeton);
        if ($record === null || (int) ($record['document_id'] ?? 0) !== $document) {
            return null;
        }
        $base = $this->version($document, (int) $record['version_base']);
        $autre = $this->version($document, (int) $record['version_autre']);
        if ($base !== null) {
            $base['texte_paragraphes'] = $this->paragraphes($base['archive']);
            $base['texte'] = implode("\n", $base['texte_paragraphes']);
        }
        if ($autre !== null) {
            $autre['texte_paragraphes'] = $this->paragraphes($autre['archive']);
            $autre['texte'] = implode("\n", $autre['texte_paragraphes']);
            $autre['changements'] = $base !== null
                ? Docx::changements($base['texte_paragraphes'], $autre['texte_paragraphes']) : [];
        }
        $copie = $this->cheminCopie($absolu, $record);
        $mien = [
            'auteur' => (string) ($record['auteur'] ?? ''),
            'quand' => (string) ($record['quand'] ?? ''),
            'commentaire' => (string) ($record['commentaire'] ?? ''),
            'copie' => $copie,
            'empreinte' => (string) ($record['empreinte'] ?? ''),
            'texte_paragraphes' => $this->paragraphes($copie),
        ];
        $mien['texte'] = implode("\n", $mien['texte_paragraphes']);
        $mien['changements'] = $base !== null
            ? Docx::changements($base['texte_paragraphes'], $mien['texte_paragraphes']) : [];

        return [
            'id' => (string) ($record['id'] ?? ''),
            'document' => $document,
            'titre' => (string) ($record['titre'] ?? ''),
            'cree_le' => (string) ($record['cree_le'] ?? ''),
            'etat' => (string) ($record['etat'] ?? 'ouvert'),
            'decision' => (string) ($record['decision'] ?? ''),
            'decision_le' => (string) ($record['decision_le'] ?? ''),
            'base' => $base,
            'autre' => $autre,
            'mien' => $mien,
            'extraction_depuis' => (string) ($record['extraction_depuis'] ?? ''),
            'version_finale' => (int) ($record['version_finale'] ?? 0),
            'ouvert' => ($record['etat'] ?? 'ouvert') === 'ouvert',
        ];
    }

    /**
     * Conflits d'un document (ouverts d'abord, du plus récent au plus ancien), pour la fiche et
     * l'historique. Une lecture impossible rend une liste vide et se TRACE.
     *
     * @return list<array<string, mixed>>
     */
    public function conflits(int $document): array
    {
        try {
            [, , $absolu] = $this->lire($document);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 fiche] conflits illisibles pour le document %d : %s', $document, $e->getMessage()));

            return [];
        }
        $liste = [];
        foreach (glob($this->dossierConflits($absolu) . '/*.json') ?: [] as $fichier) {
            $decode = json_decode((string) file_get_contents($fichier), true);
            if (is_array($decode) && (int) ($decode['document_id'] ?? 0) === $document) {
                $liste[] = $decode;
            }
        }
        usort($liste, static fn (array $a, array $b): int => strcmp((string) ($b['cree_le'] ?? ''), (string) ($a['cree_le'] ?? '')));

        return $liste;
    }

    /**
     * Tranche un conflit.
     *
     * - `deposer` : ma copie devient la nouvelle version courante (le Socle archive l'ancienne) ;
     * - `garder`  : la version de l'autre reste courante, ma copie reste conservée dans `.versions/` ;
     * - `demander`: la copie est conservée, une demande est tracée à l'attention de l'autre auteur.
     *
     * @return array{decision:string, version:int, version_courante:int}
     */
    public function decider(int $document, string $jeton, string $decision, string $auteur): array
    {
        $decision = strtolower(trim($decision));
        if (!in_array($decision, ['deposer', 'garder', 'demander'], true)) {
            throw new RuntimeException("conflit : décision inconnue « $decision » (deposer, garder ou demander)");
        }
        [$meta, $relatif, $absolu] = $this->lire($document);
        $record = $this->lireConflit($absolu, $jeton);
        if ($record === null || (int) ($record['document_id'] ?? 0) !== $document) {
            throw new RuntimeException("conflit : le conflit $jeton n’existe pas pour le document $document");
        }
        if (($record['etat'] ?? '') === 'resolu') {
            throw new RuntimeException('conflit : ce conflit est déjà tranché');
        }
        if (trim($auteur) !== (string) ($record['auteur'] ?? '')) {
            throw new RuntimeException(sprintf('conflit : seul %s peut trancher ce conflit', (string) ($record['auteur'] ?? '')));
        }
        $copie = $this->cheminCopie($absolu, $record);
        if (!is_file($copie)) {
            throw new RuntimeException('conflit : votre copie conservée a disparu du dossier');
        }

        $versionCourante = $this->versionCourante($document);
        $versionFinale = $versionCourante;
        if ($decision === 'deposer') {
            $versionFinale = $this->depot->remplacerContenu($document, $copie, $auteur);
            $this->ecrireVersionMeta($document, $versionFinale, $auteur,
                (string) ($record['commentaire'] ?? '') !== '' ? (string) $record['commentaire'] : 'Réintégration de votre copie après conflit',
                (int) ($record['version_base'] ?? 0), true);
        }

        $record['etat'] = $decision === 'demander' ? 'en_attente' : 'resolu';
        $record['decision'] = $decision;
        $record['decision_le'] = $this->maintenant();
        $record['version_finale'] = $versionFinale;
        $this->ecrireConflit($absolu, $record);

        unset($meta['extraction'], $meta['verrou']);
        $this->ecrireMeta($relatif, $absolu, $meta);

        $messages = [
            'deposer' => 'Votre copie est déposée en v' . $versionFinale . ' ; la version de l’autre reste dans l’historique.',
            'garder' => 'La version de l’autre reste courante ; votre copie est conservée dans l’historique.',
            'demander' => 'Demande envoyée à ' . (string) ($record['auteur_autre'] ?? 'l’auteur') . ' ; votre copie est conservée.',
        ];
        $action = $decision === 'demander' ? 'demande_auteur' : 'conflit_' . $decision;
        $this->tracer($document, $action, $auteur, $messages[$decision]);

        return ['decision' => $decision, 'version' => $versionFinale, 'version_courante' => $this->versionCourante($document)];
    }

    /**
     * Écrit un .docx de comparaison (les deux textes + les changements de chacun par rapport au départ)
     * pour « Fusionner dans Word ». Rend le chemin du fichier temporaire ; l'appelant le sert puis le
     * retire. Aucun état du fonds n'est modifié.
     */
    public function comparaison(int $document, string $jeton): string
    {
        $conflit = $this->conflit($document, $jeton);
        if ($conflit === null) {
            throw new RuntimeException("comparaison : le conflit $jeton n’existe pas");
        }
        $paragraphes = [
            'Comparaison de versions — ' . ($conflit['titre'] !== '' ? $conflit['titre'] : 'document ' . $document),
            sprintf('Version de %s (v%d) — %s — %s',
                (string) ($conflit['autre']['auteur'] ?? 'l’autre compte'),
                (int) ($conflit['autre']['n'] ?? 0),
                (string) ($conflit['autre']['quand'] ?? ''),
                (string) ($conflit['autre']['commentaire'] ?? '')),
            '',
        ];
        foreach ((array) ($conflit['autre']['texte_paragraphes'] ?? []) as $paragraphe) {
            $paragraphes[] = (string) $paragraphe;
        }
        $paragraphes[] = '';
        $paragraphes[] = sprintf('Votre copie — %s — %s — %s',
            (string) ($conflit['mien']['auteur'] ?? 'vous'),
            (string) ($conflit['mien']['quand'] ?? ''),
            (string) ($conflit['mien']['commentaire'] ?? ''));
        foreach ((array) ($conflit['mien']['texte_paragraphes'] ?? []) as $paragraphe) {
            $paragraphes[] = (string) $paragraphe;
        }
        $paragraphes[] = '';
        $paragraphes[] = sprintf('Changements par rapport à la version de départ v%d', (int) ($conflit['base']['n'] ?? 0));
        foreach (['autre' => 'Version de l’autre', 'mien' => 'Votre copie'] as $cle => $libelle) {
            $changements = (array) ($conflit[$cle]['changements'] ?? []);
            $paragraphes[] = $libelle . ' : ' . count($changements) . ' changement(s)';
            foreach ($changements as $changement) {
                $paragraphes[] = sprintf('%s — %s → %s',
                    (string) ($changement['titre'] ?? ''),
                    (string) ($changement['avant'] ?? ''),
                    (string) ($changement['apres'] ?? ''));
            }
        }

        // Sous Windows, le dossier temporaire système refuse le renommage de ZipArchive::close().
        // Le dossier de travail du produit (`var/tmp`) est inscriptible et nettoyable.
        $dossierTemporaire = $this->config->chemin('TEMP_DIR', 'var/tmp');
        $fichier = rtrim($dossierTemporaire, '/\\') . '/gedv2-comparaison-' . $document . '-'
            . preg_replace('/[^a-f0-9]/', '', $jeton) . '.docx';
        Docx::creer($fichier, $paragraphes);

        return $fichier;
    }

    /**
     * Version d'index enrichie de l'auteur, du commentaire et du texte (sidecar `.versions/`).
     *
     * @return array{n:int, quand:string, auteur:string, commentaire:string, archive:string, taille:int, empreinte:string, texte:string}|null
     */
    public function version(int $document, int $numero): ?array
    {
        $requete = $this->pdo->prepare('SELECT numero, nom_archive, empreinte, taille, cree_le FROM document_versions'
            . ' WHERE document_id = ? AND numero = ?');
        $requete->execute([$document, $numero]);
        $ligne = $requete->fetch();
        if (!is_array($ligne)) {
            return null;
        }
        $fiche = $this->depot->fiche($document);
        $absolu = $this->contenu((string) ($fiche['chemin_relatif'] ?? ''));
        $archive = VersionMeta::cheminArchive($absolu, (string) $ligne['nom_archive']);
        $meta = VersionMeta::lire($archive);

        return [
            'n' => (int) $ligne['numero'],
            'quand' => (string) $ligne['cree_le'],
            'auteur' => (string) ($meta['auteur'] ?? 'système'),
            'commentaire' => (string) ($meta['commentaire'] ?? ''),
            'archive' => $archive,
            'taille' => (int) $ligne['taille'],
            'empreinte' => (string) $ligne['empreinte'],
            'texte' => '',
        ];
    }

    /** Numéro de la dernière version (0 si l'index n'en connaît aucune). */
    public function versionCourante(int $document): int
    {
        $requete = $this->pdo->prepare('SELECT COALESCE(MAX(numero), 0) FROM document_versions WHERE document_id = ?');
        $requete->execute([$document]);

        return (int) $requete->fetchColumn();
    }

    /** @return list<string> */
    public function paragraphes(string $chemin): array
    {
        if ($chemin === '' || !is_file($chemin)) {
            return [];
        }
        $extension = strtolower(pathinfo($chemin, PATHINFO_EXTENSION));
        if ($extension === 'docx') {
            return Docx::paragraphes($chemin);
        }
        if (in_array($extension, ['txt', 'md', 'csv', 'rtf'], true)) {
            $texte = (string) file_get_contents($chemin);

            return array_values(array_filter(array_map('trim', preg_split('/\R/u', $texte) ?: [])));
        }

        return [];
    }

    /**
     * Enregistre l'auteur et le commentaire À CÔTÉ de l'archive d'une version (dossier fait foi).
     */
    public function ecrireVersionMeta(int $document, int $numero, string $auteur, string $commentaire, int $versionBase = 0, bool $conflit = false): void
    {
        $fiche = $this->depot->fiche($document);
        if ($fiche === null) {
            return;
        }
        $absolu = $this->contenu((string) $fiche['chemin_relatif']);
        $requete = $this->pdo->prepare('SELECT nom_archive FROM document_versions WHERE document_id = ? AND numero = ?');
        $requete->execute([$document, $numero]);
        $nomArchive = (string) ($requete->fetchColumn() ?: '');
        if ($nomArchive === '') {
            return;
        }
        VersionMeta::ecrire(VersionMeta::cheminArchive($absolu, $nomArchive), [
            'auteur' => $auteur,
            'commentaire' => mb_substr(trim($commentaire), 0, 500),
            'cree_le' => $this->maintenant(),
            'version_base' => $versionBase,
            'conflit' => $conflit,
        ]);
    }

    /** @return array{0:array<string,mixed>, 1:string, 2:string} */
    private function lire(int $document): array
    {
        $fiche = $this->depot->fiche($document);
        if ($fiche === null) {
            throw new RuntimeException("extraction : document $document inconnu");
        }
        if ($fiche['supprime_le'] !== null) {
            throw new RuntimeException("extraction : le document $document est à la corbeille, le restaurer d’abord");
        }
        $relatif = (string) $fiche['chemin_relatif'];
        $absolu = $this->contenu($relatif);
        $meta = [];
        // Objet MULTI-FICHIERS : les métadonnées vivent DANS le dossier de l'objet.
        if (\Ged\Socle\MultiFichiers::estDossier(dirname($absolu)) && \Ged\Socle\MultiFichiers::estChemin($relatif)) {
            $meta = \Ged\Socle\MultiFichiers::lireMeta(dirname($absolu)) ?? [];
        } else {
            $fichierMeta = $absolu . '.meta.json';
            if (is_file($fichierMeta)) {
                $decode = json_decode((string) file_get_contents($fichierMeta), true);
                $meta = is_array($decode) ? $decode : [];
            }
        }

        return [$meta, $relatif, $absolu];
    }

    /**
     * Chemin du CONTENU : un objet multi-fichiers est extrait/ouvert par sa PIÈCE PRINCIPALE, jamais par
     * son dossier.
     */
    private function contenu(string $relatif): string
    {
        $absolu = $this->depot->cheminAbsolu($relatif);
        if (\Ged\Socle\MultiFichiers::estDossier($absolu)) {
            return \Ged\Socle\MultiFichiers::cheminPrincipal($absolu) ?? $absolu;
        }

        return $absolu;
    }

    /** @param array<string, mixed> $meta */
    private function ecrireMeta(string $relatif, string $absolu, array $meta): void
    {
        $dossierObjet = dirname($absolu);
        if (\Ged\Socle\MultiFichiers::estChemin($relatif) && \Ged\Socle\MultiFichiers::estDossier($dossierObjet)) {
            \Ged\Socle\MultiFichiers::ecrireMeta($dossierObjet, $meta);
            $this->depot->rapporterMeta($relatif, \Ged\Socle\MultiFichiers::metaIndex($meta, $dossierObjet));

            return;
        }
        Fichiers::ecrireMeta($absolu, Fichiers::json($meta, true));
        $this->depot->rapporterMeta($relatif, $meta);
    }

    private function dossierConflits(string $absoluDocument): string
    {
        return Fichiers::dossierVersions($absoluDocument) . '/.conflits';
    }

    /** @return array<string, mixed>|null */
    private function lireConflit(string $absoluDocument, string $jeton): ?array
    {
        if (preg_match('/^[a-f0-9]{8,32}$/', $jeton) !== 1) {
            return null;
        }
        $fichier = $this->dossierConflits($absoluDocument) . '/' . $jeton . '.json';
        if (!is_file($fichier)) {
            return null;
        }
        $decode = json_decode((string) file_get_contents($fichier), true);

        return is_array($decode) ? $decode : null;
    }

    /** @param array<string, mixed> $record */
    private function ecrireConflit(string $absoluDocument, array $record): void
    {
        $dossier = $this->dossierConflits($absoluDocument);
        if (!is_dir($dossier) && !mkdir($dossier, 0775, true) && !is_dir($dossier)) {
            throw new RuntimeException('conflit : dossier des conflits impossible');
        }
        $cible = $dossier . '/' . (string) $record['id'] . '.json';
        $temporaire = $cible . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporaire, Fichiers::json($record, true)) === false) {
            @unlink($temporaire);
            throw new RuntimeException('conflit : écriture impossible');
        }
        if (!rename($temporaire, $cible)) {
            @unlink($temporaire);
            throw new RuntimeException('conflit : remplacement impossible');
        }
    }

    /** @param array<string, mixed> $record */
    private function cheminCopie(string $absoluDocument, array $record): string
    {
        $nom = basename((string) ($record['copie'] ?? ''));

        return $nom === '' ? '' : $this->dossierConflits($absoluDocument) . '/' . $nom;
    }

    private function actif(string $expireLe): bool
    {
        if ($expireLe === '') {
            return false;
        }
        try {
            return new DateTimeImmutable($expireLe) > new DateTimeImmutable('now');
        } catch (Throwable $e) {
            error_log('extraction : échéance illisible « ' . $expireLe . ' » — ' . $e->getMessage());

            return false;
        }
    }

    private function heure(string $atom): string
    {
        try {
            return (new DateTimeImmutable($atom))->setTimezone(new DateTimeZone('Europe/Zurich'))->format('H:i');
        } catch (Throwable) {
            return '';
        }
    }

    private function maintenant(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format('Y-m-d H:i:s');
    }

    private function tracer(int $document, string $action, string $auteur, string $texte): void
    {
        try {
            $this->pdo->prepare("INSERT INTO document_collaboration (document_id, type, action, auteur, texte) VALUES (?, 'evenement', ?, ?, ?)")
                ->execute([$document, mb_substr($action, 0, 64), mb_substr($auteur, 0, 128), $texte]);
        } catch (\PDOException $e) {
            // L'état vit dans le dossier ; la trace d'index manque mais la cause est journalisée.
            error_log(sprintf('[GEDv2 fiche] trace « %s » impossible pour le document %d : %s', $action, $document, $e->getMessage()));
        }
    }
}
