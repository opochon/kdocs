<?php

declare(strict_types=1);

namespace Ged\Tests\Fiche;

use Ged\Fiche\Historique;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de l'historique d'un objet (équivalent GEDv2 de `GET /objects/{type}/{objectid}/history`) :
 * versions archivées ET déplacements réels, du plus récent au plus ancien, lus du fonds ; aucune date
 * inventée et une base sans ligne ne fait jamais échouer la lecture.
 */
final class HistoriqueTest extends TestCase
{
    use SupportFiche;

    /** Le déplacement tracé n'existe qu'en mode gabarit (sur un serveur existant, rien ne bouge). */
    private string|false $rangementAvant;

    protected function setUp(): void
    {
        $this->rangementAvant = getenv('RANGEMENT');
        putenv('RANGEMENT=gabarit');
        $this->setUpCorpus();
    }

    protected function tearDown(): void
    {
        $this->rangementAvant === false ? putenv('RANGEMENT') : putenv('RANGEMENT=' . $this->rangementAvant);
        $this->tearDownCorpus();
    }

    public function testLHistoriqueReunitVersionsEtDeplacementsDuPlusRecentAuPlusAncien(): void
    {
        $depot = new DepotFichiers($this->config);
        $id = $this->deposerFiche('contrat.txt', 'Contrat synthétique', 'version une');
        $version = $depot->remplacerContenu($id, $this->pieceADeposer('contrat-v2.txt', 'version deux'), 'alice@exemple.test');
        // Le geste de la fiche écrit le sidecar d'auteur (constat 5) ; ici on l'écrit comme le fait la
        // route pour vérifier que l'historique le lit.
        (new \Ged\Fiche\Extraction($this->config))->ecrireVersionMeta($id, $version, 'alice@exemple.test',
            'Nouvelle version déposée depuis la fiche');
        // Une version posée par un compte de SERVICE ne doit jamais afficher son identifiant.
        $versionAuto = $depot->remplacerContenu($id,
            $this->pieceADeposer('contrat-v3.txt', 'version trois'), 'reclassement-12h15');
        (new \Ged\Fiche\Extraction($this->config))->ecrireVersionMeta($id, $versionAuto, 'reclassement-12h15',
            'Reclassement automatique');
        $depot->mettreAJour($id, ['type' => 'Contrat'], 'alice@exemple.test');

        $historique = (new Historique($this->config))->pour($id);

        self::assertNotEmpty($historique, 'l’historique doit porter les gestes réels du document');
        $quois = implode(' | ', array_column($historique, 'quoi'));
        self::assertStringContainsString('Version ' . $version . ' enregistrée', $quois, 'chaque version archivée doit être listée');
        self::assertStringContainsString('par Alice', $quois, 'l’auteur est un nom de personne, pas un compte brut');
        self::assertStringNotContainsString('alice@exemple.test', $quois, 'l’identifiant de compte n’est pas affiché');
        self::assertStringNotContainsString('reclassement-12h15', $quois, 'un compte technique n’est jamais montré');
        self::assertStringContainsString('Version ' . $versionAuto . ' enregistrée par un traitement automatique — Reclassement automatique', $quois,
            'le geste automatique reste lisible, sans son compte de service mais avec son auteur en mots');
        self::assertStringNotContainsString('v001_', $quois, 'aucun nom d’archive technique à l’écran');
        self::assertStringContainsString('Déplacé de «', $quois, 'le changement de rangement est tracé en langage courant');
        self::assertStringContainsString('2026 › Facture › Atelier Fictif SA', $quois,
            'le dossier est lisible avec des séparateurs, pas un chemin de fichier');
        self::assertStringNotContainsString('2026/Facture', $quois, 'aucun chemin brut à l’écran');
        self::assertStringNotContainsString('contrat-v2.txt', $quois, 'le nom de fichier interne n’est pas montré');
        self::assertContains('version', array_column($historique, 'nature'));
        self::assertContains('deplacement', array_column($historique, 'nature'));

        $quands = array_column($historique, 'quand');
        $attendu = $quands;
        rsort($attendu);
        self::assertSame($attendu, $quands, 'le plus récent doit venir en tête');
    }

    /**
     * Cas réels constatés sur k-ged2 après le déploiement de 319a4d9c (documents 96 et 125) : le journal
     * porte un identifiant de connexion (`he060-noms`) et des « déplacements » qui ne changent que
     * l'orthographe du dossier (underscore → espace) ; la v1 d'avant les sidecars n'a pas d'auteur.
     */
    public function testAucunCompteTechniqueEtAucunFauxDeplacementDansLActivite(): void
    {
        $id = $this->deposerFiche('facture-hornbach.txt', 'Facture Hornbach', 'facture de test',
            ['auteur' => 'ingestion']);
        $inserer = $this->pdo->prepare('INSERT INTO document_deplacements'
            . ' (document_id, chemin_avant, chemin_apres, cause, auteur) VALUES (?, ?, ?, ?, ?)');
        // Document 125 : le dossier est seulement normalisé (`_` → espace), par un compte technique.
        $inserer->execute([$id,
            '2026/Facture/HORNBACH_Baumarkt_(Schweiz)_SA/Facture_Hornbach_3029044556.pdf',
            '2026/Facture/HORNBACH Baumarkt (Schweiz) SA/Facture_Hornbach_3029044556.pdf',
            'mise_a_jour', 'he060-noms']);
        // Document 96 : même normalisation sur le dossier « Police d’assurance ».
        $inserer->execute([$id,
            '2010/Police_d’assurance/Emetteur_a_identifier/Synthèse_de_souscription.pdf',
            '2010/Police d’assurance/Emetteur_a_identifier/Synthèse_de_souscription.pdf',
            'mise_a_jour', 'he060-noms']);
        // Un VRAI déplacement doit continuer à se lire comme un déplacement.
        $inserer->execute([$id,
            '2026/Facture/HORNBACH Baumarkt (Schweiz) SA/Facture_Hornbach_3029044556.pdf',
            '2026/Facture/Atelier Fictif SA/Facture_Hornbach_3029044556.pdf',
            'mise_a_jour', 'alice@exemple.test']);

        $historique = (new Historique($this->config))->pour($id);
        $quois = implode(' | ', array_column($historique, 'quoi'));

        // a) Un identifiant de compte n'est jamais une personne.
        self::assertStringNotContainsString('he060-noms', $quois, 'le compte technique n’est jamais affiché');
        self::assertStringContainsString('Reclassé dans « 2026 › Facture › HORNBACH Baumarkt (Schweiz) SA » par un traitement automatique',
            $quois, 'la normalisation du dossier est dite en mots, avec son auteur en clair');
        // b) Origine et destination identiques : ce n'est pas un déplacement.
        self::assertStringNotContainsString(
            'Déplacé de « 2026 › Facture › HORNBACH Baumarkt (Schweiz) SA » vers « 2026 › Facture › HORNBACH Baumarkt (Schweiz) SA »',
            $quois, 'deux fois le même dossier ne doit jamais s’afficher comme un déplacement');
        self::assertStringContainsString('Reclassé dans « 2010 › Police d’assurance › Emetteur a identifier » par un traitement automatique',
            $quois, 'le dossier du document 96 est nommé lisiblement, sans chemin brut');
        // Le vrai déplacement garde son geste et nomme une personne.
        self::assertStringContainsString(
            'Déplacé de « 2026 › Facture › HORNBACH Baumarkt (Schweiz) SA » vers « 2026 › Facture › Atelier Fictif SA » par Alice',
            $quois, 'un changement réel de dossier reste un déplacement attribué à une personne');
        // c) La v1 sans sidecar n'est jamais « Version 1 enregistrée » tout court.
        self::assertStringContainsString('Version 1 enregistrée à l’import', $quois,
            'la première version dit d’où elle vient quand aucun sidecar ne nomme son auteur');
        self::assertStringNotContainsString('Version 1 enregistrée |', $quois . ' |',
            'l’import est nommé, jamais une version orpheline');
    }

    public function testUnIdentifiantSansLigneRendUneListeVideSansEchouer(): void
    {
        self::assertSame([], (new Historique($this->config))->pour(999999));
        self::assertSame([], (new Historique($this->config))->pour(0));
    }
}
