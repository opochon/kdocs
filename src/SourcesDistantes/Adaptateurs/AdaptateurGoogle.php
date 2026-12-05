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
 * Adaptateur Google Drive API v3.
 *
 * Première synchronisation : `files.list` (tous les fichiers, champs partiels), paginée par
 * `nextPageToken`, puis `changes.getStartPageToken` pour le jeton incrémental. Les suivantes :
 * `changes.list?pageToken=…`, `nextPageToken` pour la page, `newStartPageToken` à persister.
 * Un Google Docs/Sheets/Slides n'a pas de contenu binaire : il est EXPORTÉ (PDF ou texte).
 */
final class AdaptateurGoogle implements SourceDistante, Publicateur
{
    private const CHAMPS_FICHIER = 'id,name,mimeType,size,modifiedTime,md5Checksum,webViewLink,parents,capabilities,trashed';
    private const CHAMPS_LISTE = 'nextPageToken,files(' . self::CHAMPS_FICHIER . ')';
    private const CHAMPS_DELTA = 'nextPageToken,newStartPageToken,changes(changeType,fileId,removed,file(' . self::CHAMPS_FICHIER . '))';

    /** Préfixe interne du jeton de page de `files.list` (le jeton reste opaque côté fournisseur). */
    private const PREFIXE_LISTE = 'liste:';

    public function __construct(
        private readonly ClientApi $client,
        private readonly string $dossierRacine = '',
    ) {
    }

    public function type(): string
    {
        return 'google';
    }

    public function libelle(): string
    {
        return 'Google Drive';
    }

    public function lister(string $dossierId = '', ?string $jeton = null, int $taille = 200): PageDistante
    {
        $parent = $dossierId !== '' ? $dossierId : $this->dossierRacine;
        $parametres = [
            'q' => $parent !== ''
                ? "'" . str_replace("'", "\\'", $parent) . "' in parents and trashed=false"
                : 'trashed=false',
            'pageSize' => max(1, min(1000, $taille)),
            'fields' => self::CHAMPS_LISTE,
            'includeItemsFromAllDrives' => 'true',
            'supportsAllDrives' => 'true',
        ];
        if ($jeton !== null && $jeton !== '') {
            $parametres['pageToken'] = $jeton;
        }
        $donnees = $this->client->json('GET', '/files', $parametres);
        $elements = [];
        foreach ((array) ($donnees['files'] ?? []) as $ligne) {
            if (is_array($ligne)) {
                $elements[] = $this->mapper($ligne);
            }
        }
        $suivant = isset($donnees['nextPageToken']) ? (string) $donnees['nextPageToken'] : null;

        return new PageDistante($elements, $suivant, $suivant === null);
    }

    public function delta(?string $jeton = null): PageDelta
    {
        if ($jeton === null || $jeton === '') {
            return $this->premierePage();
        }
        if (str_starts_with($jeton, self::PREFIXE_LISTE)) {
            return $this->pageListe(substr($jeton, strlen(self::PREFIXE_LISTE)));
        }

        try {
            $donnees = $this->client->json('GET', '/changes', [
                'pageToken' => $jeton,
                'pageSize' => 1000,
                'includeRemoved' => 'true',
                'includeItemsFromAllDrives' => 'true',
                'supportsAllDrives' => 'true',
                'fields' => self::CHAMPS_DELTA,
            ]);
        } catch (ErreurSource $erreur) {
            if (in_array($erreur->statut, [400, 410], true)) {
                return new PageDelta([], null, false, [], true);
            }
            throw $erreur;
        }
        $elements = [];
        $supprimes = [];
        foreach ((array) ($donnees['changes'] ?? []) as $change) {
            if (!is_array($change)) {
                continue;
            }
            if (!empty($change['removed'])) {
                $id = (string) ($change['fileId'] ?? '');
                if ($id !== '') {
                    $supprimes[] = $id;
                }
                continue;
            }
            $file = $change['file'] ?? null;
            if (is_array($file) && empty($file['trashed'])) {
                $elements[] = $this->mapper($file);
            }
        }
        $nouveau = isset($donnees['newStartPageToken']) ? (string) $donnees['newStartPageToken'] : null;
        $suivant = isset($donnees['nextPageToken']) ? (string) $donnees['nextPageToken'] : $nouveau;
        $complet = $nouveau !== null && !isset($donnees['nextPageToken']);

        return new PageDelta($elements, $suivant, $complet, $supprimes);
    }

    public function contenu(string $elementId): FluxContenu
    {
        // Un fichier natif Google n'a pas de contenu binaire : export PDF (ou texte à défaut).
        $meta = $this->client->json('GET', '/files/' . rawurlencode($elementId), ['fields' => 'id,mimeType,name']);
        $mime = (string) ($meta['mimeType'] ?? '');
        if (str_starts_with($mime, 'application/vnd.google-apps.')) {
            return $this->client->flux('/files/' . rawurlencode($elementId) . '/export',
                ['mimeType' => $this->mimeExport($mime)]);
        }

        return $this->client->flux('/files/' . rawurlencode($elementId), ['alt' => 'media']);
    }

    public function lien(string $elementId): string
    {
        try {
            $meta = $this->client->json('GET', '/files/' . rawurlencode($elementId), ['fields' => 'id,webViewLink']);
            $url = (string) ($meta['webViewLink'] ?? '');
            if ($url !== '') {
                return $url;
            }
        } catch (ErreurSource) {
            // Lien de secours stable : l'écran garde une action, même si l'API ne répond plus.
        }

        return 'https://drive.google.com/file/d/' . rawurlencode($elementId) . '/view';
    }

    public function droits(string $elementId): DroitsDistants
    {
        try {
            $meta = $this->client->json('GET', '/files/' . rawurlencode($elementId),
                ['fields' => 'id,capabilities(canDownload,canListChildren,canReadDrive),trashed']);
        } catch (ErreurSource $erreur) {
            if (in_array($erreur->statut, [401, 403, 404], true)) {
                return DroitsDistants::refuses('droit Google Drive insuffisant (' . $erreur->statut . ')');
            }
            throw $erreur;
        }
        if (!empty($meta['trashed'])) {
            return DroitsDistants::refuses('fichier dans la corbeille du drive');
        }
        $cap = is_array($meta['capabilities'] ?? null) ? $meta['capabilities'] : [];
        $lisible = (bool) ($cap['canReadDrive'] ?? true);
        $telechargeable = (bool) ($cap['canDownload'] ?? true);

        return new DroitsDistants($lisible, $telechargeable, $telechargeable ? null : 'téléchargement interdit par le drive');
    }

    public function publier(string $dossierId, string $nom, string $fichier, bool $nouvelleVersion): array
    {
        $existant = $this->trouver($dossierId, $nom);
        if ($existant !== null && !$nouvelleVersion) {
            throw new ErreurSource('le fichier « ' . $nom . ' » existe déjà dans ce dossier Google Drive :'
                . ' choisissez « nouvelle version », aucun écrasement silencieux', 409, null, 'Google Drive');
        }
        $mime = function_exists('mime_content_type') ? (string) @mime_content_type($fichier) : 'application/octet-stream';
        if ($mime === '') {
            $mime = 'application/octet-stream';
        }
        if ($existant !== null) {
            $id = $existant;
            $version = 2;
        } else {
            $meta = $this->client->envoyerJson('POST', '/files', array_filter([
                'name' => $nom, 'parents' => $dossierId !== '' ? [$dossierId] : null,
            ]));
            $id = (string) ($meta['id'] ?? '');
            $version = 1;
        }
        $this->client->televerser('PATCH',
            'https://www.googleapis.com/upload/drive/v3/files/' . rawurlencode($id),
            $fichier, ['Content-Type' => $mime]);

        return ['id' => $id, 'lien' => $this->lien($id), 'nouvelle_version' => $existant !== null, 'version' => $version];
    }

    private function trouver(string $dossierId, string $nom): ?string
    {
        $parent = $dossierId !== '' ? $dossierId : $this->dossierRacine;
        $q = ($parent !== '' ? "'" . str_replace("'", "\\'", $parent) . "' in parents and " : '')
            . "name = '" . str_replace("'", "\\'", $nom) . "' and trashed=false";
        $donnees = $this->client->json('GET', '/files', ['q' => $q, 'pageSize' => 10, 'fields' => 'files(id,name)']);
        $files = (array) ($donnees['files'] ?? []);

        return isset($files[0]['id']) ? (string) $files[0]['id'] : null;
    }

    public function jetonInitial(): ?string
    {
        return null;   // la première page de delta fait le files.list puis pose le startPageToken
    }

    private function premierePage(): PageDelta
    {
        try {
            $donnees = $this->client->json('GET', '/files', [
                'q' => 'trashed=false',
                'pageSize' => 1000,
                'fields' => self::CHAMPS_LISTE,
                'includeItemsFromAllDrives' => 'true',
                'supportsAllDrives' => 'true',
            ]);
        } catch (ErreurSource $erreur) {
            throw $erreur;
        }
        $elements = [];
        foreach ((array) ($donnees['files'] ?? []) as $ligne) {
            if (is_array($ligne)) {
                $elements[] = $this->mapper($ligne);
            }
        }
        $suivant = isset($donnees['nextPageToken']) ? self::PREFIXE_LISTE . $donnees['nextPageToken'] : null;
        if ($suivant !== null) {
            return new PageDelta($elements, $suivant, false);
        }

        return new PageDelta($elements, $this->demarrerChangements(), true, [], true);
    }

    private function pageListe(string $jeton): PageDelta
    {
        $donnees = $this->client->json('GET', '/files', [
            'q' => 'trashed=false',
            'pageSize' => 1000,
            'pageToken' => $jeton,
            'fields' => self::CHAMPS_LISTE,
            'includeItemsFromAllDrives' => 'true',
            'supportsAllDrives' => 'true',
        ]);
        $elements = [];
        foreach ((array) ($donnees['files'] ?? []) as $ligne) {
            if (is_array($ligne)) {
                $elements[] = $this->mapper($ligne);
            }
        }
        $suivant = isset($donnees['nextPageToken']) ? self::PREFIXE_LISTE . $donnees['nextPageToken'] : null;
        if ($suivant !== null) {
            return new PageDelta($elements, $suivant, false);
        }

        return new PageDelta($elements, $this->demarrerChangements(), true, [], true);
    }

    private function demarrerChangements(): string
    {
        $reponse = $this->client->json('GET', '/changes/getStartPageToken', ['supportsAllDrives' => 'true']);
        $jeton = (string) ($reponse['startPageToken'] ?? '');
        if ($jeton === '') {
            throw new ErreurSource('Google Drive : changes.getStartPageToken n’a rendu aucun jeton', 502, null, 'Google Drive');
        }

        return $jeton;
    }

    /** @param array<string, mixed> $fichier */
    private function mapper(array $fichier): ElementDistant
    {
        $id = (string) ($fichier['id'] ?? '');
        $nom = (string) ($fichier['name'] ?? '');
        $mime = (string) ($fichier['mimeType'] ?? 'application/octet-stream');
        $parents = array_values(array_filter(array_map('strval', (array) ($fichier['parents'] ?? []))));
        $parent = $parents[0] ?? null;
        $dossier = $mime === 'application/vnd.google-apps.folder';
        $cap = is_array($fichier['capabilities'] ?? null) ? $fichier['capabilities'] : [];
        $telechargeable = (bool) ($cap['canDownload'] ?? true);
        $lien = (string) ($fichier['webViewLink'] ?? '');
        if ($lien === '') {
            $lien = 'https://drive.google.com/file/d/' . rawurlencode($id) . '/view';
        }

        return new ElementDistant(
            'google', $id, $nom, $mime, (int) ($fichier['size'] ?? 0),
            (string) ($fichier['md5Checksum'] ?? ''), $parent, $nom,
            isset($fichier['modifiedTime']) ? (string) $fichier['modifiedTime'] : null,
            $lien, $dossier, empty($fichier['trashed']), $telechargeable && !$dossier,
            $telechargeable ? null : 'téléchargement interdit par le drive',
            ['parents' => $parents, 'capabilities' => $cap],
        );
    }

    private function mimeExport(string $mime): string
    {
        return match ($mime) {
            'application/vnd.google-apps.document',
            'application/vnd.google-apps.spreadsheet',
            'application/vnd.google-apps.presentation',
            'application/vnd.google-apps.drawing' => 'application/pdf',
            'application/vnd.google-apps.script' => 'application/vnd.google-apps.script+json',
            default => 'text/plain',
        };
    }
}
