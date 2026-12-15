<?php

declare(strict_types=1);

namespace Ged\Ui;

/**
 * Table UNIQUE des libellés français des clés internes (recette rc1).
 *
 * Une clé technique (mode d'affichage, colonne, opérateur de workflow, action, état, permission) ne
 * doit jamais atteindre un texte visible : les gabarits passent par le filtre Twig `libelle`, qui
 * renvoie toujours une formulation française. Une clé inconnue est humanisée (séparateurs remplacés,
 * première lettre en capitale) — jamais recopiée telle quelle.
 */
final class Libelles
{
    /** Clés → libellés français. Une même clé garde le même mot partout (table unique). */
    private const TABLE = [
        // Modes d'affichage (Paperless : display_mode).
        'table' => 'Tableau', 'small_cards' => 'Petites cartes', 'large_cards' => 'Grandes cartes',
        // Colonnes affichées et tris (Paperless : display_fields).
        'title' => 'Titre', 'title_custom' => 'Titre personnalisé',
        'created' => 'Date du document', 'added' => 'Date d’ajout', 'modified' => 'Date de modification',
        'asn' => 'Numéro d’archive', 'correspondent' => 'Émetteur', 'document_type' => 'Type de document',
        'tags' => 'Étiquettes', 'storage_path' => 'Dossier de stockage', 'owner' => 'Propriétaire',
        'notes' => 'Notes', 'shared' => 'Partagé', 'page_count' => 'Nombre de pages',
        'custom_fields' => 'Champs personnalisés',
        // Champs de condition des workflows.
        'type' => 'Type de document', 'emetteur' => 'Émetteur', 'montant' => 'Montant', 'date' => 'Date',
        'etiquette' => 'Étiquette', 'etiquettes' => 'Étiquettes (liste)', 'texte' => 'Texte extrait',
        'delai_echeance_jours' => 'Délai d’échéance (jours)',
        // Opérateurs de condition.
        'egal' => 'est égal à', 'different' => 'est différent de', 'contient' => 'contient',
        'superieur' => 'est supérieur à', 'superieur_ou_egal' => 'est supérieur ou égal à',
        'inferieur' => 'est inférieur à', 'inferieur_ou_egal' => 'est inférieur ou égal à',
        'dans' => 'fait partie de', 'non_vide' => 'n’est pas vide',
        // Actions des workflows.
        'poser' => 'Poser un champ', 'etiqueter' => 'Étiqueter', 'notifier' => 'Notifier',
        'appeler_jonction' => 'Appeler une jonction', 'demander_validation' => 'Demander une validation',
        'assigner' => 'Assigner',
        // États du fonds et des circuits.
        'recu' => 'Reçu', 'decoupe' => 'Découpe en cours', 'pret' => 'Prêt',
        'a_controler' => 'À contrôler', 'a_valider' => 'À valider', 'valide' => 'Validé',
        'a_renouveler' => 'À renouveler', 'archive' => 'Archivé',
        // Gabarits de workflow installables (recette rc1 : le chip ne montre pas la clé interne).
        'facture_a_seuil' => 'Facture à seuil', 'contrat_a_echeance' => 'Contrat à échéance',
        // Déclencheurs et actions du moteur de workflows (écran d'administration).
        'consommation' => 'Consommation', 'document_ajoute' => 'Document ajouté',
        'document_mis_a_jour' => 'Document mis à jour', 'planifie' => 'Planifié',
        'affectation' => 'Affectation', 'retrait' => 'Retrait', 'courriel' => 'Courriel',
        'webhook' => 'Webhook', 'suppression' => 'Suppression',
        // Langues proposées dans les réglages.
        'fr' => 'Français', 'en' => 'Anglais', 'de' => 'Allemand', 'it' => 'Italien',
        // Permissions courantes (l'écran « Mes permissions » les liste).
        '*' => 'Tous les droits',
        'documents:lire' => 'Lire les documents', 'documents:traiter' => 'Traiter les documents',
        'documents:modifier' => 'Modifier les documents', 'documents:supprimer' => 'Mettre en corbeille',
        'application:administrer' => 'Administrer l’application', 'workflow.gerer' => 'Gérer les workflows',
        // Actions et clés de contexte du journal d'audit (NDJSON).
        'changement_role' => 'Changement de rôle', 'modification_masse' => 'Modification en masse',
        'partage_externe_cree' => 'Partage externe créé', 'partage_externe_acces' => 'Accès à un partage externe',
        'partage_interne_cree' => 'Partage interne créé', 'partage_revoque' => 'Partage révoqué',
        'arret_heritage' => 'Héritage interrompu', 'retablir_heritage' => 'Héritage rétabli',
        'changement_metadonnees' => 'Métadonnées modifiées', 'document_purge' => 'Document purgé',
        'validation_exception' => 'Exception validée', 'verification_acces' => 'Vérification des accès',
        'instantane_cree' => 'Instantané créé',
        'Instantane cree' => 'Instantané créé', 'retention_instantanes' => 'Conservation des instantanés',
        'refus' => 'Refus', 'connexion' => 'Connexion', 'echec_connexion' => 'Échec de connexion',
        'connexion_secours' => 'Connexion en mode secours', 'mode_secours' => 'Mode secours',
        'mode' => 'Mode', 'deconnexion' => 'Déconnexion',
        // Recette rc2 : les actions du journal d'audit s'écrivent en français accentué, pas en clé.
        'depot_document' => 'Dépôt du document', 'version_creee' => 'Version créée',
        'classement_document' => 'Classement du document', 'changement_droit' => 'Changement de droit',
        'note_ajoutee' => 'Note ajoutée', 'note_modifiee' => 'Note modifiée', 'note_retiree' => 'Note retirée',
        'lien_ajoute' => 'Lien ajouté', 'lien_retire' => 'Lien retiré',
        'document' => 'Document', 'action' => 'Action',
        'methode' => 'Méthode', 'chemin' => 'Chemin', 'cause' => 'Cause', 'role' => 'Rôle',
        'compte' => 'Compte', 'utilisateur' => 'Utilisateur', 'adresse' => 'Adresse', 'dossier' => 'Dossier',
        'objet' => 'Objet', 'titre' => 'Titre', 'source' => 'Source', 'version' => 'Version',
        'ip' => 'Adresse IP', 'nom' => 'Nom',
        'actif' => 'Actif', 'ancien_chemin' => 'Ancien chemin', 'nouveau_chemin' => 'Nouveau chemin',
    ];

    /** Codes de statut du fonds (jamais affichés bruts). */
    public const STATUTS = [
        'recu', 'decoupe', 'pret', 'a_controler', 'a_valider', 'valide', 'a_renouveler', 'archive',
        'brouillon', 'classe_auto', 'supprime',
    ];

    /**
     * Libellé d'un statut du fonds. Une valeur vide se dit « — » ; un code inconnu est humanisé
     * par la table unique (jamais recopié tel quel).
     */
    public static function statut(?string $code): string
    {
        $code = trim((string) $code);

        return $code === '' ? '—' : self::pour($code);
    }

    public static function pour(?string $cle): string
    {
        $cle = trim((string) $cle);
        if ($cle === '') {
            return '';
        }
        if (isset(self::TABLE[$cle])) {
            return self::TABLE[$cle];
        }
        // Une transition de circuit est nommée par son geste, jamais par sa permission.
        $prefixe = 'workflow.transition.';
        if (str_starts_with($cle, $prefixe)) {
            return ucfirst(str_replace('_', ' ', substr($cle, strlen($prefixe))));
        }

        return ucfirst(str_replace(['_', ':', '.'], ' ', $cle));
    }

    /**
     * Traduit la clé qui OUVRE une phrase composée (« document_ajoute — Filtre : *facture* »)
     * sans toucher au reste : les résumés d'administration gardent leur détail lisible.
     */
    public static function pourPhrase(?string $phrase): string
    {
        $phrase = trim((string) $phrase);
        if ($phrase === '') {
            return '';
        }
        $parties = explode(' — ', $phrase, 2);
        $libelle = self::pour($parties[0]);

        return isset($parties[1]) ? $libelle . ' — ' . $parties[1] : $libelle;
    }
}
