<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\Arbre;
use Ged\Explorateur\Dossiers;
use Ged\Securite\DroitsDossiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du balayage disque de l'explorateur (`Dossiers::dossiersDisque`) : c'est lui qui fait
 * apparaître les dossiers VIDES dans l'arbre, donc il voit exactement les répertoires visibles du
 * fonds, jamais un fichier ni un dossier caché technique (.versions, .corbeille, .cache).
 *
 * Ces oracles figent le CONTRAT du balayage (dossiers visibles seulement, vides compris, noms à
 * métacaractère intacts) : la façon d'énumérer le répertoire peut changer sans jamais changer ce que
 * voit l'écran.
 */
final class DossiersDisqueTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
    }

    protected function tearDown(): void
    {
        Arbre::viderCache($this->config());
        $this->tearDownExplorateur();
    }

    public function testLeBalayageRendLesDossiersVisiblesYComprisVidesEtRienDAutre(): void
    {
        $p = $this->prefixe();
        $racine = $this->fonds();
        foreach ([$p . '/2026/Facture', $p . '/Vide', $p . '/.cache', $p . '/Dossier [1]/Enfant'] as $dossier) {
            self::assertTrue(mkdir($racine . '/' . $dossier, 0775, true) || is_dir($racine . '/' . $dossier), $dossier);
        }
        file_put_contents($racine . '/' . $p . '/piece.txt', "pièce synthétique\n");

        $liste = (new Dossiers($this->config(), null, true))->dossiersDisque('');

        self::assertSame([
            $p,
            $p . '/2026',
            $p . '/2026/Facture',
            $p . '/Dossier [1]',
            $p . '/Dossier [1]/Enfant',
            $p . '/Vide',
        ], $liste, 'dossiers visibles seulement, vides compris, nom à métacaractère intact');
    }

    public function testLeBalayageDUneSousArborescenceRendDesCheminsRelatifsAuFonds(): void
    {
        $p = $this->prefixe();
        $racine = $this->fonds();
        foreach ([$p . '/2026/Facture/Atelier A', $p . '/2025'] as $dossier) {
            self::assertTrue(mkdir($racine . '/' . $dossier, 0775, true) || is_dir($racine . '/' . $dossier), $dossier);
        }

        $liste = (new Dossiers($this->config(), null, true))->dossiersDisque($p . '/2026');

        self::assertSame([$p . '/2026/Facture', $p . '/2026/Facture/Atelier A'], $liste);
    }

    /**
     * Le balayage d'un LECTEUR applique la même règle que `DroitsDossiers::autorise`, sans requête
     * par dossier : un sous-dossier SANS règle hérite du parent, un refus explicite coupe la branche.
     */
    public function testLeBalayageDUneLecteurSuitLaRegleACLSansRequeteParDossier(): void
    {
        $p = $this->prefixe();
        $racine = $this->fonds();
        foreach ([$p . '/SansRegle/Enfant', $p . '/Refus', $p . '/FermeDepot/Enfant', $p . '/Vide'] as $dossier) {
            self::assertTrue(mkdir($racine . '/' . $dossier, 0775, true) || is_dir($racine . '/' . $dossier), $dossier);
        }

        $droits = new DroitsDossiers($this->pdo());
        $groupe = $droits->creerGroupe('explorateur-' . $this->sel, 'utilisateur');
        $this->pdo()->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute(['explorateur-' . $this->sel . '@exemple.test', password_hash('secret', PASSWORD_DEFAULT), 'utilisateur']);
        $compte = (int) $this->pdo()->lastInsertId();
        $droits->ajouterCompteAuGroupe($compte, $groupe);
        $this->pdo()->prepare('INSERT INTO securite_dossiers (parent_id, chemin_relatif) VALUES (NULL, ?)')->execute([$p]);
        $racineId = (int) $this->pdo()->lastInsertId();
        $this->pdo()->prepare('INSERT INTO securite_dossiers (parent_id, chemin_relatif) VALUES (?, ?)')->execute([$racineId, $p . '/Refus']);
        $refusId = (int) $this->pdo()->lastInsertId();
        $this->pdo()->prepare('INSERT INTO securite_dossiers (parent_id, chemin_relatif) VALUES (?, ?)')->execute([$racineId, $p . '/FermeDepot']);
        $fermeDepotId = (int) $this->pdo()->lastInsertId();
        $droits->poserRegle($racineId, $groupe, 'lire', true);
        $droits->poserRegle($refusId, $groupe, 'lire', false);
        // Règle la plus proche qui n'est PAS « lire » : elle ne masque pas la lecture héritée.
        $droits->poserRegle($fermeDepotId, $groupe, 'deposer', false);

        $liste = (new Dossiers($this->config(), $compte, false))->dossiersDisque('');

        self::assertContains($p, $liste);
        self::assertContains($p . '/SansRegle', $liste, 'un dossier sans règle hérite de la lecture du parent');
        self::assertContains($p . '/SansRegle/Enfant', $liste);
        self::assertNotContains($p . '/Refus', $liste, 'un refus explicite de lire retire la branche');
        self::assertNotContains($p . '/Refus/Enfant', $liste);
        self::assertContains($p . '/FermeDepot', $liste,
            'une règle plus proche qui refuse seulement le DÉPÔT ne masque pas la lecture héritée');
        self::assertContains($p . '/FermeDepot/Enfant', $liste);

        // La carte précalculée dit exactement ce que dirait la décision dossier par dossier.
        foreach ($liste as $chemin) {
            $dossier = $droits->dossierPourChemin($chemin);
            self::assertNotNull($dossier);
            self::assertTrue($droits->autorise($compte, $dossier, 'lire'), 'visible : ' . $chemin);
        }
        $refus = $droits->dossierPourChemin($p . '/Refus');
        self::assertNotNull($refus);
        self::assertFalse($droits->autorise($compte, $refus, 'lire'));

        // Un compte SANS aucune règle ne voit RIEN : une carte ACL vide n'est pas « pas de filtre ».
        $this->pdo()->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute(['explorateur-' . $this->sel . '-sans@exemple.test', password_hash('secret', PASSWORD_DEFAULT), 'utilisateur']);
        $sansDroit = (int) $this->pdo()->lastInsertId();
        self::assertSame([], (new Dossiers($this->config(), $sansDroit, false))->dossiersDisque(''),
            'un compte sans règle ACL ne découvre aucun dossier');
    }

    public function testUnDossierDuFondsAbsentNeRendAucunDossier(): void
    {
        self::assertSame([], (new Dossiers($this->config(), null, true))->dossiersDisque('Inexistant-' . $this->prefixe()));
    }
}
