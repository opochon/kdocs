<?php

declare(strict_types=1);

namespace Ged\Fiche;

use Ged\Base;
use Ged\Config;
use PDO;
use Throwable;

/**
 * Historique d'un objet : versions archivées et déplacements, lus du FONDS via l'index (le dossier fait
 * foi). Équivalent GEDv2 de `GET /objects/{type}/{objectid}/history` : le plus récent d'abord, chaque
 * entrée venant d'une ligne réelle de `document_versions` ou `document_deplacements` — aucune date ni
 * aucun geste inventé.
 *
 * Une base muette rend une liste vide et TRACE la panne : la fiche dit « aucun déplacement », elle ne
 * tombe jamais en 500.
 */
final class Historique
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param PDO|null $pdo connexion partagée déjà ouverte par l'appelant (`Base::pdo`), ou null pour l'ouvrir.
     *
     * @return list<array{quand:string, quoi:string, nature:string}>
     */
    public function pour(int $idDocument, ?PDO $pdo = null): array
    {
        if ($idDocument < 1) {
            return [];
        }
        if ($pdo === null) {
            try {
                $pdo = Base::pdo($this->config);
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 fiche] historique indisponible (base) pour le document %d : %s', $idDocument, $e->getMessage()));

                return [];
            }
        }

        try {
            $lignes = [];
            foreach ($this->deplacements($pdo, $idDocument) as $deplacement) {
                $lignes[] = $deplacement;
            }
            foreach ($this->versions($pdo, $idDocument) as $version) {
                $lignes[] = $version;
            }
            foreach ($this->gestes($idDocument) as $geste) {
                $lignes[] = $geste;
            }
            foreach ($this->evenementsExternes($pdo, $idDocument) as $externe) {
                $lignes[] = $externe;
            }
            usort($lignes, static fn (array $a, array $b): int => strcmp($b['quand'], $a['quand']));
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 fiche] historique illisible pour le document %d : %s', $idDocument, $e->getMessage()));

            return [];
        }

        return $lignes;
    }

    /**
     * @return list<array{quand:string, quoi:string, nature:string}>
     */
    private function deplacements(PDO $pdo, int $idDocument): array
    {
        $requete = $pdo->prepare('SELECT chemin_avant, chemin_apres, cause, auteur, date_deplacement'
            . ' FROM document_deplacements WHERE document_id = ?');
        $requete->execute([$idDocument]);

        // Langage courant, jamais de code interne (`mise_a_jour`, `rejeu-ia`…), de chemin brut
        // (`2024/Facture/…`) ni de nom d'archive : « Déplacé de « 2024 › Facture » vers « … » par
        // Alice ». Le constat 5 de la recette lisait du jargon et des chemins techniques.
        //
        // Deux pièges vus sur k-ged2 (documents 96 et 125) : un compte technique (`he060-noms`) n'est
        // pas une personne, et une normalisation de dossier (`Police_d’assurance` → `Police
        // d’assurance`) produit un « déplacement » dont l'origine et la destination s'affichent à
        // l'identique. On nomme alors le geste réel, jamais deux fois le même dossier.
        return array_map(function (array $d): array {
            $auteur = self::auteurLisible((string) ($d['auteur'] ?? ''));
            $cause = (string) ($d['cause'] ?? '');
            $avant = self::dossierLisible((string) $d['chemin_avant']);
            $apres = self::dossierLisible((string) $d['chemin_apres']);

            if ($cause === 'restauration') {
                $quoi = 'Version restaurée' . self::par($auteur);
            } elseif ($cause === 'renommage') {
                $quoi = 'Renommé' . self::par($auteur);
            } elseif ($avant === $apres) {
                $quoi = 'Reclassé dans « ' . $apres . ' »' . self::par($auteur);
            } else {
                $quoi = 'Déplacé de « ' . $avant . ' » vers « ' . $apres . ' »' . self::par($auteur);
            }

            return [
                'quand' => (string) $d['date_deplacement'],
                'quoi' => $quoi,
                'nature' => 'deplacement',
            ];
        }, $requete->fetchAll());
    }

    /**
     * Gestes humains du journal d'audit : qui a déposé, classé ou corrigé la pièce, et quand. Les versions
     * et les déplacements ont déjà leur ligne ; les connexions et les accès ne regardent pas la fiche.
     *
     * @return list<array{quand:string, quoi:string, nature:string}>
     */
    private function gestes(int $idDocument): array
    {
        $lignes = [];
        try {
            $entrees = (new \Ged\Ui\Journaux($this->config))->activiteDuDocument($idDocument);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 fiche] journal d’audit illisible pour le document %d : %s', $idDocument, $e->getMessage()));

            return [];
        }
        foreach ($entrees as $entree) {
            $contexte = $entree['contexte'];
            $par = self::par(self::auteurLisible($entree['auteur']));
            $classement = trim(implode(' · ', array_filter([
                trim((string) ($contexte['type'] ?? '')), trim((string) ($contexte['emetteur'] ?? '')),
            ], static fn (string $v): bool => $v !== '')));
            $quoi = match ($entree['action']) {
                'depot_document' => 'Déposé' . $par,
                'classement_document' => ($contexte['deplace'] ?? false) === true
                    ? ''
                    : (($contexte['initial'] ?? false) === true
                        ? 'Classé' . ((string) ($contexte['source_classement'] ?? '') === 'humain' ? $par : ' automatiquement')
                        : 'Classement ' . ((string) ($contexte['source_classement'] ?? '') === 'humain' ? 'corrigé ou confirmé' : 'validé') . $par)
                        . ($classement !== '' ? ' : ' . $classement : ''),
                'changement_metadonnees' => 'Informations modifiées' . $par,
                'note_ajoutee' => 'Note ajoutée' . $par,
                'note_modifiee' => 'Note modifiée' . $par,
                'note_retiree' => 'Note retirée' . $par,
                'lien_ajoute' => 'Lien ajouté' . $par,
                'lien_retire' => 'Lien retiré' . $par,
                'partage_externe_cree', 'partage_interne_cree' => 'Partagé' . $par,
                'partage_revoque' => 'Partage révoqué' . $par,
                default => '',
            };
            if ($quoi === '') {
                continue;
            }
            $quand = strtotime($entree['quand']);
            $lignes[] = [
                'quand' => $quand === false ? $entree['quand'] : gmdate('Y-m-d H:i:s', $quand),
                'quoi' => $quoi,
                'nature' => 'geste',
            ];
        }

        return $lignes;
    }

    /**
     * Changements constatés HORS GED sur une source montée (veille persistée en base) : quoi,
     * quand, ancienne empreinte, et qui lorsqu'une source fiable le donne — la certitude est
     * toujours écrite en clair (« certain » ou « probable »).
     *
     * @return list<array{quand:string, quoi:string, nature:string}>
     */
    private function evenementsExternes(PDO $pdo, int $idDocument): array
    {
        $evenements = (new \Ged\DepotFileserver\EvenementsSources($this->config, $pdo))
            ->pourDocument($idDocument, 100);
        $lignes = [];
        foreach ($evenements as $evenement) {
            $type = (string) ($evenement['type'] ?? '');
            $quoi = match ($type) {
                'modifie' => 'Modifié hors GED',
                'supprime' => 'Supprimé hors GED',
                'deplace' => 'Déplacé hors GED',
                'restaure' => 'Restauré hors GED',
                'nouveau' => 'Ajouté hors GED',
                default => '',
            };
            if ($quoi === '') {
                continue;
            }
            $qui = trim((string) ($evenement['qui'] ?? ''));
            $certitude = trim((string) ($evenement['qui_certitude'] ?? ''));
            if ($qui !== '') {
                $quoi .= ' par ' . $qui
                    . ($certitude !== '' ? ' (' . ($certitude === 'certain' ? 'certain' : 'probable') . ')' : '');
            } else {
                $quoi .= ' — auteur non identifié';
            }
            if ($type === 'deplace') {
                $ancien = trim((string) ($evenement['ancien_chemin'] ?? ''));
                $nouveau = trim((string) ($evenement['chemin'] ?? ''));
                if ($ancien !== '' && $nouveau !== '' && $ancien !== $nouveau) {
                    $quoi .= ' de « ' . $ancien . ' » vers « ' . $nouveau . ' »';
                }
            }
            $ancienne = trim((string) ($evenement['ancienne_empreinte'] ?? ''));
            if ($ancienne === '' && $type === 'supprime') {
                $ancienne = trim((string) ($evenement['empreinte'] ?? ''));
            }
            if ($ancienne !== '') {
                $quoi .= ' — ancienne empreinte ' . substr($ancienne, 0, 12);
            }
            $quand = trim((string) ($evenement['survenu_le'] ?? ''));
            if ($quand === '') {
                continue;
            }
            $lignes[] = ['quand' => $quand, 'quoi' => $quoi, 'nature' => 'externe'];
        }

        return $lignes;
    }

    /**
     * @return list<array{quand:string, quoi:string, nature:string}>
     */
    private function versions(PDO $pdo, int $idDocument): array
    {
        $requete = $pdo->prepare('SELECT numero, nom_archive, cree_le FROM document_versions WHERE document_id = ?');
        $requete->execute([$idDocument]);
        $dossier = $this->dossierDuDocument($idDocument);
        $auteurDocument = $this->auteurDuDocument($idDocument);

        return array_map(static function (array $v) use ($dossier, $auteurDocument): array {
            $archive = $dossier === '' ? '' : VersionMeta::cheminArchive($dossier, (string) $v['nom_archive']);
            $meta = $archive === '' ? [] : VersionMeta::lire($archive);
            $numero = (int) $v['numero'];
            $auteur = self::auteurLisible((string) ($meta['auteur'] ?? ''));
            // Une archive d'avant les sidecars n'a pas d'auteur : pour la v1, le `.meta.json` du
            // document dit qui l'a déposée (souvent « ingestion »). Sinon, on l'écrit en mots — jamais
            // « Version 1 enregistrée » tout court.
            if ($auteur === '' && $numero === 1) {
                $auteur = self::auteurLisible($auteurDocument);
            }
            $commentaire = trim((string) ($meta['commentaire'] ?? ''));
            $mention = $auteur !== ''
                ? ' par ' . $auteur
                : ($numero === 1 ? ' à l’import' : ' par un traitement automatique');
            $quoi = 'Version ' . $numero . ' enregistrée' . $mention;
            if ($commentaire !== '') {
                $quoi .= ' — ' . $commentaire;
            }

            return [
                'quand' => (string) $v['cree_le'],
                'quoi' => $quoi,
                'nature' => 'version',
            ];
        }, $requete->fetchAll());
    }

    /** Contenu absolu du document (objet multi-fichiers : sa pièce principale), ou '' si introuvable. */
    private function dossierDuDocument(int $idDocument): string
    {
        try {
            $fiche = (new \Ged\Socle\DepotFichiers($this->config))->fiche($idDocument);
            if ($fiche === null) {
                return '';
            }
            $absolu = (new \Ged\Socle\DepotFichiers($this->config))->cheminAbsolu((string) $fiche['chemin_relatif']);

            return \Ged\Socle\MultiFichiers::contenu($absolu);
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 fiche] auteur de version illisible pour le document %d : %s', $idDocument, $e->getMessage()));

            return '';
        }
    }

    /** Acteur du `.meta.json` du document (repli de la v1 quand l'archive n'a pas de sidecar). */
    private function auteurDuDocument(int $idDocument): string
    {
        try {
            $fiche = (new \Ged\Socle\DepotFichiers($this->config))->fiche($idDocument);
            $meta = is_array($fiche['meta'] ?? null) ? $fiche['meta'] : [];
            foreach (['auteur', 'depose_par', 'utilisateur'] as $cle) {
                $valeur = trim((string) ($meta[$cle] ?? ''));
                if ($valeur !== '' && $valeur !== '?') {
                    return $valeur;
                }
            }
        } catch (Throwable $e) {
            error_log(sprintf('[GEDv2 fiche] auteur du document illisible pour le document %d : %s', $idDocument, $e->getMessage()));
        }

        return '';
    }

    /** « par Alice », ou en mots quand aucun nom de personne n'est disponible. */
    private static function par(string $auteur): string
    {
        return $auteur === '' ? ' par un traitement automatique' : ' par ' . $auteur;
    }

    /** @var list<string> Comptes de service et codes de traitement : jamais un nom de personne. */
    private const AUTEURS_TECHNIQUES = ['systeme', 'système', 'system', 'inconnu', 'inconnue',
        'ingestion', 'lecture-bureautique', 'reclassement', 'rattrapage', 'tache', 'tâche', 'batch',
        'cron', 'worker', 'scheduler', 'migration', 'veille', 'installateur', 'api', 'webhook',
        'serveur', 'agent', 'automate', 'noreply', 'no-reply', 'rejeu-ia', 'indexeur', 'types',
        'types2', 'devise', 'garde-emetteur'];

    /**
     * Nom de PERSONNE affiché dans l'activité : un identifiant de compte devient un nom lisible
     * (« alice@exemple.test » → « Alice »), un compte technique ou un simple identifiant de connexion
     * (« he060-noms », « he053 ») n'est JAMAIS montré : l'appelant écrit alors le geste en mots.
     */
    private static function auteurLisible(string $auteur): string
    {
        $auteur = trim($auteur);
        $plie = mb_strtolower($auteur, 'UTF-8');
        if ($auteur === '' || in_array($plie, self::AUTEURS_TECHNIQUES, true)
            || str_starts_with($plie, 'reclassement-') || str_starts_with($plie, 'tache-')
            || preg_match('/^(?:svc|service|compte|bot)[-_.:]/u', $plie) === 1) {
            return '';
        }
        if (str_contains($auteur, '@')) {
            $local = trim((string) strstr($auteur, '@', true));
            $local = trim((string) preg_replace('/[._-]+/u', ' ', $local));
            if ($local === '') {
                return '';
            }

            return mb_convert_case($local, MB_CASE_TITLE, 'UTF-8');
        }
        // Identifiant de connexion sans nom de personne : tout en minuscules, avec un chiffre ou un
        // séparateur de compte. Un vrai nom affiché (« Alice », « Jean-Luc ») garde ses majuscules.
        if (preg_match('/^[a-z0-9._-]+$/u', $auteur) === 1
            && (preg_match('/[0-9]/', $auteur) === 1 || str_contains($auteur, '.') || str_contains($auteur, '_'))) {
            return '';
        }

        return $auteur;
    }

    /**
     * Dossier lisible depuis un chemin de fichier : « 2024/Facture/Acme/facture.pdf » devient
     * « 2024 › Facture › Acme ». Le nom du fichier n'est jamais montré et aucun chemin brut ne sort.
     */
    private static function dossierLisible(string $chemin): string
    {
        $morceaux = array_values(array_filter(
            array_map('trim', explode('/', str_replace('\\', '/', trim($chemin)))),
            static fn (string $morceau): bool => $morceau !== '',
        ));
        if ($morceaux === []) {
            return '—';
        }
        if (count($morceaux) > 1) {
            array_pop($morceaux);   // le dernier segment est le fichier, pas le dossier
        } elseif (str_contains($morceaux[0], '.')) {
            return '—';             // fichier à la racine : il n'y a aucun dossier à nommer
        }
        foreach ($morceaux as $index => $morceau) {
            $morceaux[$index] = trim(str_replace('_', ' ', rawurldecode($morceau)));
        }

        return implode(' › ', $morceaux);
    }
}
