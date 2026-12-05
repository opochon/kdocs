<?php

declare(strict_types=1);

namespace Ged\Contrats;

use Ged\SourcesDistantes\DroitsDistants;
use Ged\SourcesDistantes\FluxContenu;
use Ged\SourcesDistantes\PageDelta;
use Ged\SourcesDistantes\PageDistante;

/**
 * Contrat commun des sources distantes (OneDrive/SharePoint, Google Drive, kDrive).
 *
 * Un adaptateur ne fait que traduire l'API du fournisseur : il ne stocke rien, ne classe rien et
 * n'écrit jamais dans le drive. L'indexation, la reprise, les quotas et le journal vivent dans le
 * secteur `SourcesDistantes`, qui ne connaît que cette interface. kDrive est le troisième adaptateur
 * de la même interface ; un quatrième (SharePoint multi-sites, par exemple) n'exigera aucun changement
 * du synchroniseur.
 */
interface SourceDistante
{
    /** Identifiant technique stable : `onedrive`, `google`, `kdrive`. */
    public function type(): string;

    /** Libellé humain du fournisseur, en français. */
    public function libelle(): string;

    /**
     * Liste les enfants d'un dossier (ou la racine quand `$dossierId` est vide).
     * `$jeton` est le jeton OPAQUE de la page suivante rendu par l'appel précédent.
     */
    public function lister(string $dossierId = '', ?string $jeton = null, int $taille = 200): PageDistante;

    /**
     * Delta depuis le dernier jeton : éléments créés/modifiés et identifiants supprimés.
     * Le jeton rendu est à persister TEL QUEL ; `complet` vaut vrai quand la synchronisation
     * courante est terminée (deltaLink Graph, `newStartPageToken` Google, curseur kDrive final).
     */
    public function delta(?string $jeton = null): PageDelta;

    /**
     * Ouvre le contenu en FLUX. L'appelant ferme le flux (`FluxContenu::fermer`) ; l'adaptateur ne
     * copie jamais le fichier entier dans une chaîne PHP. Un Google Docs est exporté (PDF/texte).
     */
    public function contenu(string $elementId): FluxContenu;

    /** Lien d'ouverture dans le drive d'origine (jamais un lien local). */
    public function lien(string $elementId): string;

    /** Droits effectifs de l'élément pour le compte connecté. */
    public function droits(string $elementId): DroitsDistants;

    /**
     * Jeton de départ quand l'API l'exige (Google `changes.getStartPageToken`). Null pour les API
     * dont le premier delta part de la racine (Graph, kDrive).
     */
    public function jetonInitial(): ?string;
}
