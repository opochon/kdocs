<?php

declare(strict_types=1);

namespace Ged\SourcesDistantes;

use Ged\Config;
use Ged\Contrats\Publicateur;
use Ged\Contrats\SourceDistante;
use Ged\Socle\DepotFichiers;
use PDO;

/**
 * Geste « Envoyer en ligne » : SEULE écriture vers un drive, toujours demandée par l'utilisateur.
 * Si le nom existe, l'appelant doit choisir explicitement « nouvelle version » ; l'adaptateur refuse
 * tout écrasement silencieux. Toute publication est journalisée (qui, quoi, source, nouvelle version).
 */
final class EnvoiEnLigne
{
    private readonly Publicateur $publicateur;

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Sources $sources,
        private readonly SourceDistante $source,
        private readonly int $sourceId,
        private readonly DepotFichiers $depot,
    ) {
        if (!$source instanceof Publicateur) {
            throw new ErreurSource('cette source distante ne sait pas publier : envoi en ligne indisponible',
                405, null, $source->libelle());
        }
        $this->publicateur = $source;
    }

    /**
     * @return array{id:string, lien:string, nouvelle_version:bool, version:int, document:int, nom:string}
     */
    public function publier(int $documentId, string $dossierDistant, bool $nouvelleVersion, string $auteur, string $compte = ''): array
    {
        $fiche = $this->depot->fiche($documentId);
        if ($fiche === null || ($fiche['supprime_le'] ?? null) !== null) {
            throw new ErreurSource("document local $documentId introuvable ou à la corbeille", 404, null, $this->source->libelle());
        }
        $absolu = $this->depot->cheminAbsolu((string) $fiche['chemin_relatif']);
        if (!is_file($absolu)) {
            throw new ErreurSource("le fichier du document $documentId est absent du fonds", 404, null, $this->source->libelle());
        }
        $maximum = max(1, (int) $this->config->get('SOURCES_CONTENU_MAX_MO', '100')) * 1024 * 1024;
        if ((int) filesize($absolu) > $maximum) {
            throw new ErreurSource('le document dépasse la borne d’envoi configurée', 413, null, $this->source->libelle());
        }
        $nom = basename((string) $fiche['chemin_relatif']);
        $resultat = $this->publicateur->publier($dossierDistant, $nom, $absolu, $nouvelleVersion);
        $this->sources->journaliser($this->sourceId, 'envoi_en_ligne', $resultat['id'],
            sprintf('document %d « %s » publié%s (version %d)', $documentId, $nom,
                $resultat['nouvelle_version'] ? ' en nouvelle version' : '', $resultat['version']), $auteur);
        if ($compte !== '') {
            $this->sources->journaliser($this->sourceId, 'envoi_compte', $resultat['id'], 'demande de ' . $compte, $compte);
        }
        try {
            $this->pdo->prepare('UPDATE sources_elements SET statut = \'envoye\' WHERE source_id = ? AND element_id = ?')
                ->execute([$this->sourceId, $resultat['id']]);
        } catch (\Throwable) {
            // L'élément publié peut ne pas être encore indexé : le journal reste la trace autoritaire.
        }

        return $resultat + ['document' => $documentId, 'nom' => $nom];
    }
}
