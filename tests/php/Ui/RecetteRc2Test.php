<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Base;
use Ged\Config;
use Ged\Ingestion\Executant;
use Ged\Ui\Application;
use Ged\Ui\Reglages;
use Ged\Ui\TableauDeBord;
use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;

/**
 * Oracles des finitions de la recette K-GED 0.7.0-rc2 (02-12-2026), points 2 et suivants.
 * Chaque défaut constaté à l'écran a son test, rendu par les VRAIS gabarits ; base gedv2_test,
 * corpus synthétique, aucune donnée réelle.
 */
final class RecetteRc2Test extends TestCase
{
    private string $racine;
    private string $travailAvant;
    private string $pythonAvant;
    private string $empreinte;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
        $avant = getenv('INGESTION_TRAVAIL');
        $this->travailAvant = $avant === false ? '' : $avant;
        $travail = sys_get_temp_dir() . '/gedv2-rc2-travail-' . bin2hex(random_bytes(4));
        mkdir($travail, 0775, true);
        putenv('INGESTION_TRAVAIL=' . $travail);
        $this->travailAvant = $this->travailAvant . '|' . $travail;
        // L'écran Application sonde l'éditeur PDF par un processus Python : on le rend absent pour
        // que l'oracle de source reste unitaire et rapide (le diagnostic réel a ses propres tests).
        $python = getenv('CMD4_PYTHON');
        $this->pythonAvant = $python === false ? '' : $python;
        putenv('CMD4_PYTHON=python-inexistant-rc2');

        $config = new Config($this->racine);
        $pdo = Base::pdo($config);
        \Ged\Ingestion\Schema::installer($pdo);
        $this->empreinte = hash('sha256', 'rc2-' . bin2hex(random_bytes(6)));
        $pdo->prepare("INSERT INTO ingestion_travaux (empreinte, source, nom_origine, chemin, etat) VALUES (?, 'test', 'rc2-attente.txt', ?, 'recu')")
            ->execute([$this->empreinte, $travail . '/rc2-attente.txt']);
    }

    protected function tearDown(): void
    {
        $config = new Config($this->racine);
        Base::pdo($config)->prepare('DELETE FROM ingestion_travaux WHERE empreinte = ?')->execute([$this->empreinte]);
        [$ancien, $cree] = array_pad(explode('|', $this->travailAvant, 2), 2, '');
        $ancien === '' ? putenv('INGESTION_TRAVAIL') : putenv('INGESTION_TRAVAIL=' . $ancien);
        if ($cree !== '' && is_dir($cree)) {
            @rmdir($cree);
        }
        $this->pythonAvant === '' ? putenv('CMD4_PYTHON') : putenv('CMD4_PYTHON=' . $this->pythonAvant);
    }

    private function vue(bool $administrateur): string
    {
        $vue = new Vue($this->racine . '/templates');
        $vue->definirContexteRail(null, $administrateur, $administrateur ? ['*'] : ['documents:lire']);

        return $vue->html('ecrans/corbeille.twig', ['ecran' => 'corbeille', 'documents' => [], 'csrf' => '']);
    }

    public function testLeBandeauDIngestionNEstVisibleQuePourUnAdministrateurEtSansCommandeTechnique(): void
    {
        $lecteur = $this->vue(false);
        self::assertStringNotContainsString('data-testid="alerte-ingestion"', $lecteur,
            'un lecteur ne voit pas l’état technique de l’exécutant');

        $admin = $this->vue(true);
        self::assertStringContainsString('data-testid="alerte-ingestion"', $admin,
            'l’administrateur voit l’alerte quand des documents attendent');
        self::assertStringContainsString('data-testid="alerte-ingestion-suivi"', $admin, 'le lien de suivi est présent');
        self::assertStringContainsString('Suivi des traitements', $admin);
        self::assertStringNotContainsString('tools/', $admin, 'aucune commande technique dans le bandeau');
        self::assertStringNotContainsString('php ', $admin, 'aucune commande technique dans le bandeau');
    }

    public function testApplicationEtBandeauPartagentLaMemeSourceExecutant(): void
    {
        $config = new Config($this->racine);
        $attendu = Executant::depuisConfig($config)->etat(Executant::enAttente(Base::pdo($config)));
        $donnees = Application::depuisRacine($this->racine)->donnees();

        self::assertSame($attendu['message'], $donnees['ingestion']['executant']['message'],
            'l’écran Application et le bandeau lisent la même trace d’exécutant');
        self::assertSame($attendu['niveau'], $donnees['ingestion']['executant']['niveau']);
    }

    public function testLesCasesDesColonnesAfficheesSontAligneesSurLeurLibelle(): void
    {
        $donnees = Reglages::depuisRacine($this->racine)->donnees('olivia', 'reglages-generaux', ['*']);
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/reglages.twig',
            $donnees + ['ecran' => 'reglages', 'csrf' => 'jeton']);

        self::assertStringContainsString('<div class="cases">', $html, 'les cases vivent dans une grille dédiée');
        self::assertMatchesRegularExpression(
            '/<label class="case"><input type="checkbox"[^>]*data-testid="reglage-colonne-title"><span>Titre<\/span><\/label>/',
            $html,
            'chaque case porte son libellé dans le même bloc, sans retour à la ligne',
        );

        $css = (string) file_get_contents($this->racine . '/public/assets/css/ged.css');
        self::assertMatchesRegularExpression('/\.champ label\.case\s*\{[^}]*display:\s*flex/s', $css,
            'la case et son libellé sont sur une même ligne');
        self::assertMatchesRegularExpression(
            '/\.champ label\.case input\[type="checkbox"\][^{]*\{[^}]*width:\s*16px/s',
            $css,
            'la case garde sa taille naturelle (16 px), pas la largeur d’un champ texte',
        );
    }

    public function testLeTableauDeBordRendLaLigneCliquableSansRepeterOuvrirLaFiche(): void
    {
        $config = new Config($this->racine);
        $pdo = Base::pdo($config);
        \Ged\Socle\Schema::installer($pdo);
        $jeton = bin2hex(random_bytes(4));
        $chemin = 'rc2/' . $jeton . '/Pièce_007.pdf';
        $pdo->prepare('INSERT INTO documents (chemin_relatif, nom, empreinte, taille, mime, meta, titre, statut, date_document)'
            . ' VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?)')
            ->execute([$chemin, 'Pièce_007.pdf', hash('sha256', $jeton), 'application/pdf', '{}', '007', 'a_controler', '2099-12-31']);

        try {
            $donnees = TableauDeBord::depuisRacine($this->racine)->donnees();
            $html = (new Vue($this->racine . '/templates'))->html('ecrans/tableau-de-bord.twig', $donnees);
            $ligne = null;
            foreach ($donnees['a_classer']['apercu'] as $apercu) {
                if ($apercu['titre'] === 'Pièce_007.pdf') {
                    $ligne = $apercu;
                }
            }

            self::assertNotNull($ligne, 'un titre réduit à « 007 » affiche le nom d’origine');
            self::assertStringNotContainsString('Ouvrir la fiche', $html, 'la ligne est cliquable, le lien n’est plus répété');
            self::assertMatchesRegularExpression(
                '/<li class="ligne-cliquable">\s*<a href="\/documents\/' . $ligne['id'] . '"[^>]*>/s',
                $html,
                'toute la ligne est un lien vers la fiche',
            );
        } finally {
            $pdo->prepare('DELETE FROM documents WHERE chemin_relatif = ?')->execute([$chemin]);
        }
    }

    public function testLesCourriersRecentsNommentUnMessageSansObjetEtSonStatut(): void
    {
        $config = new Config($this->racine);
        $pdo = Base::pdo($config);
        \Ged\Ingestion\Schema::installer($pdo);
        $jeton = bin2hex(random_bytes(4));
        $pdo->prepare('INSERT INTO ingestion_messages (boite, message_id, pieces, sujet, statut, dossier, traite_le, recu_le)'
            . ' VALUES (?, ?, 2, NULL, ?, ?, NOW(), NOW())')
            ->execute(['rc2@gedv2.test', 'rc2-' . $jeton, 'SUCCESS', 'INBOX']);
        try {
            $donnees = TableauDeBord::depuisRacine($this->racine)->donnees();
            $sujets = array_column($donnees['courriers'], 'sujet');

            self::assertContains('Courrier sans objet · 2 pièces', $sujets,
                'un message sans objet est nommé et compté, la section reste alimentée');
            $statuts = array_column($donnees['courriers'], 'statut');
            self::assertContains('traité', $statuts, 'le statut technique est traduit en français');
        } finally {
            $pdo->prepare('DELETE FROM ingestion_messages WHERE message_id = ?')->execute(['rc2-' . $jeton]);
        }
    }

    public function testLaVisionneuseTientSurUneLigneEtLAideDesRaccourcisEstUnPanneau(): void
    {
        $donnees = [
            'ecran' => 'a-traiter',
            'bilan' => ['auto' => 0, 'a_controler' => 1, 'en_cours' => 0, 'seuil' => 80, 'lots' => 0],
            'file' => [],
            'courant' => [
                'id' => 7, 'titre' => 'Pièce à éditer', 'emetteur' => '', 'type' => 'Facture', 'source' => '',
                'source_cle' => '', 'confiance' => null, 'raison' => 'type incertain', 'preuve' => '', 'date' => '2026-10-01',
                'montant' => null, 'etiquettes' => [], 'pages' => 3, 'texte' => [], 'lot' => 0,
                'rendu' => ['url' => '/documents/7/apercu/fichier', 'categorie' => 'pdf', 'pages' => 3,
                    'titre' => 'Pièce à éditer', 'message' => ''],
            ],
            'types' => ['Facture'],
            'csrf' => 'jeton',
            'fusion' => [['id' => 8, 'titre' => 'Pièce voisine']],
            'lotValide' => 0,
            'lotRefus' => [],
        ];
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/a-traiter.twig', $donnees);

        self::assertStringContainsString('data-testid="visionneuse-menu-edition"', $html,
            'les gestes d’édition sont regroupés dans un menu');
        self::assertStringContainsString('data-testid="visionneuse-aide"', $html,
            'l’aide des raccourcis est un panneau, pas un texte en vrac');
        self::assertStringContainsString('data-testid="visionneuse-aide-panneau"', $html);
        self::assertStringNotContainsString('<span class="visionneuse-clavier muted">', $html,
            'les raccourcis ne sont plus jetés dans la barre');
        self::assertStringContainsString('data-testid="edition-tourner-90"', $html, 'les gestes restent accessibles');
        self::assertStringContainsString('data-testid="edition-scinder"', $html);

        $js = (string) file_get_contents($this->racine . '/public/assets/js/visionneuse.js');
        self::assertMatchesRegularExpression('/\.visionneuse-barre\s*\{[^}]*flex-wrap:\s*nowrap/s', $js,
            'la barre d’outils ne passe pas à la ligne');
        $css = (string) file_get_contents($this->racine . '/public/assets/css/ged.css');
        self::assertMatchesRegularExpression('/\.volet-file > summary\s*\{[^}]*flex-wrap:\s*wrap/s', $css,
            'l’en-tête de file s’enroule au lieu d’être coupé');
    }

    public function testLaNouvelleVersionPasseParLeComposantDeDepotEtLesOngletsNeSontPasCoupes(): void
    {
        $donnees = [
            'ecran' => 'bibliotheque',
            'csrf' => 'jeton',
            'peut_sceller' => false,
            'tsa_configuree' => false,
            'peut_ouvrir_poste' => false,
            'lien_ouverture' => '',
            'libelle_ouverture' => '',
            'archivage_succes' => false,
            'archivage_erreur' => '',
            'version_succes' => 0,
            'version_erreur' => '',
            'secours_succes' => 0,
            'secours_erreur' => '',
            'partage_lien' => '',
            'peut_partager_externe' => false,
            'auteur_courant' => 'olivia',
            'relation_succes' => false,
            'relation_erreur' => '',
            // Variables de fiche apportees par les lots d'octobre (favoris, gestes de fiche).
            'est_favori' => false,
            'document_reel' => false,
            'favori_succes' => false,
            'fiche_succes' => '',
            'doc' => [
                'id' => 7, 'titre' => 'Pièce à versionner', 'type' => 'Facture', 'statut' => 'valide',
                'emetteur' => 'Fournisseur Fictif', 'date' => '2026-10-01', 'montant' => null,
                'dossier' => '2026/Facture/Fournisseur_Fictif', 'fichier' => 'Piece.pdf',
                'rendu' => ['url' => '/documents/7/apercu/fichier', 'categorie' => 'pdf', 'pages' => 1,
                    'titre' => 'Pièce à versionner', 'message' => ''],
                'versions' => [], 'secours' => [], 'historique' => [], 'notes' => [], 'liens' => [],
                'partages' => [], 'relations' => [], 'relations_types' => [], 'ouverture' => null,
                'proprietaire' => '', 'nom_origine' => 'Piece.pdf', 'pages' => 1, 'asn' => '', 'storage_type' => 'unencrypted',
                'nom_fichier' => 'Piece.pdf', 'verrou' => ['verrouille' => false, 'par' => '', 'depuis' => ''],
                'archivage' => ['scelle' => false, 'scelle_le' => '', 'echeance' => '', 'tsa_jeton' => '', 'tsa_url' => ''],
                'pdfa' => ['statut' => 'en_attente', 'niveau' => '2b', 'telechargeable' => false, 'chemin' => '',
                    'raison' => '', 'empreinte_sha256' => '', 'reprise' => ''],
            ],
        ];
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/document.twig', $donnees);

        self::assertStringContainsString('data-testid="dialogue-nouvelle-version"', $html,
            'le dépôt d’une version vit dans un dialogue, pas au milieu de la barre de commandes');
        self::assertStringContainsString('data-testid="action-nouvelle-version"', $html,
            'un seul bouton ouvre le dialogue');
        self::assertMatchesRegularExpression(
            '/<input id="document-fichier-version"[^>]*type="file"[^>]*required/',
            $html,
            'le sélecteur natif est présent et obligatoire dans le dialogue',
        );
        self::assertStringContainsString('Fichier de la nouvelle version', $html,
            'le champ du dialogue porte son libellé français');
        self::assertStringNotContainsString('<input id="document-fichier-version" name="fichier" type="file" required',
            $html, 'plus de sélecteur brut dans la fiche');

        $css = (string) file_get_contents($this->racine . '/public/assets/css/ged.css');
        self::assertMatchesRegularExpression('/\.onglets\s*\{[^}]*flex-wrap:\s*wrap/s', $css,
            'les onglets s’enroulent au lieu d’être coupés');
    }

    public function testLesJournauxAccentuentLeursActionsEtDeplientLeurContexte(): void
    {
        self::assertSame('Dépôt du document', \Ged\Ui\Libelles::pour('depot_document'));
        self::assertSame('Version créée', \Ged\Ui\Libelles::pour('version_creee'));

        $html = (new Vue($this->racine . '/templates'))->html('ecrans/journaux.twig', [
            'ecran' => 'journaux',
            'total_journal' => 2,
            'sources' => [['nom' => 'audit', 'existe' => true]],
            'erreur' => null,
            'lignes' => 100,
            'action' => '',
            'actions' => ['depot_document', 'version_creee'],
            'entrees' => [
                ['horodatage' => '02.12.2026 10:00:00', 'action' => 'depot_document', 'utilisateur' => 'olivia',
                    'contexte' => ['document' => '7', 'chemin' => '2026/Facture/Piece.pdf'], 'source' => 'audit'],
                ['horodatage' => '02.12.2026 10:05:00', 'action' => 'version_creee', 'utilisateur' => 'olivia',
                    'contexte' => ['document' => '7', 'version' => '2'], 'source' => 'audit'],
            ],
            'csrf' => 'jeton',
        ]);
        $texte = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        self::assertStringContainsString('Dépôt du document', $texte);
        self::assertStringContainsString('Version créée', $texte);
        self::assertStringNotContainsString('depot_document', $texte, 'la clé brute ne reste pas à l’écran');
        self::assertStringNotContainsString('version_creee', $texte);
        self::assertStringContainsString('data-testid="journal-contexte-1"', $html);
        // Lot v5-admin : le contexte se déplie dans le volet de détails (data-detail), chaque champ
        // gardant son libellé propre — plus de bouillie « Document=7 » dans la ligne.
        self::assertStringContainsString('data-volet-champs', $html);
        self::assertMatchesRegularExpression('/data-detail="[^"]*Document/', $html,
            'chaque champ du contexte est sur sa propre ligne');
        self::assertMatchesRegularExpression('/data-detail="[^"]*Chemin/', $html);
    }

    public function testLesResultatsDeRechercheSontCompactsSansGrandeLigneVide(): void
    {
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/recherche.twig', [
            'ecran' => 'recherche', 'q' => 'maintenance', 'total' => 1, 'duree' => '0,04', 'mode' => 'fulltext',
            'erreur' => null, 'filtres_actifs' => false, 'types_filtre' => [], 'csrf' => 'jeton',
            'semblable' => null, 'semblables_actifs' => false,
            'filtres' => ['type' => null, 'emetteur' => null, 'date_debut' => null, 'date_fin' => null,
                'montant_min' => null, 'montant_max' => null],
            'resultats' => [[
                'id' => 42, 'type' => 'Contrat', 'emetteur' => 'Atelier Fictif SA', 'date' => '2026-10-01', 'montant' => null,
                'titre_segments' => [['t' => 'Contrat de ', 'hit' => false], ['t' => 'maintenance', 'hit' => true]],
                'extraits' => [[['t' => 'Le contrat de ', 'hit' => false], ['t' => 'maintenance', 'hit' => true], ['t' => ' court.', 'hit' => false]]],
                'pertinence' => 4.0,
            ]],
        ]);

        self::assertStringNotContainsString('class="resultat-pied"', $html, 'plus de grande ligne de pied vide');
        self::assertTrue((bool) preg_match('/<div class="resultat-meta">(.*?)<\/div>/s', $html, $enTete),
            'la ligne de métadonnées du résultat est rendue');
        self::assertStringNotContainsString('semblables-42', $enTete[1],
            'aucune action isolée dans la ligne de métadonnées : elle retomberait seule sur une deuxième ligne de la liste');
        self::assertMatchesRegularExpression(
            '/<ul class="dropdown-menu[^"]*">.*href="\\/recherche\\?semblable=42"[^>]*data-testid="semblables-42".*Documents semblables/s',
            $html,
            'l’action « Documents semblables » vit dans le menu « … » de la ligne, avec son lien');
        self::assertStringContainsString('data-testid="recherche-emetteur-42"', $html);
        self::assertStringContainsString('data-testid="recherche-date-42"', $html);
        self::assertDoesNotMatchRegularExpression('/data-testid="resultat-(?:emetteur|date)-/',
            $html, 'le préfixe resultat- reste réservé au résultat lui-même');
        self::assertStringContainsString('Atelier Fictif SA', $html);
        self::assertStringContainsString('01.10.2026', $html);
        self::assertStringContainsString('<mark>maintenance</mark>', $html, 'l’extrait reste surligné');

        $css = (string) file_get_contents($this->racine . '/public/assets/css/ged.css');
        self::assertMatchesRegularExpression('/\.resultat\s*\{[^}]*padding:\s*8px 12px/s', $css,
            'le résultat est compact');
    }

    /** @return array<string, mixed> */
    private function donneesWorkflows(bool $avecDiagramme): array
    {
        return [
            'ecran' => 'workflows', 'installe' => true, 'csrf' => 'jeton',
            'gabarits' => [[
                'nom' => 'facture_a_seuil', 'libelle' => 'Facture à seuil', 'description' => 'Circuit de validation',
                'installe' => true,
            ]],
            'circuits' => [[
                'id' => 1, 'nom' => 'Factures', 'gabarit' => null, 'actif' => true,
                'etats' => [['nom' => 'recu', 'libelle' => 'Reçu', 'initial' => true], ['nom' => 'a_valider', 'libelle' => 'À valider', 'initial' => false]],
                'transitions' => [['de' => 'recu', 'vers' => 'a_valider', 'libelle' => 'Soumettre', 'permission' => 'workflow.transition.valider']],
                'diagramme' => $avecDiagramme ? [[
                    'de' => 'recu', 'vers' => 'a_valider', 'de_libelle' => 'Reçu', 'vers_libelle' => 'À valider',
                    'libelle' => 'Soumettre', 'permission' => 'workflow.transition.valider',
                ]] : [],
                'regles' => [],
            ]],
            'regles' => [], 'journal' => [], 'declencheurs' => ['document_depose' => 'Document déposé'], 'a_porter' => [],
        ];
    }

    public function testLesTransitionsNeSontAfficheesQuUneFoisEtLaReinstallationEstReserveeALAdministrateur(): void
    {
        // Verdict v5 : le volet de droite montre le circuit sélectionné (onglet Circuits).
        $donnees = $this->donneesWorkflows(true);
        $donnees['onglet'] = 'circuits';
        $donnees['circuit_selectionne'] = $donnees['circuits'][0];

        $lecteur = (new Vue($this->racine . '/templates'))->html('ecrans/workflows.twig',
            $donnees + ['administrateur' => false]);
        self::assertStringNotContainsString('data-testid="transitions-texte-1"', $lecteur,
            'le schéma porte déjà les transitions : le texte ne les répète pas');
        self::assertStringContainsString('data-testid="diagramme-transition-1-recu-a_valider"', $lecteur);
        self::assertStringNotContainsString('Réinstaller', $lecteur,
            'un lecteur ne réinstalle pas un gabarit depuis la liste des tâches');
        self::assertStringNotContainsString('action-installer-facture_a_seuil', $lecteur);

        // L'installation des gabarits vit dans l'administration : même geste, autre écran.
        $admin = (new Vue($this->racine . '/templates'))->html('ecrans/workflows-admin.twig',
            $donnees + ['administrateur' => true, 'workflows' => [], 'actions' => [],
                'filtres' => [], 'champs' => []]);
        self::assertStringContainsString('Réinstaller', $admin);
        self::assertStringContainsString('action-installer-facture_a_seuil', $admin);

        $sansSchema = $this->donneesWorkflows(false);
        $sansSchema['onglet'] = 'circuits';
        $sansSchema['circuit_selectionne'] = $sansSchema['circuits'][0];
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/workflows.twig',
            $sansSchema + ['administrateur' => false]);
        self::assertStringContainsString('data-testid="transitions-texte-1"', $html,
            'sans schéma, le texte reste la seule vue des transitions');
    }
}
