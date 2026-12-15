<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Apercu\Outils;
use Ged\Apercu\Source as SourceApercu;
use Ged\Config;

/**
 * Fiche résumée d'un document : métadonnées du `.meta.json` VOISIN (le dossier fait foi), miniature,
 * lien d'aperçu et moteur de rendu attendu par le navigateur. Une seule ligne d'index et UN fichier
 * sont lus, jamais le fonds. Un document hors du périmètre ACL est un 404 nommé, jamais un 403 qui
 * confirmerait son existence.
 */
final class Fiche
{
    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function donnees(int $id): array
    {
        $pdo = \Ged\Base::pdo($this->config);
        $portee = new Portee($pdo, $this->compte, $this->administrateur, $this->config);
        [$clauses, $params] = $portee->clauses('d');
        $clauses[] = 'd.id = :document_id';
        $params['document_id'] = $id;

        $requete = $pdo->prepare('SELECT d.id, d.source_id, d.chemin_relatif, d.nom, d.titre, d.type, d.emetteur,'
            . ' d.date_document, d.montant, d.devise, d.etiquettes, d.statut, d.mime, d.taille, d.meta'
            . ' FROM documents d WHERE ' . implode(' AND ', $clauses) . ' LIMIT 1');
        $requete->execute($params);
        $ligne = $requete->fetch();
        if ($ligne === false) {
            throw new ErreurExplorateur(404, 'GET /explorateur/document/{id}', 'document introuvable');
        }

        $meta = $this->meta($ligne);
        $chemin = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
        $nom = (string) ($ligne['nom'] ?? basename($chemin));
        $extension = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
        $moteur = self::moteur($extension);
        $etiquettes = json_decode((string) ($ligne['etiquettes'] ?? 'null'), true);
        $type = isset($meta['type']) && is_string($meta['type']) ? $meta['type']
            : (isset($ligne['type']) && is_string($ligne['type']) ? $ligne['type'] : null);
        $valeursChamps = isset($meta['champs']) && is_array($meta['champs']) ? $meta['champs'] : [];

        return [
            'id' => (int) $ligne['id'],
            'source_id' => (int) ($ligne['source_id'] ?? 1),
            'titre' => (string) ($meta['titre'] ?? $ligne['titre'] ?? ''),
            'nom' => $nom,
            'chemin' => $chemin,
            'extension' => $extension,
            'type' => $type,
            'emetteur' => isset($meta['emetteur']) && is_string($meta['emetteur']) ? $meta['emetteur']
                : (isset($ligne['emetteur']) && is_string($ligne['emetteur']) ? $ligne['emetteur'] : null),
            'date' => isset($meta['date']) && is_string($meta['date']) ? $meta['date']
                : (isset($ligne['date_document']) && is_string($ligne['date_document']) ? $ligne['date_document'] : null),
            'montant' => isset($meta['montant']) && is_numeric($meta['montant']) ? (float) $meta['montant']
                : (isset($ligne['montant']) && is_numeric($ligne['montant']) ? (float) $ligne['montant'] : null),
            'devise' => isset($meta['devise']) && is_string($meta['devise']) && $meta['devise'] !== ''
                ? strtoupper($meta['devise'])
                : (isset($ligne['devise']) && is_string($ligne['devise']) && $ligne['devise'] !== ''
                    ? strtoupper($ligne['devise']) : null),
            'etiquettes' => is_array($etiquettes) ? array_values(array_map('strval', $etiquettes)) : [],
            'statut' => (string) ($meta['statut'] ?? $ligne['statut'] ?? ''),
            'mime' => (string) ($ligne['mime'] ?? ''),
            'taille' => (int) ($ligne['taille'] ?? 0),
            'pages' => max(1, (int) ($meta['pages'] ?? 1)),
            'champs' => $valeursChamps,
            // Définitions ÉDITABLES du type (nature, options de la liste nommée, obligation) avec les
            // valeurs posées : le volet de détails bâtit le formulaire des champs personnalisés sans
            // connaître la nomenclature. Le dossier fait foi (valeurs relues du `.meta.json`).
            'champs_formulaire' => $this->champsFormulaire($type, $valeursChamps),
            'meta_source' => $this->metaSource(),
            'rendu' => [
                'moteur' => $moteur,
                // Word/tableur/texte sont rendus DANS le navigateur : il leur faut les octets ORIGINAUX,
                // servis par `/documents/{id}/fichier`. Les autres passent par la chaîne d'aperçu
                // existante (PDF inline, image/TIFF convertie, HTML du message, LibreOffice -> PDF).
                'url' => in_array($moteur, ['docx', 'tableur', 'texte'], true)
                    ? '/documents/' . (int) $ligne['id'] . '/fichier'
                    : '/documents/' . (int) $ligne['id'] . '/apercu/fichier',
                'apercu' => '/documents/' . (int) $ligne['id'] . '/apercu',
                'miniature' => '/documents/' . (int) $ligne['id'] . '/miniature',
                'fichier' => '/documents/' . (int) $ligne['id'] . '/fichier',
                'message' => $moteur === 'inconnu' ? Outils::MSG_FORMAT : '',
            ],
        ];
    }

    /**
     * Les champs personnalisés du TYPE du document, prêts à éditer : clé, nom, nature, options
     * (résolues depuis la liste nommée) et valeur posée dans le `.meta.json`. Un registre de
     * nomenclature illisible ne casse pas la fiche : le volet montre alors la seule valeur brute.
     *
     * @param array<string, mixed> $valeurs
     * @return list<array{cle:string, nom:string, nature:string, options:list<string>, obligatoire:bool, valeur:mixed}>
     */
    private function champsFormulaire(?string $type, array $valeurs): array
    {
        if ($type === null || $type === '') {
            return [];
        }
        try {
            $definitions = (new \Ged\Socle\Champs($this->config))->pourType($type);
        } catch (\Throwable $e) {
            error_log('[GEDv2 explorateur] champs du type indisponibles : ' . $e->getMessage());

            return [];
        }
        $champs = [];
        foreach ($definitions as $definition) {
            $cle = $definition['cle'];
            if ($cle === '') {
                continue;
            }
            $champs[] = [
                'cle' => $cle,
                'nom' => $definition['nom'],
                'nature' => $definition['nature'],
                'options' => $definition['options'],
                'obligatoire' => $definition['obligatoire'],
                'valeur' => $valeurs[$cle] ?? null,
            ];
        }

        return $champs;
    }

    /**
     * Le `.meta.json` à côté du fichier est la source ; la copie indexée ne sert que si le fonds est
     * éloigné (banc, reconstruction). Un JSON illisible ne casse pas la fiche : on le nomme et on
     * retombe sur la copie, jamais sur une valeur inventée.
     *
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function meta(array $ligne): array
    {
        $indexe = json_decode((string) ($ligne['meta'] ?? '{}'), true);
        $indexe = is_array($indexe) ? $indexe : [];
        $chemin = str_replace('\\', '/', (string) $ligne['chemin_relatif']);
        if ($chemin === '' || str_starts_with($chemin, '/') || str_contains($chemin, '..')) {
            $this->metaSource = 'index';

            return $indexe;
        }
        $sourceId = (int) ($ligne['source_id'] ?? 1);
        $racine = rtrim(str_replace('\\', '/', $this->config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents')), '/');
        if ($sourceId > 1) {
            try {
                $racine = rtrim(str_replace('\\', '/', (new \Ged\Sources\Sources($this->config))->racine($sourceId)), '/');
            } catch (\Throwable) {
                // Source illisible : on reste sur la copie indexée, jamais une lecture hors source.
                $this->metaSource = 'index';

                return $indexe;
            }
        }
        $fichier = $racine . '/' . $chemin . '.meta.json';
        if (!is_file($fichier)) {
            $this->metaSource = 'index';

            return $indexe;
        }
        $surPlace = json_decode((string) file_get_contents($fichier), true);
        if (!is_array($surPlace)) {
            error_log(sprintf('[GEDv2 explorateur] .meta.json illisible pour le document %d', (int) $ligne['id']));
            $this->metaSource = 'index';

            return $indexe;
        }
        $this->metaSource = 'fichier';

        return $surPlace;
    }

    private string $metaSource = 'index';

    private function metaSource(): string
    {
        return $this->metaSource;
    }

    /**
     * Aiguillage d'aperçu, décidé par l'extension : les formats que le navigateur rend nativement
     * (PDF.js, docx-preview, SheetJS, image, texte) sont distingués du repli serveur (LibreOffice).
     */
    private static function moteur(string $extension): string
    {
        return match ($extension) {
            'pdf' => 'pdf',
            'docx' => 'docx',
            'xlsx', 'xls', 'ods', 'csv' => 'tableur',
            'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'avif', 'tif', 'tiff' => 'image',
            'eml' => 'message',
            'txt', 'md', 'markdown', 'json', 'xml', 'html', 'htm', 'log', 'ini', 'yaml', 'yml' => 'texte',
            'doc', 'odt', 'ppt', 'pptx', 'odp', 'rtf' => 'serveur',
            default => SourceApercu::categorie($extension) === 'inconnu' ? 'inconnu' : 'serveur',
        };
    }
}
