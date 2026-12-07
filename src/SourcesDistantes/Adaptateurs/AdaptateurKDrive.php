<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes\Adaptateurs;

use Ged\Contrats\Publicateur;
use Ged\Contrats\SourceDistante;
use Ged\SourcesDistantes\DroitsDistants;
use Ged\SourcesDistantes\ElementDistant;
use Ged\SourcesDistantes\ErreurSource;
use Ged\SourcesDistantes\FluxContenu;
use Ged\SourcesDistantes\Http\ClientApi;
use Ged\SourcesDistantes\PageDelta;
use Ged\SourcesDistantes\PageDistante;

/**
 * Adaptateur Infomaniak kDrive (API officielle v2).
 *
 * Liste : `GET /2/drive/{drive_id}/files?directory_id=…&limit=…&cursor=…`.
 * Delta : `GET /2/drive/{drive_id}/files/delta?cursor=…` ; le curseur rendu est le jeton persistant.
 * Contenu : `GET /2/drive/{drive_id}/files/{file_id}/download`, en flux.
 * L'envoi en ligne (multipart, `conflict=rename` par défaut) appartient au service `EnvoiEnLigne`, qui
 * passe par le même client et journalise toute publication ; l'adaptateur ne publie jamais seul.
 */
final class AdaptateurKDrive implements SourceDistante, Publicateur
{
    /**
     * Types MIME des extensions usuelles d'une GED. La publication ne charge JAMAIS la base libmagic
     * (`mime_content_type`, ~6 Mo) : sur une suite longue, cette allocation unique a suffi à faire
     * tomber PHP à la limite mémoire par défaut (mesure du 07.12, `AdaptateurKDrive.php:180`).
     */
    private const TYPES_MIME = [
        'pdf' => 'application/pdf',
        'txt' => 'text/plain', 'text' => 'text/plain', 'csv' => 'text/csv', 'md' => 'text/markdown',
        'html' => 'text/html', 'htm' => 'text/html', 'xml' => 'application/xml', 'json' => 'application/json',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'bmp' => 'image/bmp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        'svg' => 'image/svg+xml',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'zip' => 'application/zip', 'eml' => 'message/rfc822', 'msg' => 'application/vnd.ms-outlook',
    ];

    public function __construct(
        private readonly ClientApi $client,
        private readonly string $driveId,
        private readonly string $dossierRacine = '',
    ) {
    }

    public function type(): string
    {
        return 'kdrive';
    }

    public function libelle(): string
    {
        return 'kDrive (Infomaniak)';
    }

    public function lister(string $dossierId = '', ?string $jeton = null, int $taille = 200): PageDistante
    {
        $parametres = ['limit' => max(1, min(1000, $taille)), 'filter' => 'all'];
        $dossier = $dossierId !== '' ? $dossierId : $this->dossierRacine;
        if ($dossier !== '') {
            $parametres['directory_id'] = $dossier;
        }
        if ($jeton !== null && $jeton !== '') {
            $parametres['cursor'] = $jeton;
        }
        $donnees = $this->client->json('GET', '/drive/' . rawurlencode($this->driveId) . '/files', $parametres);
        $elements = [];
        foreach ($this->lignes($donnees) as $ligne) {
            $elements[] = $this->mapper($ligne);
        }
        $pagination = is_array($donnees['pagination'] ?? null) ? $donnees['pagination'] : [];
        $suivant = isset($pagination['cursor']) ? (string) $pagination['cursor'] : null;
        $encore = (bool) ($pagination['has_more'] ?? ($suivant !== null));

        return new PageDistante($elements, $encore ? $suivant : null, !$encore);
    }

    public function delta(?string $jeton = null): PageDelta
    {
        $parametres = [];
        if ($jeton !== null && $jeton !== '') {
            $parametres['cursor'] = $jeton;
        }
        try {
            $donnees = $this->client->json('GET', '/drive/' . rawurlencode($this->driveId) . '/files/delta', $parametres);
        } catch (ErreurSource $erreur) {
            if (in_array($erreur->statut, [400, 410], true)) {
                return new PageDelta([], null, false, [], true);
            }
            throw $erreur;
        }
        $elements = [];
        $supprimes = [];
        foreach ($this->lignes($donnees) as $ligne) {
            $id = (string) ($ligne['id'] ?? '');
            $supprime = !empty($ligne['deleted_at']) || !empty($ligne['trashed_at'])
                || (string) ($ligne['status'] ?? '') === 'deleted';
            if ($supprime) {
                if ($id !== '') {
                    $supprimes[] = $id;
                }
                continue;
            }
            $elements[] = $this->mapper($ligne);
        }
        // Certaines réponses séparent les suppressions dans `data.deleted` / `data.deleted_ids`.
        $data = is_array($donnees['data'] ?? null) ? $donnees['data'] : [];
        foreach (['deleted', 'deleted_ids'] as $cle) {
            foreach ((array) ($data[$cle] ?? []) as $supprime) {
                $id = is_array($supprime) ? (string) ($supprime['id'] ?? '') : (string) $supprime;
                if ($id !== '') {
                    $supprimes[] = $id;
                }
            }
        }
        $pagination = is_array($donnees['pagination'] ?? null) ? $donnees['pagination'] : [];
        $curseur = isset($donnees['cursor']) ? (string) $donnees['cursor']
            : (isset($pagination['cursor']) ? (string) $pagination['cursor'] : $jeton);
        $encore = (bool) ($pagination['has_more'] ?? false);
        $complet = !$encore;
        if ($complet) {
            // Le curseur final est celui à réutiliser ; sans nouveau curseur, on garde le précédent.
            $dernier = isset($donnees['cursor']) ? (string) $donnees['cursor']
                : (isset($pagination['cursor']) ? (string) $pagination['cursor'] : null);
            $curseur = $dernier ?? $jeton;
        }

        return new PageDelta($elements, $curseur, $complet, array_values(array_unique($supprimes)));
    }

    public function contenu(string $elementId): FluxContenu
    {
        return $this->client->flux('/drive/' . rawurlencode($this->driveId) . '/files/' . rawurlencode($elementId) . '/download');
    }

    public function lien(string $elementId): string
    {
        try {
            $donnees = $this->client->json('GET', '/drive/' . rawurlencode($this->driveId) . '/files/' . rawurlencode($elementId));
            $ligne = $this->premiereLigne($donnees);
            foreach (['share_link', 'url', 'web_url'] as $cle) {
                if (!empty($ligne[$cle])) {
                    return (string) $ligne[$cle];
                }
            }
        } catch (ErreurSource) {
            // Lien de secours : l'écran conserve une action même si l'API ne répond plus.
        }

        return 'https://kdrive.infomaniak.com/app/drive/' . rawurlencode($this->driveId)
            . '/files/' . rawurlencode($elementId);
    }

    public function droits(string $elementId): DroitsDistants
    {
        try {
            $donnees = $this->client->json('GET', '/drive/' . rawurlencode($this->driveId) . '/files/' . rawurlencode($elementId));
        } catch (ErreurSource $erreur) {
            if (in_array($erreur->statut, [401, 403, 404], true)) {
                return DroitsDistants::refuses('droit kDrive insuffisant (' . $erreur->statut . ')');
            }
            throw $erreur;
        }
        $ligne = $this->premiereLigne($donnees);
        if (!empty($ligne['deleted_at']) || !empty($ligne['trashed_at'])) {
            return DroitsDistants::refuses('élément dans la corbeille du drive');
        }
        $cap = is_array($ligne['capabilities'] ?? null) ? $ligne['capabilities'] : [];
        $telechargeable = (bool) ($cap['can_download'] ?? true);
        $lisible = (string) ($ligne['visibility'] ?? '') !== 'hidden';

        return new DroitsDistants($lisible, $telechargeable, $telechargeable ? null : 'téléchargement interdit par le drive');
    }

    public function publier(string $dossierId, string $nom, string $fichier, bool $nouvelleVersion): array
    {
        $existant = $this->trouver($dossierId, $nom);
        if ($existant !== null && !$nouvelleVersion) {
            throw new ErreurSource('le fichier « ' . $nom . ' » existe déjà dans ce dossier kDrive :'
                . ' choisissez « nouvelle version », aucun écrasement silencieux', 409, null, 'kDrive');
        }
        // `new_version` garde l'historique kDrive ; `rename` empêche tout écrasement d'un homonyme.
        $conflit = $existant !== null ? 'new_version' : 'rename';
        $parametres = array_filter([
            'directory_id' => $dossierId !== '' ? $dossierId : null,
            'file_name' => $nom,
            'conflict' => $conflit,
        ], static fn (mixed $v): bool => $v !== null);
        $url = '/drive/' . rawurlencode($this->driveId) . '/files/upload?'
            . http_build_query($parametres, '', '&', PHP_QUERY_RFC3986);
        // Le type MIME vient de l'extension : aucun appel à libmagic (6 Mo) sur le chemin d'envoi.
        $mime = $this->typeMime($nom);
        // L'API kDrive attend un multipart/form-data avec le champ `file` : le corps est préparé
        // dans un temporaire (jamais en mémoire) puis supprimé, même en cas d'erreur.
        $frontiere = '----GEDv2' . bin2hex(random_bytes(8));
        $multipart = tempnam(sys_get_temp_dir(), 'gedv2-kdrive-envoi-');
        if ($multipart === false) {
            throw new ErreurSource('envoi kDrive : fichier temporaire indisponible', 500, null, 'kDrive');
        }
        $sortie = fopen($multipart, 'wb');
        $entree = fopen($fichier, 'rb');
        if ($sortie === false || $entree === false) {
            if (is_resource($sortie)) { fclose($sortie); }
            if (is_resource($entree)) { fclose($entree); }
            @unlink($multipart);
            throw new ErreurSource('envoi kDrive : flux local illisible', 500, null, 'kDrive');
        }
        try {
            fwrite($sortie, '--' . $frontiere . "\r\n");
            fwrite($sortie, 'Content-Disposition: form-data; name="file"; filename="'
                . str_replace(['"', "\r", "\n"], '', $nom) . '"' . "\r\n");
            fwrite($sortie, 'Content-Type: ' . $mime . "\r\n\r\n");
            stream_copy_to_stream($entree, $sortie);
            fwrite($sortie, "\r\n--" . $frontiere . "--\r\n");
        } finally {
            fclose($entree);
            fclose($sortie);
        }
        try {
            $reponse = $this->client->televerser('POST', $url, $multipart,
                ['Content-Type' => 'multipart/form-data; boundary=' . $frontiere]);
            $charge = $reponse->json();
            $data = is_array($charge['data'] ?? null) ? $charge['data'] : [];
        } finally {
            @unlink($multipart);
        }
        $id = (string) ($data['id'] ?? ($existant ?? ''));

        return ['id' => $id, 'lien' => $id !== '' ? $this->lien($id) : '',
            'nouvelle_version' => $existant !== null, 'version' => $existant !== null ? 2 : 1];
    }

    /** Type MIME déduit de l'extension du nom publié, sans lire le fichier ni charger libmagic. */
    private function typeMime(string $nom): string
    {
        $extension = strtolower(pathinfo($nom, PATHINFO_EXTENSION));

        return self::TYPES_MIME[$extension] ?? 'application/octet-stream';
    }

    private function trouver(string $dossierId, string $nom): ?string
    {
        $page = $this->lister($dossierId, null, 999);
        foreach ($page->elements as $element) {
            if ($element->nom === $nom && !$element->dossier) {
                return $element->id;
            }
        }

        return null;
    }

    public function jetonInitial(): ?string
    {
        return null;
    }

    /**
     * @param array<string, mixed> $donnees
     * @return list<array<string, mixed>>
     */
    private function lignes(array $donnees): array
    {
        $data = $donnees['data'] ?? [];
        if (is_array($data) && isset($data['files']) && is_array($data['files'])) {
            $data = $data['files'];
        }
        if (!is_array($data)) {
            return [];
        }
        $lignes = [];
        foreach ($data as $ligne) {
            if (is_array($ligne)) {
                $lignes[] = $ligne;
            }
        }

        return $lignes;
    }

    /**
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    private function premiereLigne(array $donnees): array
    {
        $lignes = $this->lignes($donnees);

        return $lignes[0] ?? (is_array($donnees['data'] ?? null) ? $donnees['data'] : []);
    }

    /** @param array<string, mixed> $ligne */
    private function mapper(array $ligne): ElementDistant
    {
        $id = (string) ($ligne['id'] ?? '');
        $nom = (string) ($ligne['name'] ?? '');
        $type = (string) ($ligne['type'] ?? 'file');
        $dossier = $type === 'dir' || $type === 'directory' || $type === 'folder';
        $mime = (string) ($ligne['mime_type'] ?? $ligne['mimeType'] ?? ($dossier ? 'inode/directory' : 'application/octet-stream'));
        $parent = isset($ligne['parent_id']) ? (string) $ligne['parent_id'] : null;
        $chemin = (string) ($ligne['path'] ?? $nom);
        $modifie = null;
        foreach (['updated_at', 'modified_at', 'created_at'] as $cle) {
            if (!empty($ligne[$cle])) {
                $modifie = is_numeric($ligne[$cle]) ? date(DATE_ATOM, (int) $ligne[$cle]) : (string) $ligne[$cle];
                break;
            }
        }
        $cap = is_array($ligne['capabilities'] ?? null) ? $ligne['capabilities'] : [];
        $telechargeable = (bool) ($cap['can_download'] ?? true);
        $lien = (string) ($ligne['share_link'] ?? $ligne['url'] ?? '');
        if ($lien === '') {
            $lien = 'https://kdrive.infomaniak.com/app/drive/' . rawurlencode($this->driveId)
                . '/files/' . rawurlencode($id);
        }
        $empreinte = (string) ($ligne['hash'] ?? $ligne['md5'] ?? $ligne['sha256'] ?? '');

        return new ElementDistant(
            'kdrive', $id, $nom, $mime, (int) ($ligne['size'] ?? 0), $empreinte, $parent, $chemin,
            $modifie, $lien, $dossier, true, $telechargeable && !$dossier,
            $telechargeable ? null : 'téléchargement interdit par le drive',
            ['capabilities' => $cap, 'visibility' => $ligne['visibility'] ?? null],
        );
    }
}
