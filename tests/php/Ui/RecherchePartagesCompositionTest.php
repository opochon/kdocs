<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;

/**
 * Composition SharePoint / M-Files des écrans Recherche et Partagés (lot v5-finition).
 *
 * Chaque écart du verdict visuel a son oracle de rendu : barre large avec compteur, puces
 * horizontales, résultats riches avec miniature et extrait surligné, aperçu à occurrences ;
 * onglets de partages, barre de commandes, tableau avec avatars et expiration proche.
 */
final class RecherchePartagesCompositionTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
    }

    public function testLaRechercheAligneBarreLargePucesEtResultatsRiches(): void
    {
        $html = $this->rendreRecherche();

        self::assertStringContainsString('class="recherche-barre"', $html, 'barre de recherche large de la maquette');
        self::assertStringContainsString('class="input-group"', $html, 'champ et loupe sur la même ligne');
        self::assertStringContainsString('data-testid="recherche-champ"', $html);
        self::assertStringContainsString('data-testid="action-rechercher"', $html);
        self::assertStringNotContainsString('>Rechercher</button>', $html, 'plus de bouton bleu plein sous la barre');
        self::assertStringContainsString('2 résultats · 0,04 s', $html, 'compteur à droite du champ');
        self::assertStringNotContainsString('volet-filtres', $html, 'le panneau vertical Filtrer est supprimé');
        self::assertStringContainsString('class="recherche-filtres"', $html);
        self::assertStringContainsString('data-testid="filtres"', $html);
        foreach (['Type : Contrat', 'Émetteur ▾', 'Date ▾', 'Dossier ▾', 'Étiquettes ▾', 'Statut ▾', 'Trier :', 'Enregistrer la recherche'] as $libelle) {
            self::assertStringContainsString($libelle, $html, "puce ou commande attendue : $libelle");
        }
        self::assertStringNotContainsString('resultat-tete', $html, 'la ligne de métadonnées remplace l’ancienne tête');
        self::assertStringContainsString('class="resultat-miniature ton-1"', $html);
        self::assertStringContainsString('class="resultat-meta"', $html);
        self::assertStringContainsString('Contrat', $html);
        self::assertStringContainsString('Atelier Fictif SA', $html);
        self::assertStringContainsString('01.10.2026', $html);
        self::assertStringContainsString('data-testid="recherche-chemin-42"', $html);
        self::assertStringContainsString('<mark>maintenance</mark>', $html);
        self::assertStringContainsString('data-testid="menu-resultat-42"', $html);
        self::assertStringContainsString('data-apercu-modele="42"', $html);
        self::assertStringContainsString('data-testid="details-recherche-occurrences"', $html);
        self::assertStringContainsString('data-testid="details-recherche-telecharger"', $html);
        self::assertStringContainsString('resultat-apercu', $html, 'le premier résultat est prévisualisé');
    }

    public function testLaRechercheVideGardeUneAstuceDuneLigneSansLeBlocDAide(): void
    {
        $donnees = $this->donneesRecherche();
        $donnees['q'] = '';
        $donnees['filtres_actifs'] = false;
        $donnees['resultats'] = [];
        $donnees['total'] = 0;
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/recherche.twig', $donnees);

        self::assertStringContainsString('data-testid="recherche-aide"', $html, 'une astuce d’une ligne remplace le bloc');
        self::assertStringNotContainsString('Comment chercher', $html, 'le bloc d’aide en carte est supprimé');
        self::assertStringNotContainsString('data-testid="recherche-exemples"', $html, 'plus de puces d’exemples');
        self::assertStringNotContainsString('data-testid="recherche-vide"', $html, 'une recherche vide n’est pas un échec');
    }

    public function testLaCaseEtLesColonnesRestentDansLeDomSansEtreVisibles(): void
    {
        $html = $this->rendreRecherche();

        self::assertStringContainsString('data-testid="coche-resultat-42"', $html, 'le testid de sélection est conservé');
        self::assertMatchesRegularExpression('/<label class="resultat-case" hidden>/', $html, 'la case n’est plus visible');
        self::assertStringContainsString('data-testid="action-colonnes"', $html, 'le choix des colonnes reste disponible');
        self::assertStringContainsString('class="recherche-colonnes-masque" hidden', $html, 'mais hors de la composition visible');
    }

    public function testLaLigneSelectionneeEstBleuClairAvecLiseréBleuAGauche(): void
    {
        $css = (string) file_get_contents($this->racine . '/public/assets/css/fluent-ged.css');

        // Maquette Recherche : fond bleu clair Fluent (--colorBrandBackground2, #ebf3fc) et liseré
        // de marque à gauche. Le gris neutre des listes ne convient pas à la ligne prévisualisée.
        self::assertMatchesRegularExpression(
            '/\.resultat\[aria-selected="true"\][^{]*\{[^}]*background:\s*var\(--colorBrandBackground2\)/s',
            $css,
            'la ligne sélectionnée porte le fond bleu clair de la maquette'
        );
        self::assertMatchesRegularExpression(
            '/\.resultat\[aria-selected="true"\][^{]*\{[^}]*box-shadow:\s*inset 3px 0 0 var\(--colorBrandStroke1\)/s',
            $css,
            'la ligne sélectionnée garde son liseré bleu à gauche'
        );
    }

    public function testLaPreparationDesEcransEcritDansLeCorpusDeTest(): void
    {
        // Sans STORAGE_ROOT imposé, le script calculait son fonds sur le corpus de test mais
        // `DepotFichiers` écrivait dans `storage/documents` : les partages semés n'étaient pas
        // indexés et l'écran Recherche restait vide. Le seed doit épingler le même fonds que le serveur.
        $script = (string) file_get_contents($this->racine . '/tests/e2e/preparer-ecrans.php');

        self::assertStringContainsString(
            "putenv('STORAGE_ROOT=tests/corpus/apercu/documents')",
            $script,
            'la préparation des écrans écrit dans le corpus de test, pas dans storage/documents'
        );
    }

    public function testPartagesAfficheOngletsBarreEtTableauAuModeleSharePoint(): void
    {
        $html = $this->rendrePartages();

        self::assertStringContainsString('<h1>Partagés</h1>', $html);
        self::assertStringNotContainsString('Partagés avec moi</h1>', $html);
        self::assertStringNotContainsString('Les documents signalés restent soumis aux droits', $html, 'sous-titre supprimé');
        foreach (['Avec moi (6)', 'Par moi (4)', 'Liens publics (2)'] as $onglet) {
            self::assertStringContainsString($onglet, $html);
        }
        self::assertStringContainsString('nav-link active', $html, 'un onglet actif souligné');
        foreach (['Ouvrir', 'Télécharger', 'Ajouter à Mon espace', 'Masquer', 'Filtrer : tous les partageurs'] as $commande) {
            self::assertStringContainsString($commande, $html, "commande attendue : $commande");
        }
        self::assertStringContainsString('class="table table-largeurs-auto table-partages"', $html);
        self::assertStringContainsString('class="avatar-initiales ton-1"', $html);
        self::assertStringContainsString('CE', $html);
        self::assertStringContainsString('Camille Exemple', $html);
        self::assertStringContainsString('Partages › Demo › Contrat_de_bail.pdf', $html);
        self::assertStringContainsString('dans 3 jours', $html);
        self::assertStringContainsString('class="col-expire expire-proche"', $html, 'l’échéance proche est colorée');
        self::assertStringContainsString('data-testid="menu-partage-13"', $html, 'menu « … » de ligne');
        self::assertStringContainsString('data-testid="partage-document-1094"', $html, 'le lien document est conservé');
        self::assertStringContainsString('data-testid="partages-liste"', $html);
    }

    public function testLEtatVideDesPartagesTientSurUneLigneCentree(): void
    {
        $html = $this->rendrePartages(lignes: []);

        self::assertStringContainsString('data-testid="partages-vide"', $html);
        self::assertStringContainsString('colspan="7"', $html);
        self::assertStringContainsString('Aucun élément partagé dans cet onglet', $html);
        self::assertStringNotContainsString('Aucun document partagé avec vous.</li>', $html);
    }

    /** @return array<string, mixed> */
    private function donneesRecherche(): array
    {
        return [
            'ecran' => 'recherche', 'q' => 'maintenance', 'total' => 2, 'duree' => '0,04', 'mode' => 'fulltext',
            'erreur' => null, 'filtres_actifs' => true, 'types_filtre' => ['Contrat', 'Courrier'], 'csrf' => 'jeton',
            'semblable' => null, 'semblables_actifs' => false,
            'filtres' => ['type' => 'Contrat', 'emetteur' => null, 'date_debut' => null, 'date_fin' => null,
                'montant_min' => null, 'montant_max' => null, 'dossier' => null, 'etiquette' => null, 'statut' => null],
            'resultats' => [[
                'id' => 42, 'titre' => 'Contrat de maintenance 2027', 'type' => 'Contrat',
                'emetteur' => 'Atelier Fictif SA', 'date' => '2026-10-01', 'montant' => null, 'chemin' => '2026/Contrat/contrat.pdf',
                'titre_segments' => [['t' => 'Contrat de ', 'hit' => false], ['t' => 'maintenance', 'hit' => true]],
                'extraits' => [[['t' => 'Le contrat de ', 'hit' => false], ['t' => 'maintenance', 'hit' => true], ['t' => ' court.', 'hit' => false]]],
                'pertinence' => 4.0, 'occurrences' => 2,
            ], [
                'id' => 43, 'titre' => 'Courrier de maintenance', 'type' => 'Courrier',
                'emetteur' => 'Commune Fictive', 'date' => '2026-09-01', 'montant' => null, 'chemin' => '2026/Courrier/courrier.pdf',
                'titre_segments' => [['t' => 'Courrier de ', 'hit' => false], ['t' => 'maintenance', 'hit' => true]],
                'extraits' => [], 'pertinence' => 2.0, 'occurrences' => 1,
            ]],
        ];
    }

    private function rendreRecherche(): string
    {
        return (new Vue($this->racine . '/templates'))->html('ecrans/recherche.twig', $this->donneesRecherche());
    }

    /** @param list<array<string, mixed>>|null $lignes */
    private function rendrePartages(?array $lignes = null): string
    {
        $lignes ??= [[
            'id' => 13, 'document' => 1094, 'titre' => 'Comptes annuels 2025',
            'chemin' => 'Partages/Demo/Comptes_annuels.pdf', 'sous_titre' => 'Partages › Demo › Comptes_annuels.pdf',
            'est_dossier' => false, 'auteur' => 'Camille Exemple', 'affiche' => 'Camille Exemple', 'initiales' => 'CE',
            'cree_le' => '2026-12-02 09:15:00', 'droit' => 'Lecture', 'expire' => 'dans 3 jours', 'expire_proche' => true,
        ], [
            'id' => 14, 'document' => 1094, 'titre' => 'Contrat de bail — locaux',
            'chemin' => 'Partages/Demo/Contrat_de_bail.pdf', 'sous_titre' => 'Partages › Demo › Contrat_de_bail.pdf',
            'est_dossier' => false, 'auteur' => 'Direction Fictive', 'affiche' => 'Direction Fictive', 'initiales' => 'DF',
            'cree_le' => '2026-11-28 14:20:00', 'droit' => 'Lecture', 'expire' => '31.12.2026', 'expire_proche' => false,
        ]];

        return (new Vue($this->racine . '/templates'))->html('ecrans/partages-avec-moi.twig', [
            'ecran' => 'partages', 'onglet' => 'avec-moi',
            'compteurs' => ['avec-moi' => 6, 'par-moi' => 4, 'liens-publics' => 2],
            'partageurs' => ['Camille Exemple', 'Direction Fictive'], 'filtre_partageur' => '',
            'erreur' => null, 'csrf' => 'jeton', 'lignes' => $lignes,
        ]);
    }
}
