<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\Acces;
use Ged\Explorateur\Arbre;
use Ged\Securite\DroitsDossiers;
use Ged\Socle\Registre;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des changements d'accès du volet de détails (lot v4-documents-fluent) : héritage lu, arrêt
 * effectif (règles du parent copiées), rétablissement qui ne retire QUE la copie, niveau accordé,
 * vérification d'une personne. Chaque geste est tracé dans le journal d'audit existant.
 */
final class AccesTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
    }

    protected function tearDown(): void
    {
        $this->tearDownExplorateur();
    }

    public function testLHéritageEtLesReglesSontLusPourUnDossier(): void
    {
        $this->semerCorpusDeBase();
        $compte = $this->compteAvecRefusContrat();
        $chemin = $this->prefixe() . '/2026/Contrat';
        $dossier = (new DroitsDossiers($this->pdo()))->dossierPourChemin($chemin);
        self::assertNotNull($dossier);

        $acces = (new Acces($this->config(), $compte['compte'], false, true))->donnees($chemin, null);
        self::assertSame('dossier', $acces['cible']['type']);
        self::assertSame($dossier, $acces['cible']['dossier_id']);
        self::assertTrue($acces['heritage']);
        self::assertSame('2026', $acces['herite_de'], 'le parent direct est nommé');
        self::assertNotEmpty($acces['groupes']);

        $ligne = null;
        foreach ($acces['regles'] as $regle) {
            if ($regle['groupe'] === $compte['groupe']) {
                $ligne = $regle;
            }
        }
        self::assertNotNull($ligne);
        self::assertFalse($ligne['autorise'], 'le refus explicite de lecture est rendu');
    }

    public function testArretBloqueUnDroitAjouteEnsuiteAuParent(): void
    {
        $this->semerCorpusDeBase();
        $chemin = $this->prefixe() . '/2026';
        $acces = new Acces($this->config(), null, true, true);
        self::assertTrue($acces->changer(['action' => 'arreter', 'dossier' => $chemin])['ok']);

        // Ce nouveau groupe reçoit la lecture sur la racine après l'arrêt.
        $compte = $this->compteAvecRefusContrat()['compte'];
        $droits = new DroitsDossiers($this->pdo());
        $parent = (int) $droits->dossierPourChemin($this->prefixe());
        $dossier = (int) $droits->dossierPourChemin($chemin);
        $enfant = (int) $droits->dossierPourChemin($chemin . '/Facture');
        self::assertTrue($droits->autorise($compte, $parent, 'lire'));
        [$sql, $params] = DroitsDossiers::predicatLecture('cible', $compte);
        $lecture = $this->pdo()->prepare("SELECT ($sql) FROM securite_dossiers cible WHERE cible.id = ?");
        foreach ([$dossier, $enfant] as $id) {
            $lecture->execute([...$params, $id]);
            self::assertSame([false, 0], [$droits->autorise($compte, $id, 'lire'), (int) $lecture->fetchColumn()]);
        }
        self::assertFalse($droits->lisibles($compte)[$chemin]);

        $acces->changer(['action' => 'retablir', 'dossier' => $chemin]);
        self::assertTrue($droits->autorise($compte, $enfant, 'lire'));
        [$sql, $params] = DroitsDossiers::predicatLecture('cible', $compte);
        $lecture = $this->pdo()->prepare("SELECT ($sql) FROM securite_dossiers cible WHERE cible.id = ?");
        $lecture->execute([...$params, $enfant]);
        self::assertSame(1, (int) $lecture->fetchColumn());
    }

    public function testArreterPuisRetablirLHéritageNeToucheQueLaCopie(): void
    {
        $this->semerCorpusDeBase();
        $compte = $this->compteAvecRefusContrat();
        // `2026` n'a aucune règle directe : son parent (la racine du test) en porte une. C'est le cas
        // exact de l'héritage à arrêter, sans écraser une règle humaine.
        $chemin = $this->prefixe() . '/2026';
        $dossier = (int) (new DroitsDossiers($this->pdo()))->dossierPourChemin($chemin);
        $acces = new Acces($this->config(), $compte['compte'], false, true);

        $avant = $this->pdo()->prepare('SELECT COUNT(*) FROM securite_dossiers_droits WHERE dossier_id = ?');
        $avant->execute([$dossier]);
        self::assertSame(0, (int) $avant->fetchColumn(), 'aucune règle directe avant l’arrêt');

        $arret = $acces->changer(['action' => 'arreter', 'dossier' => $chemin, 'auteur' => 'oracle']);
        self::assertTrue($arret['ok']);
        self::assertFalse($arret['acces']['heritage']);

        // La règle du parent est désormais DIRECTE sur le dossier : l'arrêt est réel, pas décoratif.
        $directe = $this->pdo()->prepare('SELECT COUNT(*) FROM securite_dossiers_droits WHERE dossier_id = ?');
        $directe->execute([$dossier]);
        self::assertGreaterThan(0, (int) $directe->fetchColumn());

        $retour = $acces->changer(['action' => 'retablir', 'dossier' => $chemin, 'auteur' => 'oracle']);
        self::assertTrue($retour['acces']['heritage']);
        $directe->execute([$dossier]);
        self::assertSame(0, (int) $directe->fetchColumn(), 'les règles copiées sont retirées');

        $audit = $this->config()->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson';
        self::assertFileExists($audit);
        self::assertStringContainsString('arret_heritage', (string) file_get_contents($audit));
        self::assertStringContainsString('retablir_heritage', (string) file_get_contents($audit));
    }

    /**
     * « Rétablir l'héritage » ne retire QUE les copies listées dans le registre : une règle posée à la
     * main sur le même dossier doit survivre. C'est la contrepartie comportementale de l'exception
     * étroite du DELETE dans `CorbeilleTest`.
     */
    public function testRetablirNeSupprimePasUneRegleManuelleDuDossier(): void
    {
        $this->semerCorpusDeBase();
        $compte = $this->compteAvecRefusContrat();
        $chemin = $this->prefixe() . '/2026';
        $droits = new DroitsDossiers($this->pdo());
        $dossier = (int) $droits->dossierPourChemin($chemin);
        $droits->poserRegle($dossier, $compte['groupe'], 'modifier', true);

        $acces = new Acces($this->config(), $compte['compte'], false, true);
        $acces->changer(['action' => 'arreter', 'dossier' => $chemin, 'auteur' => 'oracle']);
        $retour = $acces->changer(['action' => 'retablir', 'dossier' => $chemin, 'auteur' => 'oracle']);
        self::assertTrue($retour['acces']['heritage']);

        $restantes = $this->pdo()->prepare('SELECT action_code, autorise FROM securite_dossiers_droits'
            . ' WHERE dossier_id = ? AND groupe_id = ?');
        $restantes->execute([$dossier, $compte['groupe']]);
        $regles = $restantes->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(['modifier' => 1], array_map('intval', $regles),
            'la règle manuelle reste, la copie de l’héritage est partie');
    }

    public function testRetablirConserveUneCopieModifieeManuellement(): void
    {
        $this->semerCorpusDeBase();
        $compte = $this->compteAvecRefusContrat();
        $chemin = $this->prefixe() . '/2026';
        $droits = new DroitsDossiers($this->pdo());
        $dossier = (int) $droits->dossierPourChemin($chemin);
        $droits->poserRegle((int) $droits->dossierPourChemin($this->prefixe()), $compte['groupe'], 'modifier', true);
        $acces = new Acces($this->config(), $compte['compte'], false, true);

        $acces->changer(['action' => 'arreter', 'dossier' => $chemin]);
        self::assertTrue($droits->autorise($compte['compte'], $dossier, 'lire'));
        $acces->changer(['action' => 'niveau', 'dossier' => $chemin, 'groupe' => $compte['groupe'],
            'niveau' => 'lire', 'autorise' => '0']);
        $retour = $acces->changer(['action' => 'retablir', 'dossier' => $chemin]);

        self::assertTrue($retour['acces']['heritage']);
        $restantes = $this->pdo()->prepare('SELECT action_code, autorise FROM securite_dossiers_droits'
            . ' WHERE dossier_id = ? AND groupe_id = ?');
        $restantes->execute([$dossier, $compte['groupe']]);
        self::assertSame(['lire' => 0], array_map('intval', $restantes->fetchAll(\PDO::FETCH_KEY_PAIR)),
            'le refus manuel reste et seule la copie intacte est retirée');
    }

    public function testRetablirConserveLaRegleModifieeQuandLeGroupeDuRegistreEstEnTexte(): void
    {
        $this->semerCorpusDeBase();
        $compte = $this->compteAvecRefusContrat();
        $chemin = $this->prefixe() . '/2026';
        $droits = new DroitsDossiers($this->pdo());
        $dossier = (int) $droits->dossierPourChemin($chemin);
        $acces = new Acces($this->config(), $compte['compte'], false, true);
        $acces->changer(['action' => 'arreter', 'dossier' => $chemin]);
        $registre = new Registre($this->config());
        $registre->modifier('acces', static function (array $etat) use ($dossier): array {
            foreach ($etat['heritage_arrete'][$dossier]['copies'] as $index => $copie) {
                $etat['heritage_arrete'][$dossier]['copies'][$index]['groupe'] = (string) $copie['groupe'];
            }

            return $etat;
        });

        $acces->changer(['action' => 'niveau', 'dossier' => $chemin, 'groupe' => $compte['groupe'],
            'niveau' => 'lire', 'autorise' => '0']);
        $acces->changer(['action' => 'retablir', 'dossier' => $chemin]);

        self::assertFalse($droits->autorise($compte['compte'], $dossier, 'lire'));
    }

    public function testRetablirConserveLeRefusPoseDepuisAdministration(): void
    {
        $this->semerCorpusDeBase();
        $compte = $this->compteAvecRefusContrat();
        $chemin = $this->prefixe() . '/2026';
        $droits = new DroitsDossiers($this->pdo());
        $dossier = (int) $droits->dossierPourChemin($chemin);
        $acces = new Acces($this->config(), $compte['compte'], false, true);

        $acces->changer(['action' => 'arreter', 'dossier' => $chemin]);
        self::assertTrue($droits->autorise($compte['compte'], $dossier, 'lire'));
        $droits->poserRegle($dossier, $compte['groupe'], 'lire', false);
        $acces->changer(['action' => 'retablir', 'dossier' => $chemin]);

        self::assertFalse($droits->autorise($compte['compte'], $dossier, 'lire'));
    }

    public function testAccorderUnNiveauEtVerifierLAccesDUnePersonne(): void
    {
        $this->semerCorpusDeBase();
        $compte = $this->compteAvecRefusContrat();
        $chemin = $this->prefixe() . '/2026/Contrat';
        $groupe = $compte['groupe'];
        self::assertGreaterThan(0, $groupe);

        // Un arbre chaud pour ce compte : le changement de droit doit le rendre froid (les dossiers
        // visibles dépendent des ACL, la signature de l'index seule ne bouge pas).
        $arbre = new Arbre($this->config(), $compte['compte'], false);
        $arbre->complet();
        self::assertTrue($arbre->complet()['cache'], 'l’arbre est servi par le cache avant le geste');

        $acces = new Acces($this->config(), $compte['compte'], false, true);
        $accord = $acces->changer(['action' => 'niveau', 'dossier' => $chemin, 'groupe' => $groupe,
            'niveau' => 'lire', 'autorise' => '1', 'auteur' => 'oracle']);
        self::assertTrue($accord['ok']);
        self::assertFalse($arbre->complet()['cache'], 'un changement d’accès invalide l’arbre en cache');
        self::assertStringContainsString('accès accordé', (string) $accord['message']);

        $verification = $acces->changer(['action' => 'verifier', 'dossier' => $chemin,
            'identifiant' => $compte['identifiant'], 'auteur' => 'oracle']);
        self::assertTrue($verification['niveaux']['lire'], 'le refus a été remplacé par une autorisation');

        $audit = (string) file_get_contents($this->config()->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson');
        self::assertStringContainsString('changement_droit', $audit);
        self::assertStringContainsString('verification_acces', $audit);
    }
}
