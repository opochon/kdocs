<?php

declare(strict_types=1);

namespace Ged\Explorateur;

use Ged\Base;
use Ged\Config;
use Ged\Securite\DroitsDossiers;
use PDO;
use Throwable;

/**
 * Construit le menu contextuel UNIQUE de l'application côté serveur : les entrées, leur libellé,
 * leur cible et, quand le droit manque, la RAISON du refus. Le module JS ne décide jamais des
 * droits : il affiche ce que ce service rend et appelle les routes réelles.
 *
 * Contexte : lignes et vignettes de Documents, arbre de la Bibliothèque, résultats de Recherche,
 * file À traiter, Corbeille, Partagés avec moi et fond vide de la liste Documents.
 */
final class MenuContextuel
{
    private const MAX_IDS = 100;
    private readonly PDO $pdo;

    /** @param list<string> $permissions */
    public function __construct(
        private readonly Config $config,
        private readonly ?int $compte = null,
        private readonly bool $administrateur = false,
        private readonly array $permissions = [],
        private readonly string $auteur = '',
    ) {
        $this->pdo = Base::pdo($config);
    }

    /**
     * @param array<string, mixed> $parametres query string de `GET /explorateur/menu`
     * @return array<string, mixed>
     */
    public function construire(array $parametres): array
    {
        $contexte = trim((string) ($parametres['contexte'] ?? 'documents'));
        $type = trim((string) ($parametres['type'] ?? 'document'));

        if ($type === 'dossier') {
            return $this->menuDossier($parametres, $contexte);
        }
        if ($type === 'fond') {
            return $this->menuFond($parametres, $contexte);
        }
        if ($type === 'corbeille') {
            return $this->menuCorbeille($parametres, $contexte);
        }

        return $this->menuDocument($parametres, $contexte);
    }

    /**
     * @param array<string, mixed> $parametres
     * @return array<string, mixed>
     */
    private function menuDocument(array $parametres, string $contexte): array
    {
        $ids = self::ids($parametres);
        $documents = $this->documents($ids, false);
        if (count($documents) > 1) {
            return $this->menuSelection($documents, $ids, $contexte);
        }
        $document = $documents[0];
        $id = (int) $document['id'];
        $titre = (string) ($document['titre'] ?? '');
        $chemin = trim(str_replace('\\', '/', (string) ($document['chemin_relatif'] ?? '')), '/');
        $dossier = str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '';

        $modifier = $this->capaciteModifierDocument($id, (string) ($document['chemin_relatif'] ?? ''));
        $copiable = $this->permission('documents:modifier');
        $raisonCopie = $copiable ? '' : 'Permission « documents:modifier » requise';

        $entrees = [];
        $entrees[] = self::entree('ouvrir', 'Ouvrir', 'menu-contextuel-ouvrir', true, '', '/documents/' . $id);
        $apercu = '/documents?doc=' . $id . '&details=1'
            . ($dossier !== '' ? '&dossier=' . rawurlencode($dossier) : '');
        $entrees[] = self::entree('apercu', 'Aperçu', 'menu-contextuel-apercu', true, '', $apercu);
        $edition = $this->edition($document);
        if ($edition !== null) {
            $entrees[] = self::entree('edition', $edition['libelle'], 'menu-contextuel-edition', true, '', '',
                false, ['edition' => $edition]);
        }
        $entrees[] = self::entree('telecharger', 'Télécharger', 'menu-contextuel-telecharger', true, '', '/documents/' . $id . '/fichier');
        $entrees[] = self::entree('renommer', 'Renommer', 'menu-contextuel-renommer', $modifier[0], $modifier[1]);
        $entrees[] = self::entree('deplacer', 'Déplacer vers…', 'menu-contextuel-deplacer', $modifier[0], $modifier[1]);
        $entrees[] = self::entree('copier_vers', 'Copier vers…', 'menu-contextuel-copier-vers', $copiable, $raisonCopie);
        $entrees[] = self::entree('cloner', 'Cloner', 'menu-contextuel-cloner', $modifier[0], $modifier[1]);
        $entrees[] = self::entree('partager', 'Partager', 'menu-contextuel-partager');
        [$droitsHref, $raisonDroits] = $this->droitsLien($dossier, $id);
        $entrees[] = self::entree('droits', 'Droits…', 'menu-contextuel-droits', $droitsHref !== null, $raisonDroits, $droitsHref ?? '');
        $entrees[] = self::entree('proprietes', 'Propriétés', 'menu-contextuel-proprietes');
        $entrees[] = self::entree('versions', 'Historique des versions', 'menu-contextuel-versions', true, '', '/documents/' . $id . '?onglet=Versions');
        $entrees[] = self::entree('nouvelle_version', 'Nouvelle version', 'menu-contextuel-version', $modifier[0], $modifier[1], '/documents/' . $id);
        $entrees[] = self::entree('copier_lien', 'Copier le lien', 'menu-contextuel-copier');
        $entrees[] = self::entree('corbeille', 'Mettre à la corbeille', 'menu-contextuel-corbeille', $modifier[0], $modifier[1], '', true);

        return [
            'type' => 'document',
            'contexte' => $contexte,
            'titreMenu' => $titre,
            'dossier' => $dossier,
            'objets' => [self::objet($document)],
            'entrees' => $entrees,
        ];
    }

    /**
     * Menu d'une SÉLECTION MULTIPLE : uniquement les actions qui s'appliquent à plusieurs
     * documents, et seulement si TOUS les droits nécessaires sont réunis.
     *
     * @param list<array<string, mixed>> $documents
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private function menuSelection(array $documents, array $ids, string $contexte): array
    {
        $tousModifiables = true;
        $raison = '';
        foreach ($documents as $document) {
            $capacite = $this->capaciteModifierDocument((int) $document['id'], (string) ($document['chemin_relatif'] ?? ''));
            if (!$capacite[0]) {
                $tousModifiables = false;
                if ($raison === '') {
                    $raison = $capacite[1];
                }
            }
        }
        $copiable = $this->permission('documents:modifier');
        $raisonCopie = $copiable
            ? ($tousModifiables ? '' : 'Droits insuffisants sur au moins un document sélectionné')
            : 'Permission « documents:modifier » requise';

        $entrees = [
            self::entree('deplacer', 'Déplacer vers…', 'menu-contextuel-deplacer', $tousModifiables, $raison),
            self::entree('copier_vers', 'Copier vers…', 'menu-contextuel-copier-vers', $copiable, $raisonCopie),
            self::entree('cloner', 'Cloner', 'menu-contextuel-cloner', $tousModifiables, $raison),
            self::entree('corbeille', 'Mettre à la corbeille', 'menu-contextuel-corbeille', $tousModifiables, $raison, '', true),
        ];

        return [
            'type' => 'document',
            'contexte' => $contexte,
            'titreMenu' => count($documents) . ' documents sélectionnés',
            'dossier' => '',
            'objets' => array_map(static fn (array $document): array => self::objet($document), $documents),
            'entrees' => $entrees,
            'ids' => $ids,
        ];
    }

    /**
     * @param array<string, mixed> $parametres
     * @return array<string, mixed>
     */
    private function menuDossier(array $parametres, string $contexte): array
    {
        $dossier = $this->dossierExistant($parametres);
        $modifier = $this->capaciteDossier($dossier, 'modifier');
        $deposer = $this->capaciteDossier($dossier, 'deposer');
        $copiable = $this->permission('documents:modifier') && $this->capaciteDossier($dossier, 'lire')[0];
        $raisonCopie = $copiable ? '' : ($this->permission('documents:modifier')
            ? 'Droit « lire » requis sur ce dossier' : 'Permission « documents:modifier » requise');
        [$droitsHref, $raisonDroits] = $this->droitsLien($dossier, null);

        $entrees = [
            self::entree('ouvrir_dossier', 'Ouvrir', 'menu-contextuel-ouvrir-dossier', true, '',
                '/documents?dossier=' . rawurlencode($dossier)),
            self::entree('nouveau_dossier', 'Nouveau dossier', 'menu-contextuel-nouveau-dossier', $modifier[0], $modifier[1]),
            self::entree('importer_ici', 'Importer ici', 'menu-contextuel-importer-ici', $deposer[0], $deposer[1]),
            self::entree('renommer_dossier', 'Renommer', 'menu-contextuel-renommer-dossier', $modifier[0], $modifier[1]),
            self::entree('deplacer_dossier', 'Déplacer vers…', 'menu-contextuel-deplacer-dossier', $modifier[0], $modifier[1]),
            self::entree('copier_dossier', 'Copier vers…', 'menu-contextuel-copier-dossier', $copiable, $raisonCopie),
            self::entree('droits_dossier', 'Droits…', 'menu-contextuel-droits-dossier', $droitsHref !== null, $raisonDroits, $droitsHref ?? ''),
            self::entree('proprietes_dossier', 'Propriétés', 'menu-contextuel-proprietes-dossier'),
            self::entree('corbeille_dossier', 'Mettre à la corbeille', 'menu-contextuel-corbeille-dossier', $modifier[0], $modifier[1], '', true),
        ];

        return [
            'type' => 'dossier',
            'contexte' => $contexte,
            'titreMenu' => self::libelleDossier($dossier),
            'dossier' => $dossier,
            'objets' => [['chemin' => $dossier]],
            'entrees' => $entrees,
        ];
    }

    /**
     * @param array<string, mixed> $parametres
     * @return array<string, mixed>
     */
    private function menuFond(array $parametres, string $contexte): array
    {
        $dossier = $this->dossierExistant($parametres, true);
        $modifier = $this->capaciteDossier($dossier, 'modifier');
        $deposer = $this->capaciteDossier($dossier, 'deposer');
        $entrees = [
            self::entree('nouveau_dossier', 'Nouveau dossier', 'menu-contextuel-nouveau-dossier', $modifier[0], $modifier[1]),
            self::entree('importer', 'Importer', 'menu-contextuel-importer', $deposer[0], $deposer[1]),
            self::entree('coller', 'Coller', 'menu-contextuel-coller', $deposer[0], $deposer[1]),
            self::entree('actualiser', 'Actualiser', 'menu-contextuel-actualiser'),
        ];

        return [
            'type' => 'fond',
            'contexte' => $contexte,
            'titreMenu' => self::libelleDossier($dossier),
            'dossier' => $dossier,
            'objets' => [],
            'entrees' => $entrees,
        ];
    }

    /**
     * @param array<string, mixed> $parametres
     * @return array<string, mixed>
     */
    private function menuCorbeille(array $parametres, string $contexte): array
    {
        if (!$this->permission('application:administrer')) {
            throw new ErreurExplorateur(403, 'corbeille', 'la corbeille exige la permission « application:administrer »');
        }
        $documents = $this->documents(self::ids($parametres), true);
        $document = $documents[0];
        $id = (int) $document['id'];
        $titre = (string) ($document['titre'] ?? '');
        $entrees = [
            self::entree('restaurer', 'Restaurer', 'menu-contextuel-restaurer'),
            self::entree('proprietes', 'Propriétés', 'menu-contextuel-proprietes'),
            self::entree('copier_lien', 'Copier le lien', 'menu-contextuel-copier'),
        ];

        return [
            'type' => 'corbeille',
            'contexte' => $contexte,
            'titreMenu' => $titre,
            'dossier' => '',
            'objets' => [self::objet($document) + ['corbeille' => true]],
            'entrees' => $entrees,
        ];
    }

    /**
     * @param array<string, mixed> $parametres
     */
    private function dossierExistant(array $parametres, bool $racineAutorisee = false): string
    {
        $dossier = Chemin::normaliser($parametres['dossier'] ?? '');
        if ($dossier === '' && !$racineAutorisee) {
            throw new ErreurExplorateur(400, 'menu contextuel', 'dossier non désigné');
        }
        if (preg_match('~(^|/)\.~', $dossier) === 1) {
            throw new ErreurExplorateur(400, 'menu contextuel', 'chemin de dossier invalide');
        }
        $racine = rtrim(str_replace('\\', '/', (new \Ged\Socle\DepotFichiers($this->config))->racine()), '/');
        if (!is_dir($racine . ($dossier === '' ? '' : '/' . $dossier))) {
            throw new ErreurExplorateur(404, 'menu contextuel', 'dossier introuvable');
        }

        return $dossier;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function documents(array $ids, bool $corbeille): array
    {
        $placeholders = [];
        $params = [];
        foreach ($ids as $index => $id) {
            $nom = 'id_' . $index;
            $placeholders[] = ':' . $nom;
            $params[$nom] = $id;
        }
        if ($corbeille) {
            $sql = 'SELECT d.id, d.titre, d.nom, d.chemin_relatif, d.type, d.statut, d.mime, d.taille,'
                . ' d.empreinte, d.date_document, d.cree_le, d.maj_le, d.meta, d.supprime_le, d.supprime_par'
                . ' FROM documents d WHERE d.id IN (' . implode(', ', $placeholders) . ') AND d.supprime_le IS NOT NULL';
        } else {
            $portee = new Portee($this->pdo, $this->compte, $this->administrateur, $this->config);
            [$clauses, $porteeParams] = $portee->clauses('d');
            $params = $params + $porteeParams;
            $sql = 'SELECT d.id, d.titre, d.nom, d.chemin_relatif, d.type, d.statut, d.mime, d.taille,'
                . ' d.empreinte, d.date_document, d.cree_le, d.maj_le, d.meta, d.supprime_le, d.supprime_par'
                . ' FROM documents d WHERE d.id IN (' . implode(', ', $placeholders) . ') AND '
                . implode(' AND ', $clauses);
            Portee::verifier($sql);
        }
        $requete = $this->pdo->prepare($sql);
        $requete->execute($params);
        $parId = [];
        foreach ($requete->fetchAll() as $ligne) {
            if (is_array($ligne)) {
                $parId[(int) $ligne['id']] = $ligne;
            }
        }
        $documents = [];
        foreach ($ids as $id) {
            if (!isset($parId[$id])) {
                throw new ErreurExplorateur(404, 'menu contextuel', 'document introuvable');
            }
            $documents[] = $parId[$id];
        }
        if ($documents === []) {
            throw new ErreurExplorateur(404, 'menu contextuel', 'document introuvable');
        }

        return $documents;
    }

    /**
     * @param array<string, mixed> $parametres
     * @return list<int>
     */
    private static function ids(array $parametres): array
    {
        $brut = $parametres['ids'] ?? $parametres['id'] ?? '';
        if (is_array($brut)) {
            $valeurs = $brut;
        } else {
            $valeurs = explode(',', (string) $brut);
        }
        $ids = [];
        foreach ($valeurs as $valeur) {
            $id = (int) $valeur;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            throw new ErreurExplorateur(400, 'menu contextuel', 'aucun document désigné');
        }
        if (count($ids) > self::MAX_IDS) {
            throw new ErreurExplorateur(400, 'menu contextuel', 'trop de documents désignés (100 au plus)');
        }

        return $ids;
    }

    /** @return array{0:bool, 1:string} */
    private function capaciteModifierDocument(int $id, string $chemin): array
    {
        if (!$this->permission('documents:modifier')) {
            return [false, 'Permission « documents:modifier » requise'];
        }
        if ($this->compte === null || $this->administrateur) {
            return [true, ''];
        }
        try {
            $droits = new DroitsDossiers($this->pdo);
            $dossier = $droits->dossierPourChemin($chemin) ?? $droits->dossierPourDocument($id);
            if ($dossier !== null && $droits->autorise($this->compte, $dossier, 'modifier')) {
                return [true, ''];
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 menu contextuel] droits illisibles pour le document ' . $id . ' : ' . $e->getMessage());

            return [false, 'Droits du document illisibles (contrôle indisponible)'];
        }

        return [false, 'Droit « modifier » requis sur le dossier de ce document'];
    }

    /** @return array{0:bool, 1:string} */
    private function capaciteDossier(string $dossier, string $action): array
    {
        $permission = match ($action) {
            'modifier' => 'documents:modifier',
            'deposer' => 'documents:deposer',
            default => 'documents:lire',
        };
        if (!$this->permission($permission)) {
            return [false, 'Permission « ' . $permission . ' » requise'];
        }
        if ($this->compte === null || $this->administrateur) {
            return [true, ''];
        }
        try {
            $droits = new DroitsDossiers($this->pdo);
            $id = $droits->dossierPourChemin($dossier);
            if ($id !== null && $droits->autorise($this->compte, $id, $action)) {
                return [true, ''];
            }
        } catch (Throwable $e) {
            error_log('[GEDv2 menu contextuel] droits illisibles pour le dossier ' . $dossier . ' : ' . $e->getMessage());

            return [false, 'Droits du dossier illisibles (contrôle indisponible)'];
        }

        return [false, 'Droit « ' . $action . ' » requis sur ce dossier'];
    }

    /** @return array{0:?string, 1:string} */
    private function droitsLien(string $dossier, ?int $document): array
    {
        if (!$this->permission('dossiers:gerer') && !$this->administrateur) {
            return [null, 'Permission « dossiers:gerer » requise pour gérer les droits'];
        }
        if ($document === null && $dossier === '') {
            return [null, 'La racine Documents n’a pas de fiche de droits'];
        }
        try {
            $droits = new DroitsDossiers($this->pdo);
            $id = $document !== null ? $droits->dossierPourDocument($document) : $droits->dossierPourChemin($dossier);
        } catch (Throwable $e) {
            error_log('[GEDv2 menu contextuel] lien des droits indisponible : ' . $e->getMessage());

            return [null, 'Droits du dossier illisibles'];
        }
        if ($id === null) {
            return [null, 'Aucun dossier de droits pour cet objet'];
        }

        return ['/dossiers/' . $id . '/droits', ''];
    }

    /**
     * @param array<string, mixed> $document
     * @return array{libelle:string, lien:string, agent_appaire:bool}|null
     */
    private function edition(array $document): ?array
    {
        $id = (int) ($document['id'] ?? 0);
        $nom = (string) ($document['nom'] ?? '');
        if ($id < 1 || $nom === '' || !\Ged\Edition\Formats::editable($nom)) {
            return null;
        }
        if (!\Ged\Edition\Droits::peutModifier($this->config, $this->compte, $this->permissions, $id)) {
            return null;
        }
        $agentAppaire = false;
        try {
            $agent = new \Ged\Edition\AgentPoste($this->config, new \Ged\Jonctions\Jetons(Base::pdo($this->config)));
            $agentAppaire = $this->auteur !== '' && $this->auteur !== 'inconnu'
                && $agent->appaire($this->compte, $this->auteur);
        } catch (Throwable $e) {
            error_log('[GEDv2 menu contextuel] agent local indisponible : ' . $e->getMessage());
        }

        return [
            'libelle' => \Ged\Edition\Formats::libelle($nom),
            'lien' => \Ged\Edition\Pieces::lien($id),
            'agent_appaire' => $agentAppaire,
        ];
    }

    private function permission(string $code): bool
    {
        return in_array('*', $this->permissions, true) || in_array($code, $this->permissions, true);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private static function objet(array $document): array
    {
        $chemin = trim(str_replace('\\', '/', (string) ($document['chemin_relatif'] ?? '')), '/');
        $dossier = str_contains($chemin, '/') ? substr($chemin, 0, (int) strrpos($chemin, '/')) : '';

        return [
            'id' => (int) ($document['id'] ?? 0),
            'titre' => (string) ($document['titre'] ?? ''),
            'chemin' => $chemin,
            'dossier' => $dossier,
        ];
    }

    private static function libelleDossier(string $dossier): string
    {
        if ($dossier === '') {
            return 'Documents';
        }

        return ucfirst(str_replace('_', ' ', (string) basename($dossier)));
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function entree(
        string $code,
        string $libelle,
        string $testid,
        bool $actif = true,
        string $raison = '',
        string $href = '',
        bool $danger = false,
        array $extra = [],
    ): array {
        return $extra + [
            'code' => $code,
            'libelle' => $libelle,
            'testid' => $testid,
            'actif' => $actif,
            'raison' => $raison,
            'href' => $href,
            'danger' => $danger,
        ];
    }
}
