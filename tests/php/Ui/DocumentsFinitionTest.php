<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;

/**
 * Oracles d'écran de la finition visuelle du 05.12 (verdict v5) : chaque écart corrigé sur Documents
 * et sur le cadre commun est vérifié sur le HTML RENDU, jamais sur une intention de code.
 *
 * - en-tête : « Nouveau » sans flèche de menu, proportions de la maquette ;
 * - menu : Administration dépliée et « Mes réglages » en pied (Rail.dc.html, lot v5-calque) ;
 * - Bibliothèque : un seul titre avec son « + », plus de sous-titre « Dossiers » ;
 * - volet de droite : onglet « Aperçu » par défaut et bouton « Page 1 / N » ;
 * - barre de commandes : recherche et colonnes déplacées dans le volet Filtrer, pas retirées ;
 * - liste : colonnes Montant CHF / Statut et « N° · titre » du profil Facture.
 */
final class DocumentsFinitionTest extends TestCase
{
    private function rendreDocuments(): string
    {
        $vue = new Vue(dirname(__DIR__, 3) . '/templates', null, true);
        // Contexte d'un administrateur complet : la section Administration existe alors dans le rail.
        $vue->definirContexteRail(null, true, ['*']);

        return $vue->html('explorateur.twig', [
            'ecran' => 'explorateur',
            'csrf' => 'jeton-synthetique',
            'vues' => [],
            'types' => [],
            'masse' => null,
            'vue_filtres' => [
                'type' => '', 'emetteur' => '', 'de' => '', 'a' => '', 'etiquette' => '',
                'champ_cle' => '', 'champ_op' => '', 'champ_valeur' => '',
            ],
            'dossier_initial' => '',
            'vue_id' => 0,
            'affichage_initial' => 'liste',
            'doc_initial' => 0,
            'initial_json' => 'null',
        ]);
    }

    /** Écart : « Ajouter dans l'en-tête le bouton Nouveau sans flèche de menu ». */
    public function testLeNouveauDeLEnteNeteNaPasDeFlecheDeMenu(): void
    {
        $html = $this->rendreDocuments();

        self::assertStringContainsString('d="M7 2v10M2 7h10"', $html);
        self::assertStringContainsString('d="M4 13V8a5 5 0 0110 0v5l1.5 1.5h-13zM7.5 16h3"', $html);

        self::assertMatchesRegularExpression(
            '/<button[^>]*data-testid="depot-global-nouveau"[^>]*>/',
            $html,
            'le bouton Nouveau de l’en-tête existe',
        );
        self::assertMatchesRegularExpression(
            '/<button(?![^>]*dropdown-toggle)[^>]*data-testid="depot-global-nouveau"/',
            $html,
            'aucune flèche dropdown-toggle sur le bouton de l’en-tête',
        );
        self::assertStringContainsString('Nouveau</button>', $html);
    }

    /**
     * v5-calque remplace l'ancien attendu tiré de Main par le composant Rail commun.
     * Tous les liens restent vérifiés, ainsi que les deux accès aux réglages.
     */
    public function testAdministrationEstDeplieeEtMesReglagesRestentEnPiedDuMenu(): void
    {
        $html = $this->rendreDocuments();

        self::assertStringContainsString('<details class="rail-admin" open>', $html);
        self::assertStringContainsString('data-testid="menu-administration"', $html);
        self::assertMatchesRegularExpression('/<summary[^>]*menu-administration[^>]*>\s*<span>Administration<\/span>/', $html);
        self::assertMatchesRegularExpression('/<div class="bas">\s*<a href="\/reglages" data-testid="menu-reglages"/s', $html);
        self::assertStringContainsString('data-testid="avatar-reglages"', $html, 'l’accès depuis le compte reste disponible');
        foreach (['menu-metadonnees', 'menu-comptes', 'menu-journaux', 'menu-application'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $html, $testid . ' reste atteignable');
        }
    }

    /**
     * Écart : « Accueil » et « À traiter » partageaient l'icône tiroir ; la maquette met une maison
     * pour « Accueil ». Le déplacement de « Mes réglages » (pied de rail → menu du compte) est
     * vérifié ici dans le HTML rendu : la fonction existe toujours, elle a seulement changé d'endroit.
     */
    public function testLAccueilPorteUneMaisonEtMesReglagesViventDansLeMenuDuCompte(): void
    {
        $html = $this->rendreDocuments();

        self::assertMatchesRegularExpression(
            '/<a[^>]*data-testid="menu-tableau-de-bord"[^>]*>.*?<path d="M3 8l6-5 6 5v7H3zM7 15v-4h4v4"\/>/s',
            $html,
            '« Accueil » porte l’icône maison de la maquette',
        );
        self::assertMatchesRegularExpression(
            '/<a[^>]*data-testid="menu-a-traiter"[^>]*>.*?<path d="M2 10l2-6h10l2 6v5H2zM2 10h4l1 2h4l1-2h4"/s',
            $html,
            '« À traiter » garde l’icône tiroir, distincte de la maison',
        );
        self::assertStringContainsString(
            'data-testid="avatar-reglages"',
            $html,
            '« Mes réglages » est déplacé dans le menu du compte, pas retiré du produit',
        );
    }

    /** Écart : « Le titre de section est Bibliothèque avec +, plus de libellé Dossiers ». */
    public function testLaBibliothequeNaQuUnTitreAvecSonBoutonPlus(): void
    {
        $html = $this->rendreDocuments();

        self::assertStringContainsString('class="arbre-titre"', $html);
        self::assertMatchesRegularExpression('/<span class="titre-section">Bibliothèque<\/span>/', $html);
        self::assertStringContainsString('data-testid="arbre-nouveau-dossier"', $html);
        self::assertStringNotContainsString('class="arbre-tete"', $html, 'le sous-en-tête Dossiers est retiré');
    }

    /** Écart : « Le volet de droite s'ouvre sur Aperçu, avec Page 1 / N ». */
    public function testLeVoletDOuvreSurApercuEtPorteLeNumeroDePage(): void
    {
        $html = $this->rendreDocuments();

        self::assertMatchesRegularExpression(
            '/id="details-tab-apercu"[^>]*class="nav-link active"|class="nav-link active"[^>]*id="details-tab-apercu"/',
            $html,
        );
        self::assertStringContainsString('data-testid="details-onglet-apercu"', $html);
        self::assertStringContainsString('aria-selected="true"', $html);
        self::assertStringContainsString('data-testid="apercu-page"', $html);
        self::assertMatchesRegularExpression('/data-testid="apercu-page"[^>]*>Page 1 \/ 1</', $html);
        self::assertStringContainsString('Ouvrir en plein écran', $html);
    }

    /**
     * Écart : « Retirer de la barre de commandes le champ Rechercher, le bouton colonnes et le
     * libellé Filtrer ». Rien n'est supprimé du produit : la recherche et les colonnes vivent dans
     * le volet Filtrer, la barre porte des icônes.
     */
    public function testLaBarreDeCommandesEstReduiteMaisGardelesFonctions(): void
    {
        $html = $this->rendreDocuments();

        $debut = (int) strpos($html, 'data-testid="barre-commandes"');
        $fin = (int) strpos($html, 'data-testid="barre-selection"', $debut);
        $barre = substr($html, $debut, $fin > $debut ? $fin - $debut : null);

        foreach (['documents-nouveau', 'documents-importer', 'documents-vue-liste', 'documents-vue-vignettes',
            'documents-filtrer', 'documents-info', 'documents-plus'] as $testid) {
            self::assertStringContainsString('data-testid="' . $testid . '"', $barre, $testid . ' reste dans la barre');
        }
        self::assertStringNotContainsString('explorateur-recherche', $barre, 'la recherche quitte la barre');
        self::assertStringNotContainsString('action-colonnes', $barre, 'les colonnes quittent la barre');
        self::assertStringNotContainsString('>Filtrer</button>', $barre, 'Filtrer devient une icône');
        self::assertStringContainsString('aria-label="Filtrer"', $barre);

        // Les deux fonctions restent dans le volet Filtrer, avec leurs data-testid d'origine.
        $filtres = substr($html, (int) strpos($html, 'data-testid="documents-filtres"'));
        self::assertStringContainsString('data-testid="explorateur-recherche"', $filtres);
        self::assertStringContainsString('data-testid="action-colonnes"', $filtres);
    }

    /** Écart : colonnes de la maquette Facture, Montant CHF et Statut présents dans la liste. */
    public function testLaListeExposeLesColonnesMontantStatutEtNumero(): void
    {
        $html = $this->rendreDocuments();

        self::assertMatchesRegularExpression('/<th[^>]*data-colonne="emetteur"[^>]*>Émetteur</', $html);
        self::assertMatchesRegularExpression('/<th[^>]*data-colonne="titre"[^>]*>Nom</', $html);
        self::assertMatchesRegularExpression('/<th[^>]*data-colonne="montant"[^>]*>Montant CHF</', $html);
        self::assertMatchesRegularExpression('/<th[^>]*data-colonne="statut"[^>]*>Statut</', $html);
        self::assertStringContainsString('data-colonne="date"', $html);
        // Le profil Facture réordonne ces colonnes côté navigateur ; le module qui le fait est chargé.
        self::assertStringContainsString('/assets/js/documents/documents.js', $html);
    }
}
