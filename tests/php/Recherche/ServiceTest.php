<?php

declare(strict_types=1);

namespace Ged\Tests\Recherche;

use Ged\Recherche\Requete;
use Ged\Recherche\Schema;
use PHPUnit\Framework\TestCase;

/** Le moteur : filtres au même périmètre, repli LIKE (fragment, terme court, index retiré), erreur nommée. */
final class ServiceTest extends TestCase
{
    use SupportRecherche;

    protected function setUp(): void
    {
        $this->setUpRecherche();
        $this->deposerCorpus($this->corpusOracle());
    }

    protected function tearDown(): void
    {
        $this->tearDownRecherche();
    }

    public function testFiltresTexteEtMontantPartagentLeMemePerimetre(): void
    {
        $resultat = $this->moteur()->rechercher(Requete::depuisParametres(['q' => 'facture', 'montant_min' => '1000']));

        self::assertNull($resultat->erreur?->cause);
        self::assertSame(1, $resultat->total, 'le total applique le filtre montant, pas seulement la liste');
        self::assertSame('Facture AN-5001', $resultat->trouvailles[0]->titre);
    }

    public function testFiltreSeulSansTexteListeLeFondsFiltre(): void
    {
        $resultat = $this->moteur()->rechercher(Requete::depuisParametres(['q' => '', 'type' => 'Assurance']));

        self::assertSame('liste', $resultat->mode);
        self::assertSame(1, $resultat->total);
        self::assertSame('Police RC avenant', $resultat->trouvailles[0]->titre);
    }

    public function testSansTexteNiFiltreLeFondsEstListeDuPlusRecent(): void
    {
        $resultat = $this->moteur()->rechercher(new Requete(''));

        self::assertSame(6, $resultat->total);
        self::assertSame('Facture énergie', $resultat->trouvailles[0]->titre, 'la plus récente d’abord');
    }

    public function testFragmentInterneBasculeSurLeRepliLike(): void
    {
        $resultat = $this->moteur()->rechercher(new Requete('ntrat'));

        self::assertSame('like', $resultat->mode);
        self::assertSame(
            ['Contrat de maintenance CM-2026-04', 'Facture AN-5001'],
            array_map(static fn ($t): string => $t->titre, array_slice($resultat->trouvailles, 0, 2)),
        );
    }

    /**
     * Constat 7 : « la dernière facture de Hornbach » rendait zéro résultat parce que les mots de
     * liaison étaient cherchés comme des termes. La demande en langage courant doit trouver les
     * pièces, la plus récente en tête.
     */
    public function testUneDemandeEnLangageCourantTrouveLaDerniereFacture(): void
    {
        $resultat = $this->moteur()->rechercher(new Requete('la dernière facture de Atelier Horizon'));

        self::assertNull($resultat->erreur?->cause);
        self::assertSame(1, $resultat->total, '« dernière » et « de » ne sont pas des mots du document');
        self::assertSame('Facture AN-5001', $resultat->trouvailles[0]->titre);

        $toutes = $this->moteur()->rechercher(new Requete('dernière facture'));
        self::assertSame(2, $toutes->total, 'les deux factures du corpus sont trouvées');
        self::assertSame('Facture énergie', $toutes->trouvailles[0]->titre,
            'l’intention « dernière » classe par date, la pièce la plus récente en tête');
    }

    /**
     * Repli LIKE : « pelle » ne doit pas sortir pour un relevé qui ne contient que « appelle » ;
     * une vraie occurrence (« pelle hydraulique ») sort et porte le champ qui a matché.
     */
    public function testUnSousMotAccidentelNeSortPasDuRepliLike(): void
    {
        $inserer = $this->pdo->prepare('INSERT INTO ' . Schema::TABLE
            . ' (cle, chemin, document_id, titre, type, emetteur, date_document, montant, contenu, signature)'
            . ' VALUES (?, ?, NULL, ?, ?, ?, ?, NULL, ?, ?)');
        $inserer->execute([hash('sha256', 'ui1/releve'), 'ui1/releve.txt', 'Relevé de compte Client Fictif', 'Relevé',
            'Banque Fictive SA', '2026-10-02', 'La banque vous appelle pour confirmer le solde.',
            hash('sha256', 'ui1/releve-contenu')]);
        $inserer->execute([hash('sha256', 'ui1/pelle'), 'ui1/pelle.txt', 'Facture entretien', 'Facture',
            'ChaufTech Fictif', '2026-10-03', 'Intervention sur pelle hydraulique.',
            hash('sha256', 'ui1/pelle-contenu')]);
        // Index retiré : on force le repli LIKE, celui qui tolérait le sous-mot interne.
        $this->pdo->exec('ALTER TABLE ' . Schema::TABLE . ' DROP INDEX ' . Schema::INDEX_PLEIN_TEXTE);

        $resultat = $this->moteur()->rechercher(new Requete('pelle'));

        self::assertSame('like', $resultat->mode);
        self::assertSame(1, $resultat->total, '« appelle » ne contient pas le mot « pelle »');
        self::assertSame(['Facture entretien'], array_map(static fn ($t): string => $t->titre, $resultat->trouvailles));
        self::assertContains('contenu', $resultat->trouvailles[0]->champs, 'le champ qui a matché est nommé');
    }

    /**
     * « pelle » ne fait sortir que les documents dont le TEXTE contient ce mot : « appelle » ne suffit pas,
     * en plein texte comme en repli LIKE, et un résultat « Texte du document » porte toujours un extrait.
     */
    public function testUnMotAbsentDuTexteNeFaitPasSortirLeDocument(): void
    {
        $inserer = $this->pdo->prepare('INSERT INTO ' . Schema::TABLE
            . ' (cle, chemin, document_id, titre, type, emetteur, date_document, montant, contenu, signature)'
            . ' VALUES (?, ?, NULL, ?, ?, ?, ?, NULL, ?, ?)');
        $lignes = [
            ['releve', 'Relevé de compte Olivier Fictif', 'Relevé', 'Banque Fictive SA',
                'Le conseiller vous appelle. Il rappelle que le solde est à jour. Chapelle-sur-Fictive.'],
            ['pelle', 'Facture entretien engin', 'Facture', 'ChaufTech Fictif', 'Intervention sur pelle hydraulique.'],
        ];
        foreach ($lignes as [$cle, $titre, $type, $emetteur, $contenu]) {
            $inserer->execute([hash('sha256', 'ui3/' . $cle), 'ui3/' . $cle . '.txt', $titre, $type, $emetteur,
                '2026-10-02', $contenu, hash('sha256', 'ui3/c-' . $cle)]);
        }

        foreach (['fulltext', 'like'] as $mode) {
            if ($mode === 'like') {
                $this->pdo->exec('ALTER TABLE ' . Schema::TABLE . ' DROP INDEX ' . Schema::INDEX_PLEIN_TEXTE);
            }
            $resultat = $this->moteur()->rechercher(new Requete('pelle'));
            $titres = array_map(static fn ($t): string => $t->titre, $resultat->trouvailles);
            self::assertSame(['Facture entretien engin'], $titres, "mode $mode : seul le texte contenant le mot sort");
            self::assertSame(1, $resultat->total, "mode $mode : le total suit");
            self::assertContains('contenu', $resultat->trouvailles[0]->champs);
            self::assertNotSame([], $resultat->trouvailles[0]->extraits, "mode $mode : un extrait est fourni");
        }
    }

    public function testUnTermeDeMoinsDeQuatreLettresPasseParLike(): void
    {
        $resultat = $this->moteur()->rechercher(new Requete('RH'));

        self::assertSame('like', $resultat->mode, 'MyISAM n’indexe pas moins de quatre lettres');
        self::assertSame('Attestation de travail', $resultat->trouvailles[0]->titre);
    }

    public function testIndexFulltextRetireActiveLeRepliLikeSansMigration(): void
    {
        $moteur = $this->moteur();
        $moteur->rechercher(new Requete('maintenance'));
        $this->pdo->exec('ALTER TABLE ' . Schema::TABLE . ' DROP INDEX ' . Schema::INDEX_PLEIN_TEXTE);

        $resultat = $moteur->rechercher(new Requete('maintenance'));

        self::assertNull($resultat->erreur?->cause);
        self::assertSame('like', $resultat->mode, 'un écran ne répare jamais le schéma');
        self::assertSame('Contrat de maintenance CM-2026-04', $resultat->trouvailles[0]->titre);
    }

    public function testUnFragmentResteCherchableQuandLIndexEstIndisponible(): void
    {
        $moteur = $this->moteur(false);   // pas d'auto-installation : on veut voir le repli
        $moteur->rechercher(new Requete('maintenance'));   // chauffe l'index
        $this->pdo->exec('ALTER TABLE ' . Schema::TABLE . ' DROP INDEX ' . Schema::INDEX_PLEIN_TEXTE);

        $resultat = $moteur->rechercher(new Requete('maintenance'));

        self::assertNull($resultat->erreur?->cause);
        self::assertSame('like', $resultat->mode);
        self::assertNotEmpty($resultat->trouvailles);
    }

    public function testUnePieceMarqueeAbsenteSortDuPerimetre(): void
    {
        // Défaut du 09.12 : une pièce dont le fichier n'est plus sur le disque restait proposée par la
        // recherche (et sa miniature répondait 404). Le dossier fait foi, même avant réconciliation
        // de l'index.
        $avant = $this->moteur()->rechercher(new Requete('maintenance'));
        self::assertNotEmpty($avant->trouvailles);
        $titre = $avant->trouvailles[0]->titre;

        $this->pdo->prepare('UPDATE documents SET absent_depuis = ? WHERE titre = ?')
            ->execute([date('Y-m-d H:i:s'), $titre]);
        try {
            $apres = $this->moteur()->rechercher(new Requete('maintenance'));
            $titres = array_map(static fn ($t): string => $t->titre, $apres->trouvailles);
            self::assertNotContains($titre, $titres, 'une pièce absente du disque sort du périmètre');
        } finally {
            // Le corpus est partagé par les autres oracles du répertoire : on rend la pièce présente.
            $this->pdo->prepare('UPDATE documents SET absent_depuis = NULL WHERE titre = ?')->execute([$titre]);
        }
    }

    public function testUnePieceMiseALaCorbeilleSortDuPerimetre(): void
    {
        $avant = $this->moteur()->rechercher(new Requete('maintenance'));
        self::assertNotEmpty($avant->trouvailles);
        $titre = $avant->trouvailles[0]->titre;

        $this->pdo->prepare('UPDATE documents SET supprime_le = ? WHERE titre = ?')
            ->execute([date('Y-m-d H:i:s'), $titre]);
        try {
            $apres = $this->moteur()->rechercher(new Requete('maintenance'));
            $titres = array_map(static fn ($t): string => $t->titre, $apres->trouvailles);
            self::assertNotContains($titre, $titres, 'une pièce à la corbeille sort du périmètre');
        } finally {
            $this->pdo->prepare('UPDATE documents SET supprime_le = NULL WHERE titre = ?')->execute([$titre]);
        }
    }

    public function testUneErreurSqlEstNommee(): void
    {
        $this->pdo->exec('DROP TABLE ' . Schema::TABLE);   // table du secteur uniquement

        $resultat = $this->moteur()->rechercher(new Requete('maintenance'));

        self::assertNotNull($resultat->erreur);
        self::assertSame('recherche plein texte', $resultat->erreur->etape);
        self::assertNotSame('', $resultat->erreur->cause);
        self::assertNotSame('', $resultat->erreur->reference);
    }

    /** Une référence qui contient une année (« CM-2026-04 ») se cherche telle quelle, sans filtre de date. */
    public function testUneReferenceAvecAnneeSeChercheTelleQuelle(): void
    {
        $resultat = $this->moteur()->rechercher(new Requete('CM-2026-04'));

        self::assertNotEmpty($resultat->trouvailles, 'la référence du contrat est introuvable');
        self::assertSame('Contrat de maintenance CM-2026-04', $resultat->trouvailles[0]->titre);
    }

    /** P3 a) : une année demandée fait passer la date avant le comptage du corps. */
    public function testUneAnneeDemandeeClasseLesPiecesLesPlusRecentesEnTete(): void
    {
        $resultat = $this->moteur()->rechercher(new Requete('facture 2026'));

        self::assertContains($resultat->mode, ['fulltext', 'like'], 'le moteur peut replier sur LIKE');
        self::assertSame(
            ['Facture énergie', 'Facture AN-5001'],
            array_map(static fn ($t): string => $t->titre, array_slice($resultat->trouvailles, 0, 2)),
            'à type et titre égaux, novembre (énergie, 02.03) passe avant janvier (AN-5001, 12.01)',
        );
    }

    /** P3 b) : le type et l'émetteur nommés priment sur un simple mot du corps. */
    public function testLeTypeEtLEmetteurNommesPrimentSurLePleinTexte(): void
    {
        $resultat = $this->moteur()->rechercher(new Requete('derniere facture Atelier Horizon'));

        self::assertSame('Facture AN-5001', $resultat->trouvailles[0]->titre,
            'le Contrat du même émetteur ne passe pas devant une Facture');
        $titres = array_map(static fn ($t): string => $t->titre, $resultat->trouvailles);
        self::assertNotContains('Contrat de maintenance CM-2026-04', $titres,
            'un autre type n’est pas une facture, même avec le même émetteur');
    }

    /** P3 d) : recherche par champ, le nom du champ n'est pas cherché dans le texte. */
    public function testLaRechercheParChampDevientUnVraiFiltre(): void
    {
        $parEmetteur = $this->moteur()->rechercher(new Requete('emetteur:"Régies Énergie Léman"'));
        self::assertSame(1, $parEmetteur->total);
        self::assertSame('Facture énergie', $parEmetteur->trouvailles[0]->titre);

        $parType = $this->moteur()->rechercher(new Requete('type:Facture'));
        self::assertSame(2, $parType->total, 'les deux factures du corpus');

        $parAnnee = $this->moteur()->rechercher(new Requete('annee:2025'));
        self::assertSame(1, $parAnnee->total);
        self::assertSame('Police RC avenant', $parAnnee->trouvailles[0]->titre);

        $combine = $this->moteur()->rechercher(new Requete('emetteur:Atelier type:Contrat'));
        self::assertSame(1, $combine->total);
        self::assertSame('Contrat de maintenance CM-2026-04', $combine->trouvailles[0]->titre);
    }
}
