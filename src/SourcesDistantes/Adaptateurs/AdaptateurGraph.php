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
 * Adaptateur Microsoft Graph (OneDrive / SharePoint).
 *
 * Delta : `/drives/{drive}/root/delta`, puis l'URL `@odata.deltaLink` STOCKÉE TELLE QUELLE. Seul
 * `@odata.deltaLink` est le jeton de reprise ; `@odata.nextLink` ne sert qu'à la page courante.
 * Un 410 Gone repart d'un delta complet. Les éléments supprimés arrivent avec la facette `deleted` :
 * on ne rend que leur identifiant, jamais un contenu.
 */
final class AdaptateurGraph implements SourceDistante, Publicateur
{
    private const SELECT = 'id,name,size,file,folder,parentReference,webUrl,lastModifiedDateTime,deleted,shared,@microsoft.graph.downloadUrl';

    public function __construct(
        private readonly ClientApi $client,
        private readonly string $driveId,
        private readonly string $racineId = '',
    ) {
    }

    public function type(): string
    {
        return 'onedrive';
    }

    public function libelle(): string
    {
        return 'OneDrive / SharePoint';
    }

    public function lister(string $dossierId = '', ?string $jeton = null, int $taille = 200): PageDistante
    {
        $url = $jeton !== null && $jeton !== ''
            ? $jeton
            : ($dossierId === '' && $this->racineId === ''
                ? '/drives/' . rawurlencode($this->driveId) . '/root/children'
                : '/drives/' . rawurlencode($this->driveId) . '/items/'
                    . rawurlencode($dossierId !== '' ? $dossierId : $this->racineId) . '/children');
        $donnees = $this->client->json('GET', $url, $jeton === null || $jeton === ''
            ? ['$top' => max(1, min(999, $taille)), '$select' => self::SELECT]
            : []);
        $elements = [];
        foreach ((array) ($donnees['value'] ?? []) as $ligne) {
            if (is_array($ligne)) {
                $elements[] = $this->mapper($ligne);
            }
        }
        $suivant = isset($donnees['@odata.nextLink']) ? (string) $donnees['@odata.nextLink'] : null;

        return new PageDistante($elements, $suivant, $suivant === null);
    }

    public function delta(?string $jeton = null): PageDelta
    {
        $url = $jeton !== null && $jeton !== ''
            ? $jeton
            : ($this->racineId === ''
                ? '/drives/' . rawurlencode($this->driveId) . '/root/delta'
                : '/drives/' . rawurlencode($this->driveId) . '/items/' . rawurlencode($this->racineId) . '/delta');
        try {
            $donnees = $this->client->json('GET', $url, $jeton === null || $jeton === ''
                ? ['$top' => 999, '$select' => self::SELECT]
                : []);
        } catch (ErreurSource $erreur) {
            if ($erreur->statut === 410) {
                // Le deltaLink a expiré : la source repart d'une synchronisation complète. Le
                // synchroniseur voit `repriseComplete` et efface son jeton avant de recommencer.
                return new PageDelta([], null, false, [], true);
            }
            throw $erreur;
        }

        $elements = [];
        $supprimes = [];
        foreach ((array) ($donnees['value'] ?? []) as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            if (isset($ligne['deleted'])) {
                $id = (string) ($ligne['id'] ?? '');
                if ($id !== '') {
                    $supprimes[] = $id;
                }
                continue;
            }
            $elements[] = $this->mapper($ligne);
        }
        $delta = isset($donnees['@odata.deltaLink']) ? (string) $donnees['@odata.deltaLink'] : null;
        $suivant = isset($donnees['@odata.nextLink']) ? (string) $donnees['@odata.nextLink'] : null;
        $complet = $delta !== null;

        return new PageDelta($elements, $complet ? $delta : $suivant, $complet, $supprimes);
    }

    public function contenu(string $elementId): FluxContenu
    {
        return $this->client->flux('/drives/' . rawurlencode($this->driveId) . '/items/' . rawurlencode($elementId) . '/content');
    }

    public function lien(string $elementId): string
    {
        try {
            $item = $this->client->json('GET', '/drives/' . rawurlencode($this->driveId) . '/items/' . rawurlencode($elementId),
                ['$select' => 'id,webUrl']);
            $url = (string) ($item['webUrl'] ?? '');
            if ($url !== '') {
                return $url;
            }
        } catch (ErreurSource) {
            // Le lien de secours ne dépend d'aucun appel : l'écran ne doit jamais rester sans action.
        }

        return 'https://graph.microsoft.com/v1.0/drives/' . rawurlencode($this->driveId)
            . '/items/' . rawurlencode($elementId);
    }

    public function droits(string $elementId): DroitsDistants
    {
        try {
            $item = $this->client->json('GET', '/drives/' . rawurlencode($this->driveId) . '/items/' . rawurlencode($elementId),
                ['$select' => 'id,name,file,folder,deleted']);
        } catch (ErreurSource $erreur) {
            if (in_array($erreur->statut, [401, 403, 404], true)) {
                return DroitsDistants::refuses('droit Microsoft Graph insuffisant (' . $erreur->statut . ')');
            }
            throw $erreur;
        }
        if (isset($item['deleted'])) {
            return DroitsDistants::refuses('élément supprimé du drive');
        }
        $dossier = isset($item['folder']);

        return new DroitsDistants(true, !$dossier, $dossier ? 'un dossier n’a pas de contenu téléchargeable' : null);
    }

    public function publier(string $dossierId, string $nom, string $fichier, bool $nouvelleVersion): array
    {
        $existant = $this->trouver($dossierId, $nom);
        if ($existant !== null && !$nouvelleVersion) {
            throw new ErreurSource('le fichier « ' . $nom . ' » existe déjà dans ce dossier :'
                . ' choisissez « nouvelle version », aucun écrasement silencieux', 409, null, 'OneDrive / SharePoint');
        }
        $mime = function_exists('mime_content_type') ? (string) @mime_content_type($fichier) : 'application/octet-stream';
        if ($mime === '') {
            $mime = 'application/octet-stream';
        }
        if ($existant !== null) {
            $this->client->televerser('PUT', '/drives/' . rawurlencode($this->driveId)
                . '/items/' . rawurlencode($existant) . '/content', $fichier,
                ['Content-Type' => $mime]);
            $id = $existant;
            $version = $this->versionSuivante($id);
        } else {
            $chemin = $dossierId !== '' ? rawurlencode($dossierId) . ':/' . rawurlencode($nom) : 'root:/' . rawurlencode($nom);
            $reponse = $this->client->televerser('PUT', '/drives/' . rawurlencode($this->driveId)
                . '/items/' . $chemin . ':/content', $fichier, ['Content-Type' => $mime]);
            $id = (string) ($reponse->json()['id'] ?? '');
            $version = 1;
        }

        return ['id' => $id, 'lien' => $this->lien($id), 'nouvelle_version' => $existant !== null, 'version' => $version];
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

    private function versionSuivante(string $elementId): int
    {
        try {
            $item = $this->client->json('GET', '/drives/' . rawurlencode($this->driveId)
                . '/items/' . rawurlencode($elementId) . '/versions', ['$top' => 1]);
            $versions = (array) ($item['value'] ?? []);

            return count($versions) + 1;
        } catch (ErreurSource) {
            return 2;   // une version existait déjà : la publication en crée une seconde
        }
    }

    public function jetonInitial(): ?string
    {
        return null;
    }

    /** @param array<string, mixed> $ligne */
    private function mapper(array $ligne): ElementDistant
    {
        $id = (string) ($ligne['id'] ?? '');
        $nom = (string) ($ligne['name'] ?? '');
        $parent = is_array($ligne['parentReference'] ?? null) ? $ligne['parentReference'] : [];
        $parentId = isset($parent['id']) ? (string) $parent['id'] : null;
        $cheminParent = (string) ($parent['path'] ?? '');
        if (str_contains($cheminParent, '/root:')) {
            $cheminParent = substr($cheminParent, (int) strpos($cheminParent, '/root:') + 6);
        }
        $chemin = trim($cheminParent, '/');
        $chemin = $chemin !== '' ? $chemin . '/' . $nom : $nom;
        $dossier = isset($ligne['folder']);
        $file = is_array($ligne['file'] ?? null) ? $ligne['file'] : [];
        $hash = is_array($file['hashes'] ?? null) ? $file['hashes'] : [];
        $empreinte = (string) ($hash['sha256'] ?? $hash['quickXorHash'] ?? '');
        $mime = (string) ($file['mimeType'] ?? ($dossier ? 'inode/directory' : 'application/octet-stream'));
        $taille = (int) ($ligne['size'] ?? 0);
        $modifie = isset($ligne['lastModifiedDateTime']) ? (string) $ligne['lastModifiedDateTime'] : null;
        $lien = (string) ($ligne['webUrl'] ?? '');
        if ($lien === '') {
            $lien = 'https://graph.microsoft.com/v1.0/drives/' . rawurlencode($this->driveId)
                . '/items/' . rawurlencode($id);
        }
        $deleted = isset($ligne['deleted']);
        $download = (string) ($ligne['@microsoft.graph.downloadUrl'] ?? '');

        return new ElementDistant(
            'onedrive', $id, $nom, $mime, $taille, $empreinte, $parentId, $chemin, $modifie, $lien,
            $dossier, !$deleted, !$dossier && !$deleted && ($download !== '' || $mime !== ''),
            $deleted ? 'élément supprimé du drive' : null,
            ['download_url' => $download, 'shared' => $ligne['shared'] ?? null],
        );
    }
}
